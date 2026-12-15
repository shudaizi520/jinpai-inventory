const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const index = fs.readFileSync(require.resolve('../../php/index.php'), 'utf8');
const source = index.slice(index.indexOf('function checkedVersions('), index.indexOf('function reloadAfterEdit('))
    + fs.readFileSync(require.resolve('../../php/assets/inventory-drafts.js'), 'utf8');

function browser() {
    const storage = new Map(), server = new Map(), calls = [], opened = [];
    let offline = false;
    function page(version = 4, tab = 'US', peerVersion = version) {
        const events = {};
        const boxes = ['3','5','7'].map(value => ({value, checked:false}));
        const form = {
            // Named controls shadow the form's .id property in a browser.
            id: {value:'3'}, getAttribute: () => 'itemForm',
            querySelector() { return this.notice; },
            prepend(node) { this.notice = node; node.remove = () => { delete this.notice; }; }
        };
        const returns = {...form, getAttribute:()=>'returnFields', dataset:{saleId:'3'}};
        const fields = {
            returnFields:returns, returnQty:{form:returns,id:'returnQty',oninput(){}},
            returnExpense:{form:returns,id:'returnExpense'},
            returnFee_3:{form:returns,id:'returnFee_3'},returnFee_5:{form:returns,id:'returnFee_5'},
            batchReturnRows:{oninput(){}},
            resumeDraft: {}, draftDiscard: {}, form_id: form.id, itemForm: form,
            form_row_version: {value:String(version)}, form_remarks: {form,id:'form_remarks',value:''},
            form_unit_freight: {form,id:'form_unit_freight',value:'14'},
            form_unit_cost: {form,id:'form_unit_cost',value:'88'},
            draftConflict: {querySelector() { return this; }, showModal() {this.open = true;}, close() {this.open = false;}},
        };
        const window = {addEventListener(type, fn) {events[type] = fn;}};
        const document = {
            querySelectorAll:selector=>selector === '.row-checkbox:checked' ? boxes.filter(cb=>cb.checked) : boxes,
            body:{dataset:{draftOwner:'1-2'}}, getElementById:id => fields[id],
            addEventListener:window.addEventListener, createElement:()=>({style:{},setAttribute(){},remove(){}}),
        };
        const context = {
            window, document, sessionStorage:{getItem:k=>storage.get(k), setItem:(k,v)=>storage.set(k,v), removeItem:k=>storage.delete(k)},
            FormData, crypto:require('node:crypto').webcrypto, setTimeout(){}, clearTimeout(){},
            INVENTORY_API_URL:'api_inventory.php', currentTab:tab, currentSearchTerm:'test', currentDateFilter:null,
            returnInventory(id){opened.push(['return',id]);}, checkSelection(){},executeBatchMove(){opened.push('batchReturn');},
            currentPage:2, inventoryScreenLocked:()=>false, inventoryListReady:true,
            rowVersionFor:id=>id === '5' ? peerVersion : version,
            switchTab(){}, editItemById(id) {opened.push(id);}, toggleModalFields(){}, alert(){},
            apiFetch: async (_, {body}) => {
                const op = body.get('op'), slot = body.get('slot');
                calls.push(op);
                if (offline) throw Error('offline');
                if (op === 'resume') {
                    assert.equal(body.get('draft_owner'),'1-2');
                    assert.equal(body.get('_csrf_token'),'fresh form');
                    server.set(slot, JSON.parse(body.get('draft')));
                }
                if (op === 'put') server.set(slot, JSON.parse(body.get('draft')));
                if (op === 'clear') server.delete(slot);
                return {ok:true,json:async()=>({status:'success',draft:server.get(slot)})};
            },
        };
        context.fetch = async (url, opts) => {
            if (offline) throw Error('offline');
            if (url === 'login.php?unlock=1') return Response.json({csrf:'fresh form'});
            return context.apiFetch(url, opts);
        };
        fields['tab_' + tab] = {};
        vm.runInNewContext(source, context);
        return {drafts:window.inventoryDrafts, fields, events, boxes, type(id, value) {
            fields[id].value = value;
            events.input({target:fields[id]});
        }};
    }
    return {storage, server, calls, page, opened, network(up) { offline = !up; }};
}

test('autosave stays silent and removes a failed save warning after retry', async () => {
    const {page, network, server} = browser();
    const editor = page();
    const form = editor.fields.itemForm;
    editor.type('form_remarks', '草稿');
    assert.equal(form.notice, undefined);
    await editor.drafts.flush();
    assert.equal(form.notice, undefined);
    network(false);
    editor.type('form_remarks', '离线修改');
    await editor.drafts.flush();
    assert.match(form.notice.textContent, /未暂存/);
    network(true);
    await editor.drafts.flush();
    assert.equal(form.notice, undefined);
    assert.equal([...server.values()][0].fields.form_remarks, '离线修改');
});

test('an immediate lock flushes only edits and restores zero without copying unchanged costs', async () => {
    const {storage, server, page, opened} = browser();
    const first = page();
    first.type('form_remarks', '未提交');
    first.type('form_unit_freight','0');
    await first.drafts.flush();
    assert.deepEqual([...server.values()][0].fields, {form_remarks:'未提交',form_unit_freight:'0'});
    assert.match([...storage.values()][0], /^[a-f0-9]{32}$/);
    const next = page();
    assert.equal(await next.drafts.restore(), true);
    assert.deepEqual(opened,['3']);
    assert.equal(next.fields.form_unit_freight.value,'0');
    assert.equal(next.fields.form_remarks.value,'未提交');
    next.drafts.close('itemForm');
    await next.drafts.flush();
    assert.equal(storage.size,0);
    assert.equal(server.size,0);
});

