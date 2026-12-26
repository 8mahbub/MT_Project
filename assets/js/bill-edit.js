const $=(selector,root=document)=>root.querySelector(selector);
async function request(url,options={}){const response=await fetch(url,options);const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'The request could not be completed.');return data;}
const money=value=>Number(value||0).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
const quantity=value=>Number(value||0).toLocaleString('en-US',{maximumFractionDigits:2,useGrouping:false});
const units=value=>Number(value||0).toLocaleString('en-US',{maximumFractionDigits:3});
function addCell(row,text,className=''){const cell=document.createElement('td');cell.textContent=text??'-';if(className)cell.className=className;row.append(cell);return cell;}
let billData;
function calculate(){
    let total=0;
    document.querySelectorAll('.bill-correction-row').forEach(row=>{
        const qty=Number($('.correction-quantity',row).value||0),rate=Number($('.correction-rate',row).value||0);
        const factor=Number(row.dataset.unitFactor||0),lineUnits=Math.round(qty*factor*1000)/1000,amount=Math.round(lineUnits*rate*100)/100;
        $('.correction-units',row).textContent=row.dataset.removed==='1'?'—':units(lineUnits);
        $('.correction-amount',row).textContent=row.dataset.removed==='1'?'—':money(amount);
        if(row.dataset.removed!=='1')total+=amount;
    });
    total=Math.round(total*100)/100;$('#correctionTotal').textContent=money(total);
    const credited=Number(billData.received_amount||0)+Number(billData.discount_amount||0);
    const paid=billData.status_code==='Paid';let message='';
    if(paid&&Math.abs(total-Number(billData.total_amount))>0.001)message='This bill is fully paid. Its total must remain unchanged.';
    else if(!paid&&total+0.001<credited)message=`The corrected total cannot be below the amount already credited (${money(credited)}).`;
    else if(total<0.005&&credited<0.005&&![...document.querySelectorAll('.bill-correction-row')].some(row=>row.dataset.removed!=='1'&&Number($('.correction-quantity',row).value||0)>0))message='All items are removed. Saving will mark this bill as Deleted and keep it in the records.';
    $('#correctionRule').textContent=message||'The corrected amount meets this bill’s payment limit.';
    $('#correctionRule').classList.toggle('error-text',Boolean(message));
    $('#saveBillCorrection').disabled=Boolean(message);
}
function render(bill){
    billData=bill;const root=$('#billEditContent');root.replaceChildren();
    const card=document.createElement('section');card.className='form-card bill-correction-card';
    const toolbar=document.createElement('div');toolbar.className='list-toolbar';
    const heading=document.createElement('div');heading.innerHTML='<h2></h2><p class="muted-copy"></p>';$('h2',heading).textContent=bill.bill_number;$('p',heading).textContent=`${bill.company_name||bill.customer_name||'Client'} · ${bill.status_code}`;
    const buttons=document.createElement('div');buttons.className='to-view-actions';const back=document.createElement('a');back.className='button button-secondary button-link';back.href=`bill-view.php?id=${encodeURIComponent(bill.id)}`;back.textContent='Cancel';const save=document.createElement('button');save.id='saveBillCorrection';save.className='button button-primary';save.type='button';save.textContent='Save Correction';buttons.append(back,save);toolbar.append(heading,buttons);card.append(toolbar);
    const notice=document.createElement('div');notice.className='bill-correction-rule';
    const credit=document.createElement('span');credit.textContent=`Amount received: ${money(bill.received_amount)} · Discount: ${money(bill.discount_amount)} · Current bill total: ${money(bill.total_amount)}`;
    const rule=document.createElement('strong');rule.id='correctionRule';notice.append(credit,rule);card.append(notice);
    const wrap=document.createElement('div');wrap.className='table-wrap';const table=document.createElement('table');table.className='bill-correction-table';const thead=document.createElement('thead');const head=document.createElement('tr');
    ['#','TO / PROJECT','ITEM','DESCRIPTION','SIZE','BILLED QTY','UNIT','TOTAL UNITS','UNIT RATE','AMOUNT','ACTION'].forEach(title=>{const th=document.createElement('th');th.textContent=title;head.append(th)});thead.append(head);table.append(thead);const body=document.createElement('tbody');
    bill.items.forEach((item,index)=>{const row=document.createElement('tr');row.className='bill-correction-row';row.dataset.id=item.id;row.dataset.unitFactor=Number(item.task_order_quantity)>0?Number(item.task_order_total_units)/Number(item.task_order_quantity):(Number(item.quantity)>0?Number(item.total_units)/Number(item.quantity):0);
        addCell(row,index+1);const orderCell=document.createElement('td');const orderLabel=[item.to_number,item.project_name].filter(Boolean).join(' / ')||'-';if(item.task_order_id){const orderLink=document.createElement('a');orderLink.href='task-order-view.php?id='+encodeURIComponent(item.task_order_id);orderLink.textContent=orderLabel;orderCell.append(orderLink)}else orderCell.textContent=orderLabel;row.append(orderCell);addCell(row,item.item_name);addCell(row,item.item_description);addCell(row,item.size_text);
        const qtyCell=document.createElement('td');const qty=document.createElement('input');qty.className='correction-quantity';qty.type='number';qty.min='0';qty.step='0.01';qty.value=quantity(item.quantity);qty.setAttribute('aria-label',`Billed quantity for ${item.item_name}`);qty.addEventListener('input',calculate);qtyCell.append(qty);row.append(qtyCell);
        addCell(row,item.unit);addCell(row,'','correction-units');const rateCell=document.createElement('td');const rate=document.createElement('input');rate.className='correction-rate';rate.type='number';rate.min='0';rate.step='0.01';rate.value=Number(item.unit_rate).toFixed(2);rate.setAttribute('aria-label',`Unit rate for ${item.item_name}`);rate.addEventListener('input',calculate);rateCell.append(rate);row.append(rateCell);addCell(row,'','correction-amount');
        const actionCell=document.createElement('td');const remove=document.createElement('button');remove.type='button';remove.className='text-action danger-action correction-remove';remove.textContent='Remove';remove.addEventListener('click',()=>{const removed=row.dataset.removed!=='1';row.dataset.removed=removed?'1':'0';remove.textContent=removed?'Restore':'Remove';row.classList.toggle('is-removed',removed);qty.disabled=removed;rate.disabled=removed;calculate()});actionCell.append(remove);row.append(actionCell);body.append(row);
    });
    table.append(body);wrap.append(table);card.append(wrap);
    const totals=document.createElement('div');totals.className='bill-document-total';const label=document.createElement('span');label.textContent='Corrected bill total';const amount=document.createElement('strong');amount.id='correctionTotal';amount.textContent='0.00';totals.append(label,amount);card.append(totals);
    const message=document.createElement('p');message.id='correctionFeedback';message.className='form-message';message.setAttribute('role','status');card.append(message);root.append(card);calculate();
    save.addEventListener('click',async()=>{message.textContent='';message.className='form-message';const rows=[...document.querySelectorAll('.bill-correction-row')].map(row=>({id:Number(row.dataset.id),quantity:$('.correction-quantity',row).value,unit_rate:$('.correction-rate',row).value,remove:row.dataset.removed==='1'}));const form=new FormData();form.set('action','save_bill_correction');form.set('bill_id',String(bill.id));form.set('items_json',JSON.stringify(rows));save.disabled=true;try{const result=await request('index.php',{method:'POST',body:form});const notice=result.status_code==='Deleted'?'&deleted=1':'&corrected=1';location.href=`bill-view.php?id=${encodeURIComponent(bill.id)}${notice}`}catch(error){message.textContent=error.message;message.classList.add('error');save.disabled=false}});
}
async function load(){try{const data=await request(`index.php?action=get_bill&id=${encodeURIComponent(window.billEditId)}`);render(data.bill)}catch(error){const message=$('#billEditMessage');message.textContent=error.message;message.hidden=false;$('#billEditContent').replaceChildren()}}
load();
