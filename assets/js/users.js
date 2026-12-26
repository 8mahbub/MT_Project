(() => {
    const $ = selector => document.querySelector(selector);
    let users = [];
    let modules = {};
    let selected = null;
    let access = {};

    async function api(action, body = null, query = '') {
        const response = await fetch(`index.php?action=${action}${query}`, body ? { method: 'POST', body } : {});
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error(data.message || 'Request failed.');
        return data;
    }

    function setFeedback(message, target = '#feedback') { $(target).textContent = message; }

    function renderUsers() {
        const list = $('#userList');
        list.replaceChildren();
        users.forEach(user => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = Number(selected?.id) === Number(user.id) ? 'active' : '';
            const name = document.createElement('strong'); name.textContent = user.username;
            const state = document.createElement('span'); state.className = 'user-state';
            state.textContent = Number(user.is_admin) ? 'Administrator' : Number(user.is_active) ? 'Active' : 'Suspended';
            button.append(name, state);
            button.addEventListener('click', () => { selected = user; renderUsers(); renderPermissions(); renderDataOwners(); loadDataAccess(); });
            list.append(button);
        });
    }

    function renderPermissions() {
        const grid = $('#permissionGrid');
        const save = $('#permissionForm button[type="submit"]');
        const remove = $('#deleteUser');
        const toggle = $('#toggleUser');
        if (!selected) {
            $('#permissionTitle').textContent = 'Select a user'; grid.replaceChildren();
            save.hidden = remove.hidden = toggle.hidden = true; return;
        }
        $('#permissionTitle').textContent = `Permissions: ${selected.username}`;
        save.hidden = Boolean(Number(selected.is_admin));
        remove.hidden = toggle.hidden = Boolean(Number(selected.is_admin));
        toggle.textContent = Number(selected.is_active) ? 'Suspend access' : 'Restore access';
        grid.replaceChildren();
        const table = document.createElement('table'); table.className = 'permission-table';
        table.innerHTML = '<thead><tr><th>Module</th><th>View</th><th>Add</th><th>Edit</th><th>Delete</th></tr></thead>';
        const tbody = document.createElement('tbody');
        Object.entries(modules).forEach(([key, label]) => {
            const row = document.createElement('tr'); const title = document.createElement('td'); title.textContent = label; row.append(title);
            ['view', 'add', 'edit', 'delete'].forEach(action => {
                const cell = document.createElement('td'); const input = document.createElement('input');
                input.type = 'checkbox'; input.dataset.module = key; input.dataset.action = action;
                input.checked = Boolean(Number(selected.is_admin)) || Boolean(Number(selected.permissions?.[key]?.[`can_${action}`] || 0));
                input.disabled = Boolean(Number(selected.is_admin)); cell.append(input); row.append(cell);
            });
            tbody.append(row);
        });
        table.append(tbody); grid.append(table);
        grid.querySelectorAll('tr').forEach(row => {
            const view = row.querySelector('[data-action="view"]');
            row.querySelectorAll('input:not([data-action="view"])').forEach(input => { input.disabled = !view.checked || Boolean(Number(selected.is_admin)); });
        });
    }

    function renderDataOwners() {
        const select = $('#dataOwner'); const previous = select.value; select.replaceChildren();
        const placeholder = document.createElement('option'); placeholder.value = ''; placeholder.textContent = 'Select a data owner'; select.append(placeholder);
        users.filter(user => Number(user.is_active) === 1 && Number(user.id) !== Number(selected?.id)).forEach(user => {
            const option = document.createElement('option'); option.value = user.id;
            option.textContent = Number(user.is_admin) ? `${user.username} (all company data)` : user.username;
            select.append(option);
        });
        if ([...select.options].some(option => option.value === previous)) select.value = previous;
        const disabled = !selected || Number(selected.is_admin) === 1;
        select.disabled = disabled; $('#saveDataAccess').disabled = disabled || !select.value;
        $('#accessTargetNote').textContent = disabled ? 'Choose a non-admin user above to configure access.' : `Configure which ${select.value ? users.find(user => Number(user.id) === Number(select.value))?.username : 'user'} records ${selected.username} can access.`;
    }

    function renderDataAccess() {
        const host = $('#dataAccessGrid'); host.replaceChildren();
        if (!selected || Number(selected.is_admin) || !$('#dataOwner').value) {
            const empty = document.createElement('div'); empty.className = 'access-empty'; empty.textContent = 'Select a non-admin user and a different data owner to set access.'; host.append(empty); return;
        }
        const table = document.createElement('table'); table.className = 'access-table';
        table.innerHTML = '<thead><tr><th>Data module</th><th>View</th><th>Edit</th><th>Delete</th></tr></thead>';
        const tbody = document.createElement('tbody');
        Object.entries(modules).forEach(([key, label]) => {
            const row = document.createElement('tr'); const moduleCell = document.createElement('td');
            const title = document.createElement('strong'); title.textContent = label;
            const hint = document.createElement('small'); hint.textContent = `All ${label.toLowerCase()} records owned by the selected user`;
            moduleCell.append(title, hint); row.append(moduleCell);
            ['view', 'edit', 'delete'].forEach(capability => {
                const cell = document.createElement('td'); const checkbox = document.createElement('input');
                checkbox.type = 'checkbox'; checkbox.dataset.module = key; checkbox.dataset.capability = capability;
                checkbox.checked = Boolean(Number(access[key]?.[`can_${capability}`] || 0));
                if (capability !== 'view') checkbox.disabled = !Boolean(Number(access[key]?.can_view || 0));
                cell.append(checkbox); row.append(cell);
            });
            tbody.append(row);
        });
        table.append(tbody); host.append(table);
    }

    async function loadDataAccess() {
        const ownerId = $('#dataOwner').value;
        if (!selected || Number(selected.is_admin) || !ownerId) { access = {}; renderDataAccess(); return; }
        $('#dataAccessGrid').innerHTML = '<div class="access-empty">Loading access settings…</div>';
        $('#saveDataAccess').disabled = true;
        try {
            const result = await api('list_user_data_access', null, `&user_id=${encodeURIComponent(selected.id)}&owner_id=${encodeURIComponent(ownerId)}`);
            access = result.access || {}; renderDataAccess(); $('#saveDataAccess').disabled = false;
        } catch (error) {
            access = {}; $('#dataAccessGrid').innerHTML = '';
            const message = document.createElement('div'); message.className = 'access-empty'; message.textContent = error.message; $('#dataAccessGrid').append(message);
            setFeedback(error.message, '#dataAccessFeedback');
        }
    }

    async function load() {
        try {
            const result = await api('list_users'); users = result.users; modules = result.modules;
            selected = users.find(user => Number(user.is_admin) === 0) || users[0] || null;
            renderUsers(); renderPermissions(); renderDataOwners(); await loadDataAccess();
        } catch (error) { setFeedback(error.message); }
    }

    $('#createUser').addEventListener('submit', async event => {
        event.preventDefault(); const form = new FormData(event.currentTarget);
        try { await api('save_user', form); event.currentTarget.reset(); await load(); setFeedback('User created.'); }
        catch (error) { setFeedback(error.message); }
    });

    $('#permissionForm').addEventListener('submit', async event => {
        event.preventDefault(); if (!selected || Number(selected.is_admin)) return;
        const permissions = {}; Object.keys(modules).forEach(module => { permissions[module] = {}; });
        document.querySelectorAll('#permissionGrid input').forEach(input => { permissions[input.dataset.module][input.dataset.action] = input.checked ? 1 : 0; });
        const form = new FormData(); form.set('user_id', selected.id); form.set('permissions', JSON.stringify(permissions));
        try { await api('save_user_permissions', form); const selectedId = selected.id; await load(); selected = users.find(user => Number(user.id) === Number(selectedId)) || selected; renderUsers(); renderPermissions(); renderDataOwners(); await loadDataAccess(); setFeedback('Permissions saved.'); }
        catch (error) { setFeedback(error.message); }
    });

    $('#permissionGrid').addEventListener('change', event => {
        const input = event.target; if (input.type !== 'checkbox') return;
        const row = input.closest('tr'); const view = row?.querySelector('[data-action="view"]'); if (!view) return;
        if (input.dataset.action === 'view' && !view.checked) row.querySelectorAll('input:not([data-action="view"])').forEach(box => { box.checked = false; });
        row.querySelectorAll('input:not([data-action="view"])').forEach(box => { box.disabled = !view.checked || Boolean(Number(selected?.is_admin)); });
    });

    $('#dataAccessGrid').addEventListener('change', event => {
        const input = event.target; if (input.type !== 'checkbox') return;
        const row = input.closest('tr'); const view = row?.querySelector('[data-capability="view"]'); if (!view) return;
        if (input.dataset.capability === 'view' && !view.checked) row.querySelectorAll('[data-capability="edit"],[data-capability="delete"]').forEach(box => { box.checked = false; });
        row.querySelectorAll('[data-capability="edit"],[data-capability="delete"]').forEach(box => { box.disabled = !view.checked; });
    });

    $('#dataOwner').addEventListener('change', () => { renderDataOwners(); loadDataAccess(); });
    $('#saveDataAccess').addEventListener('click', async () => {
        if (!selected || !$('#dataOwner').value) return;
        const permissions = {}; Object.keys(modules).forEach(module => { permissions[module] = {}; });
        document.querySelectorAll('#dataAccessGrid input').forEach(input => { permissions[input.dataset.module][input.dataset.capability] = input.checked ? 1 : 0; });
        const form = new FormData(); form.set('user_id', selected.id); form.set('owner_id', $('#dataOwner').value); form.set('permissions', JSON.stringify(permissions));
        const button = $('#saveDataAccess'); button.disabled = true;
        try { await api('save_user_data_access', form); await loadDataAccess(); setFeedback('Data access permissions saved.', '#dataAccessFeedback'); }
        catch (error) { setFeedback(error.message, '#dataAccessFeedback'); }
        finally { button.disabled = false; }
    });

    $('#deleteUser').addEventListener('click', async () => {
        if (!selected || !confirm(`Delete user ${selected.username}?`)) return;
        const form = new FormData(); form.set('id', selected.id);
        try { await api('delete_user', form); selected = null; await load(); setFeedback('User deleted.'); }
        catch (error) { setFeedback(error.message); }
    });

    $('#toggleUser').addEventListener('click', async () => {
        if (!selected) return; const form = new FormData(); form.set('id', selected.id); form.set('is_active', Number(selected.is_active) ? '0' : '1');
        try { const id = selected.id; await api('set_user_active', form); await load(); selected = users.find(user => Number(user.id) === Number(id)) || selected; renderUsers(); renderPermissions(); renderDataOwners(); await loadDataAccess(); setFeedback('User access updated.'); }
        catch (error) { setFeedback(error.message); }
    });

    load();
})();
