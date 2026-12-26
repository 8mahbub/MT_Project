const $ = (selector, root = document) => root.querySelector(selector);
const $$ = selector => [...document.querySelectorAll(selector)];
const form = $('#taskOrderForm');
const itemRows = $('#taskOrderItemRows');
const message = $('#taskOrderMessage');
const clientSearch = $('#taskOrderClientSearch');
const clientId = $('#taskOrderClient');
const clientResults = $('#taskOrderClientResults');
const clientKeyboard = window.bindKeyboardSuggestions(clientSearch, clientResults);
const departmentsRoot = $('#taskOrderDepartments');
const deliveryAtInput = $('#deliveryAt');
const deliveryLocationInput = $('#deliveryLocation');
const deliveryTimeSuggestions = $('#deliveryTimeSuggestions');
const deliveryLocationSuggestions = $('#deliveryLocationSuggestions');
const itemNoteDialog = $('#toItemNoteDialog');
const itemNoteInput = $('#toItemNoteInput');
let itemNoteRow = null;
let departments = [];
const catalogList = document.createElement('div');
catalogList.className = 'to-catalog-suggestions';
catalogList.id = 'taskOrderSavedItemSuggestions';
catalogList.setAttribute('role', 'listbox');
catalogList.setAttribute('aria-label', 'Saved items');
catalogList.hidden = true;
document.body.append(catalogList);
const normalizeCatalogTerm = value => String(value || '').trim().normalize('NFKC').toLocaleLowerCase();
let catalogItems = [];
let clients = [];
let selectedClient = null;
let lastDeliveryDate = '';
let openingCustomDeliveryPicker = false;
let activeItemRow = null;
let activeCatalogInput = null;
let rowNumber = 0;

