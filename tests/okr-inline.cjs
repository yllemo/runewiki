// Run via php tests/mcp-http.php --okr-only --browser (Playwright and Edge).
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const base = process.argv[2];
(async () => {
    const browser = await chromium.launch({channel: 'msedge', headless: true});
    try {
        const page = await browser.newPage({viewport: {width: 390, height: 844}});
        page.setDefaultTimeout(5000);
        page.on('pageerror', error => console.error(error));
        await page.route('**/*', route => route.request().url().startsWith(base + '/') ? route.continue() : route.abort());
        await page.goto(base + '/fixture-login');
        await page.goto(base + '/goal');
        const boxes = page.locator('[data-okr-row] input[type=checkbox]');
        const summary = page.locator('[data-okr-url] .okr-summary');
        const metric = page.locator('.okr-metric');
        const current = metric.locator('[name=current]');
        async function preview(name, width, theme) {
            await page.setViewportSize({width, height: 920});
            await page.evaluate(t => document.documentElement.dataset.theme = t, theme);
            const body = page.locator('.wiki-body').filter({has: page.locator('[data-okr-url],.okr-report')}).first();
            if (process.env.OKR_PREVIEW) await body.screenshot({path: process.env.OKR_PREVIEW + '/' + name + '.png'});
            assert(await body.evaluate(el => el.scrollWidth <= el.clientWidth + 1), name + ' overflow');
        }
        await preview('goal', 1280, 'light');
        await preview('mobile', 390, 'dark');
        await boxes.first().check();
        await summary.filter({hasText: '87,5 %'}).waitFor();
        await boxes.last().uncheck();
        await summary.filter({hasText: '62,5 %'}).waitFor();
        await current.fill('9');
        await metric.locator('button').click();
        await summary.filter({hasText: '70 %'}).waitFor();
        assert.match(await page.locator('.okr-result-name .okr-meter').textContent(), /90 %/);
        await current.fill('10');
        await current.press('Enter');
        await summary.filter({hasText: '75 %'}).waitFor();
        await page.reload();
        assert.equal(await current.inputValue(), '10');
        assert.equal(await boxes.first().isChecked(), true);
        assert.equal(await boxes.last().isChecked(), false);
        assert.match(await summary.textContent(), /75 %/);
        await page.goto(base + '/dashboard');
        await page.locator('.okr-report summary').first().click();
        await preview('report', 1280, 'light');
        await preview('report-mobile', 390, 'dark');
        await page.goto(base + '/overview');
        assert.equal(await page.locator('.okr-report .okr-summary').count(), 1);
        assert.equal(await page.locator('.okr-report .okr-card').count(), 0);
        assert.equal(await page.locator('.okr-compact li').count(), 1);
        assert.match(await page.locator('.okr-compact a').textContent(), /Hjälp nya kunder/);
        await preview('compact-mobile', 390, 'dark');
        await page.goto(base + '/kundstart');
        await preview('kundstart', 1280, 'light');
        await preview('kundstart-mobile', 390, 'dark');
        page.on('dialog', dialog => dialog.accept());
        await page.locator('[data-okr-action=close]').click();
        await page.locator('[data-okr-action=reopen]').waitFor();
        assert.equal(await page.locator('[data-okr-row]').count(), 0);
        await page.locator('[data-okr-action=reopen]').click();
        await page.locator('[data-okr-action=close]').waitFor();
        await page.locator('[data-okr-action=remove]').click();
        await page.locator('[data-okr-url]').waitFor({state:'detached'});
        await page.getByText('Pilotkunder som klarar introduktionen utan hjälp', {exact:false}).first().waitFor();
        console.log('PASS: close, reopen and detach OKR');
        console.log('PASS: inline check, uncheck, numeric updates, summary and reload');
    } finally { await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