test('a single sales edit restores the complete selection without changing the edited record', async () => {
    const app = browser(), editor = app.page(4,'CN_WH',9);
    editor.boxes[0].checked = editor.boxes[1].checked = true;
    editor.type('form_remarks','补填中');
    await editor.drafts.flush();
    const next = app.page(4,'CN_WH',9);
    await next.drafts.restore();
    assert.deepEqual(app.opened,['3']);
    assert.deepEqual(next.boxes.map(cb=>cb.checked),[true,true,false]);
    assert.equal(next.fields.form_remarks.value,'补填中');
});

for (const peer of [10,0]) {
    test('a changed or missing peer drops the whole selection but keeps the edit (version '+peer+')', async () => {
        const app = browser(), editor = app.page(4,'CN_WH',9);
        editor.boxes[0].checked = editor.boxes[1].checked = true;
        editor.type('form_remarks','继续编辑');
        await editor.drafts.flush();
        const next = app.page(4,'CN_WH',peer);
        await next.drafts.restore();
        assert.deepEqual(app.opened,['3']);
        assert.equal(next.fields.form_remarks.value,'继续编辑');
        assert.equal(next.boxes.some(cb=>cb.checked),false);
        assert.match(next.fields.itemForm.notice.textContent,/重新勾选/);
    });
}

test('clearing an editor while a save is in flight cannot recreate its draft', async () => {
    const {page, calls, server} = browser();
    const editor = page();
    editor.type('form_remarks','first');
    editor.drafts.flush();
    editor.drafts.close('itemForm');
    await editor.drafts.flush();
    assert.deepEqual(calls,['put','clear']);
    assert.equal(server.size,0);
});

test('a changed row only presents the saved text for manual reconciliation', async () => {
    const {page, opened} = browser();
    const editor = page();
    editor.type('form_remarks','原备注');
    await editor.drafts.flush();
    const next = page(5);
    await next.drafts.restore();
    assert.deepEqual(opened,[]);
    assert.equal(next.fields.draftConflict.open,true);
    assert.match(next.fields.draftConflict.textContent,/原备注/);
});

test('keeping a conflict and editing another record does not discard the older draft', async () => {
    const {page} = browser();
    const old = page();
    old.type('form_remarks','保留内容');
    await old.drafts.flush();
    const next = page(5);
    await next.drafts.restore();
    next.fields.draftConflict.close();
    next.type('form_remarks','新内容');
    await next.drafts.flush();
    next.drafts.close('itemForm');
    await next.drafts.flush();
    assert.equal(next.fields.resumeDraft.hidden, false);
    await next.drafts.restore();
    assert.match(next.fields.draftConflict.textContent,/保留内容/);
});

test('failed offline edit is retried before leaving lock screen without writing fields into browser storage', async () => {
    const app = browser(), editor = app.page();
    editor.type('form_remarks','old');
    await editor.drafts.flush();
    app.network(false);
    editor.type('form_remarks','last unsaved edit');
    await editor.drafts.flush();
    assert.equal(await editor.drafts.syncAfterUnlock(),false);
    assert.equal([...app.server.values()][0].fields.form_remarks,'old');
    app.network(true);
    assert.equal(await editor.drafts.syncAfterUnlock(),true);
    assert.deepEqual(app.calls,['put','put','resume']);
    const reopened = app.page();
    await reopened.drafts.restore();
    assert.equal(reopened.fields.form_remarks.value,'last unsaved edit');
    assert.equal(JSON.stringify([...app.storage]).includes('last unsaved edit'),false);
});

test('returning online retries the pending draft but never a cancelled edit', async () => {
    const app = browser(), editor = app.page();
    app.network(false);
    editor.type('form_remarks','keep me');
    await editor.drafts.flush();
    app.network(true);
    await editor.events.online();
    assert.equal([...app.server.values()][0].fields.form_remarks,'keep me');
    editor.drafts.close('itemForm');
    await editor.events.online();
    await editor.drafts.flush();
    assert.equal(app.server.size,0);
});

test('offline return submission keeps the latest fee and quantity through unlock', async () => {
    const app = browser(), current = app.page(4,'PARTS_SOLD');
    current.type('returnQty','1');
    current.type('returnExpense','5.00');
    await current.drafts.flush();
    app.network(false);
    current.type('returnExpense','8.60');
    current.drafts.deferReturn();
    assert.equal(await current.drafts.syncAfterUnlock(),false);
    app.network(true);
    assert.equal(await current.drafts.syncAfterUnlock(),true);
    const next = app.page(4,'PARTS_SOLD');
    await next.drafts.restore();
    assert.deepEqual(app.opened,[['return',3]]);
    assert.equal(next.fields.returnQty.value,'1');
    assert.equal(next.fields.returnExpense.value,'8.60');
    next.drafts.close('returnFields');
    await next.drafts.flush();
    assert.equal(app.server.size,0);
});

test('batch return drafts preserve fees by record and refuse changed versions', async () => {
    const app = browser(), current = app.page(4,'SOLD');
    current.boxes[0].checked = current.boxes[1].checked = true;
    current.fields.returnFields.dataset.saleId = '';
    current.type('returnFee_5','2.00');
    current.type('returnFee_3','4.57');
    await current.drafts.flush();
    const conflict = app.page(5,'SOLD');
    await conflict.drafts.restore();
    assert.equal(conflict.fields.draftConflict.open,true);
    assert.deepEqual(app.opened,[]);
    const next = app.page(4,'SOLD');
    await next.drafts.restore();
    assert.deepEqual(app.opened,['batchReturn']);
    assert.equal(next.fields.returnFee_3.value,'4.57');
    assert.equal(next.fields.returnFee_5.value,'2.00');
});
