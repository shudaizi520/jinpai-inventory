const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const XLSX = require('../../php/assets/xlsx.full.min.js');
const source = fs.readFileSync(path.join(__dirname, '../../php/index.php'), 'utf8');
const save = source.slice(source.indexOf('function rowVersionFor('), source.indexOf('window.onload = async'))
    + source.slice(source.indexOf('function updateModalTotals('), source.indexOf('// --- 拆分出库模态框控制 ---'));

const exportCode = source.slice(source.indexOf('function inventoryScaledAmount('), source.indexOf('function inventoryTotalFromUnit('))
    + source.slice(source.indexOf('function exportToExcel('), source.indexOf('function updateDateTime('));

for (const [cost, expected] of [['***', '1'], ['400.00', '0']]) {
    test(`save marks ${cost === '***' ? 'masked' : 'visible'} financial fields for the correct retry behavior`, async () => {
        let payload, restored;
        class BrowserFormData extends FormData {
            constructor() {
                super();
                // Cost can be absent while the editable receipt is blank.
                for (const [key, value] of Object.entries({id: '3', row_version: '4', status: 'CN_WH', quantity: '1', unit_collected: ''})) this.set(key, value);
            }
        }
        const page = vm.createContext({
            FormData: BrowserFormData,
            window: {}, setTimeout() {},
            document: {
                getElementById: () => ({classList:{remove(){}}}),
                querySelectorAll: selector => selector === '.row-checkbox:checked' ? [{value:'3'}, {value:'5'}] : [],
            },
            alert(message) {throw new Error(message);},
            loadData(versions) {restored=versions;},
            submitInventoryMutation: async (_, init) => { payload = init.body; return {json: async () => ({status: 'success'})}; },
        });
        vm.runInContext(`
            const INVENTORY_API_URL = 'api_inventory.php';
            let isFinanceUnlocked = false;
            let currentData = [{id: 3, row_version: 4, status: 'SOLD', cost_rmb: ${JSON.stringify(cost)}, freight: '25.00', collected_amount: '150.00'},
                {id: 5, row_version: 6, status: 'SOLD'}];
            ${save}
        `, page);
        await vm.runInContext('saveItem({preventDefault(){}, target:{querySelector(){return null;}}})', page);
        assert.equal(payload.get('preserve_cost'), expected);
        assert.deepEqual({...restored}, {3: 5, 5: 6});
    });
}

test('batch edit sends the checked versions and expects exactly one change per saved record', async () => {
    const rows = [{id: 3, row_version: 4}, {id: 5, row_version: 6}];
    let request, restored;
    const page = vm.createContext({
        FormData: class extends FormData { constructor() { super(); } },
        INVENTORY_API_URL: 'api_inventory.php', currentData: rows, isFinanceUnlocked: false,
        document: {
            querySelectorAll: () => rows.map(row => ({value: String(row.id), checked: true})),
            getElementById: id => ({checked: id === 'chk_batch_remarks'}),
        },
        sysConfirm: async () => true, closeBatchEditModal() {},
        apiFetch: async (_, {body}) => {
            request = body;
            rows[1].row_version = 9;
            return {json: async () => ({status: 'success'})};
        },
        loadData(versions) { restored = versions; },
    });
    const batch = source.slice(source.indexOf('async function submitBatchEdit('), source.indexOf('function missingSaleFields('));
    vm.runInContext(save + batch, page);
    await page.submitBatchEdit({preventDefault() {}});
    assert.deepEqual(JSON.parse(request.get('versions')), {3: 4, 5: 6});
    assert.deepEqual({...restored}, {3: 5, 5: 7});
});

