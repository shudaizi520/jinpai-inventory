const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require.resolve('../../php/assets/theme.js'), 'utf8');

function page(saved, dark = true) {
    const events = {};
    const root = {dataset:{}, style:{}};
    const system = {matches:dark, addEventListener(type, handler) { events[type] = handler; }};
    const document = {documentElement:root, addEventListener(type, handler) { events[type] = handler; }};
    const window = {matchMedia:() => system, addEventListener:document.addEventListener};
    const localStorage = {getItem() {
        if (saved instanceof Error) throw saved;
        return saved;
    }};
    vm.runInNewContext(source, {window, document, localStorage});
    return {
        check(expected) {
            assert.equal(root.dataset.theme, expected);
            assert.equal(root.style.colorScheme, expected);
        },
        changeOS(matches) { system.matches = matches; events.change(); },
        sync(newValue, key = 'jinpai.appearance') { events.storage({key, newValue}); }
    };
}

test('system mode is resolved before DOM readiness and follows later changes', () => {
    for (const saved of [null, 'system', 'unknown', new Error('storage unavailable')]) {
        const view = page(saved);
        view.check('dark');
        view.changeOS(false);
        view.check('light');
    }
});

test('explicit preference wins over OS settings and unrelated storage events', () => {
    const view = page('dark', false);
    view.check('dark');
    view.changeOS(true);
    view.changeOS(false);
    view.sync('1', 'sys_global_locked');
    view.check('dark');
    view.sync('light');
    view.changeOS(true);
    view.check('light');
    view.sync('system');
    view.check('dark');
    view.changeOS(false);
    view.check('light');
});

test('clearing preferences in another tab returns to system mode', () => {
    const view = page('light');
    view.check('light');
    view.sync(null, null);
    view.check('dark');
    view.sync('light');
    view.sync(null);
    view.check('dark');
});
