// EA-7 (A-02): axe-core over every page a signed-in company owner reaches plus the public pages, at three widths
// (desktop 1440, tablet 768, phone 375) in light AND dark. Fails on any moderate, serious or critical WCAG 2.0-2.2 A/AA
// violation that is not in ALLOW, on horizontal overflow below 768 px, and on page errors. Then a keyboard smoke test
// (see the bottom). Pattern from Dot.Projects scripts/a11y/sweep.mjs: every UI state is polled with waitForFunction,
// never read straight after a key press, and nothing assumes the newest Chrome (CI's Chrome is older than a desktop one).
//   node scripts/a11y/sweep.mjs --base http://127.0.0.1:8491 --email test@example.com --password password [--max 60]
import { chromium } from 'playwright-core';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';

const arg = (name, fallback) => { const i = process.argv.indexOf('--' + name); return i > -1 ? process.argv[i + 1] : fallback; };
const BASE = arg('base', 'http://127.0.0.1:8491');
const MAX = Number(arg('max', '60'));
const OUT = arg('json', null);
const SHOTS = arg('shots', null);
const SHOT_PATHS = (arg('shot-paths', '/user/profile,/teams/1,/forms/site-visit') || '').split(',');
const AXE = readFileSync(new URL('../../node_modules/axe-core/axe.min.js', import.meta.url), 'utf8');
const CHROME = [process.env.CHROME_BIN, '/usr/bin/google-chrome', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].filter(Boolean).find((p) => existsSync(p));
// Accepted findings, each with the reason. Empty means nothing is accepted: { id: 'axe-rule-id', target: /regex on the first node's selector/, reason: '...' }.
const ALLOW = [];
const IMPACTS = ['moderate', 'serious', 'critical'];
const allowed = (v) => ALLOW.some((a) => a.id === v.id && (!a.target || a.target.test(v.target ?? '')));
const SKIP = /\/(logout|sso\/|auth\/|user\/profile-photo|.*export|.*\.csv|.*\/download|.*\/files\/|guardian|up\b|ready\b|csp-report|\.well-known)/;
// Reached by link from the dashboard in most cases; listed so the sweep never depends on what the seed happens to show.
const EXTRA = ['/user/profile', '/teams/1', '/teams/1/forms', '/teams/1/forms/templates', '/notifications', '/forms/site-visit', '/forms/embedded-enquiry', '/privacy-policy', '/terms-of-service', '/cookies', '/teams/1/forms/1/builder', '/teams/1/forms/1/submissions'];

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, bypassCSP: true }); // only so axe can be injected; the app's CSP is checked by its own tests
const page = await ctx.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(`${page.url()}: ${e.message}`));

await page.goto(BASE + '/login');
await page.fill('input[name=email]', arg('email', 'test@example.com'));
await page.fill('input[name=password]', arg('password', 'password'));
await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
if (page.url().includes('/login')) { console.error('sign-in failed'); process.exit(2); }

const norm = (u) => { const x = new URL(u, BASE); x.hash = ''; return x.toString(); };
const shapeOf = (u) => new URL(u).pathname.replace(/\/\d+/g, '/#');
const queue = [norm('/dashboard'), ...EXTRA.map(norm)];
const seen = new Set(queue);
const pages = [];
while (queue.length && pages.length < MAX) {
    const url = queue.shift();
    const res = await page.goto(url, { waitUntil: 'networkidle' }).catch(() => null);
    if (!res || res.status() >= 400 || !res.headers()['content-type']?.includes('text/html')) {
        if (res && res.status() >= 500) errors.push(`${url}: HTTP ${res.status()}`);
        continue;
    }
    pages.push(url);
    const links = await page.$$eval('a[href]', (as) => as.map((a) => a.href));
    for (const l of links) {
        if (!l.startsWith(BASE)) continue;
        const n = norm(l);
        // One of each record page is enough: collapse numeric ids in the path for de-duplication.
        if (SKIP.test(new URL(n).pathname) || [...seen].some((s) => shapeOf(s) === shapeOf(n) && new URL(s).pathname.replace(/\/\d+/g, '') === new URL(n).pathname.replace(/\/\d+/g, ''))) continue;
        seen.add(n); queue.push(n);
    }
}