test('editing an odd-cent parts record keeps untouched totals and saves explicit price changes', async () => {
    const elements = new Map();
    const document = {
        querySelectorAll: () => [],
        getElementById(id) {
            if (!elements.has(id)) elements.set(id, {value: '', options: [{value: 'PARTS'}], classList: {toggle() {}, remove() {}}});
            return elements.get(id);
        },
    };
    const names = ['id', 'status', 'quantity', 'unit_cost', 'unit_freight', 'unit_collected'];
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

test('resizing parts rounds half cents like dispatch and keeps untouched amounts', () => {
    const total = vm.runInNewContext(save + '\ninventoryTotalFromUnit');
    assert.equal(total('5.01', 1, '10.01', 2), 5.01);
    assert.equal(total('5.01', 2, '10.01', 2), 10.01);
    assert.equal(total('5.01', 3, '10.01', 2), 15.02);
    assert.equal(total('5.00', 2, '10.01', 2), 10.00);
    assert.equal(total('0.02', 2, '0.03', 2), 0.03);
    assert.equal(total('0.29', 3), 0.87);
});

test('parts export passes exact totals through the spreadsheet read/write cycle', () => {
    const exportFunction = exportCode;
    let exported;
    vm.runInNewContext(exportFunction + '\nexportToExcel()', {
        inventoryListReady:true, currentSearchTerm:"", searchBox:{value:""}, PERM_EXPORT: 1, PERM_FINANCE: 1, LOCK_TABS: {}, currentTab: 'PARTS', isFinanceUnlocked: true,
        currentData: [{id: 27, row_version: 5, service_no: 'PART', status: 'PARTS', quantity: 2, cost_rmb: '10.01', freight: '0.03', collected_amount: '4.00'}],
        XLSX: {...XLSX, writeFile(workbook) {
            const file = XLSX.write(workbook, {type: 'buffer', bookType: 'xlsx'});
            const reloaded = XLSX.read(file, {type: 'buffer'});
            [exported] = XLSX.utils.sheet_to_json(reloaded.Sheets[reloaded.SheetNames[0]]);
        }},
    });
    assert.deepEqual([2, 10.01, 0.03, 4], [exported['数量'], exported['成本'], exported['运费'], exported['收款金额']]);
    assert.deepEqual(['27', '5'], [exported['记录ID'], exported['记录版本']]);
    assert.equal(exported['单件成本（参考）'], '5.01');
    assert.equal(exported['单件运费（参考）'], '0.02');
    assert.equal(exported['单件成本'], undefined);
});

test('opening an older multi-unit computer reveals the quantity without resetting it', () => {
    const start = source.indexOf('function toggleModalFields(');
    const toggle = source.slice(start, source.indexOf("document.addEventListener('click'", start));
    const fields = {
        form_status: {value: 'CN_WH'},
        form_quantity: {value: '3'},
        modal_qty_container: {style: {}},
    };
    vm.runInNewContext(toggle + '\ntoggleModalFields()', {
        document: {getElementById: id => fields[id] ?? null}, updateModalTotals() {},
    });
    assert.equal(fields.form_quantity.value, '3');
    assert.equal(fields.modal_qty_container.style.display, 'block');
});

test('downloaded template keeps example rows out of the import sheet', () => {
    const code = source.slice(source.indexOf('function downloadTemplate('), source.indexOf('function handleExcelUpload('));
    let wb;
    const context = {PERM_DOWNLOAD_TPL: 1, XLSX: {...XLSX, writeFile(book) {
        wb = XLSX.read(XLSX.write(book, {type:'buffer', bookType:'xlsx'}), {type:'buffer'});
    }}};
    const readRows = vm.runInNewContext(code + '\ndownloadTemplate(); readInventoryImportRows', context);
    const sheet = wb.Sheets[wb.SheetNames[0]];
    assert.equal(readRows(sheet).length, 0);
    const [header] = XLSX.utils.sheet_to_json(sheet, {header: 1});
    assert.ok(header.includes('服务编号') && header.includes('操作'));
    assert.ok(!header.includes('入库日期'));
    assert.ok(wb.Sheets['填写说明']);
});

test('a missing service number identifies the actual Excel row and stops the upload', async () => {
    const code = source.slice(source.indexOf('function readInventoryImportRows('), source.indexOf('function exportToExcel('));
    const wb = XLSX.utils.book_new();
    const sheet = XLSX.utils.aoa_to_sheet([['编号', '数量'], ['0', 1], [], [' ', 2]]);
    XLSX.utils.book_append_sheet(wb, sheet, '导入');
    const buffer = XLSX.write(wb, {type: 'array', bookType: 'xlsx'});
    const input = {files: [{}]};
    let reading, notice, submitted = false;
    vm.runInNewContext(code + '\nhandleExcelUpload({target: input})', {
        XLSX, input, alert(message) { notice = message; },
        FileReader: class { readAsArrayBuffer() { reading = this.onload({target: {result: buffer}}); } },
        submitInventoryMutation() { submitted = true; },
    });
    await reading;
    assert.match(notice, /第 4 行缺少服务编号/);
    assert.equal(submitted, false);
    assert.equal(input.disabled, false);
});

test('Excel upload preserves padded identifiers and reuses the request ID after an unknown result', async () => {
    const start = source.indexOf('function downloadTemplate(');
    const upload = source.slice(start, source.indexOf('function exportToExcel(', start));
    const workbook = XLSX.utils.book_new();
    const sheet = XLSX.utils.aoa_to_sheet([['服务编号', '编号', '数量'], [123, '', true], ['', 45, 3]]);
    sheet.A2.z = '000000';
    sheet.B3.z = '00000';
    XLSX.utils.book_append_sheet(workbook, sheet, '导入');
    const buffer = XLSX.write(workbook, {type: 'array', bookType: 'xlsx'});
    const file = {name: 'stock.xlsx', size: buffer.byteLength, lastModified: 15};
    const session = new Map();
    const requests = [];
    const notices = [];
    let reading;
    const page = vm.createContext({
        XLSX, input: {files: [file]}, INVENTORY_API_URL: 'api_inventory.php', isFinanceUnlocked: false,
        crypto: require('node:crypto').webcrypto,
        sessionStorage: {getItem: key => session.get(key), setItem: (key, value) => session.set(key, value), removeItem: key => session.delete(key)},
        FileReader: class { readAsArrayBuffer() { reading = this.onload({target: {result: buffer}}); } },
        alert: message => notices.push(message), loadData() {},
        submitInventoryMutation: async (_, request) => {
            requests.push(request);
            if (requests.length === 1) throw new Error('lost response');
            if (requests.length === 2) return {status: 409, json: async () => ({status: 'error', message: 'busy'})};
            return {json: async () => ({status: 'success', message: 'ok'})};
        },
    });
    vm.runInContext(upload + '\nhandleExcelUpload({target: input})', page);
    await reading;
    vm.runInContext('handleExcelUpload({target: input})', page);
    await reading;
    assert.equal(session.size, 1);
    vm.runInContext('handleExcelUpload({target: input})', page);
    await reading;
    const rows = JSON.parse(requests[0].body);
    assert.equal(rows[0]['服务编号'], '000123');
    assert.equal(rows[0]['数量'], true);
    assert.equal(rows[1]['编号'], '00045');
    assert.equal(rows[1]['数量'], 3);
    assert.match(notices[0], /未能确认导入结果/);
    assert.match(requests[0].headers['X-Inventory-Import-Id'], /^[0-9]{13}-[a-f0-9]{32}$/);
    assert.equal(requests[0].headers['X-Inventory-Import-Id'], requests[1].headers['X-Inventory-Import-Id']);
    assert.equal(requests[0].headers['X-Inventory-Import-Id'], requests[2].headers['X-Inventory-Import-Id']);
    assert.equal(session.size, 0);
});

test('inventory forms show only the appropriate warehouse options each time they open', () => {
    const choices = ['US', 'TRANSIT', 'CN_WH', 'SOLD', 'PARTS', 'PARTS_SOLD', 'REPAIR', 'REPAIR_DONE'];
    const options = choices.map(value => ({value, hidden: false, disabled: false}));
    const fields = new Map([['form_status', {value: '', options}]]);
    const page = vm.createContext({
        document: {getElementById(id) {
            if (!fields.has(id)) fields.set(id, {value: '', classList: {toggle() {}, remove() {}}, reset() {}});
            return fields.get(id);
        }},
        PERM_ADD: 1, PERM_FINANCE: 1, LOCK_TABS: {}, isFinanceUnlocked: true,
        currentTab: 'PARTS', setTimeout() {}, toggleModalFields() {},
    });
    vm.runInContext(save, page);
    const available = () => options.filter(option => !option.hidden && !option.disabled).map(option => option.value);
    vm.runInContext('openModal()', page);
    assert.deepEqual(available(), ['PARTS']);
    vm.runInContext("currentTab = 'PARTS_SOLD'; editItem({status: 'PARTS_SOLD', quantity: 1})", page);
    assert.deepEqual(available(), ['PARTS_SOLD']);
    assert.equal(fields.get('form_status').value, 'PARTS_SOLD');
    vm.runInContext("currentTab = 'CN_WH'; editItem({status: 'CN_WH', quantity: 1})", page);
    assert.deepEqual(available(), ['US', 'TRANSIT', 'CN_WH', 'SOLD']);
    assert.equal(fields.get('form_status').value, 'CN_WH');
    vm.runInContext("currentTab = 'REPAIR'; openModal()", page);
    assert.deepEqual(available(), ['REPAIR', 'REPAIR_DONE']);
    assert.equal(fields.get('form_status').value, 'REPAIR');
    vm.runInContext("editItem({status: 'REPAIR_DONE', quantity: 1})", page);
    assert.deepEqual(available(), ['REPAIR', 'REPAIR_DONE']);
    assert.equal(fields.get('form_status').value, 'REPAIR_DONE');
});

test('a restricted spreadsheet includes freight and receipts without costs or profit', () => {
    const fn = exportCode;
    let exported;
    vm.runInNewContext(fn + '\nexportToExcel()', {
        inventoryListReady:true, currentSearchTerm:"", searchBox:{value:""}, PERM_EXPORT:1, PERM_FINANCE:0, LOCK_TABS:{PARTS_SOLD:1}, currentTab:'PARTS_SOLD', isFinanceUnlocked:false,
        currentData:[{id:1,row_version:1,service_no:'SSD',status:'PARTS_SOLD',quantity:2,cost_rmb:'***',profit:'***',freight:'5.60',collected_amount:'80.50'}],
        XLSX:{...XLSX,writeFile(wb){ [exported]=XLSX.utils.sheet_to_json(wb.Sheets[wb.SheetNames[0]]); }},
    });
    assert.ok('售出日期' in exported);
    assert.equal(exported['运费'], 5.6);
    assert.equal(exported['收款金额'], 80.5);
    assert.equal(exported['单件运费（参考）'],'2.80');
    assert.equal(exported['单件收款金额（参考）'],'40.25');
    assert.equal(Object.keys(exported).some(key=>/利润|成本/.test(key)),false);
});

test('export does not use the previous warehouse or a pending search', () => {
    const fn = exportCode;
    for (const ready of [false, true]) {
        let message;
        vm.runInNewContext(fn + '\nexportToExcel()', {
            inventoryListReady: ready, currentSearchTerm: '', searchBox: {value: ready ? 'new' : ''},
            PERM_EXPORT: 1, currentData: [{service_no: 'previous'}], alert(text) { message = text; },
        });
        assert.match(message, /加载/);
    }
});

test('import accepts the sold and repair labels from the inventory tabs', () => {
    const fn = source.slice(source.indexOf('function readInventoryImportRows('), source.indexOf('function handleExcelUpload('));
    const worksheet = XLSX.utils.aoa_to_sheet([['状态'],['已售出'],[' 维修中 '],['已售配件'],['其他']]);
    const rows = vm.runInNewContext(fn + '\nreadInventoryImportRows(worksheet)', {worksheet, XLSX});
    assert.deepEqual(Array.from(rows, row => row['状态']), ['已售', '售后维修', '已售配件', '其他']);
});

test('sold part editor confirms inventory changes and maps zero to a full return', async () => {
    let quantity = 1, response = false;
    const writes = [], confirmations = [];
    class EditForm extends FormData {
        constructor() {
            super();
            for (const [k,v] of Object.entries({id:7,status:'PARTS_SOLD',quantity,row_version:5,unit_freight:'3.34',unit_collected:'79.90'})) this.set(k,v);
        }
    }
    const page = vm.createContext({
        fmtMoney:n=>Number(n).toFixed(2), FormData:EditForm, currentData:[{id:7,part_origin_id:7,service_no:'RAM',status:'PARTS_SOLD',quantity:2,cost_rmb:'***',freight:'6.67',collected_amount:'159.80'}],
        document:{getElementById:()=>({}),querySelectorAll:()=>[]}, isFinanceUnlocked:false, INVENTORY_API_URL:'api_inventory.php',
        sysConfirm:async (message, row, count)=>{ confirmations.push([message,count]); return response; },
        submitInventoryMutation:async (_,opts)=>{writes.push(opts.body);return {json:async()=>({status:'error',message:'test'})};},
        alert(message){assert.equal(message,'test');}
    });
    vm.runInContext(save, page);
    const submit = () => vm.runInContext('saveItem({preventDefault(){}, target:{querySelector(){return null;}}})', page);
    await submit();
    assert.equal(writes.length,0);
    assert.equal(confirmations[0][1],1);
    response = {expense:'2.30'};
    await submit();
    assert.equal(writes[0].get('action'),'save');
    assert.equal(writes[0].get('return_expense'),'2.30');
    quantity=0;
    await submit();
    assert.equal(writes[1].get('action'),'update_status');
    assert.equal(writes[1].get('status'),'PARTS');
    assert.equal(writes[1].get('return_qty'),'2');
    assert.equal(writes[1].get('row_version'),'5');
    quantity=3;
    await submit();
    assert.match(confirmations.at(-1)[0],/扣减 1 件/);
    assert.equal(writes[2].get('quantity'),'3');
});
