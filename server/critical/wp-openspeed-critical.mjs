// WP OpenSpeed critical CSS generator. Runs in a throwaway container (server/bin/wp-openspeed-critical), never in PHP-FPM.
//
//   node wp-openspeed-critical.mjs --origin=http://127.0.0.1 --site=https://example.com --out=/data/critical
//                                  [--page=/path/ ...] [--force]
//
// For each page (the site's sitemap, or --page): asks nginx for the HTML with ?openspeed-nocritical=1. With that
// parameter the plugin returns the page as it is served today (minified copies, delayed scripts), without the critical
// CSS, plus a marker with the state (on, off, excluded, unverifiable), the page signature and the list of stylesheets
// that may get critical CSS. Which sheets qualify and the signature come ONLY from the plugin; nothing is decided twice.
//
// A page that is on and has a new signature is opened in Chromium (phone 412x915 and desktop 1366x900, before any
// interaction) and, for each listed sheet, the rules whose selector matches an element of the first screen (plus a
// 400 px margin) are kept. Everything Chromium asks for comes from nginx through this process (nothing goes out to
// the internet: other addresses are aborted and Chromium uses a dead proxy). Result: pages/<sha256(path)>.json,
// written atomically. The plugin uses it only while the page has the same signature and the same sheets.
//
// Used CSS (only when the plugin asks for it in the marker): for each sheet, the rules whose selector matches some
// element of the WHOLE page (no position filter, so it does not depend on the screen) or whose classes and ids all show
// up in the HTML or in the code of the site's scripts (a class added by JavaScript). Written to used/<sha256 of the
// content>.css (pages with the same reduced sheet share the file, so the browser cache still works across pages);
// nginx serves it at /openspeed-used/. A file no page cites is removed after 48 h (a cached page may still cite it).
import puppeteer from 'puppeteer-core';
import postcss from 'postcss';
import { transformSync } from 'esbuild';
import { createHash } from 'node:crypto';
import http from 'node:http';
import { mkdirSync, readFileSync, writeFileSync, renameSync, readdirSync, unlinkSync, existsSync, statSync, rmSync } from 'node:fs';

// 2 (1.3.0): same version as the plugin (CRITICAL_VERSION). A file of another version is rebuilt.
const VERSION = 2;
const PARAM = 'openspeed-nocritical=1';
const DELAYED = 'text/openspeed-delayed';   // type of the scripts the plugin delays until the first interaction
const MARGIN = 400;                          // px below the first screen that also count
const MAX_CSS = 400 * 1024;                  // critical CSS larger than this: the page gets none (something went wrong)
const MAX_HTML = 8 * 1024 * 1024;
const VIEWPORTS = {
  phone: { width: 412, height: 915, deviceScaleFactor: 1, isMobile: true, hasTouch: true },
  desktop: { width: 1366, height: 900, deviceScaleFactor: 1 },
};
const TARGET = ['chrome58', 'edge18', 'firefox57', 'safari11', 'ios11'];   // the same as the minifier
const SAFE_MEDIA = /^[\w\s(),:.\/-]{1,200}$/;

function die(msg) { console.error(`wp-openspeed-critical: ${msg}`); process.exit(2); }
const arg = { page: [], force: false };
for (const a of process.argv.slice(2)) {
  const m = a.match(/^--(origin|site|out|page)=(.*)$/s);
  if (m) { if (m[1] === 'page') arg.page.push(m[2]); else arg[m[1]] = m[2]; }
  else if (a === '--force') arg.force = true;
  else die(`unknown argument: ${a}`);
}
if (!arg.origin || !arg.site || !arg.out) die('usage: --origin=<nginx> --site=<public address> --out=<folder> [--page=/x/] [--force]');
if (process.getuid?.() === 0) die('refused: does not run as root');
const SITE = new URL(arg.site), ORIGIN = new URL(arg.origin);
if (SITE.pathname !== '/' || SITE.search) die('--site must be the root of the domain');
const PAGES_DIR = `${arg.out}/pages`;
mkdirSync(PAGES_DIR, { recursive: true, mode: 0o755 });
const USED_DIR = `${arg.out}/used`;
const USED_VERSION = 2;
const MAX_USED = 2 * 1024 * 1024;        // a reduced sheet bigger than this: the full one stays
const MAX_JS = 8 * 1024 * 1024;          // script text searched for classes added by JavaScript
const KEEP_USED_MS = 48 * 3600 * 1000;

const st = { pages: 0, built: 0, kept: 0, off: 0, excluded: 0, unverifiable: 0, no_sheets: 0, failures: 0, removed: 0, bytes: 0 };
const usedStats = {};
const unverifiable = [];
const errors = [];
const log = m => console.error(`wp-openspeed-critical: ${m}`);

