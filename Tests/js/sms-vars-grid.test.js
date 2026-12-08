// Test-tags: areas=dispatch-sms,templates risks=FLUXO
// The SMS form shows the variable rows as a grid (like the HSM form): the answer of getSmsVariables is rendered with the
// grid flag, so the rows the save reads (data-var-name) keep coming out.
//
// Run inside the Mautic container, no extra dependencies:
//   docker exec mautic-mautic_web-1 sh -c "cd /var/www/html/docroot/plugins/N8nDispatchBundle && node --test 'Tests/js/*.test.js'"
'use strict';

const test   = require('node:test');
const assert = require('node:assert');
const fs     = require('node:fs');
const path   = require('node:path');
const vm     = require('node:vm');

const code = fs.readFileSync(path.join(__dirname, '../../Assets/js/campaign-sms-dispatch.js'), 'utf8');

function load() {
    const log    = {ajax: null, render: null};
    const shared = new Proxy({}, {get: (t, k) => ('renderVariablesFromResponse' === k
        ? (field, response, grid) => { log.render = {response, grid}; }
        : () => false)});
    const Mautic = {n8ndispatchShared: shared, ajaxActionRequest: (action, params, cb) => { log.ajax = {action, params}; log.cb = cb; }};
    const node   = {0: {}, length: 1, val: () => 'Hi {{1}}', data: () => 'x'};
    const chain  = new Proxy(node, {get: (t, k) => (k in t ? t[k] : () => chain)});
    const mQuery = () => chain;

    vm.runInNewContext(code, {window: {Mautic, mQuery}, Mautic, mQuery, document: {body: {contains: () => true}}});

    return {Mautic, log, el: {}};
}

test('sms text with a placeholder: asks the server and renders the answer as a grid', () => {
    const {Mautic, log, el} = load();
    Mautic.n8nDispatchInitSmsVariables(el);

    assert.strictEqual(log.ajax.action, 'plugin:N8nDispatch:getSmsVariables');
    assert.strictEqual(log.ajax.params.text, 'Hi {{1}}');

    const response = {success: true, variables: ['1']};
    log.cb(response);

    assert.strictEqual(log.render.response, response);
    assert.strictEqual(log.render.grid, true);
});
