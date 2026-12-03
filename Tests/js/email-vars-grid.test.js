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

test('email grid: header, blank help row, then one panel row per variable with name | value | calculation columns', () => {
    const {shared, out, node} = load();
    shared.renderVariablesFromResponse(node, response, true);

    assert.match(out.html, /^<div class="n8ndispatch-vgrid">/);
    assert.ok(out.html.indexOf('n8ndispatch-vgrid-head') < out.html.indexOf('n8ndispatch-var-row'), 'header comes first');
    // one row per variable, keeping data-var-name (the save reads it)
    assert.strictEqual((out.html.match(/n8ndispatch-var-row n8ndispatch-vgrid-row" data-var-name=/g) || []).length, 2);
    assert.match(out.html, /data-var-name="name"/);
    assert.match(out.html, /data-var-name="city"/);
    // the column order: name, then the value selects, then the calculation input
    const row = out.html.slice(out.html.indexOf('data-var-name="name"'));
    assert.ok(row.indexOf('vgrid-name') < row.indexOf('vgrid-value'));
    assert.ok(row.indexOf('vgrid-value') < row.indexOf('vgrid-calc'));
    assert.ok(row.indexOf('n8ndispatch-var-source') > row.indexOf('vgrid-value'));
    assert.ok(row.indexOf('n8ndispatch-var-offset-days') > row.indexOf('vgrid-calc'));
});

test('email grid: the Calculation help is in the blank first row, without its title', () => {
    const {shared, out, node} = load();
    shared.renderVariablesFromResponse(node, response, true);

    assert.strictEqual((out.html.match(/n8ndispatch-var-offset-help/g) || []).length, 1);
    assert.doesNotMatch(out.html, /Calculation:/);
    assert.ok(out.html.indexOf('n8ndispatch-var-offset-help') < out.html.indexOf('n8ndispatch-var-row'));
});

test('email grid: no calculation column content when the response does not allow it', () => {
    const {shared, out, node} = load();
    shared.renderVariablesFromResponse(node, Object.assign({}, response, {dateOffset: false}), true);

    assert.doesNotMatch(out.html, /n8ndispatch-var-offset-days/);
    assert.doesNotMatch(out.html, /n8ndispatch-var-offset-help/);
});

test('SMS/HSM (no grid flag): old layout is kept, help with title, no grid markup', () => {
    const {shared, out, node} = load();
    shared.renderVariablesFromResponse(node, response);

    assert.doesNotMatch(out.html, /vgrid/);
    assert.match(out.html, /Calculation:/);
    assert.match(out.html, /<label class="control-label">/);
});

test('an unsuccessful response renders nothing', () => {
    const {shared, out, node} = load();
    shared.renderVariablesFromResponse(node, {success: false}, true);

    assert.strictEqual(out.html, null);
});

test('the grid header texts exist in both languages', () => {
    for (const lang of ['en_US', 'pt_BR']) {
        const ini = fs.readFileSync(path.join(__dirname, '../../Translations', lang, 'javascript.ini'), 'utf8');
        assert.match(ini, /^mautic\.n8ndispatch\.js\.grid\.variable=".+"$/m, lang);
        assert.match(ini, /^mautic\.n8ndispatch\.js\.grid\.value=".+"$/m, lang);
    }
});

test('the email tab asks for the grid layout', () => {
    const src = fs.readFileSync(path.join(__dirname, '../../Assets/js/email-tab-variables.js'), 'utf8');
    assert.match(src, /renderVariablesFromResponse\(\$el, response, true\)/);
});
