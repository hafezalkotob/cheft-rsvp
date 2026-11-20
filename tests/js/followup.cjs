const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../resources/assets/followup.js'), 'utf8');

test('failed follow-up form reopens the dialog and focuses its invalid field', () => {
    let opened = 0, prepared = 0, focused = 0, locked = 0;
    const dialog = { open: false, showModal: () => opened++, querySelector: () => ({ focus: () => focused++ }) };
    const document = { querySelector: () => ({}), getElementById: () => dialog, documentElement: { classList: { add: () => locked++ } } };
    vm.runInNewContext(source, { document, window: { CheftDateTime: { prepareDialog: () => prepared++ } } });
    assert.deepEqual([opened, prepared, focused, locked], [1, 1, 1, 1]);
});

test('ordinary page reads leave the follow-up dialog closed', () => {
    vm.runInNewContext(source, { document: { querySelector: () => null, getElementById: () => { throw Error('Unexpected dialog access'); } } });
});
