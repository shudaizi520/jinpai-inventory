const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const XLSX = require('../../php/assets/xlsx.full.min.js');
const source = fs.readFileSync(path.join(__dirname, '../../php/index.php'), 'utf8');
const save = source.slice(source.indexOf('function updateModalTotals('), source.indexOf('// --- 拆分出库模态框控制 ---'));

for (const [cost, expected] of [['***', '1'], ['400.00', '0']]) {
    test(`save marks ${cost === '***' ? 'masked' : 'visible'} financial fields for the correct retry behavior`, async () => {
        let payload;
        class BrowserFormData extends FormData {
            constructor() {
                super();
                // Disabled cost/freight inputs are absent; blank masked collected becomes zero.
                for (const [key, value] of Object.entries({id: '3', status: 'CN_WH', quantity: '1', unit_collected: ''})) this.set(key, value);
            }
        }
        const page = vm.createContext({
            FormData: BrowserFormData,
            document: {getElementById: () => ({})}, alert() {}, closeModal() {}, loadData() {},
            submitInventoryMutation: async (_, init) => { payload = init.body; return {json: async () => ({status: 'success'})}; },
        });
        vm.runInContext(`
            const INVENTORY_API_URL = 'api_inventory.php';
            let isFinanceUnlocked = false;
            let currentData = [{id: 3, status: 'SOLD', cost_rmb: ${JSON.stringify(cost)}, freight: ${JSON.stringify(cost)}, collected_amount: ${JSON.stringify(cost)}}];
            ${save}
        `, page);
        await vm.runInContext('saveItem({preventDefault(){}, target:{querySelector(){return null;}}})', page);
        assert.equal(payload.get('preserve_finance'), expected);
    });
}

test('editing an odd-cent parts record keeps untouched totals and saves explicit price changes', async () => {
    const elements = new Map();
    const document = {
        getElementById(id) {
            if (!elements.has(id)) elements.set(id, {value: '', classList: {toggle() {}, remove() {}}});
            return elements.get(id);
        },
    };
    const names = ['id', 'quantity', 'unit_cost', 'unit_freight', 'unit_collected'];
    class BrowserFormData extends FormData {
        constructor() {
            super();
            for (const name of names) this.set(name, document.getElementById(`form_${name}`).value);
        }
    }
    let payload;
    const part = {id: 3, quantity: 3, status: 'PARTS', cost_rmb: '100.00', freight: '2.00', collected_amount: '0.01'};
    const page = vm.createContext({
        FormData: BrowserFormData, document, currentData: [part], currentTab: 'PARTS',
        isFinanceUnlocked: true, LOCK_TABS: {}, PERM_FINANCE: 1, INVENTORY_API_URL: 'api_inventory.php',
        setTimeout() {}, toggleModalFields() {}, loadData() {},
        submitInventoryMutation: async (_, init) => { payload = init.body; return {json: async () => ({status: 'error'})}; },
        alert() {},
    });
    vm.runInContext(save + '\neditItem(currentData[0]); updateModalTotals()', page);
    assert.equal(document.getElementById('modal_cost_total').innerText, '总成本计: ¥100.00');
    document.getElementById('form_remarks').value = 'remark only';
    const submit = 'saveItem({preventDefault(){}, target:{querySelector(){return null;}}})';
    await vm.runInContext(submit, page);
    const amounts = () => ['cost_rmb', 'freight', 'collected_amount'].map(field => Number(payload.get(field)).toFixed(2));
    assert.deepEqual(amounts(), ['100.00', '2.00', '0.01']);
    document.getElementById('form_unit_cost').value = '30';
    document.getElementById('form_unit_collected').value = '0';
    await vm.runInContext(submit, page);
    assert.deepEqual(amounts(), ['90.00', '2.00', '0.00']);
});

test('parts export passes exact totals through the spreadsheet read/write cycle', () => {
    const exportFunction = source.slice(source.indexOf('function exportToExcel('), source.indexOf('function updateDateTime('));
    let exported;
    vm.runInNewContext(exportFunction + '\nexportToExcel()', {
        PERM_EXPORT: 1, PERM_FINANCE: 1, LOCK_TABS: {}, currentTab: 'PARTS', isFinanceUnlocked: true,
        currentData: [{service_no: 'PART', status: 'PARTS', quantity: 3, cost_rmb: '100.00', freight: '2.00', collected_amount: '4.00'}],
        XLSX: {...XLSX, writeFile(workbook) {
            const file = XLSX.write(workbook, {type: 'buffer', bookType: 'xlsx'});
            const reloaded = XLSX.read(file, {type: 'buffer'});
            [exported] = XLSX.utils.sheet_to_json(reloaded.Sheets[reloaded.SheetNames[0]]);
        }},
    });
    assert.deepEqual([3, 100, 2, 4], [exported['数量'], exported['成本'], exported['运费'], exported['收款金额']]);
});
