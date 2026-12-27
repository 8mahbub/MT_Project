const $ = (selector, root = document) => root.querySelector(selector);
const taskOrderList = $('#billTaskOrderList');
const itemRows = $('#billItemRows');
const selectedTaskOrderIds = new Set();
let orders = [];
let sourceItems = [];
let billItems = [];
let manualItems = [];
let removedGroups = new Set();
let savedItems = [];
let activeManualIndex = -1;
const catalogDialog = $('#billCatalogDialog'), catalogSearch = $('#billCatalogSearch'), catalogList = $('#billCatalogItems');
let searchTimer;
let loadToken = 0;
let activeCompanyId = '';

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
function parseMoney(value) { return Number(String(value ?? '').replace(/,/g, '').trim()); }
function formatQuantity(value) { return Number(value).toLocaleString('en-US', { maximumFractionDigits: 2, useGrouping: false }); }
function validQuantity(value) {
    const amount = Number(value);
    return Number.isFinite(amount) && amount > 0 && Math.abs(amount * 100 - Math.round(amount * 100)) < 1e-8;
}
function validRate(value) {
    const amount = parseMoney(value);
    return Number.isFinite(amount) && amount >= 0 && Math.abs(amount * 100 - Math.round(amount * 100)) < 1e-8;
}
function cell(row, value, className = '') {
    const td = document.createElement('td');
    if (className) td.className = className;
    td.textContent = value === '' || value === null || value === undefined ? '-' : String(value);
    row.append(td);
    return td;
}
function selectedCompanyId() {
    const first = orders.find(order => selectedTaskOrderIds.has(String(order.id)));
    return first ? String(first.company_id) : '';
}
function showBillMessage(text) {
    const message = $('#billMessage');
    message.textContent = text;
    message.className = `form-message${text ? ' error' : ''}`;
}
function renderCompanyFilters() {
    const filters = $('#billCompanyFilters');
    const companies = new Map();
    orders.forEach(order => {
        const id = String(order.company_id || '');
        if (!id) return;
        if (!companies.has(id)) companies.set(id, { id, name: order.company_name || 'Company', count: 0 });
        companies.get(id).count++;
    });
    filters.replaceChildren();
    const addFilter = (id, name, count = null) => {
        const button = document.createElement('button');
        button.type = 'button'; button.className = `bill-company-filter${activeCompanyId === id ? ' active' : ''}`;
        button.dataset.companyId = id;
        button.textContent = count === null ? name : `${name} (${count})`;
        filters.append(button);
    };
    addFilter('', 'All companies');
    companies.forEach(company => addFilter(company.id, company.name, company.count));
}
function renderTaskOrders() {
    const term = $('#billTaskOrderSearch').value.trim().toLocaleLowerCase();
    const companyId = selectedCompanyId();
    const matches = orders.filter(order => (!activeCompanyId || String(order.company_id) === activeCompanyId)
        && `${order.to_number || ''} ${order.project_name} ${order.customer_name} ${order.company_name || ''}`.toLocaleLowerCase().includes(term));
    $('#billTaskOrderCount').textContent = `${matches.length} available`;
    taskOrderList.replaceChildren();
    if (!matches.length) {
        const empty = document.createElement('div'); empty.className = 'empty-row';
        empty.textContent = orders.length ? 'No task orders matched this company filter and search.' : 'No task orders have unbilled quantities.';
        taskOrderList.append(empty); return;
    }
    matches.forEach(order => {
        const label = document.createElement('label'); label.className = 'bill-to-option';
        const checkbox = document.createElement('input'); checkbox.type = 'checkbox'; checkbox.value = order.id;
        checkbox.checked = selectedTaskOrderIds.has(String(order.id));
        checkbox.disabled = Boolean(companyId && companyId !== String(order.company_id) && !checkbox.checked);
        const body = document.createElement('span'); body.className = 'bill-to-option-body';
        const title = document.createElement('strong'); title.textContent = `${order.to_number ? `${order.to_number} · ` : ''}${order.project_name}`;
        const contact = document.createElement('span'); contact.className = 'bill-to-client'; contact.textContent = `Contact: ${order.customer_name}`;
        const pending = document.createElement('small'); pending.textContent = `${Number(order.pending_item_count)} pending item lines · ${formatQuantity(order.pending_quantity)} units remaining`;
        body.append(title, contact, pending); label.append(checkbox, body); taskOrderList.append(label);
    });
}
function groupingKey(item) {
    const normalize = value => String(value || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase();
    return [item.item_name, item.item_description, item.size_text, item.unit].map(normalize).join('\u001f');
}
function makeGroups(items) {
    const groups = new Map();
    items.forEach(item => {
        const key = groupingKey(item);
        if (!groups.has(key)) groups.set(key, {
            item_name: item.item_name, item_description: item.item_description || '', size_text: item.size_text || '', unit: item.unit,
            sources: [], ordered_quantity: 0, billed_quantity: 0, remaining_quantity: 0, unit_rate: 0, task_order_references: [], task_order_records: []
        });
        const group = groups.get(key);
        const source = {
            id: Number(item.id), task_order_id: Number(item.task_order_id), to_number: item.to_number || '', project_name: item.project_name,
            ordered_quantity: Number(item.ordered_quantity), billed_quantity: Number(item.billed_quantity), remaining_quantity: Number(item.remaining_quantity),
            total_units: Number(item.total_units), unit_rate: Number(item.unit_rate)
        };
        if (source.remaining_quantity > 0) group.sources.push(source);
        group.ordered_quantity += source.ordered_quantity;
        group.billed_quantity += source.billed_quantity;
        group.remaining_quantity += source.remaining_quantity;
        group.unit_rate = Math.max(group.unit_rate, source.unit_rate);
        const reference = source.to_number || source.project_name;
        if (reference && !group.task_order_references.includes(reference)) group.task_order_references.push(reference);
        if (reference && !group.task_order_records.some(record => Number(record.id) === source.task_order_id)) group.task_order_records.push({ id: source.task_order_id, label: reference });
    });
    return [...groups.values()].filter(group => group.remaining_quantity > 0);
}
function allocatedSources(group, quantity) {
    let left = quantity;
    const allocations = [];
    group.sources.forEach(source => {
        if (left <= 0) return;
        const taken = Math.min(source.remaining_quantity, left);
        if (taken > 0) allocations.push({ source, quantity: Math.round(taken * 100) / 100 });
        left = Math.round((left - taken) * 100) / 100;
    });
    return { allocations, unallocated: Math.max(0, left) };
}
function allocationAmount(allocations, rate) {
    return allocations.reduce((sum, allocation) => {
        const ordered = allocation.source.ordered_quantity;
        const perQuantity = ordered > 0 ? allocation.source.total_units / ordered : 0;
        const units = Math.round(perQuantity * allocation.quantity * 1000) / 1000;
        return sum + Math.round(units * rate * 100) / 100;
    }, 0);
}
function manualUnits(item) {
    const qty=Number(item.quantity); if(!Number.isFinite(qty)||qty<=0)return null;
    if(String(item.unit||'').toLowerCase()==='sft') { const size=String(item.size_text||'').trim(); const d=size.match(/^(\d+(?:\.\d+)?)$/); if(d)return Math.round(Number(d[1])*qty*1000)/1000; const m=size.match(/^(\d+(?:\.\d+)?)\s*(ft|feet|foot|in|inch|inches|['"])?\s*[x×]\s*(\d+(?:\.\d+)?)\s*(ft|feet|foot|in|inch|inches|['"])?$/i); if(!m)return null;let a=(m[2]||'').toLowerCase(),b=(m[4]||'').toLowerCase();if(!a&&!b)a=b='in';else if(!a)a=b;else if(!b)b=a;const feet=u=>['ft','feet','foot',"'"].includes(u);return Math.round(Number(m[1])*(feet(a)?12:1)*Number(m[3])*(feet(b)?12:1)/144*qty*1000)/1000; }
    return Math.round(qty*1000)/1000;
}
function removeButton(row, click) { const td=document.createElement('td'),button=document.createElement('button');button.type='button';button.className='remove-to-row';button.textContent='×';button.title='Remove item';button.onclick=click;td.append(button);row.append(td); }
function updateTotals() {
    let total = 0;
    let count = 0;
    itemRows.querySelectorAll('.bill-item-row').forEach(row => {
        const manual = row.dataset.kind === 'manual';
        const group = manual ? manualItems[Number(row.dataset.manualIndex)] : billItems[Number(row.dataset.groupIndex)];
        if (!group || (!manual && removedGroups.has(Number(row.dataset.groupIndex)))) return;
        const qtyInput = $('.bill-qty', row);
        const rateInput = $('.bill-rate', row);
        const qty = qtyInput.value.trim() === '' ? 0 : Number(qtyInput.value);
        const rate = parseMoney(rateInput.value);
        const validQty = qty === 0 || (validQuantity(qtyInput.value) && (manual || qty <= group.remaining_quantity));
        const validUnitRate = validRate(rateInput.value);
        qtyInput.classList.toggle('input-error', !validQty);
        rateInput.classList.toggle('input-error', !validUnitRate);
        const allocation = manual ? null : (validQty && qty > 0 ? allocatedSources(group, qty) : { allocations: [], unallocated: 0 });
        const amount = validUnitRate ? (manual ? Math.round((manualUnits(group) || 0) * rate * 100) / 100 : allocationAmount(allocation.allocations, rate)) : 0;
        $('.bill-line-amount', row).textContent = qty > 0 && validQty && validUnitRate ? formatMoney(amount) : '-';
        if (qty > 0 && validQty && validUnitRate) { total += amount; count++; }
    });
    $('#billGrandTotal').textContent = formatMoney(total);
    $('#billItemCount').textContent = String(count);
}
function renderBillItems() {
    billItems = makeGroups(sourceItems);
    itemRows.replaceChildren();
    if (!billItems.length) {
        if (!manualItems.length) { const tr = document.createElement('tr');
        cell(tr, selectedTaskOrderIds.size ? 'No pending items found for the selected task orders.' : 'Select a task order to load its pending items.', 'empty-row').colSpan = 12;
        itemRows.append(tr); }
    }
    billItems.forEach((item, index) => {
        const tr = document.createElement('tr'); tr.className = 'bill-item-row'; tr.dataset.groupIndex = String(index); tr.dataset.kind='group';
        const referenceCell=cell(tr,'','bill-to-cell');
        item.task_order_records.forEach((record,index)=>{if(index)referenceCell.append(document.createTextNode(', '));const link=document.createElement('a');link.href=`task-order-view.php?id=${encodeURIComponent(record.id)}`;link.textContent=record.label;referenceCell.append(link)});
        cell(tr, item.item_name);
        cell(tr, item.item_description);
        cell(tr, item.size_text);
        cell(tr, formatQuantity(item.ordered_quantity), 'bill-number-cell');
        cell(tr, formatQuantity(item.billed_quantity), 'bill-number-cell');
        cell(tr, formatQuantity(item.remaining_quantity), 'bill-number-cell');
        const qtyCell = document.createElement('td'); qtyCell.className = 'bill-number-cell';
        const qty = document.createElement('input'); qty.type = 'text'; qty.inputMode = 'decimal'; qty.autocomplete = 'off'; qty.className = 'bill-qty'; qty.value = formatQuantity(item.remaining_quantity); qty.setAttribute('aria-label', `Quantity to bill for ${item.item_name}`); qtyCell.append(qty); tr.append(qtyCell);
        cell(tr, item.unit, 'bill-number-cell');
        const rateCell = document.createElement('td'); rateCell.className = 'bill-number-cell';
        const rate = document.createElement('input'); rate.type = 'text'; rate.inputMode = 'decimal'; rate.autocomplete = 'off'; rate.className = 'bill-rate'; rate.value = formatMoney(item.unit_rate); rate.setAttribute('aria-label', `Unit rate for ${item.item_name}`); rateCell.append(rate); tr.append(rateCell);
        const amount = document.createElement('td'); amount.className = 'bill-line-amount bill-money-cell'; amount.textContent = '-'; tr.append(amount);
        removeButton(tr,()=>{removedGroups.add(index);tr.hidden=true;updateTotals()});
        itemRows.append(tr);
    });
    manualItems.forEach((item,index)=>renderManualRow(item,index));
    updateTotals();
}
function renderManualRow(item,index) {
    const tr=document.createElement('tr');tr.className='bill-item-row';tr.dataset.kind='manual';tr.dataset.manualIndex=String(index);
    const source=orders.find(order=>selectedTaskOrderIds.has(String(order.id)));const ref=cell(tr,'');if(source){const link=document.createElement('a');link.href=`task-order-view.php?id=${encodeURIComponent(source.id)}`;link.textContent=`${source.to_number||source.project_name} (Manual)`;ref.append(link)}else ref.textContent='Manual item';
    const makeField=(key,placeholder,tag='input')=>{const td=document.createElement('td'),field=document.createElement(tag);field.className=`bill-manual-input bill-manual-${key}`;field.placeholder=placeholder;field.value=item[key]||'';field.addEventListener('input',()=>{item[key]=field.value;updateTotals()});td.append(field);tr.append(td);return field};
    makeField('item_name','Item name');makeField('item_description','Description','textarea');makeField('size_text','Size');
    cell(tr,'—','bill-number-cell');cell(tr,'—','bill-number-cell');cell(tr,'—','bill-number-cell');
    const qd=document.createElement('td'),qty=document.createElement('input');qty.className='bill-qty';qty.value=item.quantity||1;qd.append(qty);tr.append(qd);
    const ud=document.createElement('td'),unit=document.createElement('select');unit.className='bill-manual-unit';[['Sft','Sft'],['Pcs','Pcs'],['Job','Job'],['Other','Other']].forEach(([v,l])=>unit.add(new Option(l,v)));const other=document.createElement('input');other.className='bill-manual-unit-other';other.placeholder='Unit';const preset=['Sft','Pcs','Job'].includes(item.unit)?item.unit:'Other';unit.value=preset;if(preset==='Other')other.value=item.unit||'';other.hidden=preset!=='Other';ud.append(unit,other);tr.append(ud);
    const rd=document.createElement('td'),rate=document.createElement('input');rate.className='bill-rate';rate.value=formatMoney(item.unit_rate||0);rd.append(rate);tr.append(rd);
    const amount=document.createElement('td');amount.className='bill-line-amount bill-money-cell';amount.textContent='-';tr.append(amount);
    const recalc=()=>{item.quantity=qty.value;item.unit=unit.value==='Other'?other.value.trim():unit.value;item.unit_rate=rate.value;item.total_units=manualUnits(item);updateTotals()};qty.oninput=recalc;unit.onchange=()=>{other.hidden=unit.value!=='Other';if(unit.value!=='Other')other.value='';recalc()};other.oninput=recalc;rate.oninput=recalc;removeButton(tr,()=>{manualItems.splice(index,1);renderBillItems()});itemRows.append(tr);recalc();
}
async function loadSelectedItems() {
    const token = ++loadToken;
    const ids = [...selectedTaskOrderIds];
    if (!ids.length) { sourceItems = []; renderBillItems(); return; }
    try {
        const data = await request(`index.php?action=get_billable_task_order_items&ids=${encodeURIComponent(ids.join(','))}`);
        if (token !== loadToken) return;
        const orderRank = new Map(ids.map((id, index) => [String(id), index]));
        sourceItems = data.items.sort((a, b) => (orderRank.get(String(a.task_order_id)) ?? 0) - (orderRank.get(String(b.task_order_id)) ?? 0)
            || Number(a.serial_no) - Number(b.serial_no) || Number(a.id) - Number(b.id));
        renderBillItems();
    } catch (error) { $('#billMessage').textContent = error.message; $('#billMessage').className = 'form-message error'; }
}
taskOrderList.addEventListener('change', event => {
    const checkbox = event.target.closest('input[type="checkbox"]');
    if (!checkbox) return;
    const order = orders.find(row => String(row.id) === checkbox.value);
    if (!order) return;
    const selectedCompany = selectedCompanyId();
    if (checkbox.checked && selectedCompany && selectedCompany !== String(order.company_id)) {
        checkbox.checked = false; showBillMessage('A bill can include task orders from one company. Clear the selection to switch companies.'); return;
    }
    if (checkbox.checked) selectedTaskOrderIds.add(checkbox.value); else selectedTaskOrderIds.delete(checkbox.value);
    showBillMessage(''); renderCompanyFilters(); renderTaskOrders(); loadSelectedItems();
});
$('#billCompanyFilters').addEventListener('click', event => {
    const button = event.target.closest('[data-company-id]');
    if (!button) return;
    const nextCompany = button.dataset.companyId;
    const selectedCompany = selectedCompanyId();
    if (nextCompany && selectedCompany && nextCompany !== selectedCompany) { showBillMessage('Clear the current task order selection before switching to another company.'); return; }
    activeCompanyId = nextCompany; showBillMessage(''); renderCompanyFilters(); renderTaskOrders();
});
$('#selectVisibleTaskOrders').addEventListener('click', () => {
    const companyToSelect = activeCompanyId || selectedCompanyId();
    if (!companyToSelect) { showBillMessage('Choose a company filter before selecting all its task orders.'); return; }
    orders.filter(order => String(order.company_id) === companyToSelect).forEach(order => selectedTaskOrderIds.add(String(order.id)));
    showBillMessage(''); renderCompanyFilters(); renderTaskOrders(); loadSelectedItems();
});
$('#clearTaskOrders').addEventListener('click', () => { selectedTaskOrderIds.clear(); showBillMessage(''); renderCompanyFilters(); renderTaskOrders(); loadSelectedItems(); });
$('#billTaskOrderSearch').addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(renderTaskOrders, 150); });
$('#addBillItem').addEventListener('click',()=>{manualItems.push({item_name:'',item_description:'',size_text:'',quantity:1,unit:'Pcs',unit_rate:0});renderBillItems();$('.bill-manual-item_name',itemRows.lastElementChild)?.focus();});
function renderSavedItems(){catalogList.replaceChildren();const term=catalogSearch.value.trim().toLocaleLowerCase();const matches=savedItems.filter(item=>`${item.item_name||''} ${item.description||''}`.toLocaleLowerCase().includes(term));if(!matches.length){const empty=document.createElement('div');empty.className='suggestion-empty';empty.textContent=savedItems.length?'No saved items match this search.':'No saved items found.';catalogList.append(empty);return;}matches.forEach(item=>{const button=document.createElement('button');button.type='button';button.className='suggestion-option to-catalog-option';const name=document.createElement('strong');name.textContent=item.item_name;const description=document.createElement('span');description.textContent=item.description||'';button.append(name,description);button.onclick=()=>{const target=manualItems[activeManualIndex];if(!target)return;target.item_name=item.item_name;target.item_description=item.description||'';if(item.unit)target.unit=item.unit;catalogDialog.close();renderBillItems();$('.bill-manual-item_name',itemRows.querySelector(`[data-manual-index="${activeManualIndex}"]`))?.focus();};catalogList.append(button);});}
function openBillCatalog(row){activeManualIndex=Number(row.dataset.manualIndex);$('#billCatalogTarget').textContent=`Choose an item for ${$('.bill-manual-item_name',row).value||'this row'}`;catalogSearch.value='';renderSavedItems();catalogDialog.showModal();catalogSearch.focus();}
itemRows.addEventListener('pointerdown',event=>{if(!event.target.matches('.bill-manual-item_name'))return;const row=event.target.closest('[data-kind="manual"]');activeManualIndex=Number(row.dataset.manualIndex);clearTimeout(window.billCatalogHold);window.billCatalogHold=setTimeout(()=>openBillCatalog(row),650);});
document.addEventListener('pointerup',()=>clearTimeout(window.billCatalogHold));itemRows.addEventListener('keydown',event=>{if(event.target.matches('.bill-manual-item_name')&&(event.key==='F2'||(event.altKey&&event.key==='ArrowDown'))){event.preventDefault();openBillCatalog(event.target.closest('[data-kind="manual"]'));}});
catalogSearch.addEventListener('input',renderSavedItems);$('#closeBillCatalog').addEventListener('click',()=>catalogDialog.close());catalogDialog.addEventListener('click',event=>{if(event.target===catalogDialog)catalogDialog.close();});
itemRows.addEventListener('focusin', event => { if (event.target.matches('.bill-rate')) event.target.value = event.target.value.replace(/,/g, ''); });
itemRows.addEventListener('input', event => {
    if (event.target.matches('.bill-qty')) {
        let value = event.target.value.replace(/[^\d.]/g, '');
        const dot = value.indexOf('.');
        if (dot >= 0) value = `${value.slice(0, dot)}.${value.slice(dot + 1).replace(/\./g, '').slice(0, 2)}`;
        event.target.value = value;
    } else if (event.target.matches('.bill-rate')) {
        let value = event.target.value.replace(/[^\d.]/g, '');
        const dot = value.indexOf('.');
        if (dot >= 0) value = `${value.slice(0, dot)}.${value.slice(dot + 1).replace(/\./g, '').slice(0, 2)}`;
        event.target.value = value;
    } else return;
    updateTotals();
});
itemRows.addEventListener('focusout', event => {
    if (event.target.matches('.bill-qty') && validQuantity(event.target.value)) event.target.value = formatQuantity(event.target.value);
    if (event.target.matches('.bill-rate') && validRate(event.target.value)) event.target.value = formatMoney(parseMoney(event.target.value));
    updateTotals();
});
$('#billForm').addEventListener('submit', async event => {
    event.preventDefault();
    const message = $('#billMessage'); message.textContent = ''; message.className = 'form-message';
    if (!selectedTaskOrderIds.size) { message.textContent = 'Select at least one task order.'; message.classList.add('error'); return; }
    const billLines = [];
    let invalid = false;
    itemRows.querySelectorAll('.bill-item-row').forEach(row => {
        if(row.dataset.kind==='group'&&removedGroups.has(Number(row.dataset.groupIndex)))return;
        if(row.dataset.kind==='manual'){const item=manualItems[Number(row.dataset.manualIndex)],qtyValue=$('.bill-qty',row).value,rateValue=$('.bill-rate',row).value,qty=Number(qtyValue),rate=parseMoney(rateValue);if(!String(item.item_name||'').trim()||!String(item.unit||'').trim()||!validQuantity(qtyValue)||qty<=0||!validRate(rateValue)||manualUnits(item)===null){invalid=true;return;}billLines.push({manual:true,task_order_id:[...selectedTaskOrderIds][0],item_name:item.item_name.trim(),item_description:item.item_description.trim(),size_text:item.size_text.trim(),quantity:qty,unit:item.unit,total_units:manualUnits(item),unit_rate:rate});return;}
        const group = billItems[Number(row.dataset.groupIndex)];
        const value = $('.bill-qty', row).value;
        const qty = value === '' ? 0 : Number(value);
        const rateValue = $('.bill-rate', row).value;
        const rate = parseMoney(rateValue);
        if ((qty > 0 && (!validQuantity(value) || qty > group.remaining_quantity)) || qty < 0 || !validRate(rateValue)) { invalid = true; return; }
        if (qty <= 0) return;
        const allocation = allocatedSources(group, qty);
        if (allocation.unallocated > 0.001) { invalid = true; return; }
        allocation.allocations.forEach(part => billLines.push({ task_order_item_id: part.source.id, quantity: part.quantity, unit_rate: rate }));
    });
    if (invalid) { message.textContent = 'Check each quantity and unit rate. Quantities must not exceed the pending total; rates can use up to two decimal places.'; message.classList.add('error'); return; }
    if (!billLines.length) { message.textContent = 'Enter at least one quantity to bill.'; message.classList.add('error'); return; }
    const button = $('button[type="submit"]', event.currentTarget); button.disabled = true;
    try {
        const body = new FormData();
        body.set('po_number', $('#billPoNumber').value.trim()); body.set('action', 'save_bill'); body.set('bill_number', $('#billNumber').value.trim()); body.set('subject', $('#billSubject').value.trim()); body.set('task_order_ids', [...selectedTaskOrderIds].join(',')); body.set('items_json', JSON.stringify(billLines));
        const result = await request('index.php', { method: 'POST', body });
        window.location.href = `bill-view.php?id=${encodeURIComponent(result.id)}&saved=1`;
    } catch (error) { message.textContent = error.message; message.classList.add('error'); }
    finally { button.disabled = false; }
});
async function initialize() {
    try {
        savedItems=(await request('index.php?action=list_items')).items;
        const data = await request('index.php?action=list_billable_task_orders');
        orders = data.task_orders;
        const requestedOrderId = new URLSearchParams(window.location.search).get('task_order_id');
        const requestedOrder = requestedOrderId ? orders.find(order => String(order.id) === String(requestedOrderId)) : null;
        if (requestedOrder) { selectedTaskOrderIds.add(String(requestedOrder.id)); activeCompanyId = String(requestedOrder.company_id || ''); }
        renderCompanyFilters(); renderTaskOrders();
        if (requestedOrder) await loadSelectedItems();
        else if (requestedOrderId) showBillMessage('This Task Order has no pending quantity to bill. You can choose another available Task Order.');
    } catch (error) { taskOrderList.textContent = error.message; }
}
initialize();
