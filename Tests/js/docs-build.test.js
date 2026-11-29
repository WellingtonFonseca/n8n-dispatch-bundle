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