const results = [];
let failed = 0;
const STATES = [];
for (const scheme of ['light', 'dark']) for (const [name, width, height] of [['desktop', 1440, 900], ['tablet', 768, 1024], ['phone', 375, 812]]) STATES.push([`${name} ${scheme}`, width, height, scheme]);
for (const [label, width, height, scheme] of STATES) {
    await page.setViewportSize({ width, height });
    await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' });
    for (const url of pages) {
        await page.goto(url, { waitUntil: 'networkidle' });
        await page.addScriptTag({ content: AXE });
        const r = (await page.evaluate(async (impacts) => {
            const out = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } });
            return out.violations.filter((v) => impacts.includes(v.impact)).map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, target: v.nodes[0]?.target?.join(' '), detail: v.id === 'color-contrast' ? (({ fgColor, bgColor, contrastRatio }) => `${fgColor} on ${bgColor} = ${contrastRatio}`)(v.nodes[0]?.any?.[0]?.data ?? {}) : '' }));
        }, IMPACTS)).filter((v) => !allowed(v));
        if (SHOTS && SHOT_PATHS.includes(url.replace(BASE, ''))) {
            await page.screenshot({ path: `${SHOTS}/${label.replace(' ', '-')}${url.replace(BASE, '').replace(/\//g, '_')}.png`, fullPage: true });
        }
        const overflow = width < 768 ? await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth) : 0;
        if (r.length || overflow > 1) failed++;
        results.push({ label, url: url.replace(BASE, ''), violations: r, overflow });
        for (const v of r) console.log(`FAIL ${label} ${url.replace(BASE, '')} ${v.id} (${v.impact}, ${v.nodes} nodes) ${v.target} ${v.detail}`);
        if (overflow > 1) console.log(`FAIL ${label} ${url.replace(BASE, '')} horizontal overflow ${overflow}px`);
    }
}

// ---- keyboard smoke test (A-03): what a person without a mouse does on the busiest screens. Every state is polled.
await page.setViewportSize({ width: 1440, height: 900 });
await page.emulateMedia({ colorScheme: 'light', reducedMotion: 'reduce' });
const kb = [];
const kbFail = (msg) => { kb.push(msg); console.log('FAIL keyboard ' + msg); };
const settle = (fn, arg) => page.waitForFunction(fn, arg, { timeout: 5000 }).then(() => true).catch(() => false);
const activeInfo = () => page.evaluate(() => { const a = document.activeElement; if (!a) return null; const cs = getComputedStyle(a); return { tag: a.tagName, type: a.type || '', id: a.id, text: (a.getAttribute('aria-label') || a.textContent || a.value || '').trim().replace(/\s+/g, ' ').slice(0, 40), ring: (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0) || cs.boxShadow !== 'none' }; });

// 1. Tab walk: focus moves on every press (no trap), every stop shows a ring, and the walk reaches a good number of controls.
async function tabWalk(label, url, steps, minStops) {
    await page.goto(url, { waitUntil: 'networkidle' });
    await page.evaluate(() => document.activeElement?.blur());
    let last = '', same = 0; const stops = new Set(); const noRing = [];
    for (let i = 0; i < steps; i++) {
        await page.keyboard.press('Tab');
        const a = await activeInfo();
        const key = a ? `${a.tag}#${a.id}:${a.text}` : '';
        same = key === last ? same + 1 : 0; last = key; stops.add(key);
        if (a && a.tag !== 'BODY' && !a.ring && !['date', 'time'].includes(a.type)) noRing.push(key);
        if (same >= 3) { kbFail(`${label}: Tab is stuck on ${key} (keyboard trap)`); break; }
    }
    if (stops.size < minStops) kbFail(`${label}: Tab reached only ${stops.size} distinct controls (wanted ${minStops})`);
    if (noRing.length) kbFail(`${label}: focused controls with no focus ring: ${[...new Set(noRing)].join(' | ')}`);
}
await tabWalk('the builder', BASE + '/teams/1/forms/1/builder', 90, 40);
await tabWalk('company settings', BASE + '/teams/1', 40, 12);
await tabWalk('account', BASE + '/user/profile', 40, 10);
await tabWalk('the public form', BASE + '/forms/site-visit', 40, 8);

