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
