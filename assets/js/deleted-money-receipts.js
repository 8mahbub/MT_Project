const $=selector=>document.querySelector(selector);
const money=value=>Number(value||0).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
function dateTimeLabel(value){const date=new Date(String(value||'').replace(' ','T'));return Number.isNaN(date.getTime())?value||'-':date.toLocaleString('en-GB',{day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'});}
async function loadDeletedReceipts(){
    const query=$('#deletedReceiptSearch').value.trim();
    $('#deletedReceiptRows').innerHTML='<tr><td colspan="6" class="empty-row">Searching deleted receipts.</td></tr>';
    try{
        const response=await fetch(`index.php?action=list_deleted_money_receipts&q=${encodeURIComponent(query)}`);const data=await response.json();
        if(!response.ok||!data.success)throw new Error(data.message||'Could not load deleted receipts.');
        const receipts=data.receipts||[];const body=$('#deletedReceiptRows');body.replaceChildren();
        if(!receipts.length){const row=document.createElement('tr');const cell=document.createElement('td');cell.colSpan=6;cell.className='empty-row';cell.textContent=query?'No deleted receipt matches this search.':'No deleted receipts found.';row.append(cell);body.append(row);}
        receipts.forEach(receipt=>{
            const row=document.createElement('tr');const deleted=document.createElement('td');deleted.textContent=dateTimeLabel(receipt.deleted_at);
            const number=document.createElement('td');const link=document.createElement('a');link.href=`money-receipt.php?id=${encodeURIComponent(receipt.id)}`;link.textContent=receipt.receipt_number||`Receipt ${receipt.id}`;number.append(link);
            const client=document.createElement('td');client.textContent=[receipt.company_name,receipt.customer_name].filter(Boolean).join(' · ')||'-';
            const amount=document.createElement('td');amount.className='payment-amount';amount.textContent=money(receipt.amount_total);
            const reason=document.createElement('td');reason.className='deleted-receipt-reason';reason.textContent=receipt.delete_reason||'-';
            const user=document.createElement('td');user.textContent=receipt.deleted_by_name||'Unknown user';row.append(deleted,number,client,amount,reason,user);body.append(row);
        });
        $('#deletedReceiptCount').textContent=`${receipts.length} ${receipts.length===1?'receipt':'receipts'}${receipts.length===500?' · showing first 500':''}`;
    }catch(error){const row=document.createElement('tr');const cell=document.createElement('td');cell.colSpan=6;cell.className='empty-row';cell.textContent=error.message;row.append(cell);$('#deletedReceiptRows').replaceChildren(row);$('#deletedReceiptCount').textContent='';}
}
let searchTimer;$('#deletedReceiptSearch').addEventListener('input',()=>{clearTimeout(searchTimer);searchTimer=setTimeout(loadDeletedReceipts,250);});
$('#clearDeletedReceiptSearch').addEventListener('click',()=>{$('#deletedReceiptSearch').value='';loadDeletedReceipts();});
loadDeletedReceipts();
