const $ = (s, root = document) => root.querySelector(s);
const itemBody = $('#items'), catalogDialog = $('#challanCatalogDialog'), catalogSearch = $('#challanCatalogSearch'), catalogList = $('#challanCatalogItems');
const editId = Number(window.deliveryChallanEditId || 0);
let orders = [], selected = new Set(), items = [], catalogItems = [], activeRow = null, holdTimer, holdStart;
async function req(url, opt) { const response = await fetch(url, opt); const data = await response.json(); if (!response.ok || !data.success) throw new Error(data.message || 'Request failed'); return data; }
function show(message) { $('#notice').textContent = message; }
function parseArea(value) {
    const text = String(value ?? '').trim();
    const direct = text.match(/^\s*(\d+(?:\.\d+)?)\s*(?:sft|sq\.?\s*ft|sqft|square\s*(?:feet|foot))?\s*$/i);
    if (direct) return Number(direct[1]);
    const m = text.match(/^\s*(\d+(?:\.\d+)?)\s*(ft|feet|foot|in|inch|inches)?\s*[x×]\s*(\d+(?:\.\d+)?)\s*(ft|feet|foot|in|inch|inches)?\s*$/i);
    if (!m) return null;
    let a = (m[2] || '').toLowerCase(), b = (m[4] || '').toLowerCase();
    if (!a && !b) a = b = 'in'; else if (!a) a = b; else if (!b) b = a;
    const feet = unit => ['ft', 'feet', 'foot'].includes(unit);
    return Number(m[1]) * (feet(a) ? 12 : 1) * Number(m[3]) * (feet(b) ? 12 : 1) / 144;
}
function calculateUnits(item) {
    const qty = Number(item.quantity); if (!Number.isFinite(qty) || qty <= 0) return null;
    const unit = String(item.unit || '').trim().toLowerCase().replace(/[.\s]/g, '');
    if (['sft', 'sqft'].includes(unit)) { const area = parseArea(item.size_text); return area === null ? null : Math.round((area * qty + Number.EPSILON) * 1000) / 1000; }
    return Math.round((qty + Number.EPSILON) * 1000) / 1000;
}
function resize(field) { field.style.height = 'auto'; field.style.height = `${Math.min(field.scrollHeight, 72)}px`; }
function cell(row, text, className = '') { const td = document.createElement('td'); if (className) td.className = className; td.textContent = text || ''; row.append(td); return td; }
function renderItems() {
    itemBody.replaceChildren();
    if (!items.length) { const tr = document.createElement('tr'); cell(tr, 'Select Task Orders or add an item.', 'empty-row').colSpan = 8; itemBody.append(tr); updateTotals(); return; }
    items.forEach((item, index) => {
        const row = document.createElement('tr'); row.className = 'to-item-row'; row.dataset.index = String(index); if (item.task_order_item_id) row.dataset.sourceItemId = String(item.task_order_item_id);
        cell(row, item.to_number || item.project_name || 'New item', 'to-serial');
        for (const [key, placeholder, cls] of [['item_name', 'Item name', 'to-name'], ['item_description', 'Description', 'to-description'], ['size_text', 'Size', 'to-size']]) {
            const td = document.createElement('td'), input = document.createElement('textarea'); input.className = `to-multiline ${cls}`; input.rows = 1; input.placeholder = placeholder; input.value = item[key] || ''; input.setAttribute('aria-label', placeholder); resize(input);
            input.addEventListener('input', () => { item[key] = input.value; resize(input); recalc(); }); td.append(input); row.append(td);
        }
        const qtyCell = document.createElement('td'), qty = document.createElement('input'); qty.className = 'to-quantity'; qty.type = 'number'; qty.min = '0'; qty.step = '0.01'; qty.value = item.quantity ?? ''; qty.setAttribute('aria-label', 'Quantity'); qtyCell.append(qty); row.append(qtyCell);
        const unitCell = document.createElement('td'), unit = document.createElement('select'); unit.className = 'to-unit-select'; [['Sft','Sft'],['Pcs','Pcs'],['Job','Job'],['__other','Other']].forEach(([value,label]) => unit.add(new Option(label,value)));
        const custom = document.createElement('input'); custom.className = 'to-unit-custom'; custom.placeholder = 'Unit'; const saved = String(item.unit || 'Sft'); const known = ['Sft','Pcs','Job'].find(v => v.toLowerCase() === saved.toLowerCase()); if (known) unit.value = known; else { unit.value = '__other'; custom.value = saved; } custom.hidden = unit.value !== '__other'; unitCell.append(unit, custom); row.append(unitCell);
        const totalCell = document.createElement('td'), total = document.createElement('input'); total.type = 'text'; total.readOnly = true; total.className = 'to-quantity'; totalCell.append(total); row.append(totalCell);
        const removeCell = document.createElement('td'), remove = document.createElement('button'); remove.type = 'button'; remove.className = 'remove-to-row'; remove.textContent = '×'; remove.title = 'Remove item'; remove.onclick = () => { items.splice(index, 1); renderItems(); }; removeCell.append(remove); row.append(removeCell);
        const recalc = () => { item.quantity = qty.value; item.unit = unit.value === '__other' ? custom.value.trim() : unit.value; const value = calculateUnits(item); item.total_units = value === null ? '' : value; total.value = value === null ? '' : String(value); updateTotals(); };
        qty.addEventListener('input', recalc); unit.addEventListener('change', () => { custom.hidden = unit.value !== '__other'; if (unit.value !== '__other') custom.value = ''; recalc(); }); custom.addEventListener('input', recalc); recalc(); itemBody.append(row);
    });
    updateTotals();
}
function updateTotals() { let sum = 0, count = 0; items.forEach(item => { const value = Number(item.total_units); if (Number.isFinite(value)) sum += value; if (String(item.item_name || '').trim()) count++; }); $('#itemCount').textContent = String(count); $('#totalUnits').textContent = sum.toLocaleString('en-US', { maximumFractionDigits: 3 }); }
function renderCatalog() {
    catalogList.replaceChildren(); const term = catalogSearch.value.trim().toLocaleLowerCase();
    const matches = catalogItems.filter(item => `${item.item_name || ''} ${item.description || ''}`.toLocaleLowerCase().includes(term));
    if (!matches.length) { const empty = document.createElement('div'); empty.className = 'suggestion-empty'; empty.textContent = catalogItems.length ? 'No saved items match this search.' : 'No saved items found.'; catalogList.append(empty); return; }
    matches.forEach(item => { const button = document.createElement('button'); button.type = 'button'; button.className = 'suggestion-option to-catalog-option'; const name = document.createElement('strong'); name.textContent = item.item_name; const description = document.createElement('span'); description.textContent = item.description || ''; button.append(name, description); button.onclick = () => { if (!activeRow) return; const target = items[Number(activeRow.dataset.index)]; target.item_name = item.item_name; target.item_description = item.description || ''; if (item.unit) target.unit = item.unit; catalogDialog.close(); renderItems(); const nameInput = $('.to-name', itemBody.querySelector(`[data-index="${activeRow.dataset.index}"]`) || itemBody.lastElementChild); nameInput?.focus(); }; catalogList.append(button); });
}
function openCatalog(row) { if (!row || catalogDialog.open) return; activeRow = row; catalogSearch.value = ''; $('#challanCatalogTarget').textContent = `Choose a saved item for ${$('.to-name', row).value || 'this row'}`; renderCatalog(); catalogDialog.showModal(); catalogSearch.focus(); }
itemBody.addEventListener('pointerdown', event => { const name = event.target.closest('.to-name'); if (!name) return; const row = name.closest('.to-item-row'); activeRow = row; holdStart = { x: event.clientX, y: event.clientY }; clearTimeout(holdTimer); holdTimer = setTimeout(() => openCatalog(row), 650); });
document.addEventListener('pointermove', event => { if (holdStart && Math.hypot(event.clientX - holdStart.x, event.clientY - holdStart.y) > 12) { clearTimeout(holdTimer); holdStart = null; } });
['pointerup','pointercancel'].forEach(name => document.addEventListener(name, () => { clearTimeout(holdTimer); holdStart = null; }));
itemBody.addEventListener('keydown', event => { const name = event.target.closest('.to-name'); if (name && (event.key === 'F2' || (event.altKey && event.key === 'ArrowDown'))) { event.preventDefault(); openCatalog(name.closest('.to-item-row')); } });
catalogSearch.addEventListener('input', renderCatalog); $('#closeChallanCatalog').onclick = () => catalogDialog.close(); catalogDialog.addEventListener('click', event => { if (event.target === catalogDialog) catalogDialog.close(); });
$('#addRow').onclick = () => { items.push({ item_name:'', item_description:'', size_text:'', quantity:1, unit:'Sft', total_units:'' }); renderItems(); $('.to-name', itemBody.lastElementChild)?.focus(); };
async function loadItems() { if (!selected.size) { items = []; renderItems(); return; } const data = await req(`index.php?action=get_delivery_task_order_items&ids=${encodeURIComponent([...selected].join(','))}`); items = data.items.map(item => ({...item, quantity:Number(item.quantity), total_units:Number(item.total_units)})); renderItems(); }
async function initialize() {
    try {
        [orders, catalogItems] = [(await req('index.php?action=list_delivery_task_orders')).task_orders, (await req('index.php?action=list_items')).items];
        const root = $('#orders'); root.replaceChildren();
        orders.forEach(order => { const label = document.createElement('label'); label.className='bill-to-option'; const check = document.createElement('input'); check.type='checkbox'; check.value=order.id; const body=document.createElement('span'); body.className='bill-to-option-body'; const title=document.createElement('strong'); title.textContent=`${order.to_number || 'No TO number'} · ${order.project_name}`; const small=document.createElement('small'); small.textContent=`${order.customer_name} · ${order.company_name || ''}`; body.append(title,small); label.append(check,body); root.append(label); });
        if (editId) { const challan=(await req(`index.php?action=get_delivery_challan&id=${editId}`)).challan; document.getElementById("challanSubject").value=challan.subject||""; challan.task_orders.forEach(to=>{selected.add(String(to.id));const c=[...root.querySelectorAll('input')].find(input=>input.value===String(to.id));if(c){c.checked=true;c.disabled=true;}}); items=challan.items.map(item=>({...item,quantity:Number(item.quantity),total_units:Number(item.total_units)})); $('#reasonWrap').hidden=false; renderItems(); }
        else { const initial=new URLSearchParams(location.search).get('task_order_id'); if(initial){selected.add(initial);const c=[...root.querySelectorAll('input')].find(input=>input.value===initial);if(c)c.checked=true;await loadItems();} }
        root.addEventListener('change', async event => { const input=event.target.closest('input[type=checkbox]');if(!input)return; if(input.checked)selected.add(input.value);else selected.delete(input.value);const companies=new Set(orders.filter(order=>selected.has(String(order.id))).map(order=>String(order.company_id ?? `client-${order.client_id}`)));if(companies.size>1){selected.delete(input.value);input.checked=false;show('A challan can only combine Task Orders from the same company.');return;}show('');if(!editId)try{await loadItems()}catch(error){show(error.message)} });
    } catch(error) { show(error.message); }
}
$('#save').onclick = async () => { try { if(!document.getElementById("challanSubject").value.trim())throw Error("Enter a subject for this Delivery Challan.");if(!selected.size)throw Error('Select at least one Task Order.');if(!items.length)throw Error('Add at least one item.');if(editId&&!$('#editReason').value.trim())throw Error('Write the reason for editing this Delivery Challan.');for(const item of items){const total=calculateUnits(item);if(!String(item.item_name||'').trim()||!String(item.unit||'').trim()||total===null)throw Error('Each item needs a name, unit, valid quantity, and a valid size for Sft.');item.total_units=total;}const body=new FormData();body.set('action',editId?'update_delivery_challan':'save_delivery_challan');body.set('task_order_ids',[...selected].join(','));body.set('subject',document.getElementById('challanSubject').value.trim());body.set('items_json',JSON.stringify(items));if(editId){body.set('challan_id',String(editId));body.set('edit_reason',$('#editReason').value.trim());}const result=await req('index.php',{method:'POST',body});location.href=`delivery-challan-view.php?id=${editId||result.id}`;}catch(error){show(error.message); } };
initialize();
