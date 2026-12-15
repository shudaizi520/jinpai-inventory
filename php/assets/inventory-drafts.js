// The tab holds a reference only. The server checks account and warehouse access again on restore.
window.inventoryDrafts = (() => {
    const byId = id => document.getElementById(id);
    const owner = document.body.dataset.draftOwner;
    const storageKey = 'inventory-draft:v1:' + owner;
    const resume = byId('resumeDraft');
    // Keep an unresolved conflict available while the user edits something else.
    const slots = () => (sessionStorage.getItem(storageKey) || '').split(',').filter(Boolean);
    const activeSlot = () => slots()[0];
    const batchControls = {
        batch_batch_no:'chk_batch_no', batch_config:'chk_batch_config', batch_remarks:'chk_batch_remarks',
        batch_cost:'chk_batch_cost', batch_freight:'chk_batch_freight', batch_receiver:'chk_batch_receiver',
        batch_collected_amount:'chk_batch_collected_amount',
    };
    let timer, editor, pending = Promise.resolve();
    let restoring = false;

    async function request(op, slot, draft) {
        const body = new FormData();
        body.set('action', 'inventory_draft');
        body.set('op', op);
        body.set('slot', slot);
        if (draft) body.set('draft', JSON.stringify(draft));
        const options = {method:'POST', body, keepalive:true, signal:globalThis.AbortSignal?.timeout?.(12000)};
        let response;
        if (op === 'resume') {
            // Only after sign-in. The previous page's form is no longer valid.
            const ready = await fetch('login.php?unlock=1', {cache:'no-store', redirect:'error', signal:options.signal});
            const form = await ready.json();
            if (!ready.ok || !form.csrf) throw new Error('无法确认登录状态');
            body.set('_csrf_token', form.csrf);
            body.set('draft_owner', owner);
            response = await fetch(INVENTORY_API_URL, {...options, redirect:'error'});
        } else {
            response = await apiFetch(INVENTORY_API_URL, options);
        }
        const result = await response.json();
        if (!response.ok || result.status !== 'success') throw new Error(result.message || '暂时无法访问草稿');
        return result;
    }

    function notice(form, text, warning = false) {
        let label = form.querySelector('.draft-status');
        if (!label) {
            label = document.createElement('p');
            label.setAttribute('role', 'status');
            label.className = 'draft-status';
            form.prepend(label);
        }
        label.textContent = text;
        label.style.color = warning ? '#b42332' : '#52657c';
    }

    function flush() {
        clearTimeout(timer);
        if (!editor?.dirty) return pending;
        const current = editor;
        const snapshot = JSON.parse(JSON.stringify(current.data));
        const revision = current.revision;
        current.dirty = false;
        pending = pending.then(() => request('put', current.slot, snapshot)).then(() => {
            if (editor === current && revision === current.revision) notice(current.form, '草稿已暂存 24 小时，取消编辑将清除草稿。');
        }).catch(() => {
            if (editor !== current || revision !== current.revision) return;
            current.dirty = true;
            notice(current.form, '本次修改未暂存，请检查登录和网络，暂时不要关闭页面。', true);
        });
        return pending;
    }

    async function syncAfterUnlock() {
        // The lock screen replaces the DOM. Keep failed edits in memory until the new login
        // can confirm their write, instead of reloading a stale server copy.
        await pending;
        const current = editor;
        if (!current?.dirty) return true;
        clearTimeout(timer);
        try {
            await request('resume', current.slot, current.data);
            current.dirty = false;
            return true;
        } catch {
            return false;
        }
    }

    function discard() {
        clearTimeout(timer);
        const [slot, ...older] = slots();
        if (older.length) sessionStorage.setItem(storageKey, older.join(','));
        else sessionStorage.removeItem(storageKey);
        editor?.form.querySelector('.draft-status')?.remove();
        editor = null;
        resume.hidden = !older.length;
        if (slot) pending = pending.then(() => request('clear', slot)).catch(() => {});
    }

    function changed(event) {
        const field = event.target;
        const form = field.form;
        const formId = form?.getAttribute('id');
        if (!['itemForm','dispatchForm','batchEditForm'].includes(formId) || inventoryScreenLocked()) return;
        if (field.type === 'hidden' || !field.id || field.disabled) return;
        if (!editor) {
            const mode = formId === 'dispatchForm' ? 'dispatch' : formId === 'batchEditForm' ? 'batch'
                : byId('form_id').value ? 'edit' : 'new';
            const versions = {};
            if (mode === 'edit') versions[byId('form_id').value] = Number(byId('form_row_version').value);
            if (mode === 'dispatch') versions[byId('dispatch_id').value] = Number(byId('dispatch_row_version').value);
            if (mode === 'batch') {
                for (const cb of document.querySelectorAll('.row-checkbox:checked')) versions[cb.value] = rowVersionFor(cb.value);
            }
            const slot = Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
            sessionStorage.setItem(storageKey, [slot, ...slots()].join(','));
            editor = {form, slot, data:{mode, tab:currentTab, query:currentSearchTerm, date:currentDateFilter || '',
                page:currentPage, versions, fields:{}}};
            resume.hidden = true;
        }
        if (editor.form !== form) return;
        // Only capture edits. Never copy hidden prices, credentials or untouched values from inventory.
        const fields = editor.data.fields;
        if (editor.data.mode === 'batch') {
            for (const [id, check] of Object.entries(batchControls)) {
                if (byId(check)?.checked && !byId(check).disabled) fields[id] = byId(id).value;
                else delete fields[id];
            }
        } else {
            fields[field.id] = field.value;
        }
        editor.revision = (editor.revision || 0) + 1;
        editor.dirty = true;
        notice(form, '正在暂存草稿…');
        clearTimeout(timer);
        timer = setTimeout(flush, 350);
    }

    function conflict(data) {
        const box = byId('draftConflict');
        const labels = {service_no:'编号',status:'状态',batch_no:'批次',config_desc:'配置',config:'配置',
            quantity:'数量',qty:'出库数量',remarks:'备注',receiver:'收货人',unit_freight:'运费',freight:'运费',
            unit_collected:'收款',collected_amount:'收款',unit_cost:'成本',cost:'成本'};
        box.querySelector('pre').textContent = Object.entries(data.fields).map(([field, value]) =>
            (labels[field.replace(/^(form|dispatch|batch)_/, '')] || field) + '　' + (value || '（留空）')).join('\n');
        box.showModal();
    }

    async function restore(verified = false) {
        const slot = activeSlot();
        if (!slot || restoring || inventoryScreenLocked() || editor) return false;
        restoring = true;
        resume.disabled = true;
        try {
            const result = await request('get', slot);
            if (inventoryScreenLocked() || activeSlot() !== slot) return true;
            if (result.needs_unlock) {
                resume.hidden = false;
                if (!inventoryListReady) await switchTab(currentTab);
                if (!verified && !inventoryScreenLocked()) {
                    verifyLock(() => restore(true));
                    byId('draftVerifyNote').hidden = false;
                }
                return true;
            }
            const data = result.draft;
            if (!data) {
                discard();
                alert('草稿已过期或不存在。');
                return false;
            }
            const {tab, mode, versions, fields} = data;
            const ids = Object.keys(versions);
            if (!byId('tab_' + tab)) throw new Error('仓库不可用');
            await switchTab(tab, data, verified);
            if (inventoryScreenLocked() || activeSlot() !== slot) return true;
            if (!inventoryListReady || currentTab !== tab) throw new Error('列表未加载');
            resume.hidden = false;
            // Never adopt a newer version or a partial selection when reopening a saved editor.
            if (ids.some(id => rowVersionFor(id) !== versions[id])) {
                conflict(data);
                return true;
            }
            if (mode === 'new') openModal();
            if (mode === 'edit') editItemById(ids[0]);
            if (mode === 'dispatch') openDispatchModalById(ids[0]);
            if (mode === 'batch') {
                for (const cb of document.querySelectorAll('.row-checkbox')) cb.checked = ids.includes(cb.value);
                checkSelection();
                openBatchEditModal();
            }
            const form = byId(mode === 'batch' ? 'batchEditForm' : mode === 'dispatch' ? 'dispatchForm' : 'itemForm');
            for (const [id, value] of Object.entries(fields)) {
                const field = byId(id);
                if (!field || field.form !== form) continue;
                if (mode === 'batch') {
                    const check = byId(batchControls[id]);
                    if (!check || check.disabled) continue;
                    check.checked = true;
                    field.disabled = false;
                }
                if (!field.disabled) field.value = value;
            }
            if (form.getAttribute('id') === 'itemForm') toggleModalFields();
            editor = {slot, data, form, dirty:false};
            resume.hidden = true;
            notice(form, '已恢复上次编辑，请核对后保存。取消编辑将清除草稿。');
            return true;
        } catch {
            if (inventoryScreenLocked()) return true;
            resume.hidden = false;
            alert('暂时无法恢复草稿，请核对权限或网络后点击「恢复草稿」。');
            return false;
        } finally {
            restoring = false;
            resume.disabled = false;
        }
    }
    for (const name of ['input','change']) document.addEventListener(name, changed);
    document.addEventListener('visibilitychange', () => { if (document.hidden) flush(); });
    window.addEventListener('online', () => {
        if (!inventoryScreenLocked()) return flush();
    });
    window.addEventListener('pagehide', flush);
    resume.onclick = () => restore();
    byId('draftDiscard').onclick = () => { discard(); byId('draftConflict').close(); };
    return {restore, flush, syncAfterUnlock, close(form) { if (editor?.form.getAttribute('id') === form) discard(); }};
})();
