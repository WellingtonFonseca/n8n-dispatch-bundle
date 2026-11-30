// Test-tags: areas=plugin-settings risks=INFRA,FLUXO
'use strict';

const test   = require('node:test');
const assert = require('node:assert');
const fs     = require('node:fs');
const os     = require('node:os');
const path   = require('node:path');
const {spawnSync} = require('node:child_process');

const root  = path.join(__dirname, '../..');
const build = path.join(root, 'docs/_tools/build.py');
const out   = fs.mkdtempSync(path.join(os.tmpdir(), 'docs-build · '));

function run(src, dest) {
    return spawnSync('python3', [build, src, dest], {encoding: 'utf8'});
}

test('docs-build · every guide page becomes one index.html with icon, version and working menu links', () => {
    const r = run(path.join(root, 'docs'), out);
    assert.strictEqual(r.status, 0, r.stderr);
    const page = fs.readFileSync(path.join(out, 'index.html'), 'utf8');
    assert.ok(fs.existsSync(path.join(out, '.nojekyll')));

    const version = fs.readFileSync(path.join(root, 'Config/config.php'), 'utf8').match(/'version'\s*=>\s*'([^']+)'/)[1];
    assert.ok(page.includes('Versão ' + version), 'version of Config/config.php in the header');
    assert.ok(page.includes('src="data:image/png;base64,'), 'plugin icon embedded');

    const pages = fs.readdirSync(path.join(root, 'docs')).filter(n => /^\d.*\.md$/.test(n));
    assert.ok(pages.length >= 6);
    assert.strictEqual(page.split('<div class="prose">').length - 1, pages.length, 'one block per page');

    const ids = new Set([...page.matchAll(/\sid="([^"]+)"/g)].map(m => m[1]));
    const links = [...page.matchAll(/<a href="#([^"]+)"/g)].map(m => m[1]);
    assert.ok(links.length > 0, 'menu has links');
    for (const l of links) assert.ok(ids.has(l), 'menu link #' + l + ' has a target');
});

test('docs-build · a docs folder without site.txt fails instead of publishing an empty site', () => {
    const empty = fs.mkdtempSync(path.join(os.tmpdir(), 'docs-build · empty · '));
    const r = run(empty, path.join(empty, '_site'));
    assert.notStrictEqual(r.status, 0);
    assert.ok(!fs.existsSync(path.join(empty, '_site/index.html')));
});

test('docs-build · the Pages workflow builds docs and republishes when plugin version or icon change', () => {
    const wf = fs.readFileSync(path.join(root, '.github/workflows/pages.yml'), 'utf8');
    assert.ok(wf.includes('python3 docs/_tools/build.py docs docs/_site'));
    for (const p of ["'docs/**'", "'Config/config.php'", "'Assets/img/icon.png'"]) assert.ok(wf.includes(p), p);
    assert.ok(wf.includes('path: docs/_site'));
    assert.ok(wf.includes('actions/deploy-pages'));
});

test('docs-build · changelog closes the page with one block per dated day, newest order kept, other headings ignored', () => {
    const tmp  = fs.mkdtempSync(path.join(os.tmpdir(), 'docs-build · changelog · '));
    const docs = path.join(tmp, 'docs');
    fs.mkdirSync(path.join(docs, '_tools'), {recursive: true});
    fs.copyFileSync(build, path.join(docs, '_tools/build.py'));
    fs.copyFileSync(path.join(root, 'docs/_tools/style.css'), path.join(docs, '_tools/style.css'));
    for (const f of ['site.txt', ...fs.readdirSync(path.join(root, 'docs')).filter(n => /^\d.*\.md$/.test(n))]) {
        fs.copyFileSync(path.join(root, 'docs', f), path.join(docs, f));
    }
    for (const f of ['Config', 'Assets/img']) fs.cpSync(path.join(root, f), path.join(tmp, f), {recursive: true});
    fs.writeFileSync(path.join(tmp, 'CHANGELOG.md'), [
        '# Changelog', '- before any day: ignored', '',
        '## 2026-02-02', '- second **day** item', '- another item', '',
        '## Unreleased', '- under other heading: ignored', '',
        '## 2026-01-01', '- first day <b>item</b>', '',
    ].join('\n'));
    const dest = path.join(tmp, 'out');
    const r = spawnSync('python3', [path.join(docs, '_tools/build.py'), docs, dest], {encoding: 'utf8'});
    assert.strictEqual(r.status, 0, r.stderr);
    const page = fs.readFileSync(path.join(dest, 'index.html'), 'utf8');

    assert.strictEqual(page.split('class="changelog__day"').length - 1, 2, 'one block per dated day');
    assert.ok(page.indexOf('2026-02-02') < page.indexOf('2026-01-01'), 'file order kept');
    assert.ok(page.includes('<li>another item</li>'));
    assert.ok(!page.includes('before any day') && !page.includes('under other heading'));
    assert.ok(!page.includes('<b>item</b>'), 'raw html in an item is escaped');
    assert.ok(page.lastIndexOf('id="changelog"') > page.lastIndexOf('class="endpoint'), 'changelog after the guide pages');

    // no CHANGELOG.md or no dated day: the section is simply omitted, the build still works
    fs.writeFileSync(path.join(tmp, 'CHANGELOG.md'), '# Changelog\n\n## Unreleased\n- x\n');
    assert.strictEqual(spawnSync('python3', [path.join(docs, '_tools/build.py'), docs, dest], {encoding: 'utf8'}).status, 0);
    assert.ok(!fs.readFileSync(path.join(dest, 'index.html'), 'utf8').includes('id="changelog"'));
});

test('docs-build · the real CHANGELOG.md reaches the published page with every dated day', () => {
    const r = run(path.join(root, 'docs'), out);
    assert.strictEqual(r.status, 0, r.stderr);
    const page = fs.readFileSync(path.join(out, 'index.html'), 'utf8');
    const days = fs.readFileSync(path.join(root, 'CHANGELOG.md'), 'utf8').match(/^##\s+\d{4}-\d{2}-\d{2}\s*$/gm) || [];
    assert.strictEqual(page.split('class="changelog__day"').length - 1, days.length);
});

test('docs-build · the Pages workflow republishes when CHANGELOG.md changes', () => {
    const wf = fs.readFileSync(path.join(root, '.github/workflows/pages.yml'), 'utf8');
    assert.ok(wf.includes("'CHANGELOG.md'"));
});
