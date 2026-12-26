const $=selector=>document.querySelector(selector);
let employeeData=null;
let employeeDepartmentWork=null;

async function request(url,options={}){const response=await fetch(url,options);const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'The request could not be completed.');return data;}
function initials(name){return String(name||'').trim().split(/\s+/).slice(0,2).map(part=>part[0]||'').join('').toUpperCase()||'E';}
function infoCard(label,value,wide=false){const card=document.createElement('div');card.className='employee-info-card'+(wide?' wide':'');const title=document.createElement('span');title.textContent=label;const detail=document.createElement('strong');detail.textContent=value||'-';card.append(title,detail);return card;}
function showError(message){const banner=$('#employeeViewMessage');banner.textContent=message;banner.hidden=false;}
function setEmployeeAssignmentTab(name){
    const individual=name==='individual';
    $('#employeeAssignmentIndividualTab').hidden=!individual;
    $('#employeeAssignmentBulkTab').hidden=individual;
    document.querySelectorAll('[data-employee-assignment-tab]').forEach(button=>{const active=button.dataset.employeeAssignmentTab===name;button.classList.toggle('button-primary',active);button.classList.toggle('button-secondary',!active);});
}
function workTime(value){const date=new Date(String(value||'').replace(' ','T'));return Number.isNaN(date.getTime())?0:date.getTime();}
function addCheck(root,text,value,className,disabled=false){const label=document.createElement('label');label.className='assignment-check';const input=document.createElement('input');input.type='checkbox';input.className=className;input.value=String(value);input.disabled=disabled;const span=document.createElement('span');span.textContent=text;label.append(input,span);root.append(label);return label;}

async function loadAssignments(){
    const body=$('#employeeAssignmentRows');body.replaceChildren();
    const data=await request(`index.php?action=list_employee_assignments&employee_id=${encodeURIComponent(window.employeeViewId)}`);
    $('#employeeWorkCount').textContent=`${data.assignments.length} ${data.assignments.length===1?'assignment':'assignments'}`;
    if(!data.assignments.length){const row=document.createElement('tr');const td=document.createElement('td');td.colSpan=5;td.className='empty-row';td.textContent='No pending, on-hold, or in-progress assignments for this employee.';row.append(td);body.append(row);return;}
    data.assignments.sort((a,b)=>workTime(b.created_at)-workTime(a.created_at));
    data.assignments.forEach(item=>{
        const row=document.createElement('tr');
        const work=document.createElement('td');const title=document.createElement('strong');title.textContent=item.title;const details=document.createElement('small');details.className='employee-work-detail';details.textContent=String(item.details||'').replace(/[\r\n]+/g,', ').replace(/\s{2,}/g,' ').trim();work.append(title);if(details.textContent)work.append(details);
        const order=document.createElement('td');order.textContent=[item.to_number||'',item.project_name||''].filter(Boolean).join(' · ')||'Additional / Other Work';
        const status=document.createElement('td');const badge=document.createElement('span');badge.className='work-status '+String(item.status||'').toLowerCase().replaceAll(' ','-');badge.textContent=item.status;status.append(badge);
        const due=document.createElement('td');due.textContent=item.due_at||'—';
        const action=document.createElement('td');const link=document.createElement('a');link.className='button button-secondary button-link';link.href=`employee-view.php?id=${encodeURIComponent(window.employeeViewId)}&assignment_id=${encodeURIComponent(item.id)}#employeeProgressPanel`;link.textContent='View / update';action.append(link);
        row.append(work,order,status,due,action);body.append(row);
    });
}