function showMessage(text = '', type = '') {
    message.textContent = text;
    message.className = `form-message${type ? ` ${type}` : ''}`;
}
function clientLabel(client) { return `${client.customer_name} - ${client.company_name}`; }
function selectClient(client) {
    selectedClient = client;
    clientId.value = client.id;
    clientSearch.value = clientLabel(client);
    clientResults.hidden = true;
    clientResults.replaceChildren();
    if (!deliveryLocationSuggestions.hidden) renderDeliveryLocationSuggestions();
}
function renderClients(term = '') {
    clientResults.replaceChildren();
    const normalized = clientKeyboard.normalize(term);
    const matches = clients.filter(client => clientKeyboard.normalize(clientLabel(client)).includes(normalized)
        || clientKeyboard.normalize(client.customer_name).includes(normalized)
        || clientKeyboard.normalize(client.company_name).includes(normalized));
    if (!matches.length) {
        const empty = document.createElement('div'); empty.className = 'suggestion-empty'; empty.textContent = 'No saved client matches this search.'; clientResults.append(empty);
    } else matches.forEach(client => {
        const option = document.createElement('button'); option.type = 'button'; option.className = 'suggestion-option'; option.textContent = clientLabel(client); option.dataset.value = clientLabel(client); option.setAttribute('role', 'option'); option.addEventListener('click', () => selectClient(client)); clientResults.append(option);
    });
    clientResults.hidden = false;
    if (normalized) {
        const exact = matches.find(client => clientKeyboard.normalize(clientLabel(client)) === normalized);
        if (exact) selectClient(exact);
    }
}
clientSearch.addEventListener('input', () => {
    clientId.value = '';
    if (clientSearch.value.trim()) renderClients(clientSearch.value);
    else { clientResults.hidden = true; clientResults.replaceChildren(); }
});
function dateInputValue(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}
function dateTimeValue(date, hour, minute) {
    return `${dateInputValue(date)}T${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
}
function setDeliveryPreset(preset) {
    const now = new Date();
    if (preset === 'today') {
        const target = new Date(now.getTime() + 2 * 60 * 60 * 1000);
        deliveryAtInput.value = dateTimeValue(target, target.getHours(), target.getMinutes());
        lastDeliveryDate = deliveryAtInput.value.slice(0, 10);
        deliveryTimeSuggestions.hidden = true;
    } else if (preset === 'yesterday') {
        const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
        deliveryAtInput.value = dateTimeValue(yesterday, 10, 0);
        lastDeliveryDate = deliveryAtInput.value.slice(0, 10);
        deliveryTimeSuggestions.hidden = true;
    } else {
        deliveryTimeSuggestions.hidden = true;
        deliveryAtInput.value = dateTimeValue(now, 10, 0);
        lastDeliveryDate = deliveryAtInput.value.slice(0, 10);
        openingCustomDeliveryPicker = true;
        deliveryAtInput.focus();
        try { deliveryAtInput.showPicker?.(); } catch { }
        setTimeout(() => { openingCustomDeliveryPicker = false; }, 0);
    }
}
function renderDeliveryTimeSuggestions() {
    deliveryTimeSuggestions.replaceChildren();
    [
        ['today', 'Today', 'Current date, with 2 hours added'],
        ['yesterday', 'Yesterday', 'Yesterday at 10:00 AM'],
        ['other', 'Others', 'Choose a custom date; default time is 10:00 AM']
    ].forEach(([preset, title, detail]) => {
        const option = document.createElement('button'); option.type = 'button'; option.className = 'suggestion-option delivery-suggestion-option'; option.setAttribute('role', 'option');
        const strong = document.createElement('strong'); strong.textContent = title;
        const small = document.createElement('small'); small.textContent = detail;
        option.append(strong, small); option.addEventListener('click', () => setDeliveryPreset(preset)); deliveryTimeSuggestions.append(option);
    });
    deliveryTimeSuggestions.hidden = false;
}
function handleDeliveryDateTimeChange() {
    const selectedDate = deliveryAtInput.value.slice(0, 10);
    if (!selectedDate) { lastDeliveryDate = ''; return; }
    if (lastDeliveryDate && selectedDate !== lastDeliveryDate) {
        const now = new Date();
        if (selectedDate === dateInputValue(now)) {
            const plusTwoHours = new Date(now.getTime() + 2 * 60 * 60 * 1000);
            deliveryAtInput.value = dateTimeValue(plusTwoHours, plusTwoHours.getHours(), plusTwoHours.getMinutes());
        } else deliveryAtInput.value = `${selectedDate}T10:00`;
    }
    lastDeliveryDate = deliveryAtInput.value.slice(0, 10);
}
function loadDeliveryDateTime(value) {
    const normalized = String(value || '').replace(' ', 'T').slice(0, 16);
    deliveryAtInput.value = normalized;
    lastDeliveryDate = normalized.slice(0, 10);
}
function renderDeliveryLocationSuggestions() {
    deliveryLocationSuggestions.replaceChildren();
    const options = [];
    const companyAddress = String(window.companyHeadOfficeAddress || '').trim();
    const companyName = String(window.companyHeadOfficeName || '').trim();
    if (companyAddress) options.push({ label: companyName, address: companyAddress });
    if (selectedClient?.company_address) options.push({ label: selectedClient.company_name, address: String(selectedClient.company_address).trim() });
    const term = clientKeyboard.normalize(deliveryLocationInput.value);
    const matches = options.filter(option => !term || clientKeyboard.normalize(`${option.label} ${option.address}`).includes(term));
    if (!matches.length) {
        const empty = document.createElement('div'); empty.className = 'suggestion-empty'; empty.textContent = options.length ? 'No saved office matches. Keep typing your location.' : 'No saved office addresses are available. Enter a location.'; deliveryLocationSuggestions.append(empty);
    } else matches.forEach(optionData => {
        const option = document.createElement('button'); option.type = 'button'; option.className = 'suggestion-option delivery-suggestion-option'; option.setAttribute('role', 'option');
        const title = document.createElement('strong'); title.textContent = optionData.label;
        const address = document.createElement('small'); address.textContent = optionData.address;
        option.append(title, address);
        option.addEventListener('pointerdown', event => event.preventDefault());
        option.addEventListener('click', () => { deliveryLocationInput.value = optionData.address; deliveryLocationSuggestions.hidden = true; });
        deliveryLocationSuggestions.append(option);
    });
    deliveryLocationSuggestions.hidden = false;
}
deliveryAtInput.addEventListener('focus', () => { if (!openingCustomDeliveryPicker) renderDeliveryTimeSuggestions(); });
deliveryAtInput.addEventListener('click', event => { event.preventDefault(); renderDeliveryTimeSuggestions(); });
deliveryAtInput.addEventListener('change', handleDeliveryDateTimeChange);
deliveryLocationInput.addEventListener('focus', renderDeliveryLocationSuggestions);
deliveryLocationInput.addEventListener('click', renderDeliveryLocationSuggestions);
deliveryLocationInput.addEventListener('input', renderDeliveryLocationSuggestions);
document.addEventListener('pointerdown', event => {
    if (!deliveryTimeSuggestions.contains(event.target) && event.target !== deliveryAtInput) deliveryTimeSuggestions.hidden = true;
    if (!deliveryLocationSuggestions.contains(event.target) && event.target !== deliveryLocationInput) deliveryLocationSuggestions.hidden = true;
});
setDeliveryPreset('today');
async function request(url, options = {}) {
    const response = await fetch(url, options);
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'The request could not be completed.');
    return data;
}
function round3(value) { return Math.round((value + Number.EPSILON) * 1000) / 1000; }
function formatNumber(value) { return Number.isFinite(value) ? String(round3(value)) : ''; }
function formatQuantity(value) {
    const amount = Number(value);
    return Number.isFinite(amount) ? amount.toLocaleString('en-US', { maximumFractionDigits: 2, useGrouping: false }) : '';
}
function validQuantity(value) {
    const amount = Number(value);
    return Number.isFinite(amount) && amount > 0 && Math.abs(amount * 100 - Math.round(amount * 100)) < 1e-8;
}
function parseMoney(value) {
    const normalized = String(value ?? '').replace(/,/g, '').trim();
    return normalized === '' ? 0 : Number(normalized);
}
function formatMoney(value) {
    const amount = Number(value);
    return Number.isFinite(amount) ? amount.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '';
}
function isSft(unit) { return ['sft', 'sqft'].includes(String(unit).trim().toLowerCase().replace(/[.\s]/g, '')); }
function parseAreaSqft(value) {
    const input = String(value ?? '').trim();
    const directArea = input.match(/^\s*(\d+(?:\.\d+)?)\s*(?:sft|sq\.?\s*ft|sqft|square\s*(?:feet|foot))?\s*$/i);
    if (directArea) return Number(directArea[1]);
    const match = input.match(/^\s*(\d+(?:\.\d+)?)\s*(ft|feet|foot|in|inch|inches|[\x27\x22\u2032\u2033])?\s*[x\u00D7]\s*(\d+(?:\.\d+)?)\s*(ft|feet|foot|in|inch|inches|[\x27\x22\u2032\u2033])?\s*$/i);
    if (!match) return null;
    let first = (match[2] || '').toLowerCase();
    let second = (match[4] || '').toLowerCase();
    if (!first && !second) first = second = 'in';
    else if (!first) first = second;
    else if (!second) second = first;
    const feet = unit => ['ft', 'feet', 'foot'].includes(unit) || unit === String.fromCharCode(39) || unit === String.fromCharCode(8242);
    const widthIn = Number(match[1]) * (feet(first) ? 12 : 1);
    const heightIn = Number(match[3]) * (feet(second) ? 12 : 1);
    return (widthIn * heightIn) / 144;
}
function currentUnit(row) {
    const select = $('.to-unit-select', row);
    return select.value === '__other' ? $('.to-unit-custom', row).value.trim() : select.value;
}
function calculateRow(row) {
    const quantity = Number($('.to-quantity', row).value);
    const rate = parseMoney($('.to-rate', row).value);
    const unit = currentUnit(row);
    let totalUnits = null;
    if (validQuantity(quantity)) {
        if (isSft(unit)) {
            const area = parseAreaSqft($('.to-size', row).value);
            if (area !== null) totalUnits = area * quantity;
        } else totalUnits = quantity;
    }
    $('.to-total-units', row).value = totalUnits === null ? '' : formatNumber(totalUnits);
    $('.to-line-total', row).textContent = totalUnits === null || !Number.isFinite(rate) ? '-' : formatMoney(totalUnits * rate);
    updateTotals();
}
function updateTotals() {
    let quantityTotal = 0, unitTotal = 0, amountTotal = 0;
    $$('.to-item-row').forEach(row => {
        const quantity = Number($('.to-quantity', row).value);
        const units = Number($('.to-total-units', row).value);
        const rate = parseMoney($('.to-rate', row).value);
        if ($('.to-name', row).value.trim() && validQuantity(quantity)) quantityTotal += quantity;
        if ($('.to-name', row).value.trim() && Number.isFinite(units) && units > 0) {
            unitTotal += units;
            if (Number.isFinite(rate)) amountTotal += units * rate;
        }
    });
    $('#totalQuantity').textContent = formatQuantity(quantityTotal) || '0';
    $('#totalUnits').textContent = formatNumber(unitTotal) || '0';
    $('#grandTotal').textContent = formatMoney(amountTotal);
}
function makeInput(className, placeholder, type = 'text') {
    const input = document.createElement('input'); input.className = className; input.type = type; input.placeholder = placeholder;
    if (type === 'number') { input.min = '0'; input.step = className === 'to-quantity' ? '0.001' : '0.01'; }
    return input;
}
function makeMultiline(className, placeholder, value = '') {
    const textarea = document.createElement('textarea');
    textarea.className = `to-multiline ${className}`;
    textarea.placeholder = placeholder;
    textarea.rows = 1;
    textarea.value = value;
    return textarea;
}
function resizeMultiline(textarea) {
    if (!textarea?.classList.contains('to-multiline')) return;
    textarea.style.height = 'auto';
    const maxHeight = 72;
    textarea.style.height = `${Math.min(textarea.scrollHeight, maxHeight)}px`;
    textarea.style.overflowY = textarea.scrollHeight > maxHeight ? 'auto' : 'hidden';
}
function addItemRow(data = {}, blank = false) {
    rowNumber++;
    const row = document.createElement('tr'); row.className = 'to-item-row';
    if (data.id) row.dataset.taskOrderItemId = String(data.id);
    const serialCell = document.createElement('td'); serialCell.className = 'to-serial'; serialCell.textContent = String(rowNumber); row.append(serialCell);
    const nameCell = document.createElement('td'); const name = makeMultiline('to-name', 'Item name', data.item_name || ''); name.title = 'Click or type to search saved items'; name.setAttribute('aria-autocomplete', 'list'); name.setAttribute('aria-haspopup', 'listbox'); name.setAttribute('aria-controls', catalogList.id); nameCell.append(name); row.append(nameCell);
    const descriptionCell = document.createElement('td'); const description = makeMultiline('to-description', 'Item details', data.item_description || ''); descriptionCell.append(description); row.append(descriptionCell);
    const sizeCell = document.createElement('td'); const size = makeInput('to-size', 'Size or area'); size.value = data.size_text || ''; sizeCell.append(size); row.append(sizeCell);
    const quantityCell = document.createElement('td'); const quantity = makeInput('to-quantity', 'Qty'); quantity.inputMode = 'decimal'; quantity.autocomplete = 'off'; quantity.value = data.quantity !== undefined ? formatQuantity(data.quantity) : (blank ? '' : '1'); quantityCell.append(quantity); row.append(quantityCell);
    const unitCell = document.createElement('td');
    const unitSelect = document.createElement('select'); unitSelect.className = 'to-unit-select';
    [['Sft', 'Sft'], ['Pcs', 'Pcs'], ['Job', 'Job'], ['__other', 'Other']].forEach(([value, label]) => unitSelect.add(new Option(label, value)));
    const customUnit = makeInput('to-unit-custom', 'Unit'); customUnit.hidden = true; unitCell.append(unitSelect, customUnit); row.append(unitCell);
    const totalCell = document.createElement('td'); const total = makeInput('to-total-units', 'Auto', 'text'); total.readOnly = true; totalCell.append(total); row.append(totalCell);
    const rateCell = document.createElement('td'); const rate = makeInput('to-rate', 'Enter rate'); rate.inputMode = 'decimal'; rate.value = data.unit_rate !== undefined ? formatMoney(data.unit_rate) : (blank ? '' : formatMoney(0)); rateCell.append(rate); row.append(rateCell);
    const amountCell = document.createElement('td'); const amount = document.createElement('span'); amount.className = 'to-line-total'; amount.textContent = '—'; amountCell.append(amount); row.append(amountCell);
    row.dataset.itemNote = String(data.item_note || '');
    const noteCell = document.createElement('td'); const noteButton = document.createElement('button'); noteButton.type = 'button'; noteButton.className = 'button button-secondary to-item-note-button'; noteButton.textContent = row.dataset.itemNote ? 'Edit note' : 'Add note'; noteButton.setAttribute('aria-label', row.dataset.itemNote ? 'Edit item note' : 'Add item note'); noteCell.append(noteButton); row.append(noteCell);
    const removeCell = document.createElement('td'); const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'remove-to-row'; remove.setAttribute('aria-label', 'Remove item'); remove.textContent = '×'; removeCell.append(remove); row.append(removeCell);
    const unit = String(data.unit || 'Sft');
    if (['sft', 'pcs', 'job'].includes(unit.toLowerCase())) unitSelect.value = unit[0].toUpperCase() + unit.slice(1).toLowerCase();
    else { unitSelect.value = '__other'; customUnit.value = unit; customUnit.hidden = false; }
    itemRows.append(row);
    resizeMultiline(name); resizeMultiline(description);
    calculateRow(row);
    return row;
}
function setActiveItemRow(row) {
    if (!row) return;
    $$('.to-item-row').forEach(itemRow => itemRow.classList.toggle('is-active-item-row', itemRow === row));
    activeItemRow = row;
}
function openItemNote(row) {
    if (!row || !itemNoteDialog) return;
    itemNoteRow = row;
    const itemName = $('.to-name', row).value.trim() || `Item ${$('.to-serial', row).textContent}`;
    $('#toItemNoteContext').textContent = `${itemName} - This note is saved only for this item in this Task Order.`;
    itemNoteInput.value = row.dataset.itemNote || '';
    itemNoteDialog.showModal();
    itemNoteInput.focus();
}
function closeItemNote() { itemNoteDialog?.close(); itemNoteRow = null; }
$('#toItemNoteSave')?.addEventListener('click', () => {
    if (!itemNoteRow) return;
    itemNoteRow.dataset.itemNote = itemNoteInput.value.trim();
    const button = $('.to-item-note-button', itemNoteRow);
    button.textContent = itemNoteRow.dataset.itemNote ? 'Edit note' : 'Add note';
    button.setAttribute('aria-label', itemNoteRow.dataset.itemNote ? 'Edit item note' : 'Add item note');
    closeItemNote();
});
$('#toItemNoteCancel')?.addEventListener('click', closeItemNote);
$('#toItemNoteClose')?.addEventListener('click', closeItemNote);
function positionCatalogSuggestions() {
    if (!activeCatalogInput || catalogList.hidden) return;
    const rect = activeCatalogInput.getBoundingClientRect();
    const width = Math.min(Math.max(rect.width, 260), window.innerWidth - 16);
    const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
    catalogList.style.width = `${width}px`;
    catalogList.style.left = `${left}px`;
    const availableBelow = Math.max(80, window.innerHeight - rect.bottom - 12);
    catalogList.style.maxHeight = `${Math.min(260, availableBelow)}px`;
    catalogList.style.top = `${rect.bottom + 4}px`;
    activeCatalogInput.setAttribute('aria-expanded', 'true');
}
function renderCatalogItems(row, query = '') {
    if (!row || Array.from(normalizeCatalogTerm(query)).length < 3) { closeCatalogSuggestions(); return; }
    setActiveItemRow(row);
    activeCatalogInput = $('.to-name', row);
    catalogList.replaceChildren();
    const term = normalizeCatalogTerm(query);
    const matches = catalogItems.filter(item => {
        const name = normalizeCatalogTerm(item.item_name);
        const description = normalizeCatalogTerm(item.description);
        return !term || name.includes(term) || description.includes(term);
    });
    if (!matches.length) {
        const empty = document.createElement('div'); empty.className = 'suggestion-empty';
        empty.textContent = term ? 'No saved items match this search.' : 'No saved items found.';
        catalogList.append(empty);
    } else matches.slice(0, 50).forEach(item => {
        const option = document.createElement('button');
        option.type = 'button'; option.className = 'suggestion-option to-catalog-option';
        option.dataset.value = item.item_name; option.setAttribute('role', 'option');
        const name = document.createElement('strong'); name.textContent = item.item_name;
        const description = document.createElement('span'); description.textContent = item.description || '';
        option.append(name, description);
        option.addEventListener('click', () => selectCatalogItem(item, row));
        catalogList.append(option);
    });
    catalogList.hidden = false;
    positionCatalogSuggestions();
}
function selectCatalogItem(item, row = activeItemRow) {
    if (!row) return;
    const name = $('.to-name', row);
    name.value = item.item_name;
    const description = $('.to-description', row);
    description.value = item.description || '';
    resizeMultiline(name); resizeMultiline(description);
    calculateRow(row);
    addTrailingRowForInput(row, name);
    setActiveItemRow(row);
    closeCatalogSuggestions();
}
function openCatalogForRow(row) {
    if (!row) return;
    renderCatalogItems(row, $('.to-name', row).value);
}
function closeCatalogSuggestions() {
    catalogList.hidden = true;
    catalogList.replaceChildren();
    activeCatalogInput?.setAttribute('aria-expanded', 'false');
    activeCatalogInput = null;
}
function renumberRows() {
    rowNumber = 0;
    $$('.to-item-row').forEach(row => { rowNumber++; $('.to-serial', row).textContent = String(rowNumber); });
}
function ensureTrailingRow() {
    const rows = $$('.to-item-row');
    if (!rows.length) { addItemRow({}, true); return; }
    const lastRow = rows[rows.length - 1];
    const hasItemData = $('.to-name', lastRow).value.trim()
        || $('.to-description', lastRow).value.trim()
        || $('.to-size', lastRow).value.trim()
        || $('.to-unit-custom', lastRow).value.trim()
        || (Number($('.to-quantity', lastRow).value) > 0 && $('.to-quantity', lastRow).value !== '1')
        || (Number($('.to-rate', lastRow).value) > 0);
    if (hasItemData) addItemRow({}, true);
}
function addTrailingRowForInput(row, target) {
    if (row !== itemRows.lastElementChild) return;
    const hasValue = target.matches('.to-unit-select') || String(target.value ?? '').trim() !== '';
    if (hasValue) addItemRow({}, true);
}
function collectItems() {
    return $$('.to-item-row').map(row => ({
        id: row.dataset.taskOrderItemId || '',
        item_name: catalogItems.find(item => item.item_name.normalize('NFKC').toLocaleLowerCase() === $('.to-name', row).value.trim().normalize('NFKC').toLocaleLowerCase())?.item_name || $('.to-name', row).value.trim(),
        item_description: $('.to-description', row).value.trim(),
        item_note: row.dataset.itemNote || '',
        size_text: $('.to-size', row).value.trim(),
        quantity: $('.to-quantity', row).value,
        unit: currentUnit(row),
        unit_rate: Number.isFinite(parseMoney($('.to-rate', row).value)) ? parseMoney($('.to-rate', row).value).toFixed(2) : ''
    })).filter(item => item.item_name || item.item_description || item.size_text);
}

itemRows.addEventListener('keydown', event => {
    const nameField = event.target.closest('.to-name');
    if (!nameField) return;
    const options = [...catalogList.querySelectorAll('.to-catalog-option')];
    if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && !catalogList.hidden && options.length) {
        event.preventDefault();
        const current = options.findIndex(option => option.classList.contains('is-active'));
        const step = event.key === 'ArrowDown' ? 1 : -1;
        const next = current < 0 ? (step > 0 ? 0 : options.length - 1) : (current + step + options.length) % options.length;
        options.forEach((option, index) => { option.classList.toggle('is-active', index === next); option.setAttribute('aria-selected', index === next ? 'true' : 'false'); });
        options[next].scrollIntoView({ block: 'nearest' });
    } else if (event.key === 'Enter' && !catalogList.hidden) {
        const active = options.find(option => option.classList.contains('is-active'));
        const exact = options.find(option => normalizeCatalogTerm(option.dataset.value) === normalizeCatalogTerm(nameField.value));
        if (active || exact) { event.preventDefault(); (active || exact).click(); }
    } else if (event.key === 'Escape' && !catalogList.hidden) {
        event.preventDefault(); closeCatalogSuggestions();
    }
});
itemRows.addEventListener('click', event => {
    const nameField = event.target.closest('.to-name');
    if (nameField) openCatalogForRow(nameField.closest('.to-item-row'));
});
itemRows.addEventListener('focusin', event => {
    const row = event.target.closest('.to-item-row');
    if (!row) return;
    setActiveItemRow(row);
    if (event.target.matches('.to-name')) openCatalogForRow(row);
    if (event.target.matches('.to-rate')) event.target.value = event.target.value.replace(/,/g, '');
});
itemRows.addEventListener('input', event => {
    const nameField = event.target.closest('.to-name');
    if (nameField) renderCatalogItems(nameField.closest('.to-item-row'), nameField.value);
});
document.addEventListener('pointerdown', event => {
    if (catalogList.hidden || catalogList.contains(event.target) || event.target.closest('.to-name')) return;
    closeCatalogSuggestions();
});
window.addEventListener('resize', positionCatalogSuggestions, { passive: true });
window.addEventListener('scroll', positionCatalogSuggestions, true);
itemRows.addEventListener('focusout', event => {
    if (event.target.matches('.to-quantity')) {
        if (validQuantity(event.target.value)) event.target.value = formatQuantity(event.target.value);
        return;
    }
    if (!event.target.matches('.to-rate')) return;
    const value = parseMoney(event.target.value);
    if (event.target.value.trim() && Number.isFinite(value)) event.target.value = formatMoney(value);
});
itemRows.addEventListener('input', event => {
    const row = event.target.closest('.to-item-row');
    if (row) {
        if (event.target.matches('.to-quantity')) {
            let value = event.target.value.replace(/[^\d.]/g, '');
            const dot = value.indexOf('.');
            if (dot >= 0) value = `${value.slice(0, dot)}.${value.slice(dot + 1).replace(/\./g, '').slice(0, 2)}`;
            event.target.value = value;
        }
        resizeMultiline(event.target);
        calculateRow(row);
        addTrailingRowForInput(row, event.target);
    }
});
itemRows.addEventListener('change', event => {
    const row = event.target.closest('.to-item-row');
    if (!row) return;
    if (event.target.matches('.to-unit-select')) {
        $('.to-unit-custom', row).hidden = event.target.value !== '__other';
        if (event.target.value !== '__other') $('.to-unit-custom', row).value = '';
    }
    calculateRow(row);
    addTrailingRowForInput(row, event.target);
});
document.addEventListener('click', event => {
    if (!event.target.closest('.company-input-wrap')) clientResults.hidden = true;
});
itemRows.addEventListener('click', event => {
    const noteButton = event.target.closest('.to-item-note-button');
    if (noteButton) { openItemNote(noteButton.closest('.to-item-row')); return; }
    const remove = event.target.closest('.remove-to-row');
    if (!remove) return;
    const removedRow = remove.closest('tr');
    if (activeItemRow === removedRow) activeItemRow = null;
    removedRow.remove();
    renumberRows(); ensureTrailingRow(); updateTotals();
    if (!activeItemRow) activeItemRow = itemRows.querySelector('.to-item-row');
    if (activeItemRow) setActiveItemRow(activeItemRow);
});
itemRows.addEventListener('dblclick', event => {
    const description = event.target.closest('.to-description');
    if (description) openItemNote(description.closest('.to-item-row'));
});

form.addEventListener('submit', async event => {
    event.preventDefault(); showMessage();
    if (!clientId.value) { showMessage('Select a saved client from the suggestions.', 'error'); clientSearch.focus(); return; }
    const items = collectItems();
    if (!items.length) { showMessage('Add at least one item to this task order.', 'error'); return; }
    if (items.some(item => !item.item_name || !item.unit || !validQuantity(item.quantity) || !Number.isFinite(Number(item.unit_rate)) || Number(item.unit_rate) < 0)) {
        showMessage('Complete each item name, unit, quantity, and unit rate. Quantity can have up to two decimal places.', 'error'); return;
    }
    const button = $('button[type="submit"]', form); button.disabled = true;
    try {
        const data = new FormData(form); data.set('items_json', JSON.stringify(items)); data.set('department_ids', JSON.stringify([...departmentsRoot.querySelectorAll('input:checked')].map(input=>Number(input.value)))); data.set('action', 'save_task_order');
        await request('index.php', { method: 'POST', body: data });
        window.location.href = 'task-orders.php?saved=1';
    } catch (error) { showMessage(error.message, 'error'); }
    finally { button.disabled = false; }
});

async function initialize() {
    try {
        const [clientData, itemData, departmentData] = await Promise.all([
            request('index.php?action=list_task_order_clients'),
            request('index.php?action=list_items&q='),
            request('index.php?action=list_task_order_departments')
        ]);
        clients = clientData.clients;
        catalogItems = itemData.items;
        departments = departmentData.departments;
        departments.forEach(dept => { const label=document.createElement('label'); label.className='to-department-option'; const check=document.createElement('input'); check.type='checkbox'; check.value=dept.id; const name=document.createElement('span'); name.textContent=dept.department_name; label.append(check,name); departmentsRoot.append(label); });
        if (window.taskOrderEditId) {
            const { task_order: order } = await request(`index.php?action=get_task_order&id=${encodeURIComponent(window.taskOrderEditId)}`);
            const savedClient = clients.find(client => Number(client.id) === Number(order.client_id))
                || { id: order.client_id, customer_name: order.customer_name, company_name: order.company_name };
            selectClient(savedClient);
            form.elements.to_number.value = order.to_number || '';
            form.elements.project_name.value = order.project_name;
            form.elements.production_status.value = order.production_status || 'Open';
            const typeSelect=$('#taskOrderType'), otherType=$('#taskOrderTypeOther');
            const knownTypes=['Sample Order','Production Order'];
            if(knownTypes.includes(order.order_type)){typeSelect.value=order.order_type;}else{typeSelect.value='Others';otherType.hidden=false;otherType.value=order.order_type||'';}
            (order.department_ids||[]).forEach(id=>{const input=[...departmentsRoot.querySelectorAll('input')].find(node=>Number(node.value)===Number(id));if(input)input.checked=true;});
            loadDeliveryDateTime(order.delivery_at || '');
            form.elements.delivery_location.value = order.delivery_location || '';
            order.items.forEach(item => addItemRow(item));
            if (order.items.length) addItemRow({}, true);
            else addItemRow();
        } else addItemRow();
        setActiveItemRow(itemRows.querySelector('.to-item-row'));
    } catch (error) { showMessage(error.message, 'error'); }
}
initialize();

$('#taskOrderType').addEventListener('change', event => { const other=$('#taskOrderTypeOther'); other.hidden=event.target.value!=='Others'; other.required=!other.hidden; if(other.hidden)other.value=''; });
