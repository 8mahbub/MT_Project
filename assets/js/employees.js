const $ = selector => document.querySelector(selector);
let employees = [];
let departments = [];
let currentDepartment = null;
let departmentWork = null;
let directoryDepartmentId = null;

let searchTimer;
const employeeRows = $('#employeeRows');
const departmentCards = $('#departmentCards');
const departmentPanel = $('#departmentWorkPanel');
const assignmentDialog = $('#workAssignmentDialog');
const assignmentForm = $('#workAssignmentForm');

async function request(url, options = {}) {
    const response = await fetch(url, options);
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'The request could not be completed.');
    return data;
}
async function post(action, formData) {
    formData.set('action', action);
    return request('index.php', { method: 'POST', body: formData });
}
function cell(text, className = '') {
    const td = document.createElement('td'); if (className) td.className = className; td.textContent = text || '-'; return td;
}
function emptyMessage(text) {
    const item = document.createElement('div'); item.className = 'empty-work'; item.textContent = text; return item;
}
function taskOrderLabel(order) { return `${order.to_number || `TO-${order.id}`} · ${order.project_name || ''}`.trim(); }

async function loadEmployees() {
    try {
        const term = $('#employeeSearch').value.trim();
        const data = await request(`index.php?action=list_employees&q=${encodeURIComponent(term)}`);
        employees = data.employees;
        renderEmployeeDirectory();
    } catch (error) {
        const row = document.createElement('tr'); const empty = cell(error.message, 'empty-row'); empty.colSpan = 5; row.append(empty); employeeRows.replaceChildren(row);
    }
}

function renderEmployeeDirectory() {
    const term=$('#employeeSearch').value.trim();
    const filtered=employees.filter(employee=>directoryDepartmentId===null||Number(employee.department_id)===Number(directoryDepartmentId)).sort((a,b)=>Number(b.running_task_count||0)-Number(a.running_task_count||0)||String(a.employee_name||'').localeCompare(String(b.employee_name||'')));
    $('#employeeCount').textContent=`${filtered.length} ${filtered.length===1?'employee':'employees'}`;
    employeeRows.replaceChildren();
    if(!filtered.length){const row=document.createElement('tr');const message=directoryDepartmentId?'No employees found in this department.':(term?'No employees matched your search.':'No employees saved yet.');const empty=cell(message,'empty-row');empty.colSpan=5;row.append(empty);employeeRows.append(row);return;}
    filtered.forEach(employee=>{const row=document.createElement('tr');const nameCell=document.createElement('td');const name=document.createElement('a');name.className='employee-name-button';name.href=`employee-view.php?id=${encodeURIComponent(employee.id)}`;name.textContent=employee.employee_name;nameCell.append(name);const taskCount=cell(String(Number(employee.running_task_count||0)),'employee-running-task-count');row.append(nameCell,cell(employee.address),cell(employee.mobile),cell(employee.department_name),taskCount);employeeRows.append(row);});
    const title=$('#employeeDirectoryTitle');const description=$('#employeeDirectoryDescription');
    if(title&&description){const department=departments.find(item=>Number(item.id)===Number(directoryDepartmentId));title.textContent=department?`${department.department_name} employees`:'Employee directory';description.textContent=department?'Only employees from the selected department are shown. Select a name to view assigned work.':'Select an employee name to see their assigned work.';}
}

async function loadDepartments() {
    try {
        const data = await request('index.php?action=list_employee_departments');
        departments = data.departments || [];
        departmentCards.replaceChildren();
        if (!departments.length) { departmentCards.append(emptyMessage('No departments saved yet. Add a department from the employee form.')); return; }
        departments.forEach(department => {
            const button = document.createElement('button'); button.type = 'button'; button.className = 'department-card'; button.dataset.departmentId = department.id;
            const name = document.createElement('strong'); name.textContent = department.department_name;
            const employeesCount = document.createElement('span'); employeesCount.textContent = `${department.employee_count} employees`;
            const orderCount = document.createElement('span'); orderCount.textContent = `${department.active_task_order_count} active Task Orders`;
            button.append(name, employeesCount, orderCount); departmentCards.append(button);
        });
    } catch (error) { departmentCards.replaceChildren(emptyMessage(error.message)); }
}

