const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function modal() {
    const handlers = {};
    const input = { disabled: false, value: 'contrasenya-de-prova' };
    const choice = { value: 'importa', dataset: { itacaUrl: '/itaca/import/open' }, addEventListener(name, fn) { handlers.change = fn; } };
    const fields = { hidden: false, querySelectorAll: () => [input] };
    const help = { hidden: false };
    const form = { action: '/externalAuth', submitted: false, addEventListener() {}, submit() { this.submitted = true; } };
    const button = { addEventListener(name, fn) { handlers.submit = fn; }, setAttribute() {} };
    const modals = [];
    const nodes = { accion: choice, 'sao-password-fields': fields, 'itaca-import-help': help, formPassword: form };
    const document = { getElementById: id => nodes[id] || null, querySelectorAll: selector => selector === '#password .submit' ? [button] : [], addEventListener(name, fn) { fn(); } };
    vm.runInNewContext(fs.readFileSync('public/js/AlumnoFct/index.js', 'utf8'), {
        document, window: { location: { pathname: '/alumnofct' }, intranetUiHelpers: { showModal: id => modals.push(id), hideModal() {} } },
        localStorage: { setItem() {} },
    });
    return { handlers, input, choice, fields, help, form, modals };
}

test('la importació envia només a ITACA i desactiva les credencials SAO', () => {
    const ui = modal();
    assert.equal(ui.fields.hidden, true);
    assert.equal(ui.input.disabled, true);
    assert.equal(ui.input.value, '');
    ui.handlers.submit({ preventDefault() {} });
    assert.equal(ui.form.action, '/itaca/import/open');
    assert.equal(ui.form.submitted, true);
    assert.deepEqual(ui.modals, []);
});

test('les altres accions mantenen el destí SAO i el modal de càrrega', () => {
    const ui = modal();
    ui.choice.value = 'annexes';
    ui.handlers.change();
    assert.equal(ui.fields.hidden, false);
    assert.equal(ui.input.disabled, false);
    assert.equal(ui.help.hidden, true);
    ui.handlers.submit({ preventDefault() {} });
    assert.equal(ui.form.action, '/externalAuth');
    assert.deepEqual(ui.modals, ['loading']);
});
