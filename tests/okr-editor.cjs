// Run from the project root with PHP, Playwright, Edge and CDN access.
const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const assert = require('node:assert/strict');
const path = require('node:path');
const php = process.env.PHP_BIN || 'php';
const ext = process.env.PHP_BIN ? ['-d', 'extension_dir=' + path.join(path.dirname(php), 'ext'), '-d', 'extension=mbstring'] : [];
const html = execFileSync(php, [...ext, '-r', `
spl_autoload_register(fn($class) => require_once "core/$class.php");
$pageId = new PageId("test");
$isNew = $defaultDraft = true;
$body = "---\\ntitle: Test\\n---\\n\\n# Test\\n";
$skillTemplate = "---\\nskill:\\n  enabled: true\\n---\\n\\n# Test\\n## Uppdrag\\n";
$okrTemplate = "---\\nokr:\\n  owner: Alex\\n---\\n\\n# Test\\n- [0/20] Test\\n";
$assetUrl = fn($file) => "/".$file;
include "templates/default/edit.php";
`], { encoding: 'utf8' });
(async () => {
    const browser = await chromium.launch({ channel: 'msedge', headless: true });
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(12000);
        page.on('pageerror', err => console.error(err.message));
        page.on('requestfailed', req => console.error(req.url(), req.failure()));
        await page.route('http://wiki.test/**', route => {
            const file = new URL(route.request().url()).pathname;
            if (file === '/') return route.fulfill({ contentType: 'text/html', body: '<meta charset="utf-8"><style>#monaco-container{height:620px}</style>' + html });
            if (!/^\/js\/[a-z-]+\.js$/.test(file)) return route.abort();
            return route.fulfill({ path: path.resolve('templates/default/assets' + file) });
        });
        await page.goto('http://wiki.test/');
        await page.waitForFunction(() => window.monaco?.editor?.getEditors().length);
        await page.addStyleTag({path: 'templates/default/assets/css/style.css'});
        const action = page.locator('#editor-okr-btn');
        assert(await action.isVisible());
        assert.equal(await action.evaluate(el => getComputedStyle(el).borderTopWidth), '0px');
        const value = () => page.evaluate(() => monaco.editor.getEditors()[0].getValue());
        async function complete(label, query='okr') {
            await page.evaluate(() => monaco.editor.getEditors()[0].focus());
            await page.keyboard.press('Control+Space');
            await page.keyboard.type(query);
            await page.locator('.suggest-widget .monaco-list-row').filter({ hasText: label }).first().click();
        }
        await page.evaluate(() => monaco.editor.getEditors()[0].focus());
        await complete('ny skill','skill');
        await page.waitForFunction(() => monaco.editor.getEditors()[0].getValue().includes('## Uppdrag'));
        await page.keyboard.press('Control+z');
        assert.match(await value(), /title: Test/);
        await complete('nytt mål');
        await page.waitForFunction(() => monaco.editor.getEditors()[0].getValue().includes('owner: Alex'));
        await page.keyboard.press('Control+z');
        assert.match(await value(), /title: Test/);
        const existing = '---\ntags: [demo]\n---\n\n# Original\n\nText\n';
        await page.evaluate(text => monaco.editor.getEditors()[0].setValue(text), existing);
        await page.keyboard.press('Control+End');
        await complete('använd artikeln','skill');
        assert.equal(await value(), existing.replace('tags:', 'skill:\n  enabled: true\ntags:'));
        await page.keyboard.press('Control+z');
        assert.equal(await value(),existing);
        await complete('gör artikeln');
        assert.equal(await value(), existing.replace('tags:', 'okr:\n  owner: Alex\ntags:'));
        const plain = '# Original\n\nText\n';
        await page.evaluate(text => monaco.editor.getEditors()[0].setValue(text), plain);
        await page.click('#editor-okr-btn');
        assert.equal(await value(), '---\nokr:\n  owner: Alex\n---\n\n' + plain);
        await page.locator('#editor-okr-btn').waitFor({state:'hidden'});
        await page.keyboard.press('Control+End');
        await complete('mätetal');
        assert.match(await value(), /- \[0\/20\] Antal/);
        await page.keyboard.press('Escape');
        await page.keyboard.press('Control+End');
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await complete('ja/nej');
        assert.match(await value(), /- \[ \] Nyckelresultat/);
        await page.keyboard.press('Escape');
        await page.keyboard.press('Control+End');
        await page.keyboard.press('Enter');
        await page.keyboard.press('Enter');
        await complete('med delsteg');
        assert.match(await value(), /## KR: Nyckelresultat\n- \[ \] Första delsteget/);
        console.log('PASS: OKR Ctrl+Space template, undo, conversion and results');
    } finally { await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
