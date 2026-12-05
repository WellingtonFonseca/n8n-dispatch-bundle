// Test-tags: areas=templates risks=UI,FLUXO
// The state logic of Assets/js/template-status-toggle.js: what core's icon says about a template. The DOM part is checked in the browser
// (scripts/5/e2e/tests/hsm-status.spec.js and sms-status.spec.js).
const test = require('node:test');
const assert = require('node:assert');
globalThis.window = globalThis; // paintBadge reads window.mpBadgeClass
require('../../Assets/js/badge-color.js');
const api = require('../../Assets/js/template-status-toggle.js');

const icon = (className, status) => ({className, getAttribute: (n) => (n === 'data-status' ? status : null)});

test('stateOf: published and unpublished follow the data-status of the icon', () => {
    assert.strictEqual(api.stateOf(icon('ri-toggle-fill', 'published')), 'published');
    assert.strictEqual(api.stateOf(icon('ri-toggle-line', 'unpublished')), 'unpublished');
});

test('stateOf: any other status counts as published, like the isPublished flag', () => {
    assert.strictEqual(api.stateOf(icon('ri-toggle-fill', 'expired')), 'published');
    assert.strictEqual(api.stateOf(icon('ri-toggle-fill', null)), 'published');
});

test('stateOf: busy while core spins the icon', () => {
    assert.strictEqual(api.stateOf(icon('ri-toggle-fill ri-spin ri-loader-3-line', 'published')), 'busy');
});

/** A fake badge: its children are what paintBadge builds. */
function badge(state) {
    const doc = {createElement: (name) => ({name, className: '', attrs: {}, children: [], textContent: '', setAttribute(k, v) { this.attrs[k] = v; }, appendChild(c) { this.children.push(c); }})};
    const b = {
        ownerDocument: doc, className: 'mp-badge badge-icon badge-sm n8ndispatch-template-status badge-green', attrs: {'data-state': state, 'data-text-published': 'Ativo', 'data-text-unpublished': 'Inativo'},
        children: [], _text: '',
        get textContent() { return this._text; },
        set textContent(v) { this._text = v; this.children = []; },
        getAttribute(k) { return this.attrs[k] === undefined ? null : this.attrs[k]; },
        setAttribute(k, v) { this.attrs[k] = v; },
        appendChild(c) { this.children.push(c); },
    };

    return b;
}

test('paintBadge: an inactive template gets its state and its word as title', () => {
    const b = badge('published');

    api.paintBadge(b, 'unpublished');

    assert.strictEqual(b.attrs.title, 'Inativo');
    assert.strictEqual(b.attrs['data-state'], 'unpublished');
});

test('paintBadge: while core works the badge state is busy', () => {
    const b = badge('published');

    api.paintBadge(b, 'busy');

    assert.strictEqual(b.attrs['data-state'], 'busy');
});

test('paintBadge: a badge that already shows the state is not touched', () => {
    const b = badge('published');
    b.children = ['untouched'];

    api.paintBadge(b, 'published');

    assert.deepStrictEqual(b.children, ['untouched']);
});