// 2. The builder: skip the 30-odd tray buttons, select an element with Enter, hear it, add from the tray and hear that, Escape lets go.
await page.goto(BASE + '/teams/1/forms/1/builder', { waitUntil: 'networkidle' });
{
    const status = () => page.evaluate(() => [...document.querySelectorAll('.cb-sr[role=status]')].map((e) => e.textContent.trim()).join(' '));
    const skip = page.locator('a.cb-skip', { hasText: 'Skip the type tray' });
    if (!(await skip.count())) kbFail('the builder has no way to skip the type tray');
    else {
        await skip.focus(); await page.keyboard.press('Enter');
        if (!(await settle(() => document.activeElement?.id === 'fb-form-title'))) kbFail('the skip link does not move focus to the form title');
    }
    const el = page.locator('.cb-el[role=button]').nth(1);
    await el.focus(); await page.keyboard.press('Enter');
    if (!(await settle(() => document.querySelector('.cb-el[aria-pressed=true]')))) kbFail('Enter on a canvas element does not select it (aria-pressed)');
    if (!(await settle(() => /^Editing .*settings are in the panel/.test([...document.querySelectorAll('.cb-sr[role=status]')].map((e) => e.textContent.trim()).join(' '))))) kbFail('selecting an element is not announced in the status region, got: ' + await status());
    if (!(await settle(() => document.activeElement?.classList.contains('cb-el')))) kbFail('after Enter on an element, focus left the element');
    const before = await page.locator('.cb-el[role=button]').count();
    await page.locator('.cb-tray button', { hasText: 'Short text' }).first().focus(); await page.keyboard.press('Enter');
    if (!(await settle((n) => document.querySelectorAll('.cb-el[role=button]').length === n + 1, before))) kbFail('adding a field from the tray with Enter did not add it');
    if (!(await settle(() => /added at the end of the sheet/.test([...document.querySelectorAll('.cb-sr[role=status]')].map((e) => e.textContent.trim()).join(' '))))) kbFail('adding a field from the tray is not announced');
    await page.keyboard.press('Escape');
    if (!(await settle(() => !document.querySelector('.cb-el[aria-pressed=true]')))) kbFail('Escape does not leave the selected element');
}

// 3. The public form's complex fields: ranking moves by keyboard and is heard, focus follows; a signature can be typed; the matrix takes arrow keys.
await page.goto(BASE + '/forms/site-visit', { waitUntil: 'networkidle' });
{
    const rank = page.locator('.cb-ranking').first();
    if (!(await rank.count())) kbFail('the public form has no ranking field to test');
    else {
        const down = rank.locator('[data-dir=down]').first();
        const name = await down.getAttribute('aria-label');
        if (!/^Move .+ down$/.test(name ?? '')) kbFail(`a ranking button is not named for its item: "${name}"`);
        await down.focus(); await page.keyboard.press('Enter');
        if (!(await settle(() => /is now number 2 of/.test(document.querySelector('.cb-ranking [role=status]')?.textContent ?? '')))) kbFail('moving a ranking item is not announced');
        if (!(await settle(() => document.activeElement?.closest('.cb-ranking__row')))) kbFail('after moving a ranking item, focus left the list');
    }
    // Page 2 holds the signature: the form is paged, so open it by the Next control if there is one.
    const next = page.locator('button', { hasText: /^\s*Next page/ }).first();
    if (await next.count()) { await next.focus(); await page.keyboard.press('Enter'); await settle(() => document.querySelector('.cb-sigpad canvas')?.offsetParent !== null); }
    const typed = page.locator('input[id$="-typed"]').first();
    if (!(await settle(() => document.querySelector('input[id$="-typed"]')))) kbFail('the signature field has no typed alternative');
    else {
        await typed.focus(); await page.keyboard.type('Ada Lovelace');
        const inked = await settle(() => { const c = document.querySelector('.cb-sigpad canvas'); const d = c.getContext('2d').getImageData(0, 0, c.width, c.height).data; for (let i = 3; i < d.length; i += 4) if (d[i] > 0) return true; return false; });
        if (!inked) kbFail('typing a name does not sign the signature field');
    }
    const radio = page.locator('.cb-matrix input[type=radio]').first();
    if (await radio.count()) {
        // The matrix sits on the first page; it may be hidden behind page 2 now, so only check when it is visible.
        if (await radio.isVisible()) {
            await radio.focus(); await page.keyboard.press('ArrowRight');
            if (!(await settle(() => document.activeElement?.type === 'radio' && document.activeElement.checked))) kbFail('arrow keys do not move through the matrix choices');
        }
    }
}