function statusBadge(status) {
    const badge = document.createElement('span'); badge.className = `work-status ${String(status || '').toLowerCase().replaceAll(' ', '-')}`; badge.textContent = status || 'Open'; return badge;
}
function renderDepartmentWork() {
    if (!departmentWork) return;
    $('#selectedDepartmentName').textContent = departmentWork.department.department_name;
    const rows=$('#departmentWorkRows');rows.replaceChildren();
    const work=[...(departmentWork.task_orders||[]).map(order=>({kind:'order',record:order,created_at:order.created_at})),...(departmentWork.assignments||[]).map(assignment=>({kind:'assignment',record:assignment,created_at:assignment.created_at}))].sort((a,b)=>workTime(b.created_at)-workTime(a.created_at));
    if(!work.length){const row=document.createElement('tr');const td=cell('No open Task Orders or active assignments in this department.','empty-row');td.colSpan=4;row.append(td);rows.append(row);}
    work.forEach(entry=>{
        const row=document.createElement('tr');row.className='department-work-row';
        const copy=document.createElement('td');const copyWrap=document.createElement('div');copyWrap.className='department-work-title';const title=document.createElement('strong');const detail=document.createElement('small');
        const status=document.createElement('td');const statusWrap=document.createElement('div');statusWrap.className='department-work-meta';const statusLabel=document.createElement('span');statusLabel.className='work-status';
        const assigned=document.createElement('td');const action=document.createElement('td');action.className='department-row-action';
        if(entry.kind==='order'){
            const order=entry.record;title.textContent=order.to_number||`TO-${order.id}`;detail.textContent=[order.project_name,order.company_name,`${order.item_count} items`].filter(Boolean).join(' · ');statusLabel.textContent=order.production_status||'Open';const due=document.createElement('small');due.textContent=order.delivery_at?`Due ${order.delivery_at}`:'No due date';statusWrap.append(statusLabel,due);assigned.textContent='—';
            const view=document.createElement('a');view.className='text-action';view.href=`task-order-view.php?id=${encodeURIComponent(order.id)}`;view.textContent='View';const assign=document.createElement('button');assign.type='button';assign.className='text-action';assign.textContent='Assign items';assign.disabled=!departmentWork.employees.length||!window.canApp?.('employees','add')||!window.canApp?.('task_orders','view');assign.addEventListener('click',()=>openAssignmentDialog(order));action.append(view,assign);
        }else{
            const item=entry.record;title.textContent=item.title;detail.textContent=[item.to_number,item.project_name,item.details].filter(Boolean).join(', ').replace(/[\r\n]+/g,', ').replace(/\s{2,}/g,' ').trim();statusLabel.textContent=item.status||'Pending';const due=document.createElement('small');due.textContent=item.due_at?`Due ${item.due_at}`:'No due date';statusWrap.append(statusLabel,due);const employee=document.createElement('a');employee.className='text-action';employee.href=`employee-view.php?id=${encodeURIComponent(item.employee_id)}&assignment_id=${encodeURIComponent(item.id)}`;employee.textContent=item.employee_name;assigned.append(employee);const open=document.createElement('a');open.className='text-action';open.href=`employee-view.php?id=${encodeURIComponent(item.employee_id)}&assignment_id=${encodeURIComponent(item.id)}`;open.textContent='View / update';action.append(open);
        }
        copyWrap.append(title);if(detail.textContent)copyWrap.append(detail);copy.append(copyWrap);status.append(statusWrap);row.append(copy,assigned,status,action);rows.append(row);
    });
    $('#addOtherAssignment').disabled = !departmentWork.employees.length || !window.canApp?.('employees','add');
}

function workTime(value){const date=new Date(String(value||'').replace(' ','T'));return Number.isNaN(date.getTime())?0:date.getTime();}

async function openDepartment(id) {
    const department = departments.find(item => Number(item.id) === Number(id)); if (!department) return;
    directoryDepartmentId=Number(department.id);renderEmployeeDirectory();
    currentDepartment = department; departmentWork = null;
    departmentCards.hidden = true; departmentPanel.hidden = false;
    $('#selectedDepartmentName').textContent = department.department_name;
    const workRows=$('#departmentWorkRows');workRows.replaceChildren();const loading=document.createElement('tr');const loadingCell=cell('Loading department work.','empty-row');loadingCell.colSpan=4;loading.append(loadingCell);workRows.append(loading);
    try { departmentWork = await request(`index.php?action=get_department_work&department_id=${encodeURIComponent(id)}`); renderDepartmentWork(); }
    catch (error) { const row=document.createElement('tr');const message=cell(error.message,'empty-row');message.colSpan=4;row.append(message);workRows.replaceChildren(row); }
}

