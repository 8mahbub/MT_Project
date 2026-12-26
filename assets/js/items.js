const $ = selector => document.querySelector(selector);
let items = [];
let searchTimer;
const itemRows = $('#itemRows');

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
function cell(text, className = '') {
    const td = document.createElement('td'); if (className) td.className = className; td.textContent = text || '—'; return td;
}
function formatMoney(value) {
    const amount = Number(value);
    return Number.isFinite(amount) ? amount.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '0.00';
}

async function loadItems() {
    try {
        const term = $('#itemSearch').value.trim();
        const data = await request(`index.php?action=list_items&q=${encodeURIComponent(term)}`);
        items = data.items;
        $('#itemCount').textContent = `${items.length} ${items.length === 1 ? 'item' : 'items'}`;
        itemRows.replaceChildren();
        if (!items.length) {
            const row = document.createElement('tr'); const empty = cell(term ? 'No items matched your search.' : 'No items saved yet.', 'empty-row'); empty.colSpan = 5; row.append(empty); itemRows.append(row); return;
        }
        items.forEach(item => {
            const row = document.createElement('tr');
            row.append(cell(item.item_name), cell(item.description), cell(item.unit), cell(formatMoney(item.price)));
            const actions = document.createElement('td'); actions.className = 'row-actions';
            [...(Number(item.can_edit_record) ? [['Edit', 'editItem', 'text-action']] : []), ...(Number(item.can_delete_record) ? [['Delete', 'deleteItem', 'text-action danger-action']] : [])].forEach(([label, key, css]) => {
                const button = document.createElement('button'); button.type = 'button'; button.className = css; button.textContent = label; button.dataset[key] = item.id; actions.append(button);
            });
            row.append(actions); itemRows.append(row);
        });
    } catch (error) {
        const row = document.createElement('tr'); const empty = cell(error.message, 'empty-row'); empty.colSpan = 5; row.append(empty); itemRows.replaceChildren(row);
    }
}

$('#itemSearch').addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(loadItems, 200); });
itemRows.addEventListener('click', async event => {
    const edit = event.target.closest('[data-edit-item]');
    const del = event.target.closest('[data-delete-item]');
    if (edit) window.location.href = `item-form.php?id=${encodeURIComponent(edit.dataset.editItem)}`;
    if (del) {
        const item = items.find(row => row.id == del.dataset.deleteItem);
        if (!item || !confirm(`Delete item “${item.item_name}”? This cannot be undone.`)) return;
        const body = new FormData(); body.set('id', item.id);
        try { await post('delete_item', body); await loadItems(); }
        catch (error) { alert(error.message); }
    }
});

const itemTabs = [...document.querySelectorAll('[data-items-tab]')];
function activateItemTab(name, updateAddress = true) {
    const next = name === 'materials' && document.querySelector('#materialsTabPanel') ? 'materials' : 'items';
    const isMaterials = next === 'materials';
    itemTabs.forEach(tab => {
        const selected = tab.dataset.itemsTab === next;
        tab.classList.toggle('active', selected);
        tab.setAttribute('aria-selected', String(selected));
    });
    document.querySelector('#itemsTabPanel')?.toggleAttribute('hidden', next !== 'items');
    document.querySelector('#materialsTabPanel')?.toggleAttribute('hidden', next !== 'materials');
    const pageTitle = $('#itemsPageHeading'), pageDescription = $('#itemsPageDescription'), crumb = $('#itemsPageCrumb'), addMaterial = $('#addMaterialAction');
    if (pageTitle) pageTitle.textContent = isMaterials ? 'Materials Details' : 'Items';
    if (pageDescription) pageDescription.textContent = isMaterials ? 'Manage requisition materials and review their price history.' : 'View and manage your saved items.';
    if (crumb) crumb.textContent = isMaterials ? 'MATERIALS DETAILS' : 'ITEMS';
    if (addMaterial) addMaterial.hidden = !isMaterials;
    const companyTitle = document.title.split(' | ').slice(1).join(' | ');
    document.title = `${isMaterials ? 'Materials Details' : 'Items'}${companyTitle ? ` | ${companyTitle}` : ''}`;
    if (updateAddress) {
        const url = new URL(window.location.href);
        if (next === 'materials') url.searchParams.set('tab', 'materials');
        else url.searchParams.delete('tab');
        window.history.replaceState({}, '', url);
    }
}
itemTabs.forEach(tab => tab.addEventListener('click', () => activateItemTab(tab.dataset.itemsTab)));
activateItemTab(new URLSearchParams(window.location.search).get('tab') || 'items', false);

loadItems();
