const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function modal() {
    const handlers = {};
    const input = { disabled: false, value: 'contrasenya-de-prova' };
    const decrypt = { disabled: false, value: 'secret-certificat' };
    const choice = { value: 'importa', dataset: { itacaUrl: '/itaca/import/open', itacaPasswordLabel: 'Contrasenya ITACA', saoPasswordLabel: 'Contrasenya SAO' }, addEventListener(name, fn) { handlers.change = fn; } };
    const fields = { hidden: false, querySelectorAll: () => [decrypt] };
    const label = { textContent: '' };
    const help = { hidden: false };
    const form = { action: '/externalAuth', submitted: false, addEventListener() {}, reportValidity: () => true, submit() { this.submitted = true; } };
    const button = { addEventListener(name, fn) { handlers.submit = fn; }, setAttribute() {} };
    const modals = [];
    const nodes = { accion: choice, 'sao-password': input, 'sao-password-label': label, 'decrypt-fields': fields, 'itaca-import-help': help, formPassword: form };
    const document = { getElementById: id => nodes[id] || null, querySelectorAll: selector => selector === '#password .submit' ? [button] : [], addEventListener(name, fn) { fn(); } };
    vm.runInNewContext(fs.readFileSync('public/js/AlumnoFct/index.js', 'utf8'), {
        document, window: { location: { pathname: '/alumnofct' }, intranetUiHelpers: { showModal: id => modals.push(id), hideModal() {} } },
        localStorage: { setItem() {} },
    });
    return { handlers, input, decrypt, choice, fields, label, help, form, modals };
}

test('la importació envia la contrasenya a ITACA i exclou els secrets del certificat', () => {
    const ui = modal();
    assert.equal(ui.label.textContent, 'Contrasenya ITACA');
    assert.equal(ui.input.disabled, false);
    assert.equal(ui.fields.hidden, true);
    assert.equal(ui.decrypt.disabled, true);
    assert.equal(ui.decrypt.value, '');
    ui.handlers.submit({ preventDefault() {} });
    assert.equal(ui.input.value, 'contrasenya-de-prova');
    assert.equal(ui.form.action, '/itaca/import/open');
    assert.equal(ui.form.submitted, true);
    assert.deepEqual(ui.modals, []);
});

test('les altres accions mantenen el destí SAO i netegen la contrasenya en canviar de servei', () => {
    const ui = modal();
    ui.choice.value = 'annexes';
    ui.handlers.change();
    assert.equal(ui.label.textContent, 'Contrasenya SAO');
    assert.equal(ui.input.value, '');
    assert.equal(ui.decrypt.disabled, false);
    assert.equal(ui.help.hidden, true);
    ui.handlers.submit({ preventDefault() {} });
    assert.equal(ui.form.action, '/externalAuth');
    assert.deepEqual(ui.modals, ['loading']);
});

test('una contrasenya absent no envia el formulari', () => {
    const ui = modal();
    ui.form.reportValidity = () => false;
    ui.handlers.submit({ preventDefault() {} });
    assert.equal(ui.form.submitted, false);
});
