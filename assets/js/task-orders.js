const $ = selector => document.querySelector(selector);
let taskOrders = [];
let searchTimer;
const rows = $('#taskOrderRows');

async function request(url, options = {}) {
    const response = await fetch(url, options);
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'The request could not be completed.');
    return data;
}
async function post(action, formData) {
    formData.set('action', action);
    return request('index.php', { method: 'POST', body: formData });
}
function addCell(row, value, className = '') {
    const cell = document.createElement('td'); if (className) cell.className = className;
    cell.textContent = value === '' || value === null || value === undefined ? '-' : String(value); row.append(cell); return cell;
}
function displayDate(value) {
    if (!value) return '-';
    const date = new Date(value.replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? value : date.toLocaleString('en-GB', { dateStyle: 'medium', timeStyle: 'short' });
}
function formatMoney(value) {
    const amount = Number(value);
    return Number.isFinite(amount) ? amount.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '0.00';
}
function formatQuantity(value) { return Number(value).toLocaleString('en-US', { maximumFractionDigits: 2, useGrouping: false }); }
function formatTaskOrderNumber(value, id) { let raw = String(value || '').trim().replace(/^[\s\-–—]+/, '').trim(); if (!raw) return `TO-${id}`; if (/^TO[\s-]*/i.test(raw)) { const suffix = raw.replace(/^TO[\s-]*/i, '').replace(/^[\s-]+/, ''); return `TO-${suffix || id}`; } if (/^\d+$/.test(raw)) return `TO-${raw}`; return raw; }
function renderCompanyOptions() {
    const select = $('#taskOrderCompanyFilter');
    const previous = MultiSelectFilters.values(select);
    const companies = new Map();
    taskOrders.forEach(order => { if (order.company_id && order.company_name) companies.set(String(order.company_id), order.company_name); });
    select.replaceChildren(new Option('All companies', 'all'));
    [...companies.entries()].sort((a, b) => a[1].localeCompare(b[1])).forEach(([id, name]) => select.add(new Option(name, id)));
    MultiSelectFilters.refresh(select);
}
function visibleOrders() {
    const term = $('#taskOrderSearch').value.trim().toLocaleLowerCase();
    const companyIds = MultiSelectFilters.values($('#taskOrderCompanyFilter'));
    const statuses = MultiSelectFilters.values($('#taskOrderStatusFilter'));
    return taskOrders.filter(order => {
        const matchesCompany = !companyIds.length || companyIds.includes(String(order.company_id));
        const matchesStatus = !statuses.length || statuses.some(status => status === 'active' ? order.billing_status !== 'Fully billed' : order.billing_status === status);
        const searchable = `${order.to_number || ''} ${order.project_name || ''} ${order.order_type || ''} ${order.customer_name || ''} ${order.company_name || ''} ${order.delivery_location || ''}`.toLocaleLowerCase();
        return matchesCompany && matchesStatus && searchable.includes(term);
    });
}
function renderOrders() {
    const shown = visibleOrders();
    $('#taskOrderCount').textContent = `${shown.length} ${shown.length === 1 ? 'task order' : 'task orders'}`;
    const sum = field => shown.reduce((total, order) => total + Number(order[field] || 0), 0);
    $('#taskOrderTotalItems').textContent = String(sum('item_count'));
    $('#taskOrderTotalQuantity').textContent = formatQuantity(sum('total_quantity'));
    $('#taskOrderBilledQuantity').textContent = formatQuantity(sum('billed_quantity'));
    $('#taskOrderPendingQuantity').textContent = formatQuantity(sum('pending_quantity'));
    $('#taskOrderTotalAmount').textContent = formatMoney(sum('grand_total'));
    $('#taskOrderBilledAmount').textContent = formatMoney(sum('billed_amount'));
    $('#taskOrderPendingAmount').textContent = formatMoney(sum('pending_amount'));
    $('#taskOrderInternalCost').textContent = formatMoney(sum('internal_cost'));
    rows.replaceChildren();
    if (!shown.length) {
        const row = document.createElement('tr'); const empty = document.createElement('td');
        empty.className = 'empty-row'; empty.colSpan = 10; empty.textContent = 'No task orders match the selected filters.'; row.append(empty); rows.append(row); return;
    }
    shown.forEach(order => {
        const row = document.createElement('tr');
        const orderNumberCell=document.createElement('td');const orderNumberLink=document.createElement('a');orderNumberLink.href=`task-order-view.php?id=${encodeURIComponent(order.id)}`;orderNumberLink.textContent=formatTaskOrderNumber(order.to_number, order.id);orderNumberCell.append(orderNumberLink);row.append(orderNumberCell);
        addCell(row, displayDate(order.created_at));
        const project = addCell(row, order.project_name); project.classList.add('to-project-cell');
        const orderType = document.createElement('small'); orderType.className = 'client-designation'; orderType.textContent = order.order_type || 'Production Order'; project.append(orderType); const workStatus = document.createElement('small'); workStatus.className = 'client-designation'; workStatus.textContent = 'Work: ' + (order.production_status || 'Open'); project.append(workStatus);
        const client = document.createElement('td');
        const clientName = document.createElement('span'); clientName.className = 'client-name'; clientName.textContent = order.customer_name;
        const company = document.createElement('small'); company.className = 'client-designation'; company.textContent = order.company_name;
        client.append(clientName, company); row.append(client);
        const deliveryCell = document.createElement('td');
        const delivery = document.createElement('span'); delivery.textContent = displayDate(order.delivery_at);
        const location = document.createElement('small'); location.className = 'client-designation'; location.textContent = order.delivery_location || '';
        deliveryCell.append(delivery, location); row.append(deliveryCell);
        addCell(row, order.item_count);
        addCell(row, formatMoney(order.internal_cost), 'payment-amount to-internal-cost-cell');
        const financeCell = document.createElement('td'); financeCell.className = 'to-finance-summary';
        [['Billed', order.billed_amount], ['Pending', order.pending_amount]].forEach(([label, amount]) => {
            const line = document.createElement('span'); const name = document.createElement('small'); name.textContent = label;
            const value = document.createElement('strong'); value.textContent = formatMoney(amount); line.append(name, value); financeCell.append(line);
        });
        row.append(financeCell);
        const statusCell = document.createElement('td'); statusCell.className = 'to-billing-status-cell'; row.append(statusCell);
        [['Bill', order.billing_status || 'Pending'], ['Delivery', order.delivery_status || 'Delivery Pending']].forEach(([label, value]) => {
            const status = document.createElement('span');
            status.className = `to-billing-status ${String(value).toLowerCase().replace(/\s+/g, '-')}`;
            status.textContent = label === 'Bill' ? `Bill ${value}` : value; statusCell.append(status);
        });
        const actions = document.createElement('td'); actions.className = 'row-actions';
        [['View', 'viewTaskOrder', 'text-action'], ...(Number(order.can_edit_record) ? [['Edit', 'editTaskOrder', 'text-action']] : []), ...(Number(order.can_delete_record) ? [['Delete', 'deleteTaskOrder', 'text-action danger-action']] : [])].forEach(([label, key, css]) => {
            const button = document.createElement('button'); button.type = 'button'; button.className = css; button.textContent = label; button.dataset[key] = order.id; actions.append(button);
        });
        row.append(actions); rows.append(row);
    });
}
async function loadOrders() {
    try {
        const data = await request('index.php?action=list_task_orders&status=all');
        taskOrders = data.task_orders;
        renderCompanyOptions(); renderOrders();
    } catch (error) {
        const row = document.createElement('tr'); const empty = document.createElement('td'); empty.className = 'empty-row'; empty.colSpan = 10; empty.textContent = error.message; row.append(empty); rows.replaceChildren(row);
    }
}
$('#taskOrderSearch').addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(renderOrders, 140); });
$('#taskOrderStatusFilter').addEventListener('change', renderOrders);
$('#taskOrderCompanyFilter').addEventListener('change', renderOrders);
rows.addEventListener('click', async event => {
    const view = event.target.closest('[data-view-task-order]');
    const edit = event.target.closest('[data-edit-task-order]');
    const del = event.target.closest('[data-delete-task-order]');
    if (view) window.location.href = `task-order-view.php?id=${encodeURIComponent(view.dataset.viewTaskOrder)}`;
    if (edit) window.location.href = `task-order-form.php?id=${encodeURIComponent(edit.dataset.editTaskOrder)}`;
    if (del) {
        const order = taskOrders.find(item => Number(item.id) === Number(del.dataset.deleteTaskOrder));
        if (!order || !confirm(`Delete Task Order "${order.project_name}"? Its items, employee assignments, and assignment progress history will also be deleted.`)) return;
        const form = new FormData(); form.set('id', order.id);
        try { await post('delete_task_order', form); await loadOrders(); }
        catch (error) { alert(error.message); }
    }
});
MultiSelectFilters.enhance($('#taskOrderCompanyFilter'), 'Company');
MultiSelectFilters.enhance($('#taskOrderStatusFilter'), 'Bill status');
loadOrders();
