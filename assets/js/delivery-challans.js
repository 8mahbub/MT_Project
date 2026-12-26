const $ = selector => document.querySelector(selector);
let allChallans = [];

async function request(url, options) {
    const response = await fetch(url, options);
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'Request failed.');
    return data;
}
function appendCell(row, value, className = '') {
    const cell = document.createElement('td');
    if (className) cell.className = className;
    cell.textContent = value || '–';
    row.append(cell);
    return cell;
}
function dateText(value) {
    const date = new Date(String(value || '').replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? '–' : date.toLocaleDateString();
}
function populateCompanies() {
    const filter = $('#companyFilter'), prior = filter.value;
    const companies = new Map();
    allChallans.forEach(challan => {
        const id = String(challan.company_id || '');
        if (id && !companies.has(id)) companies.set(id, challan.company_name || 'Unnamed company');
    });
    filter.replaceChildren(new Option('All companies', ''));
    [...companies.entries()].sort((a, b) => a[1].localeCompare(b[1])).forEach(([id, name]) => filter.add(new Option(name, id)));
    MultiSelectFilters.refresh(filter);
}
function filteredChallans() {
    const term = $('#challanSearch').value.trim().toLocaleLowerCase();
    const companies = MultiSelectFilters.values($('#companyFilter'));
    const deliveries = MultiSelectFilters.values($('#deliveryFilter'));
    const photos = MultiSelectFilters.values($('#photoFilter'));
    const from = $('#dateFrom').value, to = $('#dateTo').value;
    return allChallans.filter(challan => {
        const refs = (challan.task_order_records || []).map(ref => ref.label).join(' ');
        if (companies.length && !companies.includes(String(challan.company_id || ''))) return false;
        const delivered = Number(challan.received) === 1, hasPhoto = Boolean(challan.received_image);
        if (deliveries.length && !deliveries.some(value => value === 'delivered' ? delivered : !delivered)) return false;
        if (photos.length && !photos.some(value => value === 'missing' ? delivered && !hasPhoto : value === 'uploaded' ? hasPhoto : !hasPhoto)) return false;
        const created = String(challan.created_at || '').slice(0, 10);
        if (from && created < from || to && created > to) return false;
        const searchable = `${challan.challan_number || ''} ${challan.company_name || ''} ${challan.customer_name || ''} ${refs}`.toLocaleLowerCase();
        return !term || searchable.includes(term);
    });
}
function render() {
    const body = $('#challanRows'), matches = filteredChallans();
    body.replaceChildren();
    $('#challanResultCount').textContent = `Showing ${matches.length} of ${allChallans.length} challans`;
    if (!matches.length) {
        const row = document.createElement('tr'), empty = appendCell(row, 'No challans match these filters.', 'empty-row');
        empty.colSpan = 8; body.append(row); return;
    }
    matches.forEach(challan => {
        const row = document.createElement('tr');
        const number = appendCell(row, '');
        const numberLink = document.createElement('a'); numberLink.href = `delivery-challan-view.php?id=${encodeURIComponent(challan.id)}`; numberLink.textContent = challan.challan_number; number.append(numberLink);
        appendCell(row, challan.company_name || '–');
        appendCell(row, challan.customer_name || '–');
        const references = appendCell(row, '');
        (challan.task_order_records || []).forEach((ref, index) => {
            if (index) references.append(document.createTextNode(', '));
            const link = document.createElement('a'); link.href = `task-order-view.php?id=${encodeURIComponent(ref.id)}`; link.textContent = ref.label; references.append(link);
        });
        if (!(challan.task_order_records || []).length) references.textContent = challan.task_order_references || '–';
        appendCell(row, dateText(challan.created_at));
        appendCell(row, Number(challan.received) ? 'Delivered' : 'Delivery Pending', Number(challan.received) ? 'delivery-status-delivered' : 'delivery-status-pending');
        const photo = appendCell(row, '');
        if (challan.received_image) {
            const link = document.createElement('a'); link.href = challan.received_image; link.target = '_blank'; link.rel = 'noopener'; link.textContent = 'View photo'; photo.append(link);
        } else photo.textContent = Number(challan.received) ? 'Missing' : 'Not uploaded';
        const actions = appendCell(row, '');
        const view = document.createElement('a'); view.href = `delivery-challan-view.php?id=${encodeURIComponent(challan.id)}`; view.textContent = 'View'; actions.append(view);
        if (Number(challan.can_delete)) {
            actions.append(document.createTextNode(' '));
            const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'text-action danger-action'; remove.textContent = 'Delete';
            remove.addEventListener('click', async () => {
                if (!confirm(`Delete ${challan.challan_number}? Its uploaded challan photos will also be deleted.`)) return;
                try { const form = new FormData(); form.set('action', 'delete_delivery_challan'); form.set('challan_id', challan.id); await request('index.php', { method: 'POST', body: form }); await load(); }
                catch (error) { alert(error.message); }
            });
            actions.append(remove);
        }
        body.append(row);
    });
}
async function load() {
    const body = $('#challanRows');
    try {
        const data = await request('index.php?action=list_delivery_challans');
        allChallans = data.challans || []; populateCompanies(); render();
    } catch (error) {
        body.replaceChildren(); const row = document.createElement('tr'), cell = appendCell(row, error.message, 'empty-row'); cell.colSpan = 8; body.append(row);
    }
}
['challanSearch', 'dateFrom', 'dateTo'].forEach(id => $(`#${id}`).addEventListener('input', render));
['companyFilter', 'deliveryFilter', 'photoFilter'].forEach(id => $(`#${id}`).addEventListener('change', render));
$('#clearChallanFilters').addEventListener('click', () => { $('#challanSearch').value = ''; MultiSelectFilters.clear($('#companyFilter')); MultiSelectFilters.clear($('#deliveryFilter')); MultiSelectFilters.clear($('#photoFilter')); $('#dateFrom').value = ''; $('#dateTo').value = ''; render(); });
MultiSelectFilters.enhance($('#companyFilter'), 'Company');
MultiSelectFilters.enhance($('#deliveryFilter'), 'Delivery');
MultiSelectFilters.enhance($('#photoFilter'), 'Photo');
load();
