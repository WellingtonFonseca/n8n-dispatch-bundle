// Test-tags: areas=templates risks=UI,FLUXO
// Run inside the Mautic container, no extra dependencies (Node's built-in runner):
//   docker exec mautic-mautic_web-1 sh -c "cd /var/www/html/docroot/plugins/N8nDispatchBundle && node --test 'Tests/js/*.test.js'"
'use strict';

const test   = require('node:test');
const assert = require('node:assert');
const fs     = require('node:fs');
const path   = require('node:path');
const vm     = require('node:vm');

// Loads the shared script over a stub mQuery that records the html the renderer writes into the variables container.
function load() {
    const out  = {html: null};
    const node = {
        length: 1,
        html  : (h) => { out.html = h; return node; },
        val   : () => '{}',
        find  : () => node, closest: () => node, after: () => node, on: () => node, each: () => node,
        toggle: () => node, empty: () => node, children: () => node, first: () => node, last: () => node,
        remove: () => node, trigger: () => node, hasClass: () => false, outerHeight: () => 0, addClass: () => node, appendTo: () => node, clone: () => node, css: () => node, data: () => '', not: () => ({length: 0}),
    };
    const esc    = (t) => ({text: (v) => ({html: () => String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')})});
    const mQuery = (arg) => ('<div>' === arg ? esc() : node);
    mQuery.extend = Object.assign;
    mQuery.each   = (list, fn) => { Array.isArray(list) ? list.forEach((v, i) => fn(i, v)) : Object.keys(list || {}).forEach((k) => fn(k, list[k])); };
    mQuery.fn     = {};
    const window  = {Mautic: {}, mQuery, addEventListener: () => {}};
    const code    = fs.readFileSync(path.join(__dirname, '../../Assets/js/n8ndispatch-shared.js'), 'utf8');

    vm.runInNewContext(code, {window, Mautic: window.Mautic, mQuery, document: {querySelector: () => null}});

    return {shared: window.Mautic.n8ndispatchShared, out, node};
}

const response = {
    success: true, variables: ['name', 'city'], labels: {name: 'Name'}, fields: {firstname: 'First name'},
    customObjects: {}, dateOffset: true,
};

test('email grid: one row per variable keeps data-var-name (the save reads it)', () => {
    const {shared, out, node} = load();
    shared.renderVariablesFromResponse(node, response, true);

    assert.strictEqual((out.html.match(/n8ndispatch-var-row n8ndispatch-vgrid-row" data-var-name=/g) || []).length, 2);
    assert.match(out.html, /data-var-name="name"/);
    assert.match(out.html, /data-var-name="city"/);
});

test('email grid: no calculation column content when the response does not allow it', () => {
    const {shared, out, node} = load();
    shared.renderVariablesFromResponse(node, Object.assign({}, response, {dateOffset: false}), true);

    assert.doesNotMatch(out.html, /n8ndispatch-var-offset-days/);
    assert.doesNotMatch(out.html, /n8ndispatch-var-offset-help/);
});

test('an unsuccessful response renders nothing', () => {
    const {shared, out, node} = load();
    shared.renderVariablesFromResponse(node, {success: false}, true);

    assert.strictEqual(out.html, null);
});
