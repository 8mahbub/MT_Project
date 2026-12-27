const $ = (selector, root = document) => root.querySelector(selector);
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
function formatQuantity(value) { return Number(value).toLocaleString('en-US', { maximumFractionDigits: 2, useGrouping: false }); }
function formatUnits(value) { return Number(value).toLocaleString('en-US', { maximumFractionDigits: 3 }); }
function cell(row, value, className = '') {
    const td = document.createElement('td'); if (className) td.className = className;
    td.textContent = value === '' || value === null || value === undefined ? '-' : String(value); row.append(td);
}
function dateLabel(value) {
    const date = new Date(String(value || '').replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString('en-GB', { day: '2-digit', month: 'long', year: 'numeric' });
}
function itemKey(item) {
    const normalize = value => String(value || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase();
    return [item.item_name, item.item_description, item.size_text, item.unit].map(normalize).join('\u001f');
}
function combineBillItems(items) {
    const groups = new Map();
    items.forEach(item => {
        const key = itemKey(item);
        if (!groups.has(key)) groups.set(key, {
            item_name: item.item_name, item_description: item.item_description || '', size_text: item.size_text || '', unit: item.unit,
            quantity: 0, total_units: 0, unit_rate: 0, line_total: 0
        });
        const group = groups.get(key);
        group.quantity += Number(item.quantity);
        group.total_units += Number(item.total_units);
        group.unit_rate = Math.max(group.unit_rate, Number(item.unit_rate));
        group.line_total += Number(item.line_total);
    });
    return [...groups.values()];
}
async function loadBill() {
    try {
        const { bill } = await request(`index.php?action=get_bill&id=${encodeURIComponent(window.billViewId)}`);
        const root = $('#billViewContent'); root.replaceChildren();
        const card = document.createElement('section'); card.className = 'form-card bill-print-card';
        const toolbar = document.createElement('div'); toolbar.className = 'bill-view-toolbar screen-only';
        const back = document.createElement('a'); back.className = 'button button-secondary button-link'; back.href = 'bills.php'; back.textContent = 'Back to Bills';
        const print = document.createElement('button'); print.className = 'button button-primary'; print.type = 'button'; print.textContent = 'Print Bill'; print.addEventListener('click', () => {const url=new URL('bill-print-preview.php',location.href);url.searchParams.set('id',String(window.billViewId));const tab=window.open(url.href,'_blank');if(!tab)location.href=url.href;});
        toolbar.append(back, print); card.append(toolbar);
        const profile = window.companyProfile || {};
        const brand = document.createElement('div'); brand.className = 'bill-document-brand';
        const logo = document.createElement('span'); logo.className = 'brand-mark';
        if (profile.logo_path) { const image = document.createElement('img'); image.src = profile.logo_path; image.alt = `${profile.company_name || 'Company'} logo`; logo.append(image); }
        else logo.textContent = 'MT';
        const brandText = document.createElement('div'); const company = document.createElement('strong'); company.textContent = profile.company_name || 'Media Trade';
        const documentType = document.createElement('small'); documentType.textContent = 'Bill'; brandText.append(company, documentType);
        const contact = document.createElement('span'); contact.className = 'bill-document-contact';
        contact.textContent = [profile.address, profile.phone, profile.email].filter(Boolean).join('  |  ');
        brand.append(logo, brandText, contact); card.append(brand);
        const details = document.createElement('div'); details.className = 'bill-document-details';
        const billInfo = document.createElement('div'); billInfo.innerHTML = '<h1></h1><strong class="bill-subject"></strong><p></p><small class="bill-reference-number"></small>'; $('h1', billInfo).textContent = bill.bill_number; $('.bill-subject', billInfo).textContent = bill.subject || ''; $('p', billInfo).textContent = `Date: ${dateLabel(bill.bill_date||bill.created_at)}`; $('.bill-reference-number', billInfo).textContent = `Ref: ${bill.reference_number || 'N/A'}`;
        const clientInfo = document.createElement('div'); clientInfo.innerHTML = '<span>Bill to</span><strong></strong><small></small>'; $('strong', clientInfo).textContent = bill.company_name || bill.customer_name; $('small', clientInfo).textContent = bill.company_name && bill.customer_name ? bill.customer_name : '';
        details.append(billInfo, clientInfo); card.append(details);

        const referenceSet = new Map();
        bill.items.forEach(item => { if (item.task_order_id && !referenceSet.has(String(item.task_order_id))) referenceSet.set(String(item.task_order_id), item.to_number || item.project_name); });
        const references = document.createElement('div'); references.className = 'bill-to-references';
        const referenceLabel = document.createElement('strong'); referenceLabel.textContent = 'TO Number';
        const referenceList = document.createElement('span');
        if (referenceSet.size) [...referenceSet].forEach(([id,label],index) => { if(index)referenceList.append(document.createTextNode(', ')); const link=document.createElement('a');link.href=`task-order-view.php?id=${encodeURIComponent(id)}`;link.textContent=label;referenceList.append(link); });
        else referenceList.textContent = 'No TO number provided';
        references.append(referenceLabel, referenceList); card.append(references);

        const statusPanel = document.createElement('div'); statusPanel.className = 'bill-view-status';
        const statusTitle = document.createElement('strong'); statusTitle.textContent = 'Payment status';
        const statusBadge = document.createElement('span'); statusBadge.className = `bill-status-badge ${String(bill.status_code || 'Due').toLowerCase().replace(/\s+/g, '-')}`; statusBadge.textContent = bill.status_code || 'Due';
        const received = document.createElement('span'); received.textContent = `Received: ${formatMoney(bill.received_amount)}`;
        const discounted = document.createElement('span'); discounted.textContent = `Discount: ${formatMoney(bill.discount_amount)}`;
        const balance = document.createElement('span'); balance.textContent = `Balance: ${formatMoney(bill.balance_amount)}`;
        statusPanel.append(statusTitle, statusBadge, received, discounted, balance);
        if (bill.status_note) { const note = document.createElement('p'); note.textContent = bill.status_note; statusPanel.append(note); }
        statusPanel.hidden = !window.canApp('payments','view');

        const editor = document.createElement('section'); editor.className = 'bill-status-editor screen-only'; editor.hidden = true;
        const editorTitle = document.createElement('h2'); editorTitle.textContent = 'Add Payment'; editor.append(editorTitle);
        const statusForm = document.createElement('form'); statusForm.className = 'bill-status-form';
        const field = (labelText, control) => { const label = document.createElement('label'); label.className = 'field'; const caption = document.createElement('span'); caption.textContent = labelText; label.append(caption, control); return label; };
        const paymentInput = document.createElement('input'); paymentInput.name = 'payment_amount'; paymentInput.type = 'number'; paymentInput.min = '0'; paymentInput.step = '0.01'; paymentInput.value = Number(bill.balance_amount || 0).toFixed(2); paymentInput.required = true;
        const discountInput = document.createElement('input'); discountInput.name = 'discount_amount'; discountInput.type = 'number'; discountInput.min = '0'; discountInput.step = '0.01'; discountInput.value = '0.00';
        const dateInput = document.createElement('input'); dateInput.name = 'payment_date'; dateInput.type = 'date'; dateInput.required = true;
        const today = new Date(); dateInput.value = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
        const method = document.createElement('select'); method.name = 'payment_method';
        ['Cash', 'Bank Transfer', 'Cheque', 'Mobile Banking', 'Other'].forEach(value => method.add(new Option(value, value)));
        const note = document.createElement('textarea'); note.name = 'note'; note.rows = 2; note.placeholder = 'Payment note';
        const discountToggle = document.createElement('label'); discountToggle.className = 'settle-short-option';
        const discountCheckbox = document.createElement('input'); discountCheckbox.type = 'checkbox';
        const discountToggleText = document.createElement('span'); discountToggleText.textContent = 'Apply a discount to the remaining balance'; discountToggle.append(discountCheckbox, discountToggleText);
        const discountHelp = document.createElement('small'); discountHelp.className = 'field-help'; discountHelp.textContent = 'Enter the amount waived. Payment plus discount cannot exceed the bill balance.';
        const discountField = field('Discount / Waiver', discountInput); discountField.append(discountHelp);
        discountField.hidden = true;
        discountCheckbox.addEventListener('change', () => {
            discountField.hidden = !discountCheckbox.checked;
            if (discountCheckbox.checked && Number(paymentInput.value || 0) >= Number(bill.balance_amount)) paymentInput.value = '0.00';
            discountInput.value = discountCheckbox.checked ? Math.max(0, Number(bill.balance_amount) - Number(paymentInput.value || 0)).toFixed(2) : '0.00';
        });
        paymentInput.addEventListener('input', () => { if (discountCheckbox.checked) discountInput.value = Math.max(0, Number(bill.balance_amount) - Number(paymentInput.value || 0)).toFixed(2); });
        statusForm.append(field('Amount received', paymentInput), field('Payment date', dateInput), field('Payment method', method), field('Note', note), discountToggle, discountField);
        const formActions = document.createElement('div'); formActions.className = 'bill-status-actions';
        const feedback = document.createElement('span'); feedback.className = 'form-message'; feedback.setAttribute('role', 'status');
        const cancel = document.createElement('button'); cancel.type = 'button'; cancel.className = 'button button-secondary'; cancel.textContent = 'Cancel'; cancel.addEventListener('click', () => { editor.hidden = true; });
        const saveStatus = document.createElement('button'); saveStatus.type = 'submit'; saveStatus.className = 'button button-primary'; saveStatus.textContent = 'Save Payment';
        const actionButtons = document.createElement('div'); actionButtons.className = 'payment-form-buttons'; actionButtons.append(cancel, saveStatus);
        formActions.append(feedback, actionButtons); statusForm.append(formActions);
        statusForm.addEventListener('submit', async event => {
            event.preventDefault(); feedback.textContent = ''; feedback.className = 'form-message';
            const body = new FormData(statusForm); body.set('action', 'add_bill_payment'); body.set('bill_id', String(bill.id)); saveStatus.disabled = true;
            try {
                const result = await request('index.php', { method: 'POST', body });
                if (result.receipt_id) { location.href = `money-receipt.php?id=${encodeURIComponent(result.receipt_id)}`; return; }
                await loadBill();
            }
            catch (error) { feedback.textContent = error.message; feedback.classList.add('error'); }
            finally { saveStatus.disabled = false; }
        });
        editor.append(statusForm);
        const paymentButton = document.createElement('button'); paymentButton.type = 'button'; paymentButton.className = 'button button-primary screen-only'; paymentButton.textContent = 'Payment';
paymentButton.hidden = Number(bill.balance_amount) <= 0 || bill.status_code === 'Deleted' || !window.canApp('payments','add') || !Number(bill.can_edit_record);
        paymentButton.addEventListener('click', () => { editor.hidden = !editor.hidden; if (!editor.hidden) paymentInput.focus(); });
        const issueButton = document.createElement('button'); issueButton.type = 'button'; issueButton.className = 'button button-secondary screen-only'; issueButton.textContent = bill.status_code === 'Issue' ? 'Update Issue' : 'Report Issue';
issueButton.hidden = bill.status_code === 'Paid' || bill.status_code === 'Deleted' || !Number(bill.can_edit_record);
        const issueEditor = document.createElement('section'); issueEditor.className = 'bill-status-editor screen-only'; issueEditor.hidden = true;
        const issueTitle = document.createElement('h2'); issueTitle.textContent = 'Issue details'; issueEditor.append(issueTitle);
        const issueForm = document.createElement('form'); issueForm.className = 'bill-status-form';
        const issueReason = document.createElement('textarea'); issueReason.name = 'issue_reason'; issueReason.rows = 3; issueReason.required = true; issueReason.placeholder = 'Describe the issue'; issueReason.value = bill.status_code === 'Issue' ? (bill.status_note || '') : '';
        issueForm.append(field('Reason', issueReason));
        const issueActions = document.createElement('div'); issueActions.className = 'bill-status-actions';
        const issueFeedback = document.createElement('span'); issueFeedback.className = 'form-message'; issueFeedback.setAttribute('role','status');
        const issueCancel = document.createElement('button'); issueCancel.type = 'button'; issueCancel.className = 'button button-secondary'; issueCancel.textContent = 'Cancel'; issueCancel.addEventListener('click',()=>{issueEditor.hidden=true;});
        const issueSave = document.createElement('button'); issueSave.type = 'submit'; issueSave.className = 'button button-primary'; issueSave.textContent = 'Save Issue';
        const issueButtons = document.createElement('div'); issueButtons.className = 'payment-form-buttons'; issueButtons.append(issueCancel,issueSave); issueActions.append(issueFeedback,issueButtons); issueForm.append(issueActions); issueEditor.append(issueForm);
        issueButton.addEventListener('click',()=>{issueEditor.hidden=!issueEditor.hidden;if(!issueEditor.hidden)issueReason.focus();});
        issueForm.addEventListener('submit',async event=>{event.preventDefault();issueFeedback.textContent='';issueFeedback.className='form-message';const body=new FormData(issueForm);body.set('action','set_bill_issue');body.set('bill_id',String(bill.id));issueSave.disabled=true;try{await request('index.php',{method:'POST',body});await loadBill()}catch(error){issueFeedback.textContent=error.message;issueFeedback.classList.add('error')}finally{issueSave.disabled=false;}});
        if (bill.status_history?.length) {
            const history = document.createElement('details'); history.className = 'bill-status-history';
            const summary = document.createElement('summary'); summary.textContent = `Status changes (${bill.status_history.length})`; history.append(summary);
            const list = document.createElement('div'); list.className = 'bill-status-history-list';
            bill.status_history.forEach(entry => {
                const row = document.createElement('div'); row.className = 'bill-status-history-entry';
                const title = document.createElement('strong'); title.textContent = `${entry.status_code}  -  ${entry.created_at}`;
                const amountText = document.createElement('span'); amountText.textContent = `Received to date: ${formatMoney(entry.received_amount)}`;
                const noteText = document.createElement('p'); noteText.textContent = entry.note || '';
                row.append(title, amountText, noteText); list.append(row);
            });
            history.append(list); editor.append(history);
        }
        if (bill.payment_history?.length) {
            const history = document.createElement('details'); history.className = 'bill-status-history';
            const summary = document.createElement('summary'); summary.textContent = `Payment transactions (${bill.payment_history.length})`; history.append(summary);
            const list = document.createElement('div'); list.className = 'bill-status-history-list';
            bill.payment_history.forEach(payment => {
                const row = document.createElement('div'); row.className = 'bill-status-history-entry';
                const methodText = payment.payment_method ? `  -  ${payment.payment_method}` : '';
                const title = document.createElement('strong'); title.textContent = `${formatMoney(payment.payment_amount)}  -  ${dateLabel(payment.payment_date)}${methodText}`;
                const noteText = document.createElement('p'); noteText.textContent = payment.note || '';
                row.append(title, noteText); list.append(row);
            });
            history.append(list); editor.append(history);
        }
        if (bill.discount_history?.length) {
            const history = document.createElement('details'); history.className = 'bill-status-history';
            const summary = document.createElement('summary'); summary.textContent = `Discounts / waivers (${bill.discount_history.length})`; history.append(summary);
            const list = document.createElement('div'); list.className = 'bill-status-history-list';
            bill.discount_history.forEach(discount => {
                const row = document.createElement('div'); row.className = 'bill-status-history-entry';
                const title = document.createElement('strong'); title.textContent = `${formatMoney(discount.discount_amount)}  -  ${dateLabel(discount.discount_date)}`;
                const noteText = document.createElement('p'); noteText.textContent = discount.note || '';
                row.append(title, noteText); list.append(row);
            });
            history.append(list); editor.append(history);
        }
        const wrap = document.createElement('div'); wrap.className = 'table-wrap';
        const table = document.createElement('table'); table.className = 'bill-view-table';
        const thead = document.createElement('thead'); const header = document.createElement('tr');
        ['#', 'ITEM', 'DESCRIPTION', 'SIZE', 'BILL QTY', 'UNIT', 'TOTAL UNITS', 'UNIT RATE', 'AMOUNT'].forEach(text => { const th = document.createElement('th'); th.textContent = text; header.append(th); });
        thead.append(header); table.append(thead);
        const tbody = document.createElement('tbody');
        combineBillItems(bill.items).forEach((item, index) => {
            const tr = document.createElement('tr');
            cell(tr, index + 1); cell(tr, item.item_name); cell(tr, item.item_description); cell(tr, item.size_text);
            cell(tr, formatQuantity(item.quantity), 'bill-number-cell'); cell(tr, item.unit); cell(tr, formatUnits(item.total_units), 'bill-number-cell'); cell(tr, formatMoney(item.unit_rate), 'bill-money-cell'); cell(tr, formatMoney(item.line_total), 'bill-money-cell');
            tbody.append(tr);
        });
        table.append(tbody); wrap.append(table); card.append(wrap);
        const total = document.createElement('div'); total.className = 'bill-document-total';
        const label = document.createElement('span'); label.textContent = 'Bill total';
        const amount = document.createElement('strong'); amount.textContent = formatMoney(bill.total_amount);
        const bottomActions = document.createElement('div'); bottomActions.className = 'bill-bottom-actions screen-only';
        const edit = document.createElement('a'); edit.className = 'button button-secondary button-link'; edit.href = `bill-edit.php?id=${encodeURIComponent(bill.id)}`; edit.textContent = 'Edit Bill';
edit.hidden = !Number(bill.can_edit_record);
        bottomActions.append(paymentButton, issueButton, edit);
        bottomActions.hidden = bill.status_code === 'Deleted' || [...bottomActions.children].every(button => button.hidden);
        const vatSetting=document.createElement('label');vatSetting.className='screen-only';vatSetting.style.cssText='display:flex;align-items:center;gap:7px;margin-top:12px';
        const vatCheck=document.createElement('input');vatCheck.type='checkbox';vatCheck.checked=Number(bill.vat_included)===1;vatCheck.disabled=!Number(bill.can_edit_record);
        const vatCaption=document.createElement('span');vatCaption.textContent='Bill amount includes VAT (15%)';
        const vatFeedback=document.createElement('small');vatFeedback.setAttribute('role','status');vatSetting.append(vatCheck,vatCaption,vatFeedback);
        vatCheck.addEventListener('change',async()=>{
            const selected=vatCheck.checked;vatCheck.disabled=true;vatFeedback.textContent='Saving...';
            try{await request('index.php',{method:'POST',body:new URLSearchParams({action:'save_bill_vat',id:String(bill.id),vat_included:selected?'1':'0'})});bill.vat_included=selected?1:0;vatFeedback.textContent='Saved';}
            catch(error){vatCheck.checked=!selected;vatFeedback.textContent=error.message;}
            finally{vatCheck.disabled=false;}
        });
        card.append(vatSetting);
        total.append(label, amount); card.append(total, statusPanel, bottomActions, editor, issueEditor); root.append(card);
        if (new URLSearchParams(location.search).has('saved')) window.history.replaceState({}, '', `bill-view.php?id=${encodeURIComponent(bill.id)}`);
    } catch (error) { const message = $('#billViewMessage'); message.textContent = error.message; message.hidden = false; }
}
loadBill();
