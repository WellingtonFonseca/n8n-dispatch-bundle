// Test-tags: areas=appearance risks=UI
'use strict';

const test   = require('node:test');
const assert = require('node:assert');
const fs     = require('node:fs');
const path   = require('node:path');
const vm     = require('node:vm');

const root = path.join(__dirname, '../..');
const win  = {};
vm.runInNewContext(fs.readFileSync(path.join(root, 'Assets/js/badge-color.js'), 'utf8'), {window: win});

test('badge-color · meaning maps to color and class', () => {
    assert.strictEqual(win.mpBadgeColor('production'), 'green');
    assert.strictEqual(win.mpBadgeColor('failed'), 'red');
    assert.strictEqual(win.mpBadgeClass('translation'), 'badge-blue');
    assert.strictEqual(win.mpBadgeClass('draft'), 'badge-cool-gray');
});

test('badge-color · unknown or empty meaning is gray', () => {
    assert.strictEqual(win.mpBadgeColor('nope'), 'gray');
    assert.strictEqual(win.mpBadgeColor(undefined), 'gray');
    assert.strictEqual(win.mpBadgeClass(''), 'badge-gray');
});

test('badge-color · JS map is the twin of Service/BadgeColor.php', () => {
    const php = fs.readFileSync(path.join(root, 'Service/BadgeColor.php'), 'utf8');
    const re  = /'([a-z-]+)'\s*=>\s*\[([^\]]*)\]/g;
    let m, n = 0;
    while ((m = re.exec(php))) {
        for (const meaning of m[2].match(/'([^']+)'/g).map((s) => s.slice(1, -1))) {
            assert.strictEqual(win.mpBadgeColor(meaning), m[1], meaning);
            n++;
        }
    }
    assert.ok(n > 30, 'parsed the PHP map');
});
