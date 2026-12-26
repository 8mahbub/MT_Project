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
function addedRow(item,body){
    const row=document.createElement('tr');row.className='bill-correction-row';
    row.dataset.id='0';row.dataset.unitFactor=String(item.units_per_quantity);
    row._newItem=item;
    addCell(row,body.rows.length+1);
    const ref=document.createElement('td');const link=document.createElement('a');
    link.href='task-order-view.php?id='+encodeURIComponent(item.task_order_id);
    link.textContent=item.to_number||item.project_name||'Task Order';ref.append(link);row.append(ref);
    addCell(row,item.item_name);addCell(row,item.item_description||'-');addCell(row,item.size_text||'-');
    const field=(cls,value,step)=>{const cell=document.createElement('td'),input=document.createElement('input');
        input.type='number';input.min='0';input.step=step;input.className=cls;input.value=value;
        input.addEventListener('input',calculate);cell.append(input);row.append(cell);return input;};
    field('correction-quantity',item.quantity,'0.01');addCell(row,item.unit);
    addCell(row,'','correction-units');field('correction-rate',Number(item.unit_rate).toFixed(2),'0.01');
    addCell(row,'','correction-amount');
    const action=document.createElement('td'),remove=document.createElement('button');
    remove.type='button';remove.className='text-action danger-action';remove.textContent='Remove';
    remove.onclick=()=>{row.remove();calculate();};action.append(remove);row.append(action);body.append(row);
}
function addItemDialog(body){
    const dialog=document.createElement('dialog');dialog.className='to-catalog-dialog';
    const panel=document.createElement('div');panel.className='to-catalog-dialog-content';
    panel.innerHTML='<div class="to-catalog-dialog-heading"><h2>Add bill items</h2><button type="button" class="to-catalog-close" data-close>&times;</button></div>'+
        '<label>Task Order<select data-order style="width:100%"></select></label>'+
        '<div style="display:flex;gap:8px;margin:12px 0"><button type="button" class="button button-secondary" data-mode="source">TO items</button><button type="button" class="button button-secondary" data-mode="manual">New item</button></div>'+
        '<div data-source></div><div data-manual hidden>'+
        '<label>Item name<input data-name maxlength="190"></label><label>Description<textarea data-description></textarea></label>'+
        '<label>Size<input data-size maxlength="100"></label><label>Unit<input data-unit value="Pcs" maxlength="40"></label>'+
        '<label>Units per quantity<input data-factor type="number" min="0.001" step="0.001" value="1"></label>'+
        '<label>Quantity<input data-qty type="number" min="0.01" step="0.01" value="1"></label>'+
        '<label>Unit rate<input data-rate type="number" min="0" step="0.01" value="0"></label></div>'+
        '<p data-error role="status"></p><button type="button" class="button button-primary" data-add>Add to bill</button>';
    dialog.append(panel);document.body.append(dialog);
    const q=sel=>panel.querySelector(sel),order=q('[data-order]'),source=q('[data-source]'),manual=q('[data-manual]'),error=q('[data-error]');
    let mode='source',token=0,orders=[];
    const loadItems=async()=>{
        const current=++token;source.replaceChildren();error.textContent='';if(!order.value)return;
        source.textContent='Loading items...';
        try{
            const result=await request('index.php?action=get_billable_task_order_items&ids='+encodeURIComponent(order.value));
            if(current!==token)return;source.replaceChildren();
            const used=new Set([...body.rows].map(row=>Number(row._newItem?.task_order_item_id||0)).filter(Boolean));
            billData.items.forEach(item=>{if(item.task_order_item_id)used.add(Number(item.task_order_item_id));});
            const items=result.items.filter(item=>Number(item.remaining_quantity)>0&&!used.has(Number(item.id)));
            if(!items.length){source.textContent='No additional pending items for this Task Order.';return;}
            items.forEach(item=>{
                const line=document.createElement('div');line.style.cssText='display:flex;align-items:center;gap:8px;margin:6px 0';
                const check=document.createElement('input');check.type='checkbox';check._item=item;
                const label=document.createElement('span');label.textContent=item.item_name+' · '+item.size_text+' · Available '+quantity(item.remaining_quantity);
                const qty=document.createElement('input');qty.type='number';qty.min='0.01';qty.max=item.remaining_quantity;qty.step='0.01';qty.value=item.remaining_quantity;qty.style.width='75px';check._qty=qty;
                const rate=document.createElement('input');rate.type='number';rate.min='0';rate.step='0.01';rate.value=Number(item.unit_rate).toFixed(2);rate.style.width='85px';check._rate=rate;
                line.append(check,label,qty,rate);source.append(line);
            });
        }catch(e){if(current===token){source.replaceChildren();error.textContent=e.message;}}
    };
    q('[data-close]').onclick=()=>dialog.close();
    dialog.addEventListener('close',()=>dialog.remove(),{once:true});
    dialog.addEventListener('click',e=>{if(e.target===dialog)dialog.close();});
    panel.querySelectorAll('[data-mode]').forEach(button=>button.onclick=()=>{
        mode=button.dataset.mode;source.hidden=mode!=='source';manual.hidden=mode!=='manual';error.textContent='';
    });
    order.onchange=()=>{if(mode==='source')loadItems();};
    q('[data-add]').onclick=()=>{
        error.textContent='';const selected=orders.find(o=>String(o.id)===order.value);
        if(!selected){error.textContent='Select a Task Order.';return;}
        let additions=[];
        const valid=(n,scale,min)=>Number.isFinite(n)&&n>=min&&Math.abs(n*scale-Math.round(n*scale))<1e-7;
        if(mode==='source'){
            for(const check of source.querySelectorAll('input[type=checkbox]:checked')){
                const item=check._item,qty=Number(check._qty.value),rate=Number(check._rate.value);
                if(!valid(qty,100,.01)||qty>Number(item.remaining_quantity)||!valid(rate,100,0)){error.textContent='Check quantities and rates.';return;}
                additions.push({...item,task_order_item_id:item.id,quantity:qty,unit_rate:rate,
                    units_per_quantity:Number(item.ordered_quantity)>0?Number(item.total_units)/Number(item.ordered_quantity):0});
            }
        }else{
            const name=q('[data-name]').value.trim(),unit=q('[data-unit]').value.trim(),factor=Number(q('[data-factor]').value);
            const qty=Number(q('[data-qty]').value),rate=Number(q('[data-rate]').value);
            if(!name||!unit||!Number.isFinite(factor)||factor<=0||!valid(qty,100,.01)||!valid(rate,100,0)){
                error.textContent='Enter item name, unit, units, quantity and rate.';return;
            }
            additions.push({task_order_id:selected.id,to_number:selected.to_number,project_name:selected.project_name,
                item_name:name,item_description:q('[data-description]').value.trim(),size_text:q('[data-size]').value.trim(),
                unit,units_per_quantity:factor,quantity:qty,unit_rate:rate});
        }
        if(!additions.length){error.textContent='Select at least one item.';return;}
        additions.forEach(item=>addedRow(item,body));calculate();dialog.close();
    };
    dialog.showModal();order.disabled=true;error.textContent='Loading Task Orders...';
    request('index.php?action=list_bill_edit_orders&bill_id='+encodeURIComponent(billData.id)).then(result=>{
        orders=result.orders;order.replaceChildren(new Option('Select Task Order',''));
        orders.forEach(o=>order.add(new Option([o.to_number,o.project_name].filter(Boolean).join(' / '),o.id)));
        const current=billData.items[0]?.task_order_id;if(current&&orders.some(o=>Number(o.id)===Number(current)))order.value=String(current);
        order.disabled=false;error.textContent=orders.length?'':'No accessible Task Orders for this company.';loadItems();
    }).catch(e=>{error.textContent=e.message;});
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
    table.append(body);wrap.append(table);
    const add=document.createElement('button');add.type='button';add.className='button button-secondary';
    add.textContent='+ Add item';add.style.marginBottom='10px';add.onclick=()=>addItemDialog(body);
    card.append(add,wrap);
    const totals=document.createElement('div');totals.className='bill-document-total';const label=document.createElement('span');label.textContent='Corrected bill total';const amount=document.createElement('strong');amount.id='correctionTotal';amount.textContent='0.00';totals.append(label,amount);card.append(totals);
    const message=document.createElement('p');message.id='correctionFeedback';message.className='form-message';message.setAttribute('role','status');card.append(message);root.append(card);calculate();
    save.addEventListener('click',async()=>{message.textContent='';message.className='form-message';const rows=[...document.querySelectorAll('.bill-correction-row')].map(row=>({
        ...(row._newItem?{task_order_id:row._newItem.task_order_id,task_order_item_id:row._newItem.task_order_item_id||0,
            item_name:row._newItem.item_name,item_description:row._newItem.item_description,size_text:row._newItem.size_text,
            unit:row._newItem.unit,units_per_quantity:row._newItem.units_per_quantity}:{}),
        id:Number(row.dataset.id),quantity:$('.correction-quantity',row).value,
        unit_rate:$('.correction-rate',row).value,remove:row.dataset.removed==='1'
    }));const form=new FormData();form.set('action','save_bill_correction');form.set('bill_id',String(bill.id));form.set('items_json',JSON.stringify(rows));save.disabled=true;try{const result=await request('index.php',{method:'POST',body:form});const notice=result.status_code==='Deleted'?'&deleted=1':'&corrected=1';location.href=`bill-view.php?id=${encodeURIComponent(bill.id)}${notice}`}catch(error){message.textContent=error.message;message.classList.add('error');save.disabled=false}});
}
async function load(){try{const data=await request(`index.php?action=get_bill&id=${encodeURIComponent(window.billEditId)}`);render(data.bill)}catch(error){const message=$('#billEditMessage');message.textContent=error.message;message.hidden=false;$('#billEditContent').replaceChildren()}}
load();