// 4. A destructive confirm on the company page: Enter opens a dialog, focus goes inside it, Escape closes it and gives focus back.
await page.goto(BASE + '/teams/1', { waitUntil: 'networkidle' });
{
    const remove = page.locator('button[aria-label^="Remove Thandi"]').first();
    if (!(await remove.count())) kbFail('the company page has no Remove button for the second person');
    else {
        const names = await page.$$eval('.cb-roll button', (bs) => bs.map((b) => (b.getAttribute('aria-label') || b.textContent).trim()));
        const dup = names.filter((n, i) => names.indexOf(n) !== i);
        if (dup.length) kbFail('buttons on the company page share an accessible name: ' + [...new Set(dup)].join(' | '));
        // Our own dialogs only (.cb-modal); the header has dialogs of its own.
        await remove.focus(); await page.keyboard.press('Enter');
        if (!(await settle(() => { const d = [...document.querySelectorAll('.cb-modal[role=dialog]')].find((x) => getComputedStyle(x).display !== 'none'); return d && d.contains(document.activeElement); }))) kbFail('opening the remove dialog does not move focus into it');
        const titled = await page.evaluate(() => { const d = [...document.querySelectorAll('.cb-modal[role=dialog]')].find((x) => getComputedStyle(x).display !== 'none'); return d ? document.getElementById(d.getAttribute('aria-labelledby'))?.textContent.trim() : null; });
        if (titled !== 'Remove this person') kbFail('the remove dialog is not named by its title, got: ' + titled);
        await page.keyboard.press('Escape');
        if (!(await settle(() => ![...document.querySelectorAll('.cb-modal[role=dialog]')].some((x) => getComputedStyle(x).display !== 'none')))) kbFail('Escape does not close the remove dialog');
        if (!(await settle((l) => (document.activeElement?.getAttribute('aria-label') ?? '').startsWith(l), 'Remove Thandi'))) kbFail('after Escape, focus is not back on the Remove button');
    }
}

// 5. F-05: an embedded form works in a cross-site frame. The host page is on 'localhost', the app on '127.0.0.1': different sites,
// so the app's session cookie is not sent (SameSite=Lax) and the form must still lodge a copy.
{
    const { createServer } = await import('node:http');
    const host = createServer((req, res) => { res.setHeader('content-type', 'text/html'); res.end(`<!doctype html><title>host</title><iframe id="f" src="${BASE}/forms/embedded-enquiry" width="700" height="800"></iframe>`); });
    await new Promise((r) => host.listen(0, 'localhost', r));
    const hostUrl = `http://localhost:${host.address().port}/`;
    if (new URL(BASE).hostname !== '127.0.0.1') console.log('NOTE the embed check needs --base on 127.0.0.1; skipped');
    else {
        const ep = await ctx.newPage();
        await ep.goto(hostUrl);
        const f = ep.frameLocator('#f');
        await f.locator('input[type=text]:not([aria-hidden])').first().fill('Embed Tester');
        let lodged = false;
        for (let attempt = 0; attempt < 4 && !lodged; attempt++) {
            await ep.waitForTimeout(3000);
            await f.locator('button[type=submit]').first().click();
            // Poll the frame's text for the receipt; "Please wait a moment" means the form's own timing guard said too soon, so click again.
            for (let i = 0; i < 20 && !lodged; i++) { lodged = /RECEIVED|Thanks for your submission/.test(await f.locator('body').innerText()); if (!lodged) await ep.waitForTimeout(250); }
        }
        if (!lodged) kbFail('an embedded form could not lodge a copy from a cross-site frame (F-05)');
        await ep.close();
    }
    host.close();
}
failed += kb.length;

await browser.close();
for (const e of errors) console.log('ERROR ' + e);
if (OUT) writeFileSync(OUT, JSON.stringify({ pages, results, keyboard: typeof kb === 'undefined' ? [] : kb, errors }, null, 2));
console.log(`== ${pages.length} pages x ${STATES.length} states + keyboard smoke (${kb.length} failing); ${failed} failing in all; ${errors.length} page errors`);
process.exit(failed || errors.length ? 1 : 0);