async function loadProgress(assignmentId){
    const panel=$('#employeeProgressPanel');panel.hidden=false;$('#employeeProgressHistory').replaceChildren();
    const data=await request(`index.php?action=get_employee_assignment_history&id=${encodeURIComponent(assignmentId)}&employee_id=${encodeURIComponent(window.employeeViewId)}`);
    const assignment=data.assignment;$('#employeeProgressTitle').textContent=assignment.title;$('#employeeProgressMeta').textContent=[assignment.employee_name,assignment.department_name,assignment.status,assignment.due_at?`Due ${assignment.due_at}`:'No due date'].join(' | ');
    const orderLink=$('#employeeProgressOrderLink');if(assignment.task_order_id){orderLink.href=`task-order-view.php?id=${encodeURIComponent(assignment.task_order_id)}`;orderLink.hidden=false;}else orderLink.hidden=true;
    const form=$('#employeeProgressForm');form.elements.id.value=assignment.id;const cancelled=assignment.status==='Cancelled';if(!cancelled)form.elements.status.value=assignment.status;
    const canEdit=Boolean(data.can_edit&&window.canApp?.('employees','edit'));const hasBulk=canEdit&&Number(assignment.task_order_item_id)>0;
    $('#employeeAssignmentIndividualTabButton').hidden=cancelled;$('#employeeAssignmentBulkTabButton').hidden=!hasBulk;form.hidden=!canEdit||cancelled;$('#employeeAssignmentBulkActions').hidden=!hasBulk;
    if(cancelled&&hasBulk)setEmployeeAssignmentTab('bulk');else setEmployeeAssignmentTab('individual');
    if(cancelled&&!hasBulk){const notice=document.createElement('p');notice.className='employee-empty';notice.textContent='This assignment is cancelled.';$('#employeeAssignmentIndividualTab').append(notice);}
    if(!data.history.length){const empty=document.createElement('p');empty.className='employee-empty';empty.textContent='No progress history has been recorded yet.';$('#employeeProgressHistory').append(empty);return;}
    const table=document.createElement('table');table.className='employee-history-table';const head=document.createElement('thead');const hr=document.createElement('tr');['DATE / TIME','STATUS','PROGRESS UPDATE'].forEach(value=>{const th=document.createElement('th');th.textContent=value;hr.append(th);});head.append(hr);const tbody=document.createElement('tbody');data.history.forEach(record=>{const row=document.createElement('tr');const date=new Date(String(record.created_at).replace(' ','T'));[Number.isNaN(date.getTime())?record.created_at:date.toLocaleString(),record.status,record.progress_note].forEach(value=>{const td=document.createElement('td');td.textContent=value||'-';row.append(td);});tbody.append(row);});table.append(head,tbody);$('#employeeProgressHistory').append(table);
}

async function loadEmployee(){
    try{
        const result=await request(`index.php?action=get_employee&id=${encodeURIComponent(window.employeeViewId)}`);employeeData=result.employee;
        const profile=$('#employeeProfile');profile.replaceChildren();const avatar=document.createElement('div');avatar.className='employee-avatar';avatar.textContent=initials(employeeData.employee_name);const copy=document.createElement('div');const name=document.createElement('h1');name.textContent=employeeData.employee_name;const subtitle=document.createElement('p');subtitle.textContent=[employeeData.department_name,employeeData.mobile].filter(Boolean).join(' · ');copy.append(name,subtitle);profile.append(avatar,copy);
        const info=$('#employeeInfo');info.replaceChildren(infoCard('Mobile number',employeeData.mobile),infoCard('Department',employeeData.department_name),infoCard('Address',employeeData.address,true),infoCard('Key activities',employeeData.key_activities,true),infoCard('Department description',employeeData.department_description,true));
        const recordActions=$('#employeeRecordActions');recordActions.replaceChildren();if(Number(employeeData.can_edit_record)){const edit=document.createElement('a');edit.className='button button-secondary button-link';edit.href=`employee-form.php?id=${encodeURIComponent(employeeData.id)}`;edit.textContent='Edit employee';recordActions.append(edit);}if(Number(employeeData.can_delete_record)){const del=document.createElement('button');del.type='button';del.className='button button-secondary danger-action';del.dataset.deleteEmployee=employeeData.id;del.textContent='Delete employee';recordActions.append(del);}
        const assignButton=$('#employeeAssignWorkButton');assignButton.disabled=!window.canApp?.('employees','add');assignButton.title=assignButton.disabled?'You do not have permission to assign work.':'';
        await loadAssignments();if(Number(window.employeeAssignmentId)>0)await loadProgress(window.employeeAssignmentId);
    }catch(error){showError(error.message);}
}

