(() => {
    if (window.__mtReminderWidgetLoaded) return;
    window.__mtReminderWidgetLoaded = true;

    const script = document.currentScript;
    const base = script ? new URL('.', script.src) : new URL('.', location.href);
    const css = document.createElement('link');
    css.rel = 'stylesheet'; css.href = new URL('../css/reminders.css?v=20261227-resizable-panel', base).href; document.head.append(css);
    const $ = (selector, root = document) => root.querySelector(selector);
    let reminders = [], upcomingReminders = [], reminderHistory = [], notifications = [], unreadCount = 0, detailDialog, todoView = 'active', todoPipWindow = null, todoPipList = null, todoPipUpcomingList = null, todoPipMessage = null, todoPipView = 'active';

    async function api(action, values = null) {
        let response;
        if (values) {
            const form = new FormData(); form.set('action', action);
            Object.entries(values).forEach(([key, value]) => form.set(key, value ?? ''));
            response = await fetch('index.php', { method: 'POST', body: form, cache: 'no-store' });
        } else response = await fetch(`index.php?action=${encodeURIComponent(action)}`, { cache: 'no-store' });
        if (!(response.headers.get('content-type') || '').includes('application/json')) throw new Error('Your sign-in session may have expired. Sign in again.');
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error(data.message || 'Could not complete this request.');
        return data;
    }
    function safeText(tag, className, value) {
        const element = document.createElement(tag); if (className) element.className = className;
        element.textContent = value ?? ''; return element;
    }
    function dateLabel(value) {
        if (!value) return '-';
        const date = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? value : date.toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }
    function localInputValue(value) {
        const date = value ? new Date(String(value).replace(' ', 'T')) : new Date(Date.now() + 60 * 60 * 1000);
        const adjusted = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
        return adjusted.toISOString().slice(0, 16);
    }
    function showMessage(message, error = false) {
        const node = $('#reminderMessage'); if (!node) return;
        node.textContent = message; node.classList.toggle('is-error', error); node.hidden = !message;
        if (message) setTimeout(() => { if (node.textContent === message) node.hidden = true; }, 4500);
    }
    function buildUi() {
        const topbar = $('.topbar');
        if (topbar) {
            const actions = document.createElement('div'); actions.className = 'reminder-topbar-actions';
            const bell = document.createElement('button'); bell.type = 'button'; bell.className = 'reminder-bell'; bell.setAttribute('aria-label', 'Notifications'); bell.setAttribute('aria-expanded', 'false');
            bell.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg><span class="reminder-unread-badge" hidden></span>';
            const panel = document.createElement('section'); panel.className = 'reminder-notification-panel'; panel.hidden = true; panel.setAttribute('aria-label', 'Notifications');
            const heading = document.createElement('div'); heading.className = 'reminder-panel-heading'; heading.append(safeText('strong', '', 'Notifications'));
            const permission = document.createElement('button'); permission.type = 'button'; permission.className = 'reminder-permission-button'; permission.textContent = 'Enable browser alerts';
            permission.hidden = !('Notification' in window) || Notification.permission !== 'default';
            permission.addEventListener('click', async () => { await Notification.requestPermission(); permission.hidden = Notification.permission !== 'default'; });
            heading.append(permission);
            const list = document.createElement('div'); list.className = 'reminder-notification-list'; list.id = 'reminderNotifications';
            panel.append(heading, list); actions.append(bell, panel);
            const account = topbar.querySelector('.topbar-user, .admin-topbar-user');
            if (account) topbar.insertBefore(actions, account); else topbar.append(actions);
            bell.addEventListener('click', () => { panel.hidden = !panel.hidden; bell.setAttribute('aria-expanded', String(!panel.hidden)); });
            document.addEventListener('click', event => { if (!actions.contains(event.target)) { panel.hidden = true; bell.setAttribute('aria-expanded', 'false'); } });
        }

        const launcher = document.createElement('button'); launcher.type = 'button'; launcher.className = 'todo-launcher'; launcher.setAttribute('aria-expanded', 'false'); launcher.innerHTML = '<span class="todo-launcher-icon" aria-hidden="true">✓</span><span>To‑Do</span><span class="todo-count" hidden></span>';
        const launcherWrap = document.createElement('div'); launcherWrap.className = 'todo-launcher-wrap';
        const hideLauncher = document.createElement('button'); hideLauncher.type = 'button'; hideLauncher.className = 'todo-hide-launcher'; hideLauncher.setAttribute('aria-label', 'Move To-Do button to the side'); hideLauncher.title = 'Move To-Do button to the side'; hideLauncher.textContent = '−';
        const restoreLauncher = document.createElement('button'); restoreLauncher.type = 'button'; restoreLauncher.className = 'todo-restore-launcher'; restoreLauncher.setAttribute('aria-label', 'Show To-Do button'); restoreLauncher.textContent = 'To-Do';
        launcherWrap.append(launcher, hideLauncher, restoreLauncher);
        const panel = document.createElement('section'); panel.className = 'todo-panel'; panel.hidden = true; panel.setAttribute('aria-label', 'To-Do list');
        const header = document.createElement('header'); header.className = 'todo-panel-header';
        const title = document.createElement('div'); title.append(safeText('strong', '', 'My To-Do List'), safeText('small', '', 'Tasks and reminders'));
        const headerActions = document.createElement('div'); headerActions.className = 'todo-header-actions';
        const minimize = document.createElement('button'); minimize.type = 'button'; minimize.className = 'todo-minimize'; minimize.textContent = '−'; minimize.title = 'Minimize To-Do'; minimize.setAttribute('aria-label', 'Minimize To-Do'); minimize.setAttribute('aria-expanded', 'true');
        const close = document.createElement('button'); close.type = 'button'; close.className = 'todo-close'; close.setAttribute('aria-label', 'Close To-Do panel'); close.textContent = '×'; headerActions.append(minimize, close); header.append(title, headerActions);
        const form = document.createElement('form'); form.className = 'todo-form'; form.id = 'reminderForm';
        const taskTitle = document.createElement('input'); taskTitle.name = 'title'; taskTitle.maxLength = 190; taskTitle.placeholder = 'What do you need to do?'; taskTitle.required = true;
        const formActions = document.createElement('div'); formActions.className = 'todo-form-actions';
        const save = document.createElement('button'); save.type = 'submit'; save.className = 'todo-save'; save.textContent = 'Add task'; formActions.append(save);
        form.append(taskTitle, formActions);
        const message = document.createElement('p'); message.id = 'reminderMessage'; message.className = 'reminder-message'; message.hidden = true;
        const tabs = document.createElement('div'); tabs.className = 'todo-tabs';
        [['active', 'To-Do'], ['upcoming', 'Upcoming'], ['history', 'History']].forEach(([view, label]) => { const tab = document.createElement('button'); tab.type = 'button'; tab.dataset.todoView = view; tab.textContent = label; tab.addEventListener('click', () => setTodoView(view)); tabs.append(tab); });
        const list = document.createElement('div'); list.className = 'todo-list'; list.id = 'todoList';
        const upcomingList = document.createElement('div'); upcomingList.className = 'todo-list'; upcomingList.id = 'todoUpcomingList'; upcomingList.hidden = true;
        const historyList = document.createElement('div'); historyList.className = 'todo-list'; historyList.id = 'todoHistoryList'; historyList.hidden = true;
        panel.append(header, form, message, tabs, list, upcomingList, historyList); const todoDock = document.createElement('section'); todoDock.className = 'todo-sidebar-dock'; todoDock.setAttribute('aria-label', 'To-Do workspace'); todoDock.append(launcherWrap); document.body.append(panel); const sidebar = document.querySelector('.sidebar'), sideNav = sidebar?.querySelector('.side-nav'); if (sideNav) sideNav.insertAdjacentElement('afterend', todoDock); else document.body.append(todoDock);
        launcher.addEventListener('click', () => { if (launcherWrap.dataset.dragged === 'true') { launcherWrap.dataset.dragged = 'false'; return; } panel.hidden = !panel.hidden; if (!panel.hidden) { setMinimized(false); panel.style.left = ''; panel.style.top = ''; panel.style.right = ''; panel.style.bottom = ''; panel.style.transform = ''; } launcher.setAttribute('aria-expanded', String(!panel.hidden)); if (!panel.hidden) taskTitle.focus(); });
        hideLauncher.addEventListener('click', () => { launcherWrap.classList.add('is-minimized'); panel.hidden = true; launcher.setAttribute('aria-expanded', 'false'); });
        restoreLauncher.addEventListener('click', () => launcherWrap.classList.remove('is-minimized'));
        function setMinimized(value) { panel.classList.toggle('is-collapsed', value); minimize.textContent = value ? '+' : '−'; minimize.title = value ? 'Expand To-Do' : 'Minimize To-Do'; minimize.setAttribute('aria-label', minimize.title); minimize.setAttribute('aria-expanded', String(!value)); }
        minimize.addEventListener('click', () => setMinimized(!panel.classList.contains('is-collapsed')));
        close.addEventListener('click', () => { panel.hidden = true; setMinimized(false); launcher.setAttribute('aria-expanded', 'false'); launcher.focus(); });
        makeDraggable(panel, header);
        makeResizable(panel);
        form.addEventListener('submit', saveReminder);
        makeLauncherDraggable(launcherWrap, launcher);
        detailDialog = document.createElement('dialog'); detailDialog.className = 'reminder-detail-dialog'; document.body.append(detailDialog);
        restoreLauncherPosition(launcherWrap);
    }
    function makeLauncherDraggable(wrap, handle) {
        let drag = null;
        handle.addEventListener('pointerdown', event => {
            if (!window.matchMedia('(max-width: 700px)').matches || event.button > 0) return;
            const rect = wrap.getBoundingClientRect();
            drag = { x: event.clientX, y: event.clientY, left: rect.left, top: rect.top, moved: false };
            handle.setPointerCapture(event.pointerId);
        });
        handle.addEventListener('pointermove', event => {
            if (!drag) return;
            const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
            if (!drag.moved && Math.hypot(dx, dy) < 6) return;
            drag.moved = true;
            wrap.style.left = `${Math.max(8, Math.min(window.innerWidth - wrap.offsetWidth - 8, drag.left + dx))}px`;
            wrap.style.top = `${Math.max(8, Math.min(window.innerHeight - wrap.offsetHeight - 72, drag.top + dy))}px`;
            wrap.style.right = 'auto'; wrap.style.bottom = 'auto'; wrap.style.transform = 'none';
        });
        const stop = () => {
            if (!drag) return;
            if (drag.moved) {
                wrap.dataset.dragged = 'true';
                localStorage.setItem('mtTodoLauncherPosition', JSON.stringify({ left: wrap.style.left, top: wrap.style.top }));
                setTimeout(() => { wrap.dataset.dragged = 'false'; }, 0);
            }
            drag = null;
        };
        handle.addEventListener('pointerup', stop); handle.addEventListener('pointercancel', stop);
        window.addEventListener('resize', () => {
            if (!window.matchMedia('(max-width: 700px)').matches) { wrap.style.left = ''; wrap.style.top = ''; wrap.style.right = ''; wrap.style.bottom = ''; wrap.style.transform = ''; return; }
            if (!wrap.style.left || !wrap.style.top) return;
            const rect = wrap.getBoundingClientRect();
            wrap.style.left = `${Math.max(8, Math.min(window.innerWidth - wrap.offsetWidth - 8, rect.left))}px`;
            wrap.style.top = `${Math.max(8, Math.min(window.innerHeight - wrap.offsetHeight - 72, rect.top))}px`;
        });
    }
    function restoreLauncherPosition(wrap) {
        if (!window.matchMedia('(max-width: 700px)').matches) return;
        try {
            const saved = JSON.parse(localStorage.getItem('mtTodoLauncherPosition') || 'null');
            if (saved?.left && saved?.top) { wrap.style.left = saved.left; wrap.style.top = saved.top; wrap.style.right = 'auto'; wrap.style.bottom = 'auto'; wrap.style.transform = 'none'; }
        } catch {}
    }
    function makeDraggable(panel, handle) {
        let drag = null;
        handle.addEventListener('pointerdown', event => {
            if (event.target.closest('button') || event.button !== 0) return;
            const rect = panel.getBoundingClientRect(); drag = { x: event.clientX, y: event.clientY, left: rect.left, top: rect.top };
            panel.style.left = `${rect.left}px`; panel.style.top = `${rect.top}px`; panel.style.right = 'auto'; panel.style.bottom = 'auto'; panel.style.transform = 'none';
            handle.setPointerCapture(event.pointerId); panel.classList.add('is-dragging');
        });
        handle.addEventListener('pointermove', event => {
            if (!drag) return;
            const left = Math.max(8, Math.min(window.innerWidth - panel.offsetWidth - 8, drag.left + event.clientX - drag.x));
            const top = Math.max(8, Math.min(window.innerHeight - 60, drag.top + event.clientY - drag.y));
            panel.style.left = `${left}px`; panel.style.top = `${top}px`;
        });
        const stop = () => { if (!drag) return; drag = null; panel.classList.remove('is-dragging');  };
        handle.addEventListener('pointerup', stop); handle.addEventListener('pointercancel', stop);
        window.addEventListener('resize', () => { if (panel.hidden || !panel.style.left) return; const rect = panel.getBoundingClientRect(); panel.style.left = `${Math.max(8, Math.min(window.innerWidth - panel.offsetWidth - 8, rect.left))}px`; panel.style.top = `${Math.max(8, Math.min(window.innerHeight - 60, rect.top))}px`; });
    }
    function makeResizable(panel) {
        const directions = ['n', 's', 'e', 'w', 'ne', 'nw', 'se', 'sw'];
        directions.forEach(direction => {
            const handle = document.createElement('span');
            handle.className = 'todo-resize-handle todo-resize-' + direction;
            handle.setAttribute('aria-hidden', 'true');
            panel.append(handle);
            let drag = null;
            handle.addEventListener('pointerdown', event => {
                if (event.button !== 0) return;
                event.preventDefault(); event.stopPropagation();
                const rect = panel.getBoundingClientRect();
                drag = { x: event.clientX, y: event.clientY, left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom };
                panel.style.transform = 'none'; panel.style.right = 'auto'; panel.style.bottom = 'auto';
                panel.style.left = rect.left + 'px'; panel.style.top = rect.top + 'px';
                panel.style.width = rect.width + 'px'; panel.style.height = rect.height + 'px';
                handle.setPointerCapture(event.pointerId);
                panel.classList.add('is-resizing');
            });
            handle.addEventListener('pointermove', event => {
                if (!drag) return;
                const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
                const minWidth = Math.min(320, window.innerWidth - 16), minHeight = Math.min(220, window.innerHeight - 16);
                let left = drag.left, right = drag.right, top = drag.top, bottom = drag.bottom;
                if (direction.includes('w')) left = Math.max(8, Math.min(right - minWidth, drag.left + dx));
                if (direction.includes('e')) right = Math.min(window.innerWidth - 8, Math.max(left + minWidth, drag.right + dx));
                if (direction.includes('n')) top = Math.max(8, Math.min(bottom - minHeight, drag.top + dy));
                if (direction.includes('s')) bottom = Math.min(window.innerHeight - 8, Math.max(top + minHeight, drag.bottom + dy));
                panel.style.left = left + 'px'; panel.style.top = top + 'px';
                panel.style.width = (right - left) + 'px'; panel.style.height = (bottom - top) + 'px';
            });
            const stop = () => { drag = null; panel.classList.remove('is-resizing'); };
            handle.addEventListener('pointerup', stop); handle.addEventListener('pointercancel', stop);
            handle.addEventListener('lostpointercapture', stop);
        });
    }
    function restorePosition(panel) {
        try { const saved = JSON.parse(localStorage.getItem('mtTodoPosition') || 'null'); if (saved?.left && saved?.top) { panel.style.left = saved.left; panel.style.top = saved.top; panel.style.right = 'auto'; panel.style.bottom = 'auto'; } } catch {}
    }
    function resetForm() { $('#reminderForm').reset(); showMessage(''); }
    async function saveReminder(event) {
        event.preventDefault(); const form = event.currentTarget; const title = form.elements.title.value.trim();
        try { await api('save_reminder', { title, due_at: '', repeat_rule: 'once', is_important: 0 }); resetForm(); await refresh(); showMessage('Task added to your To-Do list.'); form.elements.title.focus(); }
        catch (error) { showMessage(error.message, true); }
    }
    function openTaskDetail(item, isNotification = false) {
        detailDialog.replaceChildren();
        const head = document.createElement('div'); head.className = 'reminder-detail-head';
        head.append(safeText('span', 'reminder-detail-kicker', isNotification ? 'REMINDER' : 'TO-DO'), safeText('h2', '', isNotification ? item.title : 'Task details'));
        const close = document.createElement('button'); close.type = 'button'; close.className = 'reminder-detail-close'; close.textContent = '×'; close.setAttribute('aria-label', 'Close details'); close.addEventListener('click', () => detailDialog.close()); head.append(close);
        if (!isNotification && item.id) {
            const noteLabel = document.createElement('label'); noteLabel.className = 'todo-completion-label'; noteLabel.append(safeText('span', '', 'Completion comment (optional)'));
            const completionNote = document.createElement('textarea'); completionNote.rows = 3; completionNote.maxLength = 4000; completionNote.placeholder = 'What did you complete or note?'; noteLabel.append(completionNote);
            const actions = document.createElement('div'); actions.className = 'reminder-detail-actions';
            const complete = document.createElement('button'); complete.type = 'button'; complete.className = 'todo-save'; complete.textContent = 'Make Complete';
            complete.addEventListener('click', async () => { try { await api('complete_reminder', { id: item.id, comment: completionNote.value.trim() }); detailDialog.close(); await refresh(); showMessage('Task completed and saved to History.'); } catch (error) { showMessage(error.message, true); } });
            const del = document.createElement('button'); del.type = 'button'; del.className = 'todo-delete'; del.textContent = 'Delete';
            del.addEventListener('click', async () => { if (!window.confirm(item.repeat_rule !== 'once' ? 'Delete this reminder and its future repeats?' : 'Delete this task?')) return; try { await api('delete_reminder', { id: item.id }); detailDialog.close(); await refresh(); } catch (error) { showMessage(error.message, true); } });
            actions.append(complete, del);
            const taskForm = document.createElement('form'); taskForm.className = 'todo-detail-form';
            const titleLabel = document.createElement('label'); titleLabel.className = 'todo-field-label'; titleLabel.append(safeText('span', '', 'Task'));
            const titleInput = document.createElement('input'); titleInput.name = 'title'; titleInput.value = item.title || ''; titleInput.maxLength = 190; titleInput.required = true; titleLabel.append(titleInput);
            const detailsLabel = document.createElement('label'); detailsLabel.className = 'todo-field-label'; detailsLabel.append(safeText('span', '', 'Details (optional)'));
            const detailsInput = document.createElement('textarea'); detailsInput.name = 'details'; detailsInput.value = item.details || ''; detailsInput.rows = 2; detailsInput.maxLength = 4000; detailsLabel.append(detailsInput);
            const schedule = document.createElement('div'); schedule.className = 'todo-schedule-row';
            const dueLabel = document.createElement('label'); dueLabel.className = 'todo-field-label'; dueLabel.append(safeText('span', '', 'Reminder time (optional)'));
            const dueInput = document.createElement('input'); dueInput.type = 'datetime-local'; dueInput.name = 'due_at'; dueInput.value = item.due_at ? localInputValue(item.due_at) : ''; dueLabel.append(dueInput);
            const repeatLabel = document.createElement('label'); repeatLabel.className = 'todo-field-label'; repeatLabel.append(safeText('span', '', 'Repeat'));
            const repeatInput = document.createElement('select'); repeatInput.name = 'repeat_rule';
            [['once', 'Once'], ['daily', 'Every day'], ['weekly', 'Every week']].forEach(([value, label]) => repeatInput.add(new Option(label, value)));
            repeatInput.value = item.repeat_rule || 'once'; repeatLabel.append(repeatInput); schedule.append(dueLabel, repeatLabel);
            const priorityLabel = document.createElement('label'); priorityLabel.className = 'todo-priority-toggle';
            const priorityInput = document.createElement('input'); priorityInput.type = 'checkbox'; priorityInput.value = '1'; priorityInput.checked = Number(item.is_important) === 1;
            priorityLabel.append(priorityInput, safeText('span', '', 'Keep at top'));
            const saveTask = document.createElement('button'); saveTask.type = 'submit'; saveTask.className = 'todo-save'; saveTask.textContent = 'Save task';
            taskForm.append(titleLabel, detailsLabel, schedule, priorityLabel, saveTask);
            taskForm.addEventListener('submit', async event => {
                event.preventDefault(); const values = Object.fromEntries(new FormData(taskForm).entries()); values.is_important = priorityInput.checked ? 1 : 0;
                try { await api('save_reminder', { ...values, id: item.id }); detailDialog.close(); await refresh(); showMessage('Task and reminder updated.'); }
                catch (error) { showMessage(error.message, true); }
            });
            detailDialog.append(head, noteLabel, actions, taskForm); detailDialog.showModal(); return;
        }
        const when = safeText('p', 'reminder-detail-time', 'Scheduled: ' + dateLabel(item.due_at));
        const content = safeText('div', 'reminder-detail-content', item.details || 'No additional details.'); detailDialog.append(head, when, content); detailDialog.showModal();
    }
    function setTodoView(view) {
        todoView = view;
        $('#reminderForm').hidden = view === 'history';
        $('#todoList').hidden = view !== 'active'; $('#todoUpcomingList').hidden = view !== 'upcoming'; $('#todoHistoryList').hidden = view !== 'history';
        document.querySelectorAll('[data-todo-view]').forEach(tab => { tab.classList.toggle('is-active', tab.dataset.todoView === view); tab.setAttribute('aria-pressed', String(tab.dataset.todoView === view)); });
    }
    function renderReminderList(root, items, emptyText) {
        root.replaceChildren();
        if (!items.length) { root.append(safeText('div', 'todo-empty', emptyText)); return; }
        const now = new Date(); let currentGroup = '';
        items.forEach(item => {
            const due = item.due_at ? new Date(String(item.due_at).replace(' ', 'T')) : null;
            const group = Number(item.is_important) ? 'Important' : !due ? 'No reminder' : due < now ? 'Overdue' : due.toDateString() === now.toDateString() ? 'Today' : 'Soon';
            if (group !== currentGroup) { root.append(safeText('div', 'todo-group-title', group)); currentGroup = group; }
            const row = document.createElement('article'); row.className = 'todo-item'; if (Number(item.is_important)) row.classList.add('is-important'); if (Number(item.is_checked)) row.classList.add('is-checked');
            const isChecked = Number(item.is_checked) === 1;
            const check = document.createElement('button'); check.type = 'button'; check.className = 'todo-check' + (isChecked ? ' is-checked' : ''); check.setAttribute('aria-pressed', String(isChecked)); check.setAttribute('aria-label', isChecked ? 'Remove task highlight' : 'Highlight task'); check.title = check.getAttribute('aria-label'); check.textContent = isChecked ? String.fromCharCode(10003) : '';
            check.addEventListener('click', async event => { event.stopPropagation(); try { await api('toggle_reminder_check', { id: item.id, is_checked: isChecked ? 0 : 1 }); await refresh(); } catch (error) { showMessage(error.message, true); } });
            const star = document.createElement('button'); star.type = 'button'; star.className = 'todo-star' + (Number(item.is_important) ? ' is-important' : ''); star.textContent = String.fromCharCode(Number(item.is_important) ? 9733 : 9734); star.setAttribute('aria-label', Number(item.is_important) ? 'Remove priority' : 'Mark important'); star.title = star.getAttribute('aria-label');
            star.addEventListener('click', async event => { event.stopPropagation(); try { await api('toggle_reminder_important', { id: item.id, is_important: Number(item.is_important) ? 0 : 1 }); await refresh(); } catch (error) { showMessage(error.message, true); } });
            const summary = document.createElement('button'); summary.type = 'button'; summary.className = 'todo-item-summary'; summary.append(safeText('strong', '', item.title), safeText('small', '', item.due_at ? dateLabel(item.due_at) + (item.repeat_rule !== 'once' ? ' - Repeats' : '') : 'Click to add a reminder')); summary.addEventListener('click', () => { if (todoPipWindow && !todoPipWindow.closed && root.ownerDocument === todoPipWindow.document) window.focus(); openTaskDetail(item); });
            row.append(check, star, summary); root.append(row);
        });
    }
    async function openFloatingTodo() {
        if (!('documentPictureInPicture' in window)) { showMessage('Floating To-Do is not supported in this browser. Use the latest Chrome or Edge.', true); return; }
        if (todoPipWindow && !todoPipWindow.closed) { todoPipWindow.focus(); return; }
        try {
            todoPipWindow = await window.documentPictureInPicture.requestWindow({ width: 360, height: 540 });
            const pipDoc = todoPipWindow.document; pipDoc.title = 'My To-Do List';
            const stylesheet = pipDoc.createElement('link'); stylesheet.rel = 'stylesheet'; stylesheet.href = css.href; pipDoc.head.append(stylesheet);
            const baseStyle = pipDoc.createElement('style'); baseStyle.textContent = 'html,body{margin:0;min-width:300px;background:#f7f9fc;color:#26364b;font:13px Arial,sans-serif}body{padding:10px}.todo-panel-header{position:sticky;top:0;border-radius:10px 10px 0 0;cursor:default}.todo-list{max-height:330px;background:#fff}.todo-item{grid-template-columns:28px minmax(0,1fr)}.todo-pip-shell{overflow:hidden;border:1px solid #dfe5ec;border-radius:12px;background:#fff;box-shadow:0 8px 24px #142a4518}.todo-pip-tabs button{font-size:11px}.todo-pip-message{padding:8px 12px;color:#177245;font-size:11px}.todo-pip-message:empty{display:none}'; pipDoc.head.append(baseStyle);
            const shell = pipDoc.createElement('section'); shell.className = 'todo-pip-shell';
            const pipHeader = pipDoc.createElement('header'); pipHeader.className = 'todo-panel-header';
            const heading = pipDoc.createElement('div'); const strong = pipDoc.createElement('strong'); strong.textContent = 'My To-Do List'; const small = pipDoc.createElement('small'); small.textContent = 'Floating task list'; heading.append(strong, small);
            const close = pipDoc.createElement('button'); close.type = 'button'; close.className = 'todo-close'; close.textContent = '×'; close.title = 'Close floating list'; close.addEventListener('click', () => todoPipWindow?.close()); pipHeader.append(heading, close);
            const form = pipDoc.createElement('form'); form.className = 'todo-form'; const input = pipDoc.createElement('input'); input.name = 'title'; input.maxLength = 190; input.required = true; input.placeholder = 'What do you need to do?';
            const addRow = pipDoc.createElement('div'); addRow.className = 'todo-form-actions'; const add = pipDoc.createElement('button'); add.type = 'submit'; add.className = 'todo-save'; add.textContent = 'Add task'; addRow.append(add); form.append(input, addRow);
            const message = pipDoc.createElement('p'); message.className = 'todo-pip-message'; todoPipMessage = message;
            const tabs = pipDoc.createElement('div'); tabs.className = 'todo-tabs todo-pip-tabs';
            const activeTab = pipDoc.createElement('button'); activeTab.type = 'button'; const upcomingTab = pipDoc.createElement('button'); upcomingTab.type = 'button';
            activeTab.addEventListener('click', () => setFloatingView('active')); upcomingTab.addEventListener('click', () => setFloatingView('upcoming')); tabs.append(activeTab, upcomingTab);
            todoPipList = pipDoc.createElement('div'); todoPipList.className = 'todo-list';
            todoPipUpcomingList = pipDoc.createElement('div'); todoPipUpcomingList.className = 'todo-list'; todoPipUpcomingList.hidden = true;
            form.addEventListener('submit', async event => { event.preventDefault(); try { await api('save_reminder', { title: input.value.trim(), due_at: '', repeat_rule: 'once', is_important: 0 }); input.value = ''; await refresh(); showPipMessage('Task added.'); input.focus(); } catch (error) { showPipMessage(error.message, true); } });
            shell.append(pipHeader, form, message, tabs, todoPipList, todoPipUpcomingList); pipDoc.body.replaceChildren(shell);
            todoPipWindow.addEventListener('pagehide', () => { todoPipWindow = null; todoPipList = null; todoPipUpcomingList = null; todoPipMessage = null; });
            todoPipWindow._mtTodoTabs = { activeTab, upcomingTab };
            setFloatingView(todoPipView); renderFloatingTodo();
        } catch (error) { todoPipWindow = null; showMessage(error.message || 'Could not open the floating To-Do window.', true); }
    }
    function showPipMessage(message, error = false) { if (!todoPipMessage) return; todoPipMessage.textContent = message; todoPipMessage.style.color = error ? '#b42332' : '#177245'; }
    function setFloatingView(view) {
        todoPipView = view;
        if (todoPipList) todoPipList.hidden = view !== 'active';
        if (todoPipUpcomingList) todoPipUpcomingList.hidden = view !== 'upcoming';
        const tabs = todoPipWindow?._mtTodoTabs; if (!tabs) return;
        tabs.activeTab.textContent = 'To-Do (' + reminders.length + ')'; tabs.upcomingTab.textContent = 'Upcoming (' + upcomingReminders.length + ')';
        tabs.activeTab.classList.toggle('is-active', view === 'active'); tabs.upcomingTab.classList.toggle('is-active', view === 'upcoming');
    }
    function renderFloatingTodo() {
        if (!todoPipWindow || todoPipWindow.closed || !todoPipList) return;
        renderReminderList(todoPipList, reminders, 'No tasks yet. Add one above.');
        renderReminderList(todoPipUpcomingList, upcomingReminders, 'No upcoming tasks.');
        setFloatingView(todoPipView);
    }
    function renderTasks() {
        const count = $('.todo-count'); count.textContent = String(reminders.length); count.hidden = !reminders.length;
        renderReminderList($('#todoList'), reminders, 'No tasks yet. Add a task above; reminders are optional.');
        renderReminderList($('#todoUpcomingList'), upcomingReminders, 'No upcoming scheduled tasks.');
        const tabs = document.querySelectorAll('[data-todo-view]');
        tabs.forEach(tab => { const countValue = tab.dataset.todoView === 'active' ? reminders.length : tab.dataset.todoView === 'upcoming' ? upcomingReminders.length : reminderHistory.length; tab.textContent = (tab.dataset.todoView === 'active' ? 'To-Do' : tab.dataset.todoView === 'upcoming' ? 'Upcoming' : 'History') + ' (' + countValue + ')'; });
        renderHistory(); setTodoView(todoView); renderFloatingTodo();
    }
    function renderHistory() {
        const root = $('#todoHistoryList'); root.replaceChildren();
        if (!reminderHistory.length) { root.append(safeText('div', 'todo-empty', 'Completed tasks will be saved here.')); return; }
        reminderHistory.forEach(item => {
            const card = document.createElement('article'); card.className = 'todo-history-item';
            const heading = document.createElement('div'); heading.className = 'todo-history-heading'; heading.append(safeText('strong', '', item.title), safeText('span', '', 'Completed ' + dateLabel(item.completed_at)));
            card.append(heading); card.append(safeText('small', 'todo-history-scheduled', 'Scheduled: ' + dateLabel(item.due_at)));
            if (item.details) card.append(safeText('p', 'todo-history-details', item.details));
            card.append(safeText('p', 'todo-history-comment', item.completion_comment ? 'Comment: ' + item.completion_comment : 'No completion comment.'));
            root.append(card);
        });
    }
    function renderNotifications() {
        const root = $('#reminderNotifications'); if (!root) return; root.replaceChildren();
        const badge = $('.reminder-unread-badge'); badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount); badge.hidden = unreadCount === 0;
        if (!notifications.length) { root.append(safeText('div', 'reminder-notification-empty', 'No reminders have arrived yet.')); return; }
        notifications.forEach(item => {
            const row = document.createElement('button'); row.type = 'button'; row.className = `reminder-notification${Number(item.is_read) ? '' : ' is-unread'}`;
            row.append(safeText('strong', '', item.title), safeText('span', 'reminder-notification-date', dateLabel(item.due_at)));
            if (item.details) row.append(safeText('small', '', item.details));
            row.addEventListener('click', () => viewNotification(item)); root.append(row);
        });
    }
    async function viewNotification(item) {
        try { if (!Number(item.is_read)) { await api('mark_reminder_read', { id: item.id }); item.is_read = 1; unreadCount = Math.max(0, unreadCount - 1); renderNotifications(); } openTaskDetail(item, true); }
        catch (error) { showMessage(error.message, true); }
    }
    async function refresh() {
        try {
            const data = await api('get_reminder_data'); reminders = data.reminders || []; upcomingReminders = data.upcoming || []; reminderHistory = data.history || []; notifications = data.notifications || []; unreadCount = Number(data.unread_count || 0);
            renderTasks(); renderNotifications();
            if ('Notification' in window && Notification.permission === 'granted') (data.new_notifications || []).forEach(item => { const toast = new Notification(item.title, { body: item.details || `Reminder time: ${dateLabel(item.due_at)}`, tag: `mt-reminder-${item.id}` }); toast.onclick = () => { window.focus(); viewNotification(item); toast.close(); }; });
        } catch (error) { if (error.message && !/login|permission|access|session/i.test(error.message)) showMessage(error.message, true); }
    }

    buildUi(); setTodoView('active'); refresh(); setInterval(refresh, 30000); window.addEventListener('focus', refresh); document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
})();
