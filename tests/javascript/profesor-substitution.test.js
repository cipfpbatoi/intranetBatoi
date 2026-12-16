const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function setup(fetch) {
    let click;
    const classes = new Set();
    const button = {
        disabled: false, hidden: false,
        dataset: { url: '/profesor/SUB001/substitucio', token: 'csrf-token', error: 'Error, torna-ho a intentar.' },
        addEventListener(event, handler) { click = handler; },
    };
    const status = {
        textContent: '',
        classList: {
            add: value => classes.add(value),
            remove: (...values) => values.forEach(value => classes.delete(value)),
        },
    };
    const details = { removed: false, remove() { this.removed = true; } };
    const nodes = { button, '[data-substitution-status]': status, '[data-substitution-details]': details };
    const container = { querySelector: selector => nodes[selector] };
    const document = { querySelectorAll: () => [container] };
    vm.runInNewContext(fs.readFileSync('resources/assets/js/profesor-substitution.js', 'utf8'), { document, fetch });
    return { button, status, details, classes, click: () => click() };
}

test('AJAX envia només la desvinculació amb CSRF i bloqueja clics duplicats', async () => {
    const calls = [];
    let resolve;
    const ui = setup((url, options) => {
        calls.push({ url, options });
        return new Promise(done => { resolve = done; });
    });

    const pending = ui.click();
    assert.equal(ui.button.disabled, true);
    await ui.click();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].options.method, 'DELETE');
    assert.equal(calls[0].options.headers['X-CSRF-TOKEN'], 'csrf-token');
    assert.equal(calls[0].options.headers.Accept, 'application/json');
    assert.equal(calls[0].options.body, undefined);

    resolve({ ok: true, json: async () => ({ message: 'Vinculació eliminada.' }) });
    await pending;
    assert.equal(ui.details.removed, true);
    assert.equal(ui.status.textContent, 'Vinculació eliminada.');
    assert.equal(ui.classes.has('text-success'), true);
});

test('un error HTTP o de xarxa conserva el botó i permet reintentar', async () => {
    for (const fail of [async () => ({ ok: false }), async () => { throw new Error('network'); }]) {
        let attempt = 0;
        const ui = setup(async () => ++attempt === 1
            ? fail()
            : { ok: true, json: async () => ({ message: 'Fet.' }) });
        await ui.click();
        assert.equal(ui.button.disabled, false);
        assert.equal(ui.button.hidden, false);
        assert.equal(ui.details.removed, false);
        assert.equal(ui.status.textContent, ui.button.dataset.error);
        assert.equal(ui.classes.has('text-danger'), true);

        await ui.click();
        assert.equal(ui.details.removed, true);
        assert.equal(ui.classes.has('text-danger'), false);
        assert.equal(ui.status.textContent, 'Fet.');
    }
});