function setAssignMode(){
    const other=$('#employeeAssignType').value==='other';
    $('#employeeTaskOrderField').hidden=other;$('#employeeTaskItemsField').hidden=other;$('#employeeOtherTitleField').hidden=!other;$('#employeeOtherDetailsField').hidden=!other;
    $('#employeeAssignForm').elements.title.required=other;
    $('#employeeAssignForm').elements.title.disabled=!other;$('#employeeAssignForm').elements.details.disabled=!other;
}
async function loadEmployeeTaskItems(){
    const orderId=$('#employeeTaskOrderSelect').value;const root=$('#employeeTaskItems');root.replaceChildren();$('#employeeAssignForm').elements.task_order_id.value=orderId;
    if(!orderId){root.textContent='Choose a Task Order to see its available items.';return;}
    root.textContent='Loading available items.';
    try{
        const data=await request(`index.php?action=get_task_order_assignment_options&task_order_id=${encodeURIComponent(orderId)}&department_id=${encodeURIComponent(employeeData.department_id)}`);root.replaceChildren();
        const fixedTarget=(data.targets||[]).some(target=>Number(target.employee_id)===Number(employeeData.id));
        if(!fixedTarget){root.textContent='This employee is not available in the Task Order department.';return;}
        const eligible=(data.items||[]).filter(item=>Number(item.billed_quantity)<Number(item.quantity)&&Number(item.delivered_quantity)<Number(item.quantity));
        eligible.forEach(item=>{
            const existing=(data.assignments||[]).find(row=>Number(row.task_order_item_id)===Number(item.id)&&Number(row.department_id)===Number(employeeData.department_id)&&row.status!=='Cancelled');
            const label=`${item.serial_no?item.serial_no+'. ':''}${item.item_name}${item.size_text?' / '+item.size_text:''} · Qty ${item.quantity} ${item.unit||''}${existing?` · Already assigned to ${existing.employee_name}`:''}`;
            addCheck(root,label,item.id,'employee-task-item',Boolean(existing));
        });
        if(!eligible.length)root.textContent='No unbilled or undelivered items are available in this Task Order.';
    }catch(error){root.textContent=error.message;}
}
async function openAssignDialog(){
    const form=$('#employeeAssignForm');form.reset();form.elements.department_id.value=employeeData.department_id;form.elements.task_order_id.value='';form.elements.title.disabled=true;form.elements.details.disabled=true;$('#employeeTaskItems').textContent='Loading Task Orders.';$('#employeeTaskOrderSelect').replaceChildren(new Option('Select a Task Order',''));$('#employeeAssignMessage').textContent='';$('#employeeAssignMessage').className='form-message';
    const canViewTaskOrders=Boolean(window.canApp?.('task_orders','view'));$('#employeeAssignType').querySelector('option[value="task_order"]').disabled=!canViewTaskOrders;$('#employeeAssignType').value=canViewTaskOrders?'task_order':'other';
    setAssignMode();$('#employeeAssignDialog').showModal();
    try{
        employeeDepartmentWork=await request(`index.php?action=get_department_work&department_id=${encodeURIComponent(employeeData.department_id)}`);
        const select=$('#employeeTaskOrderSelect');select.replaceChildren(new Option('Select a Task Order',''));
        (employeeDepartmentWork.task_orders||[]).forEach(order=>select.add(new Option([order.to_number||`TO-${order.id}`,order.project_name].filter(Boolean).join(' · '),String(order.id))));
        $('#employeeTaskItems').textContent=select.options.length>1?'Choose a Task Order to see its items.':'No active Task Orders are available for this employee’s department.';
    }catch(error){$('#employeeTaskItems').textContent=error.message;}
}

