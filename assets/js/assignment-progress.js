const progressDialog=document.querySelector('#assignmentProgressDialog');
const progressForm=document.querySelector('#assignmentProgressForm');
const progressRoot=document.querySelector('#assignmentProgressHistory');

async function progressRequest(url,options={}){
    const response=await fetch(url,options);
    const data=await response.json();
    if(!response.ok||!data.success)throw new Error(data.message||'Could not load assignment history.');
    return data;
}

function setAssignmentTab(name){
    const individual=name==='individual';
    document.querySelector('#assignmentIndividualTab').hidden=!individual;
    document.querySelector('#assignmentBulkTab').hidden=individual;
    document.querySelectorAll('[data-assignment-tab]').forEach(button=>{
        const active=button.dataset.assignmentTab===name;
        button.classList.toggle('button-primary',active);
        button.classList.toggle('button-secondary',!active);
    });
}

async function loadAssignmentProgress(id){
    progressRoot.replaceChildren();
    const data=await progressRequest(`index.php?action=get_employee_assignment_history&id=${encodeURIComponent(id)}`);
    const assignment=data.assignment;
    document.querySelector('#assignmentProgressContext').textContent=[assignment.title,assignment.employee_name,assignment.department_name].filter(Boolean).join(' | ');
    progressForm.elements.id.value=assignment.id;
    const cancelled=assignment.status==='Cancelled';
    if(!cancelled)progressForm.elements.status.value=assignment.status;
    const canEdit=Boolean(data.can_edit&&window.canApp?.('employees','edit'));
    const hasBulk=canEdit&&Number(assignment.task_order_item_id)>0;
    document.querySelector('#assignmentIndividualTabButton').hidden=cancelled;
    document.querySelector('#assignmentBulkTabButton').hidden=!hasBulk;
    progressForm.hidden=!canEdit||cancelled;
    const bulkActions=document.querySelector('#assignmentBulkActions');
    if(bulkActions)bulkActions.hidden=!hasBulk;
    if(cancelled&&hasBulk)setAssignmentTab('bulk');
    else setAssignmentTab('individual');
    if(cancelled&&!hasBulk){const notice=document.createElement('p');notice.className='muted-copy';notice.textContent='This assignment is cancelled. Use the item-wide action when a shared status update is needed.';document.querySelector('#assignmentIndividualTab').append(notice);}
    if(!data.history.length){const empty=document.createElement('p');empty.className='muted-copy';empty.textContent='No progress history has been added yet.';progressRoot.append(empty);return;}
    const table=document.createElement('table');table.className='assignment-history-table';
    const head=document.createElement('thead');const heading=document.createElement('tr');['DATE / TIME','STATUS','PROGRESS UPDATE'].forEach(text=>{const th=document.createElement('th');th.textContent=text;heading.append(th);});head.append(heading);
    const body=document.createElement('tbody');data.history.forEach(record=>{const row=document.createElement('tr');const date=new Date(String(record.created_at).replace(' ','T'));const dateText=Number.isNaN(date.getTime())?record.created_at:date.toLocaleString();[dateText,record.status,record.progress_note].forEach(value=>{const td=document.createElement('td');td.textContent=value||'-';row.append(td);});body.append(row);});table.append(head,body);progressRoot.append(table);
}

if(progressDialog&&progressForm){
    document.addEventListener('click',event=>{const close=event.target.closest('[data-close="assignmentProgressDialog"]');if(close)progressDialog.close();});
    document.addEventListener('click',event=>{const tab=event.target.closest('[data-assignment-tab]');if(tab&&!tab.hidden)setAssignmentTab(tab.dataset.assignmentTab);});
    document.addEventListener('click',async event=>{
        const button=event.target.closest('[data-bulk-assignment-status]');if(!button)return;
        const assignmentId=progressForm.elements.id.value;if(!assignmentId)return;
        const status=button.dataset.bulkAssignmentStatus;
        if(!window.confirm(`Apply ${button.textContent} to every assignment for this item across all departments?`))return;
        button.disabled=true;const message=document.querySelector('#assignmentBulkMessage');message.textContent='';
        const body=new FormData();body.set('action','bulk_update_item_assignments');body.set('id',assignmentId);body.set('status',status);
        try{const data=await progressRequest('index.php',{method:'POST',body});message.textContent=data.message;await loadAssignmentProgress(assignmentId);window.dispatchEvent(new CustomEvent('assignment-progress-saved'));}
        catch(error){message.textContent=error.message;}
        finally{button.disabled=false;}
    });
    document.addEventListener('click',async event=>{
        const button=event.target.closest('[data-assignment-progress]');if(!button)return;
        document.querySelector('#assignmentProgressMessage').textContent='';document.querySelector('#assignmentBulkMessage').textContent='';
        progressForm.reset();setAssignmentTab('individual');progressDialog.showModal();
        try{await loadAssignmentProgress(button.dataset.assignmentProgress);}catch(error){progressRoot.textContent=error.message;}
    });
    progressForm.addEventListener('submit',async event=>{
        event.preventDefault();const button=progressForm.querySelector('button[type="submit"]');button.disabled=true;
        const body=new FormData(progressForm);body.set('action','save_employee_assignment_progress');
        try{await progressRequest('index.php',{method:'POST',body});progressForm.elements.progress_note.value='';document.querySelector('#assignmentProgressMessage').textContent='Progress update saved.';await loadAssignmentProgress(progressForm.elements.id.value);window.dispatchEvent(new CustomEvent('assignment-progress-saved'));}
        catch(error){document.querySelector('#assignmentProgressMessage').textContent=error.message;}
        finally{button.disabled=false;}
    });
}
