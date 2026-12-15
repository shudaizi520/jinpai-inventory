const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../php/index.php'), 'utf8');
const verify = source.slice(source.indexOf('function verifyLock('), source.indexOf('function closeVerifyLockModal('));
const start = source.indexOf('// Inventory mutation unlock/retry');
const mutation = start < 0 ? '' : source.slice(start, source.indexOf('// End inventory mutation unlock/retry', start));

function pageFor(code = 'FINANCIAL_LOCKED', finance = 1) {
    let writes = 0, locked = true;
    const page = vm.createContext({
        setTimeout() {}, alert() {},
        document: {getElementById: () => ({value: '', classList: {remove() {}, add() {}}, focus() {}})},
        inventoryScreenLocked: () => false,
        apiFetch: async () => {
            writes++;
            return writes === 1
                ? new Response(JSON.stringify({status: 'error', code, message: 'Locked'}), {status: 403})
                : new Response(JSON.stringify({status: 'success'}));
        },
        relockFinance: async () => { locked = true; return new Response(JSON.stringify({status: 'success'})); },
    });
    vm.runInContext(`
        const PERM_FINANCE = ${finance};
        let currentTab = 'CN_WH', currentLockCallback = null, currentLockFailCallback = null;
        let financialMutationInFlight = false, isFinanceUnlocked = false;
        ${verify}
        ${mutation}
    `, page);
    return {
        run: expression => vm.runInContext(expression, page),
        writes: () => writes,
        locked: () => locked,
        async unlock() {
            locked = false;
            await vm.runInContext('currentLockCallback()', page);
        },
    };
}

test('an authorized cost change can be verified without opening financial display', async () => {
    const page = pageFor();
    const result = page.run("submitInventoryMutation('api_inventory.php', {method: 'POST', body: 'original-request'})");
    await new Promise(setImmediate);
    assert.equal(page.run('typeof currentLockCallback'), 'function');
    await page.unlock();
    assert.equal((await (await result).json()).status, 'success');
    assert.equal(page.writes(), 2);
    assert.equal(page.locked(), true, 'Temporary financial authorization must be revoked before handing back the result');
});

test('cancelled financial verification does not retry an inventory mutation', async () => {
    const page = pageFor();
    const result = page.run("submitInventoryMutation('api_inventory.php', {method: 'POST'})");
    await new Promise(setImmediate);
    page.run('currentLockFailCallback()');
    assert.equal((await result).status, 403);
    assert.equal(page.writes(), 1);
    assert.equal(page.run('financialMutationInFlight'), false);
});

test('unrelated permission failures never trigger an unlock or retry', async () => {
    const page = pageFor('WAREHOUSE_FORBIDDEN');
    assert.equal((await page.run("submitInventoryMutation('api_inventory.php', {method: 'POST'})")).status, 403);
    assert.equal(page.writes(), 1);
    assert.equal(page.run('currentLockCallback'), null);
});

test('temporary authorization clears a stale financial display flag after relocking', async () => {
    const page = pageFor();
    page.run('isFinanceUnlocked = true');
    const result = page.run("submitInventoryMutation('api_inventory.php', {method: 'POST'})");
    await new Promise(setImmediate);
    await page.unlock();
    await result;
    assert.equal(page.run('isFinanceUnlocked'), false);
});

test('a second pending mutation cannot replace the first password prompt', async () => {
    const page = pageFor();
    const first = page.run("submitInventoryMutation('api_inventory.php', {method: 'POST'})");
    await new Promise(setImmediate);
    const originalCallback = page.run('currentLockCallback');
    // Return another financial lock rejection, as a concurrent HTTP request would.
    page.run("apiFetch = async () => ({status: 403, clone: () => ({json: async () => ({code: 'FINANCIAL_LOCKED'})})})");
    const second = page.run("submitInventoryMutation('api_inventory.php', {method: 'POST'})");
    const timeout = new Promise((_, reject) => setTimeout(() => reject(new Error('Second mutation replaced the unresolved prompt')), 100));
    assert.equal((await Promise.race([second, timeout])).status, 403);
    assert.equal(page.run('currentLockCallback'), originalCallback);
    page.run('currentLockFailCallback()');
    await first;
});