// ---------- Network: everything of the site comes from nginx (Host and scheme of the public address), once per run ----------
// node:http and not fetch: Node's fetch drops the Host header (forbidden by the spec), and WordPress would redirect
// to the canonical domain.
const memo = new Map();
function request(path) {
  return new Promise((resolve, reject) => {
    const req = http.get({ host: ORIGIN.hostname, port: ORIGIN.port || 80, path, timeout: 30000,
      headers: { host: SITE.host, 'x-forwarded-proto': SITE.protocol.replace(':', ''), 'user-agent': 'openspeed-critical', 'accept-encoding': 'identity' } }, res => {
      const parts = []; let n = 0;
      res.on('data', d => { n += d.length; if (n > 32 * 1024 * 1024) { req.destroy(new Error('response too large')); } else parts.push(d); });
      res.on('end', () => resolve({ status: res.statusCode, type: String(res.headers['content-type'] || 'application/octet-stream'), body: Buffer.concat(parts),
        retry: Number(res.headers['retry-after']) || 0 }));
      res.on('error', reject);
    });
    req.on('timeout', () => req.destroy(new Error('timed out')));
    req.on('error', reject);
  });
}
// Requests with a query string go to PHP, and nginx setups often rate limit them (429). At most one such request every
// QUERY_PAUSE_MS, and 429/502/503/504 or a network error are retried (up to 4 times, honoring Retry-After). Still
// failing, the failure is marked transient: an existing critical file is then kept (see below).
const QUERY_PAUSE_MS = Number(process.env.OPENSPEED_QUERY_PAUSE_MS || 700);
let lastQuery = 0;
const sleep = ms => new Promise(r => setTimeout(r, ms));
async function paced(path) {
  let r = null;
  for (let attempt = 1; attempt <= 4; attempt++) {
    if (path.includes('?')) {
      const wait = lastQuery + QUERY_PAUSE_MS - Date.now();
      if (wait > 0) await sleep(wait);
      lastQuery = Date.now();
    }
    try { r = await request(path); } catch (e) { r = { status: 0, error: String(e?.message || e) }; }
    if (![0, 429, 502, 503, 504].includes(r.status)) return r;
    await sleep(Math.min(30000, Math.max((r.retry || 0) * 1000, 2000 * attempt)));
  }
  r.transient = true;
  return r;
}
function fromSite(url) {
  const u = new URL(url);
  if (u.origin !== SITE.origin) return Promise.resolve(null);
  if (!memo.has(u.href)) memo.set(u.href, paced(u.pathname + u.search));
  return memo.get(u.href);
}

async function pageList() {
  if (arg.page.length) return arg.page;
  const locs = async path => {
    // With the parameter: outside the nginx cache (a cached sitemap may predate a new page).
    const r = await fromSite(new URL(`${path}?${PARAM}`, SITE).href);
    // Like the preload job: 301 (WordPress redirects sitemap_index.xml to wp-sitemap.xml), 404 and 410 = no sitemap here.
    if (!r || [301, 404, 410].includes(r.status)) return null;
    if (r.status !== 200) throw new Error(`sitemap ${path}: HTTP ${r.status || r.error}`);
    return [...r.body.toString('utf8').matchAll(/<loc>\s*([^<\s]+)\s*<\/loc>/g)].map(m => m[1].replace(/&amp;/g, '&'));
  };
  const all = ['/'];
  let index = await locs('/sitemap_index.xml');
  if (index === null) index = await locs('/wp-sitemap.xml');
  for (const sm of index || []) {
    // The same host is enough: the sitemap may say http:// behind a proxy that terminates TLS.
    const s = new URL(sm);
    if (s.host !== SITE.host) continue;
    for (const p of (await locs(s.pathname)) || []) {
      const u = new URL(p);
      if (u.host === SITE.host && !u.search && !/\.(jpe?g|png|webp|gif|avif|svg|pdf|xml|kml)$/i.test(u.pathname)) all.push(u.pathname);
    }
  }
  return [...new Set(all)];
}

const fileOf = path => `${createHash('sha256').update(path).digest('hex').slice(0, 32)}.json`;
function write(file, obj) {
  const tmp = `${file}.${process.pid}.tmp`;
  writeFileSync(tmp, JSON.stringify(obj), { mode: 0o644 });
  renameSync(tmp, file);
}
function readJson(file) { try { return JSON.parse(readFileSync(file, 'utf8')); } catch { return null; } }
function remove(file) { try { if (existsSync(file)) unlinkSync(file); } catch { /* keep going */ } }

// ---------- CSS ----------
// Elementor placeholders ("text-align:{{VALUE}}") and empty rules without a selector ("}{}") in ORIGINAL files (with
// minification off; the minifier already removes them): browsers drop those declarations, postcss rejects the file.
// Same rule as the minifier: removed only outside strings and comments. Used only when postcss rejects the file.
function withoutPlaceholders(css) {
  const kept = [];
  const masked = css.replace(/\x01/g, '').replace(/"(?:\\.|[^"\\\n])*"|'(?:\\.|[^'\\\n])*'|\/\*[\s\S]*?\*\//g, x => { kept.push(x); return `\x01${kept.length - 1}\x01`; });
  const clean = masked
    .replace(/(?<=[{;])\s*-?[A-Za-z][\w-]*\s*:[^;{}\x01]*\{\{[A-Z_]+\}\}(?:[^;{}\x01]|\{\{[A-Z_]+\}\})*(?:;|(?=\}))/g, '')
    .replace(/(?<=\})\s*\{\s*\}|^\s*\{\s*\}/g, '');
  return clean.replace(/\x01(\d+)\x01/g, (_, i) => kept[Number(i)]);
}
function parseCss(text) {
  try { return postcss.parse(text, { from: undefined }); }
  catch { return postcss.parse(withoutPlaceholders(text), { from: undefined }); }
}

