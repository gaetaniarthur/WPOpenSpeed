// First screen with ONLY the critical CSS must look like the full page. Runs inside the generator image (Chromium and
// puppeteer-core are there), on the lab network:
//   docker run --rm --network openspeed-lab_default -v <this file>:/t.mjs:ro -w /opt/wp-openspeed-critical \
//     --entrypoint node <image> /t.mjs http://nginx localhost:8090 /path/
// For each viewport: A = the page as visitors get it, every sheet loaded; B = the same HTML with the full sheets that
// the plugin made non-blocking (data-openspeed-critical-sheet) aborted, so only the inline critical CSS applies.
// Prints one JSON line per viewport: {viewport, same_pixels, same_styles, critical_styles, first_diff}.
import puppeteer from 'puppeteer-core';
import http from 'node:http';

const [origin, host, path] = process.argv.slice(2);
const O = new URL(origin);
const get = p => new Promise((ok, ko) => {
  http.get({ host: O.hostname, port: O.port || 80, path: p, headers: { host, 'accept-encoding': 'identity', 'user-agent': 'openspeed-test' } }, r => {
    const b = []; r.on('data', d => b.push(d)); r.on('end', () => ok({ status: r.statusCode, type: String(r.headers['content-type'] || ''), body: Buffer.concat(b) }));
  }).on('error', ko);
});
const page = await get(path);
const html = page.body.toString('utf8');
const sheets = new Set([...html.matchAll(/<link\b[^>]*data-openspeed-critical-sheet[^>]*>/g)].map(m => (m[0].match(/href=["']([^"']+)/) || [])[1]).filter(Boolean)
  .map(h => new URL(h.replace(/&#038;|&amp;/g, '&'), `http://${host}${path}`).href));
const browser = await puppeteer.launch({ executablePath: process.env.OPENSPEED_CHROME, headless: 'shell',
  args: ['--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--proxy-server=127.0.0.1:9'] });

async function shot(vp, onlyCritical) {
  const ctx = await browser.createBrowserContext();
  const pg = await ctx.newPage();
  await pg.setViewport(vp);
  await pg.evaluateOnNewDocument(() => {   // before any interaction, like a visitor's first screen
    for (const e of ['keydown', 'mousedown', 'mousemove', 'touchmove', 'touchstart', 'touchend', 'wheel', 'pointermove']) {
      window.addEventListener(e, ev => ev.stopImmediatePropagation(), { capture: true, passive: true });
    }
  });
  await pg.setRequestInterception(true);
  pg.on('request', async req => {
    const u = new URL(req.url());
    if (u.host !== host) return req.abort();
    if (req.isNavigationRequest()) return req.respond({ status: 200, contentType: 'text/html; charset=UTF-8', body: html });
    if (onlyCritical && sheets.has(u.href)) return req.abort();
    const r = await get(u.pathname + u.search);
    return req.respond({ status: r.status, contentType: r.type, body: r.body });
  });
  await pg.goto(`http://${host}${path}`, { waitUntil: 'networkidle0' });
  await pg.evaluate(() => document.fonts.ready);
  // The pointer of headless Chromium may rest at (0,0), over the first element, and turn its :hover on in one shot
  // and not in the other. Park it on the bottom-right corner in both.
  await pg.mouse.move(vp.width - 1, vp.height - 1);
  const styles = await pg.evaluate(() => [...document.querySelectorAll('body *')].filter(e => e.getBoundingClientRect().top < innerHeight)
    .map(e => { const s = getComputedStyle(e); return `${e.tagName}.${e.className}:${s.color}|${s.backgroundColor}|${s.fontSize}|${s.display}|${s.height}`; }));
  const png = await pg.screenshot();
  await ctx.close();
  return { png, styles };
}
for (const [name, vp] of Object.entries({ phone: { width: 412, height: 915, isMobile: true, hasTouch: true }, desktop: { width: 1366, height: 900 } })) {
  const a = await shot(vp, false), b = await shot(vp, true);
  const diff = a.styles.findIndex((s, i) => s !== b.styles[i]);
  console.log(JSON.stringify({ viewport: name, sheets: sheets.size, same_pixels: a.png.equals(b.png), same_styles: diff < 0 && a.styles.length === b.styles.length,
    critical_styles: (html.match(/data-openspeed-critical>/g) || []).length, first_diff: diff < 0 ? null : [a.styles[diff], b.styles[diff]] }));
}
await browser.close();