test('inventory-only staff never receive a cost verification prompt', async () => {
    const page = pageFor('FINANCIAL_LOCKED', 0);
    const response = await page.run("submitInventoryMutation('api_inventory.php', {method: 'POST'})");
    assert.equal(response.status, 403);
    assert.equal(page.run('currentLockCallback'), null);
    assert.equal(page.writes(), 1);
});

test('single and batch sales only submit a status change', async () => {
    const requests = [];
    const page = vm.createContext({
        window:{}, FormData, currentTab:'CN_WH', statusFlow:{CN_WH:{next:'SOLD'}},
        currentData:[{id:7, receiver:'buyer', collected_amount:'135.00', cost_rmb:'***'}],
        document:{querySelectorAll:()=>[{value:'7', checked:true}], getElementById:id=>({textContent:id==='tab_CN_WH'?'国内仓':'已售出'})},
        apiFetch:async (_, {body})=>{ requests.push(body); return {json:async()=>({status:'success'})}; },
        INVENTORY_API_URL:'api_inventory.php', rowVersionFor:()=>1, versionMapFor:()=>'{"7":1}',
        sysConfirm:async message=>{assert.match(message,/国内仓 → 已售出.*\n.*1 条/);return true;}, loadData(){},
    });
    const single = source.slice(source.indexOf('async function updateStatus('),source.indexOf('async function deleteItem('));
    const batch = source.slice(source.indexOf('function missingSaleFields('),source.indexOf('async function executeBatchDelete('));
    vm.runInContext(single + batch, page);
    await page.updateStatus(7,'SOLD');
    await page.executeBatchMove();
    assert.deepEqual(requests.map(body=>body.get('action')), ['update_status','batch_update_status']);
    requests.forEach(body=>{
        assert.equal(body.get('status'),'SOLD');
        assert.equal(body.has('cost_rmb'),false);
    });
});

test('transit can move selected rows back to US without a sale return or a cost edit', async () => {
    const tabs = {tab_TRANSIT:{textContent:'国外途中'},tab_US:{textContent:'美国仓'},tab_CN_WH:{textContent:'国内仓'}};
    const requests = [];
    const page = vm.createContext({
        FormData, currentTab:'TRANSIT',
        document:{getElementById:id=>tabs[id], querySelectorAll:()=>['7','8','9'].map(value=>({value,checked:value!=='8'}))},
        versionMapFor:()=> '{"7":2,"9":4}', submitStatusChange:body=>requests.push(body),
        sysConfirm:message=>{assert.match(message,/国外途中 → 美国仓\n确认退回选中的 2 条/);return false;},
    });
    vm.runInContext(source.slice(source.indexOf('const statusFlow ='),source.indexOf('let actionButton =')) +
        source.slice(source.indexOf('function missingSaleFields('),source.indexOf('async function executeBatchDelete(')), page);
    await page.executeBatchMove(true);
    assert.equal(requests.length,0);
    page.sysConfirm = ()=>true;
    await page.executeBatchMove(true);
    assert.deepEqual(Object.fromEntries(requests[0]), {
        action:'batch_update_status', ids:'7,9', versions:'{"7":2,"9":4}', status:'US',
    });
    delete tabs.tab_US;
    await page.executeBatchMove(true);
    assert.equal(requests.length,1);
    await page.executeBatchMove();
    assert.equal(requests[1].get('status'),'CN_WH');
});

test('domestic stock can go back to transit with only those two tabs and no sale details', async () => {
    const tabs = {tab_CN_WH:{textContent:'国内仓'},tab_TRANSIT:{textContent:'国外途中'}};
    const requests = [];
    const page = vm.createContext({
        FormData, currentTab:'CN_WH', currentData:[{id:5,receiver:'',collected_amount:0},{id:6}],
        document:{getElementById:id=>tabs[id], querySelectorAll:()=>['5','6'].map(value=>({value,checked:true}))},
        editItem:()=>assert.fail('Returning stock must not open the sales editor'),
        versionMapFor:()=>'{"5":3,"6":2}', submitStatusChange:body=>requests.push(body),
        sysConfirm:(message,sale,qty,{batch})=>{
            assert.match(message,/国内仓 → 国外途中\n确认退回选中的 2 条/);
            assert.equal(batch,null);
            return true;
        },
    });
    vm.runInContext(source.slice(source.indexOf('const statusFlow ='),source.indexOf('let actionButton =')) +
        source.slice(source.indexOf('function missingSaleFields('),source.indexOf('async function executeBatchDelete(')), page);
    await page.executeBatchMove(true);
    assert.deepEqual(Object.fromEntries(requests[0]), {
        action:'batch_update_status', ids:'5,6', versions:'{"5":3,"6":2}', status:'TRANSIT',
    });
    delete tabs.tab_TRANSIT;
    await page.executeBatchMove(true);
    assert.equal(requests.length,1);
});