// States and pseudo-elements are left out of the "matches some element" test only; the kept rule stays whole.
const DYNAMIC = /::?(?:-(?:webkit|moz|ms|o)-[\w-]+|hover|focus(?:-visible|-within)?|active|visited|target|before|after|first-letter|first-line|marker|placeholder(?:-shown)?|selection|backdrop|file-selector-button|any-link|link|autofill)(?![\w-])(?:\([^()]*\))?/gi;
function forTest(sel) {
  let s = sel.replace(DYNAMIC, '').trim();
  if (s === '' || /[>+~]$/.test(s)) s += ' *';
  return s;
}
const inKeyframes = r => r.parent?.type === 'atrule' && /keyframes$/i.test(r.parent.name);
// A relative url() is made root-relative (the <style> lives in the HTML, in another folder).
function absolute(value, base) {
  return value.replace(/url\(\s*(['"]?)([^'")]+)\1\s*\)/gi, (t, q, u) => {
    if (/^(data:|https?:|\/|#|about:|blob:)/i.test(u.trim())) return t;
    const x = new URL(u.trim(), base);
    return `url(${q}${x.pathname}${x.search}${x.hash}${q})`;
  });
}

function criticalOf(sheet, matched, selectors, fonts) {
  const r = sheet.root.clone();
  r.walkRules(x => {
    if (inKeyframes(x)) return;
    if (!x.selectors.some(s => matched.has(selectors.get(forTest(s))))) x.remove();
  });
  const used = [];
  r.walkDecls(d => { if (/^(font|font-family|animation|animation-name)$/i.test(d.prop) || d.prop.startsWith('--')) used.push(d.value.toLowerCase()); });
  const cited = n => { n = n.replace(/^['"]|['"]$/g, '').trim().toLowerCase(); return n !== '' && used.some(v => v.includes(n)); };
  r.walkAtRules(a => {
    // @font-face: only the faces whose file the browser downloaded while building the page.
    if (/^font-face$/i.test(a.name)) {
      let src = ''; a.walkDecls('src', d => { src += d.value; });
      const urls = [...src.matchAll(/url\(\s*['"]?([^'")]+)/gi)].map(x => { try { return new URL(x[1], sheet.base).pathname; } catch { return ''; } });
      if (!urls.some(u => fonts.has(u))) a.remove();
    } else if (/keyframes$/i.test(a.name)) { if (!cited(a.params)) a.remove(); }
    else if (/^(charset|import)$/i.test(a.name)) a.remove();   // @import in the middle of a <style> does not apply
  });
  let changed = true;
  while (changed) { changed = false; r.walkAtRules(a => { if (a.nodes && a.nodes.length === 0) { a.remove(); changed = true; } }); }
  r.walkDecls(d => { if (/url\(/i.test(d.value)) d.value = absolute(d.value, sheet.base); });
  let css = r.toString().trim();
  if (!css) return '';
  css = transformSync(css, { loader: 'css', minify: true, target: TARGET, logLevel: 'silent', charset: 'utf8' }).code.trim();
  if (sheet.media !== 'all') css = `@media ${sheet.media}{${css}}`;
  return css;
}

// Used CSS: form and open states are left out of the test too (the critical CSS does not change).
const DYNAMIC_USED = /::?(?:checked|disabled|enabled|indeterminate|default|invalid|valid|user-invalid|user-valid|in-range|out-of-range|required|optional|read-only|read-write|empty|open|closed|popover-open|modal|fullscreen|playing|paused|target-within|focus-within|focus-visible|focus)(?![\w-])(?:\([^()]*\))?/gi;
function forTestUsed(sel) {
  // Attributes can change after interaction. Document queries cannot see shadow parts or slotted content.
  if (sel.includes('[') || /::(?:part|slotted)\(/i.test(sel)) return '*';
  let s = forTest(sel).replace(DYNAMIC_USED, '').trim();
  if (s !== sel.trim() && /:(?:is|where|not|has)\(/i.test(sel)) return '*';
  if (/^[>+~]/.test(s)) s = '* ' + s;
  if (s === '' || /[>+~]$/.test(s)) s += ' *';
  return s;
}
// Classes and ids of a selector (".a", "#b").
const marks = sel => [...sel.matchAll(/([.#])(-?[_a-zA-Z\u00a0-\uffff][\w\u00a0-\uffff-]*)/g)].map(m => m[1] + m[2]);
// The sheet with only the rules the page uses. A rule stays when one selector matches an element (states and
// pseudo-elements left out of the test) or when its classes and ids all show up in "text" (HTML + the site's scripts).
// @font-face and @keyframes: only those cited by what stayed. A relative url() becomes root-relative (the file is
// served from another folder). The media stays on the <link> (the plugin only swaps the address). Returns the CSS, or
// null when too large.
// In two steps: usedRules() on every sheet; then, with what ALL of them and the HTML cite (fonts and animations
// defined in another sheet), finishUsed() drops the @font-face and @keyframes nobody cites.
function usedRules(sheet, used, selectors, text, keepParts) {
  const r = sheet.root.clone();
  const keep = s => {
    if (keepParts.some(x => s.includes(x))) return true;   // "Always keep" in the panel
    const t = forTestUsed(s);
    if (used.has(selectors.get(t))) return true;
    const m = marks(t);
    return m.length > 0 && m.every(x => text.includes(x.slice(1)));
  };
  r.walkRules(x => {
    if (inKeyframes(x)) return;
    const ok = x.selectors.filter(keep);
    if (!ok.length) x.remove(); else if (ok.length < x.selectors.length) x.selectors = ok;
  });
  return r;
}
// Values that cite fonts and animations in the rules that stayed (rule declarations only: the font-family inside an
// @font-face does not cite the face itself).
function citations(r, out) {
  r.walkDecls(d => { if (d.parent?.type === 'rule' && !inKeyframes(d.parent) && (/^(font|font-family|animation|animation-name)$/i.test(d.prop) || d.prop.startsWith('--'))) out.push(d.value.toLowerCase()); });
}
// Returns the CSS, or null when too large.
function finishUsed(sheet, r, citedValues) {
  const cited = n => { n = n.replace(/^['"]|['"]$/g, '').trim().toLowerCase(); return citedValues === null || (n !== '' && citedValues.some(v => v.includes(n))); };
  r.walkAtRules(a => {
    if (/^font-face$/i.test(a.name)) { let fam = ''; a.walkDecls('font-family', d => { fam = d.value; }); if (fam && !cited(fam)) a.remove(); }
    else if (/keyframes$/i.test(a.name)) { if (!cited(a.params)) a.remove(); }
    else if (/^charset$/i.test(a.name)) a.remove();
    else if (/^import$/i.test(a.name)) a.params = absolute(a.params, sheet.base);
  });
  // Even an empty named layer establishes cascade order.
  let changed = true;
  while (changed) { changed = false; r.walkAtRules(a => { if (a.nodes && a.nodes.length === 0 && !/^layer$/i.test(a.name)) { a.remove(); changed = true; } }); }
  r.walkDecls(d => { if (/url\(/i.test(d.value)) d.value = absolute(d.value, sheet.base); });
  // Not minified again: the rules stay as they are in the sheet (esbuild would rewrite custom property values, 0.3s -> .3s).
  const css = r.toString().trim();
  return css.length > MAX_USED ? null : css;
}
// Writes used/<hash>.css (atomic; the same content is the same file) and returns the hash.
function writeUsed(css) {
  const h = createHash('sha256').update(css).digest('hex').slice(0, 32);
  const file = `${USED_DIR}/${h}.css`;
  if (!existsSync(file)) {
    mkdirSync(USED_DIR, { recursive: true, mode: 0o755 });
    const tmp = `${file}.${process.pid}.tmp`;
    writeFileSync(tmp, css, { mode: 0o644 });
    renameSync(tmp, file);
  }
  rmSync(`${file}.orphan`, { force: true });
  return h;
}

// ---------- Browser ----------
const browser = await puppeteer.launch({
  executablePath: process.env.OPENSPEED_CHROME,
  headless: 'shell',
  // --no-sandbox: the container cannot create namespaces (no capabilities, no-new-privileges, default seccomp); the
  // isolation is the throwaway container itself. It only opens pages of the site, served by this process.
  args: ['--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--hide-scrollbars', '--no-first-run',
    '--proxy-server=127.0.0.1:9', '--disable-background-networking', '--disable-component-update',
    '--disable-domain-reliability', '--disable-sync', '--metrics-recording-only', '--mute-audio'],
});

// A page that, in the browser, uses a sheet or loads a file the plugin did not check (inserted by a script, imported
// by another sheet, fetched): it gets no critical CSS, like the pages the plugin already marks unverifiable.
class Unverifiable extends Error {}

// Font preload (1.3.0): the fonts that draw what is VISIBLE on the first screen, with the area each one covers. Text
// (and the content of ::before/::after, like icon fonts) inside the screen on both axes, after the clipping of its
// ancestors (overflow, clip, clip-path, contain), visible (checkVisibility: display, visibility, opacity); the family
// is the first one in the list with an @font-face valid here (@media and @supports that apply, at any level); a generic
// family (sans-serif...) before it draws with the system font and ends the search; the faces of that family with the
// same style and a covering weight, and only the subsets (unicode-range) that have a character of the text, give the
// addresses (src). Runs in the browser; only readable sheets (of this site). Returns [[address, area], ...].
// Inline backgrounds (style="background-image:url(...)" or already deferred by the plugin, data-openspeed-bg) on the
// first screen (+ MARGIN), on this screen. A fixed/sticky element (itself or an ancestor) counts as first screen (it
// shows while scrolling without coming near through the flow); one without a box (display:none) does not (the browser
// does not download it; if it shows later, the plugin's loader takes it when it comes near). Address normalized as the
// plugin does: of this site, the (decoded) path + query; of another site, the whole address.
function firstScreenBackgrounds(H) {
  const out = new Set();
  const pinned = x => /^(fixed|sticky)$/.test(getComputedStyle(x).position);
  const norm = u => {
    try {
      const x = new URL(u, location.href);
      if (x.origin !== location.origin) return x.href;
      let p = x.pathname; try { p = decodeURIComponent(p); } catch { /* kept */ }
      // raw query, as in the HTML (URL() would encode spaces and accents, and the plugin compares the raw one)
      const q = u.split('#')[0], i = q.indexOf('?');
      return p + (i >= 0 && i < q.length - 1 ? q.slice(i) : '');
    } catch { return null; }
  };
  for (const e of document.querySelectorAll('[data-openspeed-bg], [style*="background" i]')) {
    const u = e.getAttribute('data-openspeed-bg') || (/url\(\s*['"]?([^'")]+)['"]?\s*\)/i.exec(e.style.backgroundImage || '') || [])[1];
    if (!u) continue;
    let fixed = false;
    for (let a = e; a && a !== document.documentElement; a = a.parentElement) if (pinned(a)) { fixed = true; break; }
    const r = e.getBoundingClientRect();
    if (fixed || ((r.width || r.height) && r.top + scrollY < H)) { const n = norm(u.trim()); if (n) out.add(n); }
  }
  return [...out];
}

function firstScreenFonts() {
  const faces = [];
  const rules = (rs, base) => {
    for (const r of rs) {
      if (r instanceof CSSFontFaceRule) { faces.push([r, base]); continue; }
      if (r instanceof CSSImportRule) { if (r.styleSheet && (!r.media?.mediaText || matchMedia(r.media.mediaText).matches)) sheet(r.styleSheet); continue; }
      if (r instanceof CSSMediaRule && !matchMedia(r.media.mediaText).matches) continue;
      if (r instanceof CSSSupportsRule && !CSS.supports(r.conditionText)) continue;
      if (r.cssRules) rules(r.cssRules, base);
    }
  };
  const sheet = f => { if (f.disabled || (f.media?.mediaText && !matchMedia(f.media.mediaText).matches)) return;
    let rs; try { rs = f.cssRules; } catch { return; } rules(rs, f.href || location.href); };
  for (const f of document.styleSheets) sheet(f);
  const clean = n => n.trim().replace(/^['"]|['"]$/g, '').toLowerCase();
  const weight = v => ({ normal: 400, bold: 700 })[String(v).trim()] ?? parseInt(v, 10);
  const list = faces.map(([r, base]) => {
    const st = r.style, w = String(st.getPropertyValue('font-weight') || '400').trim().split(/\s+/).map(weight);
    const src = [...String(st.getPropertyValue('src')).matchAll(/url\(\s*["']?([^"')]+)/g)].map(m => { try { return new URL(m[1], base).href; } catch { return ''; } }).filter(Boolean);
    const ranges = String(st.getPropertyValue('unicode-range') || '').split(',').map(x => x.trim().replace(/^u\+/i, '')).filter(Boolean).map(x => {
      if (x.includes('-')) { const [a, b] = x.split('-'); return [parseInt(a, 16), parseInt(b, 16)]; }
      if (x.includes('?')) return [parseInt(x.replace(/\?/g, '0'), 16), parseInt(x.replace(/\?/g, 'F'), 16)];
      return [parseInt(x, 16), parseInt(x, 16)];
    });
    return { ranges, fam: clean(st.getPropertyValue('font-family')), style: (st.getPropertyValue('font-style') || 'normal').trim().split(/\s+/)[0], min: w[0], max: w[1] ?? w[0], src };
  });
  const families = new Set(list.map(f => f.fam));
  const used = new Map();
  const W = innerWidth, H = innerHeight;
  const clip = el => {
    let l = 0, t = 0, r = W, b = H;
    for (let a = el; a && a !== document.documentElement; a = a.parentElement) {
      const cs = getComputedStyle(a);
      if (cs.overflowX !== 'visible' || cs.overflowY !== 'visible' || cs.clip !== 'auto' || cs.clipPath !== 'none' || /paint|strict|content/.test(cs.contain)) {
        const q = a.getBoundingClientRect(); l = Math.max(l, q.left); t = Math.max(t, q.top); r = Math.min(r, q.right); b = Math.min(b, q.bottom);
      }
      if (cs.position === 'fixed') break;
    }
    return [l, t, r, b];
  };
  const area = (q, [l, t, r, b]) => Math.max(0, Math.min(q.right, r) - Math.max(q.left, l)) * Math.max(0, Math.min(q.bottom, b) - Math.max(q.top, t));
  const visible = el => el.checkVisibility ? el.checkVisibility({ opacityProperty: true, visibilityProperty: true, contentVisibilityAuto: true }) : true;
  const GENERIC = /^(serif|sans-serif|monospace|cursive|fantasy|system-ui|ui-[a-z-]+|emoji|math|fangsong)$/;
  const family = cs => { for (const x of cs.fontFamily.split(',').map(clean)) { if (families.has(x)) return x; if (GENERIC.test(x)) return null; } return null; };
  const count = (cs, a, text) => {
    if (a < 4) return;
    const fam = family(cs);
    if (!fam) return;
    const style = /italic|oblique/.test(cs.fontStyle) ? 'italic' : 'normal', w = weight(cs.fontWeight), k = `${fam}|${style}|${w}`;
    const u = used.get(k) || [fam, style, w, 0, new Set()];
    u[3] += a; for (const ch of text) u[4].add(ch.codePointAt(0));
    used.set(k, u);
  };
  const tw = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  for (let n = tw.nextNode(); n; n = tw.nextNode()) {
    const el = n.parentElement;
    if (!n.nodeValue.trim() || !el) continue;
    const rg = document.createRange(); rg.selectNodeContents(n);
    const q = rg.getBoundingClientRect();
    if (!q.width || !q.height || q.top >= H || q.bottom <= 0 || q.left >= W || q.right <= 0 || !visible(el)) continue;
    count(getComputedStyle(el), area(q, clip(el)), n.nodeValue.replace(/\s+/g, ''));
  }
  // ::before/::after with a real glyph (icon fonts): the element's area on the screen, up to the font size squared. An
  // empty content (overlays, clearfix), only spaces or CSS escapes of control characters ("\a"), the alternative text
  // after " / ", and a hidden or transparent pseudo-element do not count.
  for (const el of document.body.querySelectorAll('*')) {
    const q = el.getBoundingClientRect();
    if (!q.width || !q.height || q.top >= H || q.bottom <= 0 || q.left >= W || q.right <= 0) continue;
    for (const ps of ['::before', '::after']) {
      const cs = getComputedStyle(el, ps);
      const m = /^(["'])((?:\\.|(?!\1).)*)\1/s.exec(cs.content);
      const text = m ? m[2].replace(/\\[0-9a-f]{1,6}\s?/gi, h => { const c = parseInt(h.slice(1), 16); return c > 32 && c !== 127 ? String.fromCodePoint(c) : ''; }).replace(/\\(.)/g, '$1').replace(/\s+/g, '') : '';
      if (!text || cs.display === 'none' || cs.visibility === 'hidden' || !(parseFloat(cs.opacity) > 0) || !visible(el)) continue;
      count(cs, Math.min(area(q, clip(el)), parseFloat(cs.fontSize) ** 2 || 0), text);
    }
  }
  const out = new Map();
  for (const [fam, style, w, a, chars] of used.values()) {
    let c = list.filter(f => f.fam === fam && (f.style === style || (style === 'italic' && f.style === 'oblique')));
    if (!c.length) c = list.filter(f => f.fam === fam);
    const covers = c.filter(f => w >= f.min && w <= f.max);
    const chosen = covers.length ? covers : c.sort((x, y) => Math.abs(x.min - w) - Math.abs(y.min - w)).slice(0, 1).flatMap(f => c.filter(g => g.min === f.min));
    const hasText = f => !f.ranges.length || [...chars].some(ch => f.ranges.some(([i, j]) => ch >= i && ch <= j));
    for (const f of chosen) if (hasText(f)) for (const u of f.src) out.set(u, (out.get(u) || 0) + a);
  }
  return [...out];
}

async function checkDelayed(pg, delayedInHtml) {
  // No delayed script may have run during the measurement (it would be the state after the interaction).
  // How many there are, the plugin counts in the marker (real scripts only; text and <template> do not count).
  const left = await pg.evaluate(t => document.querySelectorAll(`script[type="${t}"]`).length, DELAYED);
  if (left !== delayedInHtml) throw new Error(`delayed scripts ran during the measurement (${delayedInHtml - left})`);
}

async function measure(html, path, selectors, checked, delayedInHtml, usedSelectors, withOrigins) {
  // Preconnect: third-party origins requested before any interaction (how many times; whether a request was a font).
  const origins = new Map();
  const used = new Set();
  const matched = new Set(), fonts = new Set(), fontStart = new Map(), firstScreen = new Map(), backgrounds = new Set();
  // What a script asks for while loading (imported module, import(), inserted script or sheet, fetch, XHR) is not in
  // the HTML and the signature does not cover it. Every request of these kinds must be in the plugin's checked list.
  const CHECKED_TYPES = new Set(['script', 'stylesheet', 'fetch', 'xhr', 'eventsource', 'websocket']);
  const requested = [];
  for (const vp of Object.values(VIEWPORTS)) {
    const ctx = await browser.createBrowserContext();
    try {
      const pg = await ctx.newPage();
      await pg.setViewport(vp);
      // The first screen is the one BEFORE any interaction: the plugin's delayed scripts run only on keyboard, mouse,
      // touch or wheel. Headless Chromium may synthesize a mouse move on its own; those events stop here, before any
      // listener of the page (capture phase on the window, registered before everything else).
      await pg.evaluateOnNewDocument(() => {
        for (const e of ['keydown', 'mousedown', 'mousemove', 'touchmove', 'touchstart', 'touchend', 'wheel', 'pointerdown', 'pointermove']) {
          window.addEventListener(e, ev => ev.stopImmediatePropagation(), { capture: true, passive: true });
        }
      });
      await pg.setRequestInterception(true);
      pg.on('request', async req => {
        try {
          const u = req.url();
          if (u.startsWith('data:')) return req.continue();
          if (CHECKED_TYPES.has(req.resourceType()) && !req.isNavigationRequest()) requested.push(u);
          if (withOrigins && !(req.isNavigationRequest() && req.frame() === pg.mainFrame()) && /^https?:/i.test(u)) {
            const o = new URL(u).origin;
            if (o !== SITE.origin) { const a = origins.get(o) || [0, false]; origins.set(o, [a[0] + 1, a[1] || req.resourceType() === 'font']); }
          }
          if (!['GET', 'HEAD'].includes(req.method())) return req.abort();
          if (req.isNavigationRequest() && req.frame() === pg.mainFrame()) {
            return new URL(u).origin === SITE.origin ? req.respond({ status: 200, contentType: 'text/html; charset=UTF-8', body: html }) : req.abort();
          }
          const r = await fromSite(u);   // null = another domain (analytics, fonts CDN...): aborted
          if (!r || !r.status) return req.abort();
          return req.respond({ status: r.status, contentType: r.type, body: r.body });
        } catch { try { await req.abort(); } catch { /* already handled */ } }
      });
      await pg.goto(new URL(path, SITE).href, { waitUntil: 'networkidle0', timeout: 60000 });
      await pg.evaluate(() => document.fonts.ready);
      await sleep(300);
      if (checked === null) {
        await checkDelayed(pg, delayedInHtml);
        continue;
      }
      const idx = await pg.evaluate((sels, margin) => {
        scrollTo(0, 0);
        const H = innerHeight + margin, seen = new Map();
        // No box (display:none, empty): counts by the position of the first ancestor with a box. Rules that hide
        // things at the top are critical too.
        const above = el => {
          if (seen.has(el)) return seen.get(el);
          let e = el, r = null;
          while (e) { r = e.getBoundingClientRect(); if (r.width || r.height || e === document.documentElement) break; e = e.parentElement; }
          const v = !e || r.top < H; seen.set(el, v); return v;
        };
        const out = [];
        sels.forEach((s, i) => {
          let els;
          try { els = document.querySelectorAll(s); } catch { out.push(i); return; }   // Chromium does not parse it: kept
          for (const el of els) if (above(el)) { out.push(i); break; }
        });
        return out;
      }, [...selectors.keys()], MARGIN);
      idx.forEach(i => matched.add(i));
      // Used CSS: the whole page (any position, any box), in the same state, before any interaction.
      if (usedSelectors) {
        for (const i of await pg.evaluate(sels => {
          const out = [];
          sels.forEach((s, i) => { try { if (document.querySelector(s)) out.push(i); } catch { out.push(i); } });
          return out;
        }, [...usedSelectors.keys()])) used.add(i);
      }
      const usedSheets = await pg.evaluate(() => {
        const out = [];
        const walk = f => { if (f.href) out.push(f.href); let rs = []; try { rs = [...f.cssRules]; } catch { /* other origin */ }
          for (const r of rs) if (r.styleSheet) walk(r.styleSheet); };
        for (const f of document.styleSheets) walk(f);
        return out;
      });
      const odd = usedSheets.find(u => !checked.has(u));
      if (odd) throw new Unverifiable(`sheet used in the browser and not checked by the plugin: ${odd.slice(0, 160)}`);
      const req = requested.find(u => !checked.has(u));
      if (req) throw new Unverifiable(`file requested while loading and not checked by the plugin: ${req.slice(0, 160)}`);
      await checkDelayed(pg, delayedInHtml);
      for (const [u, a] of await pg.evaluate(firstScreenFonts)) firstScreen.set(u, (firstScreen.get(u) || 0) + a);
      for (const u of await pg.evaluate(firstScreenBackgrounds, vp.height + MARGIN)) backgrounds.add(u);
      const names = await pg.evaluate(() => performance.getEntriesByType('resource').map(e => [e.name, e.startTime]).filter(([n]) => /\.(woff2?|ttf|otf|eot)(\?|#|$)/i.test(n)));
      for (const [n, t] of names) {
        fonts.add(new URL(n).pathname);
        if (!fontStart.has(n) || fontStart.get(n) > t) fontStart.set(n, t);
      }
    } finally { await ctx.close(); }
  }
  // Fonts to preload: woff2 of this site that draws visible text on the first screen (on either screen) AND that the
  // browser did download (of a family's faces, only the subsets of the characters used are downloaded); the 2 that
  // cover the largest area (tie: the one requested first). Path with the query, as the CSS asks for it.
  const preload = [...fontStart].filter(([n]) => firstScreen.get(n) > 0 && new URL(n).origin === SITE.origin && /\.woff2$/i.test(new URL(n).pathname))
    .sort((a, b) => firstScreen.get(b[0]) - firstScreen.get(a[0]) || a[1] - b[1]).slice(0, 2).map(([n]) => { const u = new URL(n); return u.pathname + u.search; });
  return { matched, fonts, preload, backgrounds: [...backgrounds].sort(), used,
    origins: [...origins].sort((a, b) => b[1][0] - a[1][0] || (a[0] < b[0] ? -1 : 1)).slice(0, 8).map(([o, [, f]]) => [o, f]) };
}

// Marker the plugin adds with ?openspeed-nocritical=1: <!--openspeed-critical BASE64(JSON)-->
function marker(html) {
  const m = html.match(/<!--openspeed-critical ([A-Za-z0-9+/=]+)-->/);
  if (!m) return null;
  try { return JSON.parse(Buffer.from(m[1], 'base64').toString('utf8')); } catch { return null; }
}

async function processPage(path) {
  const file = `${PAGES_DIR}/${fileOf(path)}`;
  const r = await fromSite(new URL(`${path}?${PARAM}`, SITE).href);
  if (!r || r.status !== 200 || !/^text\/html(;|$)/i.test(r.type)) { const e = new Error(`HTTP ${r?.status || r?.error}`); e.transient = !!r?.transient; throw e; }
  if (r.body.length > MAX_HTML) throw new Error('HTML too large');
  const html = r.body.toString('utf8');
  const mk = marker(html);
  if (!mk || mk.version !== VERSION || typeof mk.state !== 'string') throw new Error('page without the plugin marker (WP OpenSpeed inactive or not 1.3?)');
  if (mk.state !== 'on' && !(mk.preconnect === true && mk.state === 'unverifiable')) {
    remove(file);
    // A sheet that cannot be checked (CSS served by PHP, third party, with @import): no critical CSS.
    if (mk.state === 'unverifiable') { st.unverifiable++; unverifiable.push(`${path}: ${String(mk.reason || '').slice(0, 160)}`); }
    else st[mk.state === 'excluded' ? 'excluded' : 'off']++;
    return;
  }
  if (mk.path !== path || !/^[0-9a-f]{32}$/.test(mk.signature || '') || !Array.isArray(mk.sheets) || !Number.isInteger(mk.delayed)) throw new Error('invalid marker');
  if (!mk.sheets.length && mk.preconnect !== true) { remove(file); st.no_sheets++; return; }
  const current = readJson(file);
  async function writeOriginsOnly() {
    const result = await measure(html, path, null, null, mk.delayed, null, true);
    write(file, { version: VERSION, path, signature: mk.signature, generated: new Date().toISOString(),
      origins_only: true, origins_version: 2, origins: result.origins });
    st.built++;
  }
  if (mk.preconnect === true && (mk.origins_only === true || mk.state === 'unverifiable' || !mk.sheets.length)) {
    if (!arg.force && current?.version === VERSION && current.path === path && current.signature === mk.signature
      && current.origins_version === 2 && Array.isArray(current.origins)) { st.kept++; return; }
    await writeOriginsOnly();
    return;
  }
  // Used CSS asked for: a file without "used", or whose used CSS is gone from disk, is rebuilt too.
  const withUsed = mk.used === true;
  if (withUsed && usedStats.used_before === undefined) Object.assign(usedStats, { used_before: 0, used_after: 0, used_removed: 0 });
  // "Always keep" (selector parts from the panel): when it changes, the file is rebuilt.
  const keepParts = withUsed && Array.isArray(mk.keep) ? mk.keep.filter(x => typeof x === 'string' && x !== '' && x.length <= 100).slice(0, 50) : [];
  const usedOk = !withUsed || (current?.used_version === USED_VERSION
    && JSON.stringify(current?.used_keep ?? null) === JSON.stringify(keepParts)
    && Array.isArray(current.used) && current.used.length === mk.sheets.length
    && current.used.every(h => h === null || (typeof h === 'string' && /^[0-9a-f]{32}$/.test(h) && existsSync(`${USED_DIR}/${h}.css`))));
  if (!arg.force && current?.version === VERSION && current.signature === mk.signature && current.path === path && Array.isArray(current.fonts) && Array.isArray(current.backgrounds) && usedOk
    && (mk.preconnect !== true || (current.origins_version === 2 && Array.isArray(current.origins)))) { st.kept++; return; }

  // Sheets: the text comes from nginx (the same file a visitor downloads).
  const sheets = [];
  const selectors = new Map();
  const usedSelectors = withUsed ? new Map() : null;
  for (const f of mk.sheets) {
    if (typeof f.href !== 'string' || typeof f.media !== 'string' || !SAFE_MEDIA.test(f.media)) throw new Error('invalid sheet in the marker');
    const url = new URL(f.href, new URL(path, SITE));
    const c = await fromSite(url.href);
    if (!c || c.status !== 200) { const e = new Error(`sheet ${url.pathname}: HTTP ${c?.status || c?.error || 'other domain'}`); e.transient = !!c?.transient; throw e; }
    const root = parseCss(c.body.toString('utf8'));
    root.walkRules(x => {
      if (inKeyframes(x)) return;
      for (const s of x.selectors) {
        const t = forTest(s); if (!selectors.has(t)) selectors.set(t, selectors.size);
        if (usedSelectors) { const u = forTestUsed(s); if (!usedSelectors.has(u)) usedSelectors.set(u, usedSelectors.size); }
      }
    });
    sheets.push({ href: f.href, media: f.media, root, base: url.href, size: c.body.length });
  }
  const checked = new Set([...(Array.isArray(mk.all) ? mk.all : []), ...(Array.isArray(mk.scripts) ? mk.scripts : [])]
    .map(h => { try { return new URL(h, new URL(path, SITE)).href; } catch { return ''; } }));
  let m;
  try { m = await measure(html, path, selectors, checked, mk.delayed, usedSelectors, mk.preconnect === true); }
  catch (e) {
    if (!(e instanceof Unverifiable)) throw e;
    if (mk.preconnect === true) { await writeOriginsOnly(); return; }
    remove(file); st.unverifiable++; unverifiable.push(`${path}: ${e.message}`);
    return;
  }
  const out = sheets.map(s => ({ href: s.href, css: criticalOf(s, m.matched, selectors, m.fonts) }));
  const total = out.reduce((n, s) => n + s.css.length, 0);
  if (total > MAX_CSS) throw new Error(`critical CSS of ${Math.round(total / 1024)} KB (limit ${MAX_CSS / 1024} KB)`);
  const extra = {};
  // Third-party origins for the preconnect (only with the option on).
  if (mk.preconnect === true) { extra.origins_version = 2; extra.origins = m.origins; }
  if (withUsed) {
    // Where to look for classes added by JavaScript: the HTML (inline scripts) and the site's scripts it cites
    // (delayed ones included, which have not run yet: data-openspeed-src).
    let text = html;
    for (const s of html.matchAll(/<script\b[^>]*?\s(?:data-openspeed-)?src\s*=\s*["']([^"']+)["']/gi)) {
      if (text.length > MAX_JS) break;
      let u; try { u = new URL(s[1].replace(/&#0?38;|&amp;/g, '&'), new URL(path, SITE)); } catch { continue; }
      if (u.origin !== SITE.origin) continue;
      const c = await fromSite(u.href);
      if (c && c.status === 200) text += '\n' + c.body.toString('utf8');
    }
    const reduced = sheets.map(sh => usedRules(sh, m.used, usedSelectors, text, keepParts));
    // Cited by any sheet of the page or by the HTML (inline <style> and style="...": the whole HTML, to be safe).
    const citedValues = [text.toLowerCase()];
    for (const r of reduced) citations(r, citedValues);
    // A stylesheet that stays full can reference a definition in a reduced sheet.
    const measured = new Set(sheets.map(sh => sh.base));
    let referencesComplete = true;
    for (const href of mk.all ?? []) {
      const url = new URL(href, new URL(path, SITE)).href;
      if (measured.has(url)) continue;
      const response = await fromSite(url);
      if (response?.status === 200) citedValues.push(response.body.toString('utf8').toLowerCase());
      else referencesComplete = false;
    }
    extra.used = sheets.map((sh, i) => {
      const css = finishUsed(sh, reduced[i], referencesComplete ? citedValues : null);
      if (css === null) return null;
      usedStats.used_before += sh.size; usedStats.used_after += css.length;
      return writeUsed(css);
    });
    extra.used_version = USED_VERSION;
    extra.used_keep = keepParts;
  }
  write(file, { version: VERSION, path, signature: mk.signature, generated: new Date().toISOString(), sheets: out, fonts: m.preload, backgrounds: m.backgrounds, ...extra });
  st.built++; st.bytes += total;
}

let pages;
try {
  pages = await pageList();
} catch (e) {
  await browser.close();
  die(`page list: ${e.message}`);
}
st.pages = pages.length;
for (const p of pages) {
  if (!p.startsWith('/') || p.includes('..')) { st.failures++; errors.push(`${p}: invalid path`); continue; }
  try { await processPage(p); }
  catch (e) {
    // Failure: the page gets no NEW critical CSS. A transient server or network failure (429, 5xx) keeps what exists:
    // the plugin only uses a file whose signature matches the page now, so it is never stale. Other failures remove it.
    st.failures++; errors.push(`${p}: ${String(e?.message || e).slice(0, 160)}`);
    if (!e?.transient) remove(`${PAGES_DIR}/${fileOf(p)}`);
  }
}
await browser.close();

// Full run (from the sitemap): removes the critical CSS of pages that left the sitemap. The critical CSS is embedded in
// the HTML, so no cached page depends on the file.
if (!arg.page.length) {
  const valid = new Set(pages.map(fileOf));
  for (const f of readdirSync(PAGES_DIR)) {
    if (f.endsWith('.tmp') || (f.endsWith('.json') && !valid.has(f))) { remove(`${PAGES_DIR}/${f}`); if (f.endsWith('.json')) st.removed++; }
  }
}
// Used CSS no page cites, older than 48 h (a cached page may still cite the previous one).
if (!arg.page.length && existsSync(USED_DIR)) {
  const cited = new Set();
  for (const f of readdirSync(PAGES_DIR)) {
    if (!f.endsWith('.json')) continue;
    const j = readJson(`${PAGES_DIR}/${f}`);
    if (Array.isArray(j?.used)) for (const h of j.used) if (typeof h === 'string') cited.add(`${h}.css`);
  }
  // Start the grace period on first observing an orphan, even after a long gap between runs.
  for (const f of readdirSync(USED_DIR)) {
    if (!/^[0-9a-f]{32}\.css$/.test(f)) continue;
    const file = `${USED_DIR}/${f}`;
    const marker = `${file}.orphan`;
    if (cited.has(f)) {
      rmSync(marker, { force: true });
    } else if (!existsSync(marker)) {
      writeFileSync(marker, '', { flag: 'wx', mode: 0o600 });
    } else if (Date.now() - statSync(marker).mtimeMs > KEEP_USED_MS) {
      unlinkSync(file);
      unlinkSync(marker);
      usedStats.used_removed = (usedStats.used_removed ?? 0) + 1;
    }
  }
}
write(`${arg.out}/summary.json`, { version: VERSION, generated: new Date().toISOString(), complete: !arg.page.length, ...st, ...usedStats, errors: errors.slice(0, 20), unverifiable_pages: unverifiable.slice(0, 20) });
for (const e of errors.slice(0, 20)) log(`failed: ${e}`);
console.log(`wp-openspeed-critical: ${st.pages} pages: ${st.built} built, ${st.kept} kept, ${st.off} off, ${st.excluded} excluded, ${st.unverifiable} unverifiable, ${st.no_sheets} without sheets, ${st.failures} failed, ${st.removed} removed; ${Math.round(st.bytes / 1024)} KB written`
  + (usedStats.used_before ? `; used CSS: ${Math.round(usedStats.used_before / 1024)} -> ${Math.round(usedStats.used_after / 1024)} KB` : ''));
// Any failed page fails the run (exit 3, partial; 1 when none worked). The good pages are already written; the caller
// records the failure and retries.
process.exit(!st.failures ? 0 : st.failures === st.pages ? 1 : 3);
