const $=(selector,root=document)=>root.querySelector(selector);
async function request(url,options={}){const response=await fetch(url,options);const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'The request could not be completed.');return data;}
const money=value=>Number(value||0).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
const quantity=value=>Number(value||0).toLocaleString('en-US',{maximumFractionDigits:2,useGrouping:false});
const units=value=>Number(value||0).toLocaleString('en-US',{maximumFractionDigits:3});
function addCell(row,text,className=''){const cell=document.createElement('td');cell.textContent=text??'-';if(className)cell.className=className;row.append(cell);return cell;}
let billData;
function editableCell(row,key,value,maxLength=0,multiline=false){
    const cell=document.createElement('td'),input=document.createElement(multiline?'textarea':'input');
    if(maxLength)input.maxLength=maxLength;
    if(multiline)input.rows=2;
    input.value=value??'';input.dataset.itemField=key;input.setAttribute('aria-label',key.replaceAll('_',' '));
    cell.append(input);row.append(cell);return input;
}
function itemFields(row,item){
    editableCell(row,'item_name',item.item_name,190);
    editableCell(row,'item_description',item.item_description,0,true);
    editableCell(row,'size_text',item.size_text,100);
}
function totalUnitsField(row){
    const cell=document.createElement('td'),input=document.createElement('input');
    input.type='number';input.min='0.001';input.step='0.001';input.className='correction-units';input.setAttribute('aria-label','Total units');
    input.addEventListener('input',()=>{
        const qty=Number($('.correction-quantity',row).value);
        if(qty>0&&Number.isFinite(Number(input.value)))row.dataset.unitFactor=String(Number(input.value)/qty);
        calculate();
    });
    cell.append(input);row.append(cell);
}
function itemUnit(row,item){
    editableCell(row,'unit',item.unit,40);
}
function headerField(parent,label,value,type='text',limit=0){
    const wrapper=document.createElement('label');wrapper.className='field';
    const caption=document.createElement('span');caption.textContent=label;
    const input=document.createElement('input');input.type=type;input.value=value??'';if(limit)input.maxLength=limit;
    wrapper.append(caption,input);parent.append(wrapper);return input;
}
function calculate(){
    let total=0;
    document.querySelectorAll('.bill-correction-row').forEach(row=>{
        const qty=Number($('.correction-quantity',row).value||0),rate=Number($('.correction-rate',row).value||0);
        const factor=Number(row.dataset.unitFactor||0),lineUnits=Math.round(qty*factor*1000)/1000,amount=Math.round(lineUnits*rate*100)/100;
        const unitField=$('.correction-units',row);
        if(document.activeElement!==unitField)unitField.value=row.dataset.removed==='1'?'':String(lineUnits);
        unitField.disabled=row.dataset.removed==='1';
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
    link.textContent=item.to_number||item.project_name||'Task Order';ref.append(link);
    if(!item.task_order_item_id){const tag=document.createElement('small');tag.textContent='Reference / manual';tag.style.display='block';ref.append(tag);}
    row.append(ref);
    itemFields(row,item);
    const field=(cls,value,step)=>{const cell=document.createElement('td'),input=document.createElement('input');
        input.type='number';input.min='0';input.step=step;input.className=cls;input.value=value;
        input.addEventListener('input',calculate);cell.append(input);row.append(cell);return input;};
    field('correction-quantity',item.quantity,'0.01');itemUnit(row,item);
    totalUnitsField(row);field('correction-rate',Number(item.unit_rate).toFixed(2),'0.01');
    addCell(row,'','correction-amount');
    const action=document.createElement('td'),remove=document.createElement('button');
    remove.type='button';remove.className='text-action danger-action';remove.textContent='Remove';
    remove.onclick=()=>{row.remove();calculate();};action.append(remove);row.append(action);body.append(row);
}
function addItemDialog(body){
    const dialog=document.createElement('dialog');dialog.className='bill-add-dialog';
    dialog.innerHTML='<div class="ba-shell">'+
      '<header class="ba-header"><div><h2>Add bill item</h2><p data-company></p></div><button type="button" class="ba-close" data-close aria-label="Close">&times;</button></header>'+
      '<nav class="ba-tabs"><button type="button" data-mode="source" aria-selected="true">From Task Order</button><button type="button" data-mode="manual" aria-selected="false">New item</button></nav>'+
      '<div class="ba-body"><label class="ba-label">Task Order<select data-order></select></label>'+
      '<section data-source><p class="ba-help">Select items to copy or bill from the available quantity.</p><div class="ba-table-wrap"><table class="ba-table"><thead><tr><th>Select</th><th>Item / Description</th><th>Ordered</th><th>Billed</th><th>Available</th><th>Use as</th><th>Qty</th><th>Rate</th></tr></thead><tbody data-lines></tbody></table></div><p data-empty class="ba-help"></p></section>'+
      '<section data-manual hidden><div class="ba-fields">'+
      '<label class="ba-label">Item name<input data-name maxlength="190"></label><label class="ba-label">Description<textarea data-description rows="2"></textarea></label>'+
      '<label class="ba-label">Size<input data-size maxlength="100"></label><label class="ba-label">Unit<input data-unit value="Pcs" maxlength="40"></label>'+
      '<label class="ba-label">Units per quantity<input data-factor type="number" min="0.001" step="0.001" value="1"></label>'+
      '<label class="ba-label">Quantity<input data-qty type="number" min="0.01" step="0.01" value="1"></label>'+
      '<label class="ba-label">Unit rate<input data-rate type="number" min="0" step="0.01" value="0"></label></div></section>'+
      '<p data-error class="ba-error" role="status"></p></div>'+
      '<footer class="ba-footer"><button type="button" class="button button-secondary" data-cancel>Cancel</button><button type="button" class="button button-primary" data-add>Add to bill</button></footer></div>';
    document.body.append(dialog);
    const q=sel=>dialog.querySelector(sel),order=q('[data-order]'),source=q('[data-source]'),manual=q('[data-manual]');
    const lines=q('[data-lines]'),empty=q('[data-empty]'),error=q('[data-error]');
    q('[data-company]').textContent=billData.company_name||billData.customer_name||'Bill company';
    let mode='source',token=0,orders=[];
    const valid=(n,scale,min)=>Number.isFinite(n)&&n>=min&&Math.abs(n*scale-Math.round(n*scale))<1e-7;
    const usedSources=()=>new Set([
        ...billData.items.map(i=>Number(i.task_order_item_id||0)),
        ...[...body.rows].map(r=>Number(r._newItem?.task_order_item_id||0))
    ].filter(Boolean));
    const loadItems=async()=>{
        const current=++token;lines.replaceChildren();empty.textContent='';error.textContent='';
        if(!order.value){empty.textContent='Select a Task Order.';return;}
        empty.textContent='Loading items...';
        try{
            const result=await request('index.php?action=get_billable_task_order_items&ids='+encodeURIComponent(order.value));
            if(current!==token)return;
            empty.textContent='';const used=usedSources();
            if(!result.items.length){empty.textContent='This Task Order has no items.';return;}
            result.items.forEach(item=>{
                const tr=document.createElement('tr');
                const selectCell=document.createElement('td'),check=document.createElement('input');check.type='checkbox';
                check.setAttribute('aria-label','Select '+item.item_name);selectCell.append(check);tr.append(selectCell);
                const detail=document.createElement('td'),name=document.createElement('strong'),desc=document.createElement('small');
                name.textContent=item.item_name;desc.textContent=[item.item_description,item.size_text].filter(Boolean).join(' / ');
                detail.append(name,desc);tr.append(detail);
                addCell(tr,quantity(item.ordered_quantity));addCell(tr,quantity(item.billed_quantity));addCell(tr,quantity(item.remaining_quantity));
                const kindCell=document.createElement('td'),kind=document.createElement('select');
                const canLink=Number(item.remaining_quantity)>0&&!used.has(Number(item.id));
                if(canLink)kind.add(new Option('Pending bill','linked'));
                kind.add(new Option('Reference copy','reference'));kind.value='reference';
                kindCell.append(kind);tr.append(kindCell);
                const field=(value,step)=>{const td=document.createElement('td'),input=document.createElement('input');
                    input.type='number';input.min='0';input.step=step;input.value=value;td.append(input);tr.append(td);return input;};
                const qty=field(quantity(canLink?item.remaining_quantity:item.ordered_quantity),'0.01');
                const rate=field(Number(item.unit_rate).toFixed(2),'0.01');
                kind.onchange=()=>{qty.value=quantity(kind.value==='linked'?item.remaining_quantity:item.ordered_quantity);};
                tr._selection={item,check,kind,qty,rate};lines.append(tr);
            });
        }catch(e){if(current===token){empty.textContent='';error.textContent=e.message;}}
    };
    const close=()=>dialog.close();q('[data-close]').onclick=close;q('[data-cancel]').onclick=close;
    dialog.addEventListener('close',()=>dialog.remove(),{once:true});
    dialog.addEventListener('click',e=>{if(e.target===dialog)close();});
    dialog.querySelectorAll('[data-mode]').forEach(button=>button.onclick=()=>{
        mode=button.dataset.mode;source.hidden=mode!=='source';manual.hidden=mode!=='manual';error.textContent='';
        dialog.querySelectorAll('[data-mode]').forEach(b=>b.setAttribute('aria-selected',String(b===button)));
        if(mode==='source'&&!lines.rows.length)loadItems();
    });
    order.onchange=()=>{loadItems();};
    q('[data-add]').onclick=()=>{
        error.textContent='';const selected=orders.find(o=>String(o.id)===order.value);
        if(!selected){error.textContent='Select a Task Order.';return;}
        const additions=[];
        if(mode==='source'){
            for(const tr of lines.rows){
                const {item,check,kind,qty,rate}=tr._selection;if(!check.checked)continue;
                const n=Number(qty.value),r=Number(rate.value),linked=kind.value==='linked';
                if(!valid(n,100,.01)||!valid(r,100,0)||(linked&&n>Number(item.remaining_quantity))){
                    error.textContent='Check the selected quantities and rates.';return;}
                additions.push({...item,task_order_item_id:linked?item.id:0,quantity:n,unit_rate:r,
                    units_per_quantity:Number(item.ordered_quantity)>0?Number(item.total_units)/Number(item.ordered_quantity):0});
            }
        }else{
            const name=q('[data-name]').value.trim(),unit=q('[data-unit]').value.trim(),factor=Number(q('[data-factor]').value);
            const qty=Number(q('[data-qty]').value),rate=Number(q('[data-rate]').value);
            if(!name||!unit||!Number.isFinite(factor)||factor<=0||!valid(qty,100,.01)||!valid(rate,100,0)){
                error.textContent='Enter item name, unit, units, quantity and rate.';return;}
            additions.push({task_order_id:selected.id,to_number:selected.to_number,project_name:selected.project_name,
                item_name:name,item_description:q('[data-description]').value.trim(),size_text:q('[data-size]').value.trim(),
                unit,units_per_quantity:factor,quantity:qty,unit_rate:rate});
        }
        if(!additions.length){error.textContent='Select at least one item.';return;}
        additions.forEach(item=>addedRow(item,body));calculate();close();
    };
    dialog.showModal();order.disabled=true;q('[data-add]').disabled=true;empty.textContent='Loading Task Orders...';
    request('index.php?action=list_bill_edit_orders&bill_id='+encodeURIComponent(billData.id)+'&client_id='+encodeURIComponent(billData.editClientId||billData.client_id||0)).then(result=>{
        orders=result.orders;order.replaceChildren(new Option('Select Task Order',''));
        orders.forEach(o=>order.add(new Option([o.to_number,o.project_name].filter(Boolean).join(' / '),o.id)));
        const current=billData.items[0]?.task_order_id;
        if(current&&orders.some(o=>Number(o.id)===Number(current)))order.value=String(current);
        else if(orders.length===1)order.value=String(orders[0].id);
        order.disabled=false;q('[data-add]').disabled=false;
        empty.textContent=orders.length?'':'No accessible Task Orders for this company.';if(order.value)loadItems();
    }).catch(e=>{empty.textContent='';error.textContent=e.message;});
}
function render(bill){
    billData=bill;const root=$('#billEditContent');root.replaceChildren();
    const card=document.createElement('section');card.className='form-card bill-correction-card';
    const toolbar=document.createElement('div');toolbar.className='list-toolbar';
    const heading=document.createElement('div');heading.innerHTML='<h2></h2><p class="muted-copy"></p>';$('h2',heading).textContent=bill.bill_number;$('p',heading).textContent=`${bill.company_name||bill.customer_name||'Client'} · ${bill.status_code}`;
    const buttons=document.createElement('div');buttons.className='to-view-actions';const back=document.createElement('a');back.className='button button-secondary button-link';back.href=`bill-view.php?id=${encodeURIComponent(bill.id)}`;back.textContent='Cancel';const save=document.createElement('button');save.id='saveBillCorrection';save.className='button button-primary';save.type='button';save.textContent='Save Correction';buttons.append(back,save);toolbar.append(heading,buttons);card.append(toolbar);
    const notice=document.createElement('div');notice.className='bill-correction-rule';
    const credit=document.createElement('span');credit.textContent=`Amount received: ${money(bill.received_amount)} · Discount: ${money(bill.discount_amount)} · Current bill total: ${money(bill.total_amount)}`;
    const details=document.createElement('div');details.className='bill-edit-details';
    const numberInput=headerField(details,'Bill Number',bill.bill_number,'text',40);numberInput.required=true;
    const subjectInput=headerField(details,'Bill Name / Subject',bill.subject,'text',255);subjectInput.required=true;
    const poInput=headerField(details,'PO Number',bill.po_number,'text',100);poInput.placeholder='Optional';
    const dateInput=headerField(details,'Bill Date',String(bill.bill_date||bill.created_at||'').slice(0,10),'date');dateInput.required=true;
    const clientLabel=document.createElement('label');clientLabel.className='field';
    const clientCaption=document.createElement('span');clientCaption.textContent='Client / Company';
    const clientSelect=document.createElement('select');clientSelect.required=true;clientSelect.add(new Option(bill.company_name||bill.customer_name||'Current client',String(bill.client_id||'')));
    clientLabel.append(clientCaption,clientSelect);details.append(clientLabel);
    const vatLabel=document.createElement('label');vatLabel.className='field bill-edit-vat';
    const vatInput=document.createElement('input');vatInput.type='checkbox';vatInput.checked=Number(bill.vat_included)===1;
    vatLabel.append(vatInput,document.createTextNode('Bill amount includes VAT (15%)'));details.append(vatLabel);
    card.append(details);
    billData.editClientId=String(bill.client_id||'');
    request('index.php?action=list_bill_edit_orders&bill_id='+encodeURIComponent(bill.id)+'&clients=1').then(result=>{
        const current=clientSelect.value;clientSelect.replaceChildren();
        result.clients.forEach(c=>clientSelect.add(new Option([c.company_name,c.customer_name].filter(Boolean).join(' / '),c.id)));
        if(![...clientSelect.options].some(o=>o.value===current))clientSelect.add(new Option(bill.company_name||bill.customer_name||'Current client',current));
        clientSelect.value=current;
    }).catch(error=>{clientSelect.title=error.message;});
    const clientHelp=document.createElement('small');clientHelp.className='muted-copy';clientLabel.append(clientHelp);
    clientSelect.addEventListener('change',()=>{billData.editClientId=clientSelect.value;
        clientHelp.textContent=clientSelect.value===String(bill.client_id)?'':'If the company changes, remove the previous company items and add items from the new company.';});
    const rule=document.createElement('strong');rule.id='correctionRule';notice.append(credit,rule);card.append(notice);
    const wrap=document.createElement('div');wrap.className='table-wrap';const table=document.createElement('table');table.className='bill-correction-table';const thead=document.createElement('thead');const head=document.createElement('tr');
    ['#','TO / PROJECT','ITEM','DESCRIPTION','SIZE','BILLED QTY','UNIT','TOTAL UNITS','UNIT RATE','AMOUNT','ACTION'].forEach(title=>{const th=document.createElement('th');th.textContent=title;head.append(th)});thead.append(head);table.append(thead);const body=document.createElement('tbody');
    bill.items.forEach((item,index)=>{const row=document.createElement('tr');row.className='bill-correction-row';row.dataset.id=item.id;row.dataset.unitFactor=Number(item.quantity)>0?Number(item.total_units)/Number(item.quantity):0;
        addCell(row,index+1);const orderCell=document.createElement('td');const orderLabel=[item.to_number,item.project_name].filter(Boolean).join(' / ')||'-';if(item.task_order_id){const orderLink=document.createElement('a');orderLink.href='task-order-view.php?id='+encodeURIComponent(item.task_order_id);orderLink.textContent=orderLabel;orderCell.append(orderLink)}else orderCell.textContent=orderLabel;row.append(orderCell);itemFields(row,item);
        const qtyCell=document.createElement('td');const qty=document.createElement('input');qty.className='correction-quantity';qty.type='number';qty.min='0';qty.step='0.01';qty.value=quantity(item.quantity);qty.setAttribute('aria-label',`Billed quantity for ${item.item_name}`);qty.addEventListener('input',calculate);qtyCell.append(qty);row.append(qtyCell);
        itemUnit(row,item);totalUnitsField(row);const rateCell=document.createElement('td');const rate=document.createElement('input');rate.className='correction-rate';rate.type='number';rate.min='0';rate.step='0.01';rate.value=Number(item.unit_rate).toFixed(2);rate.setAttribute('aria-label',`Unit rate for ${item.item_name}`);rate.addEventListener('input',calculate);rateCell.append(rate);row.append(rateCell);addCell(row,'','correction-amount');
        const actionCell=document.createElement('td');const remove=document.createElement('button');remove.type='button';remove.className='text-action danger-action correction-remove';remove.textContent='Remove';remove.addEventListener('click',()=>{const removed=row.dataset.removed!=='1';row.dataset.removed=removed?'1':'0';remove.textContent=removed?'Restore':'Remove';row.classList.toggle('is-removed',removed);qty.disabled=removed;rate.disabled=removed;calculate()});actionCell.append(remove);row.append(actionCell);body.append(row);
    });
    table.append(body);wrap.append(table);
    const add=document.createElement('button');add.type='button';add.className='button button-secondary bill-add-trigger';
    add.textContent='+ Add item';add.style.marginBottom='10px';add.onclick=()=>addItemDialog(body);
    card.append(add,wrap);
    const totals=document.createElement('div');totals.className='bill-document-total';const label=document.createElement('span');label.textContent='Corrected bill total';const amount=document.createElement('strong');amount.id='correctionTotal';amount.textContent='0.00';totals.append(label,amount);card.append(totals);
    const message=document.createElement('p');message.id='correctionFeedback';message.className='form-message';message.setAttribute('role','status');card.append(message);root.append(card);calculate();
    save.addEventListener('click',async()=>{if(!numberInput.reportValidity()||!subjectInput.reportValidity()||!dateInput.reportValidity()||!clientSelect.reportValidity())return;
    message.textContent='';message.className='form-message';const rows=[...document.querySelectorAll('.bill-correction-row')].map(row=>({
        ...(row._newItem?{task_order_id:row._newItem.task_order_id,task_order_item_id:row._newItem.task_order_item_id||0,
            item_name:row._newItem.item_name,item_description:row._newItem.item_description,size_text:row._newItem.size_text,
            unit:row._newItem.unit,units_per_quantity:row._newItem.units_per_quantity}:{}),
        ...Object.fromEntries([...row.querySelectorAll('[data-item-field]')].map(input=>[input.dataset.itemField,input.value.trim()])),
        units_per_quantity:Number(row.dataset.unitFactor),
        id:Number(row.dataset.id),quantity:$('.correction-quantity',row).value,
        unit_rate:$('.correction-rate',row).value,remove:row.dataset.removed==='1'
    }));const form=new FormData();form.set('action','save_bill_correction');form.set('bill_id',String(bill.id));form.set('po_number',poInput.value.trim());form.set('bill_number',numberInput.value.trim());form.set('subject',subjectInput.value.trim());
    form.set('bill_date',dateInput.value);form.set('client_id',clientSelect.value);form.set('vat_included',vatInput.checked?'1':'0');form.set('items_json',JSON.stringify(rows));save.disabled=true;try{const result=await request('index.php',{method:'POST',body:form});const notice=result.status_code==='Deleted'?'&deleted=1':'&corrected=1';location.href=`bill-view.php?id=${encodeURIComponent(bill.id)}${notice}`}catch(error){message.textContent=error.message;message.classList.add('error');save.disabled=false}});
}
async function load(){try{const data=await request(`index.php?action=get_bill&id=${encodeURIComponent(window.billEditId)}`);render(data.bill)}catch(error){const message=$('#billEditMessage');message.textContent=error.message;message.hidden=false;$('#billEditContent').replaceChildren()}}
load();
