const $ = (selector, root = document) => root.querySelector(selector);
const money = value => Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
function dateLabel(value) {
    const date = new Date(String(value || '').replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? value || '-' : date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
}
let payments = [];
let dueBills = [];
function localDate() {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}
function renderHistory() {
    const query = $('#paymentSearch').value.trim().toLocaleLowerCase();
    const companyIds = MultiSelectFilters.values($('#paymentCompany'));
    const from = $('#paymentDateFrom').value;
    const to = $('#paymentDateTo').value;
    const visible = payments.filter(payment => {
        const date = String(payment.payment_date || '').slice(0, 10);
        const searchable = [payment.company_name, payment.bill_number, payment.bill_name, payment.note, payment.receipt_number, payment.payment_method].join(' ').toLocaleLowerCase();
        return (!companyIds.length || companyIds.includes(String(payment.company_id)))
            && (!from || date >= from) && (!to || date <= to) && (!query || searchable.includes(query));
    });
    const body = $('#paymentRows'); body.replaceChildren();
    if (!visible.length) {
        const row = document.createElement('tr'); const empty = document.createElement('td'); empty.colSpan = 8; empty.className = 'empty-row'; empty.textContent = payments.length ? 'No payments match these filters.' : 'No payments have been recorded yet.'; row.append(empty); body.append(row);
    } else visible.forEach(payment => {
        const row = document.createElement('tr');
        const date = document.createElement('td'); date.textContent = dateLabel(payment.payment_date);
        const company = document.createElement('td'); company.textContent = payment.company_name || '-';
        const bill = document.createElement('td');
        const billLabel = payment.bill_number || `Bill ${payment.bill_id}`;
        if (window.canApp('bills', 'view')) { const billLink = document.createElement('a'); billLink.href = `bill-view.php?id=${encodeURIComponent(payment.bill_id)}`; billLink.textContent = billLabel; bill.append(billLink); }
        else bill.textContent = billLabel;
        const project = document.createElement('td'); project.textContent = payment.bill_name || '-';
        const method = document.createElement('td'); method.textContent = payment.payment_method || 'Manual';
        const receipt = document.createElement('td');
        if (payment.receipt_id) { const receiptLink = document.createElement('a'); receiptLink.href = `money-receipt.php?id=${encodeURIComponent(payment.receipt_id)}`; receiptLink.textContent = payment.receipt_number || 'View receipt'; receipt.append(receiptLink); }
        else receipt.textContent = '-';
        const note = document.createElement('td'); note.textContent = payment.note || '-';
        const amount = document.createElement('td'); amount.className = 'payment-amount'; amount.textContent = money(payment.payment_amount);
        row.append(date, company, bill, project, method, receipt, note, amount); body.append(row);
    });
    $('#paymentCount').textContent = `${visible.length} ${visible.length === 1 ? 'payment' : 'payments'}`;
    $('#paymentTotal').textContent = money(visible.reduce((sum, payment) => sum + Number(payment.payment_amount || 0), 0));
}
function updateAllocationSummary() {
    const inputs = [...document.querySelectorAll('.bill-allocation-input')];
    const total = Number($('#paymentAmountTotal').value || 0);
    const allocated = inputs.reduce((sum, input) => sum + Number(input.value || 0), 0);
    const invalid = inputs.some(input => Number(input.value || 0) > Number(input.dataset.balance) + 0.001);
    const difference = Math.round((total - allocated) * 100) / 100;
    const summary = $('#allocationSummary');
    summary.textContent = `Allocated ${money(allocated)} of ${money(total)}${difference > 0 ? `  -  Remaining to allocate ${money(difference)}` : difference < 0 ? `  -  Over by ${money(Math.abs(difference))}` : '  -  Amounts match'}`;
    summary.classList.toggle('allocation-match', Math.abs(difference) < 0.001 && total > 0 && !invalid);
    $('#saveClientPayment').disabled = !(Math.abs(difference) < 0.001 && total > 0 && dueBills.length > 0 && !invalid && $('#paymentClient').value && $('#paymentMethod').value && $('#paymentDate').value);
}
function renderDueBills() {
    const body = $('#dueBillRows'); body.replaceChildren();
    if (!dueBills.length) {
        const row = document.createElement('tr'); const empty = document.createElement('td'); empty.colSpan = 8; empty.className = 'empty-row'; empty.textContent = $('#paymentClient').value ? 'This company has no outstanding bills.' : 'Select a client or company contact to view outstanding bills.'; row.append(empty); body.append(row); updateAllocationSummary(); return;
    }
    dueBills.forEach(bill => {
        const row = document.createElement('tr');
        const billCell = document.createElement('td'); const link = document.createElement('a'); link.href = `bill-view.php?id=${encodeURIComponent(bill.id)}`; link.target = '_blank'; link.rel = 'noopener'; link.textContent = bill.bill_number; billCell.append(link);
        const date = document.createElement('td'); date.textContent = dateLabel(bill.created_at);
        const project = document.createElement('td'); project.textContent = [bill.customer_name,bill.bill_name].filter(Boolean).join(' · ') || '-';
        const total = document.createElement('td'); total.textContent = money(bill.total_amount);
        const paid = document.createElement('td'); paid.textContent = money(bill.received_amount);
        const discount = document.createElement('td'); discount.textContent = money(bill.discount_amount);
        const balance = document.createElement('td'); balance.textContent = money(bill.balance_amount);
        const allocation = document.createElement('td'); const input = document.createElement('input'); input.type = 'number'; input.min = '0'; input.max = bill.balance_amount; input.step = '0.01'; input.value = '0.00'; input.className = 'bill-allocation-input'; input.dataset.billId = bill.id; input.dataset.balance = bill.balance_amount; input.setAttribute('aria-label', `Amount applied to ${bill.bill_number}`); input.addEventListener('input', updateAllocationSummary); allocation.append(input);
        row.append(billCell, date, project, total, paid, discount, balance, allocation); body.append(row);
    });
    updateAllocationSummary();
}
async function fetchJson(url, options) {
    const response = await fetch(url, options); const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'The request could not be completed.');
    return data;
}
async function loadDueBills(clientId) {
    dueBills = [];
    if (!clientId) { renderDueBills(); return; }
    $('#dueBillRows').innerHTML = '<tr><td colspan="8" class="empty-row">Loading outstanding bills.</td></tr>';
    try { const data = await fetchJson(`index.php?action=get_client_due_bills&client_id=${encodeURIComponent(clientId)}`); dueBills = data.bills || []; renderDueBills(); }
    catch (error) { $('#dueBillRows').innerHTML = `<tr><td colspan="8" class="empty-row"></td></tr>`; $('#dueBillRows td').textContent = error.message; }
}
async function loadHistory() {
    try {
        const data = await fetchJson('index.php?action=list_payment_history'); payments = data.payments || [];
        const companies = new Map(); payments.forEach(payment => { if (payment.company_id && payment.company_name) companies.set(String(payment.company_id), payment.company_name); });
        [...companies.entries()].sort((a,b)=>a[1].localeCompare(b[1])).forEach(([id,name]) => $('#paymentCompany').add(new Option(name,id)));
        MultiSelectFilters.refresh($('#paymentCompany'));
        renderHistory();
    } catch (error) { const row=document.createElement('tr'); const cell=document.createElement('td'); cell.colSpan=8; cell.className='empty-row'; cell.textContent=error.message; row.append(cell); $('#paymentRows').replaceChildren(row); }
}
async function openPaymentDialog() {
    $('#addPaymentForm').reset();
    $('#paymentDate').value = localDate();
    $('#paymentFormMessage').textContent = '';
    dueBills = [];
    renderDueBills();
    $('#paymentFormMessage').textContent = '';
    $('#addPaymentDialog').showModal();
    if ($('#paymentClient').options.length > 1) { updateAllocationSummary(); return; }
    try {
        const data = await fetchJson('index.php?action=list_payment_clients');
        (data.clients || []).forEach(client => {
            const label = [client.customer_name, client.company_name].filter(Boolean).join('  -  ');
            $('#paymentClient').add(new Option(label, client.id));
        });
    } catch (error) { $('#paymentFormMessage').textContent = error.message; }
}
['#paymentSearch', '#paymentDateFrom', '#paymentDateTo'].forEach(selector => $(selector).addEventListener('input', renderHistory));
$('#paymentCompany').addEventListener('change', renderHistory);
$('#clearPaymentFilters').addEventListener('click', () => { $('#paymentSearch').value=''; MultiSelectFilters.clear($('#paymentCompany')); $('#paymentDateFrom').value=''; $('#paymentDateTo').value=''; renderHistory(); });
$('#openAddPayment').addEventListener('click', openPaymentDialog);
$('#closePaymentDialog').addEventListener('click', () => $('#addPaymentDialog').close());
$('#cancelPayment').addEventListener('click', () => $('#addPaymentDialog').close());
$('#paymentClient').addEventListener('change', event => loadDueBills(event.target.value));
['#paymentAmountTotal','#paymentMethod','#paymentDate'].forEach(selector => { $(selector).addEventListener('input', updateAllocationSummary); $(selector).addEventListener('change', updateAllocationSummary); });
$('#addPaymentForm').addEventListener('submit', async event => {
    event.preventDefault();
    const feedback=$('#paymentFormMessage'); feedback.textContent=''; feedback.className='form-message';
    const allocations=[...document.querySelectorAll('.bill-allocation-input')].map(input=>({bill_id:Number(input.dataset.billId),amount:Number(input.value||0)})).filter(item=>item.amount>0);
    const body=new FormData(event.currentTarget); body.set('action','save_client_payment'); body.set('allocations_json',JSON.stringify(allocations));
    const save=$('#saveClientPayment'); save.disabled=true;
    try { const result=await fetchJson('index.php',{method:'POST',body}); location.href=`money-receipt.php?id=${encodeURIComponent(result.receipt_id)}`; }
    catch(error) { feedback.textContent=error.message; feedback.classList.add('error'); updateAllocationSummary(); }
    finally { save.disabled=false; }
});
MultiSelectFilters.enhance($('#paymentCompany'), 'Company');
loadHistory();
