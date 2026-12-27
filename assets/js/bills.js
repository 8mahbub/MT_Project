const $ = selector => document.querySelector(selector);
let bills = [];

async function request(url, options = {}) {
    const response = await fetch(url, options);
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'The request could not be completed.');
    return data;
}
function formatMoney(value) {
    const amount = Number(value);
    return Number.isFinite(amount) ? amount.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '0.00';
}
function displayDate(value) {
    if (!value) return '-';
    const date = new Date(value.replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
}
function addCell(row, value, className = '') {
    const td = document.createElement('td'); if (className) td.className = className;
    td.textContent = value === '' || value === null || value === undefined ? '-' : String(value); row.append(td); return td;
}
function renderCompanyOptions() {
    const select = $('#billCompanyFilter');
    const selected = MultiSelectFilters.values(select);
    const companies = new Map();
    bills.forEach(bill => {
        if (bill.company_id && bill.company_name) companies.set(String(bill.company_id), bill.company_name);
    });
    select.replaceChildren(new Option('All companies', 'all'));
    [...companies.entries()].sort((a, b) => a[1].localeCompare(b[1])).forEach(([id, name]) => select.add(new Option(name, id)));
    MultiSelectFilters.refresh(select);
}
function renderBills() {
    const rows = $('#billRows');
    const term = $('#billSearch').value.trim().toLocaleLowerCase();
    const companyIds = MultiSelectFilters.values($('#billCompanyFilter'));
    const statuses = MultiSelectFilters.values($('#billStatusFilter'));
    const visible = bills.filter(bill => {
        const matchesCompany = !companyIds.length || companyIds.includes(String(bill.company_id));
        const matchesStatus = !statuses.length || statuses.some(status => (status === 'open' && ['Issue', 'Due'].includes(bill.status_code)) || bill.status_code === status);
        const haystack = `${bill.bill_number || ''} ${bill.reference_number || ''} ${bill.subject || ''} ${bill.company_name || ''} ${bill.task_order_references || ''} ${bill.status_note || ''} ${bill.status_code || ''}`.toLocaleLowerCase();
        return matchesCompany && matchesStatus && haystack.includes(term);
    });
    $('#billCount').textContent = `${visible.length} ${visible.length === 1 ? 'bill' : 'bills'}`;
    rows.replaceChildren();
    if (!visible.length) {
        const tr = document.createElement('tr'); addCell(tr, 'No bills match the selected filters.', 'empty-row').colSpan = 9; rows.append(tr); return;
    }
    visible.forEach(bill => {
        const tr = document.createElement('tr');
        const billNumberCell = addCell(tr, '');
        if (window.canApp('bills', 'view')) {
            const billLink = document.createElement('a'); billLink.href = `bill-view.php?id=${encodeURIComponent(bill.id)}`; billLink.textContent = bill.bill_number || `Bill ${bill.id}`; billNumberCell.append(billLink);
        } else billNumberCell.textContent = bill.bill_number || `Bill ${bill.id}`;
        addCell(tr, bill.subject || '-');
        addCell(tr, displayDate(bill.bill_date||bill.created_at));
        addCell(tr, bill.company_name || '-');
        const statusCell = addCell(tr, '', 'bill-status-cell');
        const badge = document.createElement('span'); badge.className = `bill-status-badge ${String(bill.status_code || 'Unpaid').toLowerCase().replace(/\s+/g, '-')}`; badge.textContent = bill.status_code || 'Unpaid'; statusCell.append(badge);
        const taskOrderCell = addCell(tr, '', 'bill-to-cell');
        (bill.task_order_records || []).forEach((record, index) => { if (index) taskOrderCell.append(document.createTextNode(', ')); const link = document.createElement('a'); link.href = `task-order-view.php?id=${encodeURIComponent(record.id)}`; link.textContent = record.label; taskOrderCell.append(link); });
        if (!(bill.task_order_records || []).length) taskOrderCell.textContent = bill.task_order_references || '-';
        addCell(tr, bill.item_count, 'bill-count-cell');
        addCell(tr, formatMoney(bill.total_amount), 'bill-money-cell');
        const actions = document.createElement('td'); actions.className = 'row-actions';
        const rowActions = [...(window.canApp('bills', 'view') ? [['View', 'viewBill', 'text-action']] : []), ...(bill.status_code !== 'Deleted' && Number(bill.can_delete_record) ? [['Delete', 'deleteBill', 'text-action danger-action']] : [])];
        rowActions.forEach(([label, key, css]) => {
            const button = document.createElement('button'); button.type = 'button'; button.className = css; button.textContent = label; button.dataset[key] = bill.id; actions.append(button);
        });
        tr.append(actions); rows.append(tr);
    });
}
async function loadBills() {
    const rows = $('#billRows');
    try {
        const data = await request('index.php?action=list_bills');
        bills = data.bills.sort((a, b) =>
            String(b.bill_number || '').localeCompare(String(a.bill_number || ''), undefined, { numeric: true, sensitivity: 'base' })
            || Number(b.id) - Number(a.id)
        );
        renderCompanyOptions(); renderBills();
    } catch (error) {
        rows.replaceChildren();
        const tr = document.createElement('tr'); addCell(tr, error.message, 'empty-row').colSpan = 9; rows.append(tr);
    }
}
$('#billSearch').addEventListener('input', renderBills);
$('#billCompanyFilter').addEventListener('change', renderBills);
$('#billStatusFilter').addEventListener('change', renderBills);
$('#billRows').addEventListener('click', async event => {
    const view = event.target.closest('[data-view-bill]');
    const del = event.target.closest('[data-delete-bill]');
    if (view) { window.location.href = `bill-view.php?id=${encodeURIComponent(view.dataset.viewBill)}`; return; }
    if (!del) return;
    const bill = bills.find(row => Number(row.id) === Number(del.dataset.deleteBill));
    if (!bill || !confirm(`Delete ${bill.bill_number}? Its billed quantities will become pending again.`)) return;
    const body = new FormData(); body.set('id', bill.id); body.set('action', 'delete_bill');
    try { await request('index.php', { method: 'POST', body }); await loadBills(); }
    catch (error) { alert(error.message); }
});
MultiSelectFilters.enhance($('#billCompanyFilter'), 'Company');
MultiSelectFilters.enhance($('#billStatusFilter'), 'Status');
loadBills();