$('#employeeProgressForm').addEventListener('submit',async event=>{
    event.preventDefault();const form=event.currentTarget;const button=form.querySelector('button[type="submit"]');const message=$('#employeeProgressMessage');button.disabled=true;message.textContent='';
    const body=new FormData(form);body.set('action','save_employee_assignment_progress');
    try{await request('index.php',{method:'POST',body});form.elements.progress_note.value='';message.textContent='Progress update saved.';await Promise.all([loadProgress(form.elements.id.value),loadAssignments()]);}
    catch(error){message.textContent=error.message;}
    finally{button.disabled=false;}
});

document.addEventListener('click',event=>{const tab=event.target.closest('[data-employee-assignment-tab]');if(tab&&!tab.hidden)setEmployeeAssignmentTab(tab.dataset.employeeAssignmentTab);const close=event.target.closest('[data-close="employeeAssignDialog"]');if(close)$('#employeeAssignDialog').close();});
document.addEventListener('click',async event=>{
    const button=event.target.closest('[data-bulk-status]');if(!button)return;const id=$('#employeeProgressForm').elements.id.value;if(!id)return;
    if(!window.confirm(`Apply ${button.textContent} to every assignment for this item across all departments?`))return;
    button.disabled=true;const message=$('#employeeAssignmentBulkMessage');message.textContent='';const body=new FormData();body.set('action','bulk_update_item_assignments');body.set('id',id);body.set('status',button.dataset.bulkStatus);
    try{const data=await request('index.php',{method:'POST',body});message.textContent=data.message;await Promise.all([loadProgress(id),loadAssignments()]);}
    catch(error){message.textContent=error.message;}
    finally{button.disabled=false;}
});
$('#employeeAssignWorkButton').addEventListener('click',openAssignDialog);
$('#employeeAssignType').addEventListener('change',setAssignMode);
$('#employeeTaskOrderSelect').addEventListener('change',loadEmployeeTaskItems);
$('#employeeAssignForm').addEventListener('submit',async event=>{
    event.preventDefault();const form=event.currentTarget;const button=form.querySelector('button[type="submit"]');const message=$('#employeeAssignMessage');message.textContent='';message.className='form-message';button.disabled=true;
    const type=$('#employeeAssignType').value;const orderId=type==='task_order'?$('#employeeTaskOrderSelect').value:'';const itemIds=type==='task_order'?[...form.querySelectorAll('.employee-task-item:checked')].map(input=>Number(input.value)):[];
    if(type==='task_order'&&!orderId){message.textContent='Choose a Task Order.';message.className='form-message error';button.disabled=false;return;}
    if(type==='task_order'&&!itemIds.length){message.textContent='Select at least one Task Order item.';message.className='form-message error';button.disabled=false;return;}
    if(type==='other'&&!form.elements.title.value.trim()){message.textContent='Enter a work title.';message.className='form-message error';button.disabled=false;return;}
    const body=new FormData(form);body.set('action','save_employee_assignment');body.set('task_order_id',orderId);body.set('targets_json',JSON.stringify([{employee_id:Number(employeeData.id),department_id:Number(employeeData.department_id)}]));body.set('item_ids_json',JSON.stringify(itemIds));
    try{await request('index.php',{method:'POST',body});$('#employeeAssignDialog').close();await loadAssignments();}
    catch(error){message.textContent=error.message;message.className='form-message error';}
    finally{button.disabled=false;}
});
$('#employeeRecordActions').addEventListener('click',async event=>{
    const button=event.target.closest('[data-delete-employee]');if(!button||!employeeData)return;
    if(!window.confirm(`Delete employee “${employeeData.employee_name}”? This cannot be undone.`))return;
    button.disabled=true;const body=new FormData();body.set('id',employeeData.id);body.set('action','delete_employee');
    try{await request('index.php',{method:'POST',body});window.location.href='employees.php';}
    catch(error){showError(error.message);button.disabled=false;}
});
loadEmployee();
