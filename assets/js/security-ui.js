(() => {
    const access = window.appPermissions || {};
    const user = window.appUser || {};
    const modules = {
        clients: ['clients.php', 'client-form.php'], items: ['items.php', 'item-form.php'],
        employees: ['employees.php', 'employee-form.php'], task_orders: ['task-orders.php', 'task-order-form.php', 'task-order-view.php'], requisitions: ['requisitions.php', 'requisition-form.php', 'requisition-view.php'], materials_details: ['materials-details.php', 'material-detail-form.php', 'material-details-view.php'],
        bills: ['bills.php', 'bill-form.php', 'bill-view.php', 'bill-edit.php'], payments: ['payment-history.php', 'money-receipt.php', 'deleted-money-receipts.php'],
    };
    for (const [module, links] of Object.entries(modules)) {
        if (access[module]?.view) continue;
        document.querySelectorAll('.side-nav a').forEach(link => {
            if (links.some(page => link.getAttribute('href')?.split('?')[0] === page)) link.remove();
        });
    }
    const module = window.appModule || '';
    const permissions = access[module] || {};
    if (module !== 'dashboard' && !permissions.add) document.querySelectorAll('a[href$="-form.php"],a[href="bill-form.php"],#openAddPayment').forEach(el => el.remove());
    const topbarUser = document.querySelector('.topbar-user');
    if (!topbarUser) return;
    topbarUser.classList.add('account-menu');
    topbarUser.replaceChildren();
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'account-trigger';
    trigger.setAttribute('aria-haspopup', 'menu');
    trigger.setAttribute('aria-expanded', 'false');
    trigger.setAttribute('aria-label', `Account menu for ${user.username || 'User'}`);
    const initial = document.createElement('span'); initial.className = 'account-avatar'; initial.textContent = (user.username || 'U').trim().charAt(0).toUpperCase();
    const identity = document.createElement('span'); identity.className = 'account-identity';
    const name = document.createElement('strong'); name.textContent = user.username || 'User';
    const role = document.createElement('small'); role.textContent = Number(user.is_admin) === 1 ? 'Administrator' : 'Workspace user';
    identity.append(name, role);
    const caret = document.createElement('span'); caret.className = 'account-caret'; caret.setAttribute('aria-hidden', 'true'); caret.textContent = '▾';
    trigger.append(initial, identity, caret);
    const menu = document.createElement('div'); menu.className = 'account-dropdown'; menu.setAttribute('role', 'menu'); menu.hidden = true;
    if (Number(user.is_admin) === 1) {
        const admin = document.createElement('a'); admin.href = 'users.php'; admin.setAttribute('role', 'menuitem'); admin.textContent = 'User Control'; menu.append(admin);
    }
    const logout = document.createElement('a'); logout.href = 'logout.php'; logout.setAttribute('role', 'menuitem'); logout.textContent = 'Sign out'; menu.append(logout);
    trigger.addEventListener('click', () => { menu.hidden = !menu.hidden; trigger.setAttribute('aria-expanded', String(!menu.hidden)); if (!menu.hidden) menu.querySelector('a')?.focus(); });
    document.addEventListener('click', event => { if (!topbarUser.contains(event.target)) { menu.hidden = true; trigger.setAttribute('aria-expanded', 'false'); } });
    topbarUser.addEventListener('keydown', event => { if (event.key === 'Escape') { menu.hidden = true; trigger.setAttribute('aria-expanded', 'false'); trigger.focus(); } });
    topbarUser.append(trigger, menu);
})();