test('batch sale identifies each missing field and opens the first incomplete selected row without moving stock', async () => {
    const rows = [
        {id:1,service_no:'IGNORE', receiver:'', collected_amount:0},
        {id:2,service_no:'A', receiver:'买家', collected_amount:'5'},
        {id:3,service_no:'B', receiver:'买家', collected_amount:'0.00'},
        {id:4,service_no:'C', receiver:'  ', collected_amount:'0.00'},
    ];
    const ids = ['2','3','4'];
    const opened = [];
    const page = vm.createContext({
        currentData:rows, currentTab:'CN_WH', statusFlow:{CN_WH:{next:'SOLD'}},
        editItem:(row, field)=>opened.push([row.id,field]),
        document:{getElementById:()=>null,querySelectorAll:()=>ids.map(value=>({value,checked:true}))},
    });
    const sourceBatch = source.slice(source.indexOf('function missingSaleFields('),source.indexOf('async function executeBatchDelete('));
    vm.runInContext(sourceBatch, page);
    const gaps = page.saleGaps(ids);
    assert.deepEqual(Array.from(gaps, gap=>[gap.row.service_no,gap.fields.join('、')]), [['B','收款金额'],['C','收货人、收款金额']]);
    await page.executeBatchMove();
    assert.deepEqual(opened,[[3,'form_unit_collected']]);
    rows[2].collected_amount = '120.50';
    await page.executeBatchMove();
    assert.deepEqual(opened.at(-1),[4,'form_receiver']);
});

test('batch buttons follow the selection, incomplete sales and the warehouses available to staff', () => {
    const boxes = [{value:'1',checked:true}, {value:'2',checked:true}];
    const gaps = [], edits = [], label = {}, icon = {}, back = {};
    const nodes = {
        tab_TRANSIT:{textContent:'国外途中'}, tab_SOLD:{}, selectedCount:{},
        batchActionPanel:{classList:{add(){},remove(){}}},
        batchMoveBtn:{querySelector:selector=>selector === 'use' ? icon : label},
        batchBackBtn:{querySelector:()=>back},
        batchSaleGaps:{replaceChildren(){gaps.length=0;},append:button=>gaps.push(button)},
    };
    icon.setAttribute = (name,value) => { icon[name] = value; };
    const page = vm.createContext({
        PERM_EDIT:1, PERM_DELETE:0, currentTab:'CN_WH',
        currentData:[{id:1,service_no:'A',receiver:'张',collected_amount:50},{id:2,service_no:'B'}],
        editItem:(row,field)=>edits.push([row.id,field]),
        document:{getElementById:id=>nodes[id],querySelectorAll:()=>boxes,
            createElement:()=>({append(){},addEventListener(type,fn){this[type]=fn;}})},
    });
    vm.runInContext(source.slice(source.indexOf('const statusFlow ='),source.indexOf('let actionButton =')) +
        source.slice(source.indexOf('function checkSelection('),source.indexOf('function openBatchEditModal(')) +
        source.slice(source.indexOf('function missingSaleFields('),source.indexOf('async function executeBatchMove(')), page);
    page.checkSelection();
    assert.equal(label.textContent,'补充售出资料（1）');
    assert.equal(back.textContent,'批量退回国外途中');
    assert.equal(gaps.length,1);
    gaps[0].click();
    assert.deepEqual(edits,[[2,'form_receiver']]);
    boxes[1].checked = false;
    page.checkSelection();
    assert.equal(label.textContent,'批量标记已售');
    assert.equal(icon.href,'#ws-move');
    assert.equal(gaps.length,0);
    boxes[1].checked = true;
    delete nodes.tab_SOLD;
    page.checkSelection();
    assert.equal(nodes.batchMoveBtn.hidden,true);
    assert.equal(nodes.batchBackBtn.hidden,false);
    assert.equal(gaps.length,0);
});
