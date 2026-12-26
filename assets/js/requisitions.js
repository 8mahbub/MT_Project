const $=selector=>document.querySelector(selector);
const money=value=>Number(value||0).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
function dateLabel(value){const date=new Date(String(value||'').replace(' ','T'));return Number.isNaN(date.getTime())?value||'-':date.toLocaleString('en-GB',{day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'});}
function cell(row,value,className=''){const node=document.createElement('td');node.textContent=value??'-';if(className)node.className=className;row.append(node);return node;}
async function loadRequisitions(){
    const query=$('#requisitionSearch').value.trim();$('#requisitionRows').innerHTML='<tr><td colspan="7" class="empty-row">Loading requisitions.</td></tr>';
    try{
        const response=await fetch('index.php?action=list_requisitions&q='+encodeURIComponent(query)),data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'Could not load requisitions.');
        const rows=$('#requisitionRows');rows.replaceChildren();const requisitions=data.requisitions||[];
        if(!requisitions.length){const row=document.createElement('tr');const empty=cell(row,query?'No requisitions match this search.':'No requisitions have been submitted yet.','empty-row');empty.colSpan=7;rows.append(row);}
        requisitions.forEach(item=>{
            const row=document.createElement('tr');cell(row,dateLabel(item.created_at));
            const reqCell=cell(row,'');const numberLink=document.createElement('a');numberLink.href='requisition-view.php?id='+encodeURIComponent(item.id);numberLink.textContent=item.requisition_number||'REQ-'+item.id;reqCell.append(numberLink);
            const to=cell(row,'');const toLabel=item.to_number||'TO-'+item.task_order_id;if(window.canApp('task_orders','view')){const link=document.createElement('a');link.href='task-order-view.php?id='+encodeURIComponent(item.task_order_id);link.textContent=toLabel;to.append(link);}else to.textContent=toLabel;
            cell(row,[item.project_name,[item.customer_name,item.company_name].filter(Boolean).join(' - ')].filter(Boolean).join(' - '));cell(row,item.line_count);cell(row,money(item.total_amount),'payment-amount');
            const actions=cell(row,'','row-actions requisition-row-actions');
            const view=document.createElement('a');view.className='button button-secondary button-link';view.href='requisition-view.php?id='+encodeURIComponent(item.id);view.textContent='View';actions.append(view);
            if(Boolean(Number(item.can_edit_record))&&window.canApp('requisitions','edit')){const edit=document.createElement('a');edit.className='button button-secondary button-link';edit.href='requisition-form.php?edit_id='+encodeURIComponent(item.id)+'&return_to=list';edit.textContent='Edit';actions.append(edit);}
            if(Boolean(Number(item.can_delete_record))&&window.canApp('requisitions','delete')){const remove=document.createElement('button');remove.type='button';remove.className='button button-danger';remove.textContent='Delete';remove.addEventListener('click',async()=>{if(!window.confirm('Delete '+(item.requisition_number||'this requisition')+' and all its cost lines?'))return;const form=new FormData();form.set('action','delete_requisition');form.set('id',String(item.id));remove.disabled=true;try{const result=await fetch('index.php',{method:'POST',body:form}),payload=await result.json();if(!result.ok||!payload.success)throw new Error(payload.message||'Could not delete this requisition.');await loadRequisitions();}catch(error){window.alert(error.message);remove.disabled=false;}});actions.append(remove);}
            rows.append(row);
        });
        $('#requisitionCount').textContent=requisitions.length+' '+(requisitions.length===1?'requisition':'requisitions');
    }catch(error){const row=document.createElement('tr');const empty=cell(row,error.message,'empty-row');empty.colSpan=7;$('#requisitionRows').replaceChildren(row);$('#requisitionCount').textContent='';}
}
let timer;$('#requisitionSearch').addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(loadRequisitions,250);});loadRequisitions();