async function openAssignmentDialog(order = null) {
    if (!currentDepartment || !departmentWork) return;
    assignmentForm.reset();
    assignmentForm.elements.department_id.value = currentDepartment.id;
    assignmentForm.elements.task_order_id.value = order?.id || '';
    const itemRoot=$('#assignmentItems'),targetRoot=$('#assignmentTargets');itemRoot.replaceChildren();targetRoot.replaceChildren();
    $('#assignmentItemSection').hidden=!order;$('#assignmentTitleField').hidden=Boolean(order);
    if(!order){departmentWork.employees.forEach(employee=>addCheck(targetRoot,employee.employee_name,{employee_id:Number(employee.id),department_id:Number(currentDepartment.id)},'assignment-target'));if(!departmentWork.employees.length)targetRoot.append(emptyMessage('No employees in this department.'));}
    assignmentForm.elements.title.required = !order;
    assignmentForm.elements.title.value = order ? taskOrderLabel(order) : '';
    $('#assignmentDialogDescription').textContent = order ? 'Select Task Order items and one or more employees from any department tagged on this order.' : `Create other work for ${currentDepartment.department_name} and choose one or more employees.`;
    $('#workAssignmentMessage').textContent = '';
    assignmentDialog.showModal();
    if(order){itemRoot.append(emptyMessage('Loading items.'));targetRoot.append(emptyMessage('Loading employees.'));try{
        const data=await request(`index.php?action=get_task_order_assignment_options&task_order_id=${encodeURIComponent(order.id)}&department_id=${encodeURIComponent(currentDepartment.id)}`);itemRoot.replaceChildren();targetRoot.replaceChildren();
        data.items.forEach(item=>{const qty=Number(item.quantity||0),billed=Number(item.billed_quantity||0),delivered=Number(item.delivered_quantity||0),closed=billed>=qty||delivered>=qty;const label=`${item.serial_no?item.serial_no+'. ':''}${item.item_name}${item.size_text?' / '+item.size_text:''} | Qty ${qty} ${item.unit||''}${closed?(billed>=qty?' | Fully billed':' | Fully delivered'):''}`;addCheck(itemRoot,label,Number(item.id),'assignment-item',closed);});
        if(!data.items.length)itemRoot.append(emptyMessage('No items are available.'));
        const groups=new Map();data.targets.forEach(target=>{const key=String(target.department_id);if(!groups.has(key)){const group=document.createElement('fieldset');group.className='assignment-target-group';group.dataset.departmentId=key;const legend=document.createElement('legend');legend.textContent=target.department_name;const hint=document.createElement('small');hint.className='assignment-target-hint';hint.textContent='Select an item first. One employee can be selected for this department.';group.append(legend,hint);groups.set(key,group);targetRoot.append(group);}addCheck(groups.get(key),target.employee_name,{employee_id:Number(target.employee_id),department_id:Number(target.department_id)},'assignment-target',true,'radio',`assignment-department-${target.department_id}`);});
        const refreshTargets=()=>{const selected=[...itemRoot.querySelectorAll('.assignment-item:checked')].map(input=>Number(input.value));groups.forEach(group=>{const dept=Number(group.dataset.departmentId);const conflicts=data.assignments.filter(assignment=>selected.includes(Number(assignment.task_order_item_id))&&Number(assignment.department_id)===dept);const disabled=selected.length===0||conflicts.length>0;group.querySelectorAll('.assignment-target').forEach(input=>{input.disabled=disabled;if(disabled)input.checked=false;});const hint=group.querySelector('.assignment-target-hint');hint.textContent=selected.length===0?'Select an item first.':conflicts.length?`Already assigned for a selected item: ${conflicts[0].employee_name}.`:'Choose one employee for this department.';});};itemRoot.addEventListener('change',refreshTargets);refreshTargets();
        if(!data.targets.length)targetRoot.append(emptyMessage('No employees in the departments tagged on this Task Order.'));
    }catch(error){itemRoot.replaceChildren(emptyMessage(error.message));targetRoot.replaceChildren();}}
}

function addCheck(root,text,value,className,disabled=false,type='checkbox',name=''){const label=document.createElement('label');label.className='assignment-check';const input=document.createElement('input');input.type=type;if(name)input.name=name;input.className=className;input.value=typeof value==='object'?JSON.stringify(value):String(value);input.disabled=disabled;const span=document.createElement('span');span.textContent=text;label.append(input,span);root.append(label);return label;}

$('#employeeSearch').addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(loadEmployees, 200); });
departmentCards.addEventListener('click', event => { const card = event.target.closest('[data-department-id]'); if (card) openDepartment(card.dataset.departmentId); });
$('#backToDepartments').addEventListener('click', () => { departmentPanel.hidden = true; departmentCards.hidden = false; currentDepartment = null; departmentWork = null; directoryDepartmentId=null;renderEmployeeDirectory(); });
$('#addOtherAssignment').addEventListener('click', () => openAssignmentDialog());
assignmentForm.addEventListener('submit', async event => {
    event.preventDefault(); const button = assignmentForm.querySelector('button[type="submit"]'); button.disabled = true; button.textContent = 'Assigning…';
    const body = new FormData(assignmentForm);
    const targets=[...assignmentForm.querySelectorAll('.assignment-target:checked')].map(input=>JSON.parse(input.value));
    const itemIds=[...assignmentForm.querySelectorAll('.assignment-item:checked')].map(input=>Number(input.value));
    body.set('targets_json',JSON.stringify(targets));body.set('item_ids_json',JSON.stringify(itemIds));
    try { await post('save_employee_assignment', body); assignmentDialog.close(); if (currentDepartment) await openDepartment(currentDepartment.id); await loadDepartments(); await loadEmployees(); }
    catch (error) { $('#workAssignmentMessage').textContent = error.message; $('#workAssignmentMessage').className = 'form-message error'; }
    finally { button.disabled = false; button.textContent = 'Assign work'; }
});
document.addEventListener('click', event => { const button = event.target.closest('[data-close]'); if (button) $(`#${button.dataset.close}`).close(); });

loadDepartments();
loadEmployees();
