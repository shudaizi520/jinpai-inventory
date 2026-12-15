const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../php/index.php'), 'utf8');
const start = source.indexOf('function renderTabLockScreen(');
const lockScreen = source.slice(start, source.indexOf("window.addEventListener('storage'", start));

function screen(respond) {
    const input = {value:'test input', focus() {}};
    const button = {disabled:false}, note = {}, form = {isConnected:true};
    const elements = {unlock_pwd:input,unlock_submit:button,unlock_note:note,unlock_form:form,unlock_login:{}};
    const navigation = [], removed = [], requests = [];
    const context = {
        document: {body:{},getElementById: id => elements[id]},
        window: {location: {replace: url => navigation.push(url), reload: () => navigation.push('reload')}},
        sessionStorage: {removeItem: key => removed.push(key)},
        localStorage: {removeItem: key => removed.push(key)},
        lockRequest:null, unlockAccount:{id:7,username:'example'},
        FormData, alert: text => note.textContent=text,
        fetch: async (url, options) => {
            requests.push([url,options]);
            return options.method==='POST' ? respond(options) : Response.json({csrf:'test form value'});
        },
        apiFetch: respond, relockFinance: respond,
    };
    vm.runInNewContext(lockScreen, context);
    return {window:context.window, unlock:context.window.unlockTab, lock:context.lockIdleTab, navigation, removed, note, input, button, form, requests};
}

for (const status of [401,403]) {
    test('expired before lock ('+status+') still offers an inline password form', async () => {
        const page = screen(async () => new Response('', {status}));
        await page.lock();
        assert.ok(!page.form.hidden);
        assert.deepEqual(page.navigation,[]);
    });
}

test('unlock obtains a fresh login form and submits the password just once for the original account', async () => {
    const page = screen(async () => Response.json({status:'success'}));
    await Promise.all([page.unlock(),page.unlock()]);
    assert.equal(page.requests.length,2);
    const [[url,prepare],[target,post]] = page.requests;
    assert.equal(url,'login.php?unlock=1');
    assert.equal(target,url);
    assert.equal(prepare.cache,'no-store');
    assert.equal(post.method,'POST');
    assert.equal(post.body.get('username'),'example');
    assert.equal(post.body.get('user_id'),'7');
    assert.equal(post.body.get('password'),'test input');
    assert.equal(post.body.get('_csrf_token'),'test form value');
    assert.equal(page.input.value,'');
    assert.deepEqual(page.navigation,['index.php']);
    assert.deepEqual(page.removed,[]);
});

for (const status of [401,403,409,429]) {
    test('sign-in error '+status+' stays on the lock screen without losing the draft', async () => {
        const page = screen(async () => Response.json({status:'error',message:'请重试'}, {status}));
        await page.unlock();
        assert.deepEqual(page.navigation,[]);
        assert.deepEqual(page.removed,[]);
        assert.equal(page.input.value,'');
        assert.equal(page.button.disabled,false);
        assert.equal(page.note.textContent,'请重试');
    });
}

test('an interrupted unlock leaves the page locked and ready to retry', async () => {
    const page = screen(async () => { throw Error('offline'); });
    await page.unlock();
    assert.deepEqual(page.navigation,[]);
    assert.deepEqual(page.removed,[]);
    assert.equal(page.input.value,'');
    assert.equal(page.button.disabled,false);
    assert.ok(page.note.textContent);
});

test('a pending offline edit blocks navigation until the latest draft is stored', async () => {
    const page = screen(async () => Response.json({status:'success'}));
    page.window.inventoryDrafts = {syncAfterUnlock:async () => false};
    await page.unlock();
    assert.deepEqual(page.navigation,[]);
    assert.deepEqual(page.removed,[]);
    assert.match(page.note.textContent,/未.*暂存/);
    assert.equal(page.button.disabled,false);
});
