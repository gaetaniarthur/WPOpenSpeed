// Read PHP's optimized Elementor fixture on stdin. Run in the generator image without network access.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import puppeteer from 'puppeteer-core';

const html = readFileSync(0, 'utf8');
assert.match(html, /<details data-osp-menu>/);
const browser = await puppeteer.launch({
  executablePath: process.env.OPENSPEED_CHROME, headless: 'shell',
  args: ['--no-sandbox', '--disable-gpu', '--disable-background-networking']
});
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', err => errors.push(err.message));
  await page.setContent(html, {waitUntil: 'domcontentloaded'});
  const states = await page.evaluate(() => {
    const button = document.querySelector('header .elementor-menu-toggle');
    const nav = document.querySelector('nav[data-osp-dropdown]');
    const open = () => button.getAttribute('aria-expanded') === 'true';
    function pointer(type, target = document.body, overrides = {}) {
      target.dispatchEvent(new PointerEvent(type, {
        bubbles: true, pointerType: 'touch', isPrimary: true, pointerId: 1,
        clientX: 120, clientY: 480, ...overrides
      }));
    }
    button.click();
    const result = {first: open()};
    pointer('pointerdown');
    pointer('pointercancel');
    pointer('pointerup');
    result.cancel = open();
    pointer('pointerdown');
    pointer('pointerup', document.body, {clientY: 380});
    result.drag = open();
    pointer('pointerdown');
    pointer('pointerdown', document.body, {isPrimary: false, pointerId: 2});
    pointer('pointerup');
    result.multi = open();
    pointer('pointerdown', nav);
    pointer('pointerup');
    result.inside = open();
    // A tap on plain content can end without a synthesized click in WebKit.
    pointer('pointerdown');
    pointer('pointerup');
    result.outside = open();
    button.click();
    result.reopened = open();
    document.body.click();
    result.mouse = open();
    return result;
  });
  assert.deepEqual(errors, []);
  assert.deepEqual(states, {
    first: true, cancel: true, drag: true, multi: true, inside: true,
    outside: false, reopened: true, mouse: false
  });
  console.log('PASS: first tap, cancel, drag, multi-touch, inside, outside without click, reopen, mouse');
} finally {
  await browser.close();
}
