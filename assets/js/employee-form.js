const $ = selector => document.querySelector(selector);
const form = $('#employeeForm');
const message = $('#employeeMessage');
const departmentSearch = $('#departmentSearch');
const departmentId = $('#departmentId');
const departmentResults = $('#departmentResults');
const departmentDialog = $('#departmentDialog');
const departmentForm = $('#departmentForm');
const departmentMessage = $('#departmentMessage');
const departmentRows = $('#departmentManageRows');
const departmentManageMessage = $('#departmentManageMessage');
let managedDepartments = [];
const departmentKeyboard = window.bindKeyboardSuggestions(departmentSearch, departmentResults);
let searchTimer;

function showMessage(element, text = '', type = '') {
    element.textContent = text;
    element.className = `form-message${type ? ` ${type}` : ''}`;
}
async function request(url, options = {}) {
    const response = await fetch(url, options);
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'The request could not be completed.');
    return data;
}
async function post(action, data) {
    data.set('action', action);
    return request('index.php', { method: 'POST', body: data });
}
function selectDepartment(department) {
    departmentSearch.value = department.department_name;
    departmentId.value = department.id;
    departmentResults.hidden = true;
    departmentResults.replaceChildren();
}
function renderDepartments(departments) {
    departmentResults.replaceChildren();
    if (!departments.length) {
        const empty = document.createElement('div'); empty.className = 'suggestion-empty'; empty.textContent = 'No saved department found. Double-click to add one.'; departmentResults.append(empty);
    } else departments.forEach(department => {
        const option = document.createElement('button'); option.type = 'button'; option.className = 'suggestion-option'; option.textContent = department.department_name; option.dataset.value = department.department_name; option.setAttribute('role', 'option'); option.addEventListener('click', () => selectDepartment(department)); departmentResults.append(option);
    });
    departmentResults.hidden = false;
}

departmentSearch.addEventListener('input', () => {
    departmentId.value = '';
    clearTimeout(searchTimer);
    const term = departmentSearch.value.trim();
    if (!term) { departmentResults.hidden = true; return; }
    searchTimer = setTimeout(async () => {
        try {
            const data = await request(`index.php?action=search_departments&q=${encodeURIComponent(term)}`);
            const exact = data.departments.find(department => departmentKeyboard.normalize(department.department_name) === departmentKeyboard.normalize(term));
            if (exact) selectDepartment(exact); else renderDepartments(data.departments);
        }
        catch (error) { showMessage(message, error.message, 'error'); }
    }, 220);
});
function openDepartmentDialog(department = null, selectAfterSave = false) {
    showMessage(departmentMessage); departmentForm.reset();
    departmentForm.elements.id.value = department?.id || '';
    $('#departmentDialogTitle').textContent = department ? 'Edit department' : 'Add a department';
    $('#departmentSaveLabel').textContent = department ? 'Update Department' : 'Save Department';
    if (department) {
        departmentForm.elements.department_name.value = department.department_name || '';
        departmentForm.elements.key_activities.value = department.key_activities || '';
        departmentForm.elements.description.value = department.description || '';
    }
    departmentForm.dataset.selectAfterSave = selectAfterSave ? '1' : '0';
    departmentDialog.showModal(); departmentForm.elements.department_name.focus();
}
$('#openDepartmentModal').addEventListener('click', () => openDepartmentDialog(null, true));
departmentSearch.addEventListener('dblclick', () => openDepartmentDialog(null, true));
$('#addDepartmentFromTab').addEventListener('click', () => openDepartmentDialog());

function safeCell(value, className = '') {
    const td = document.createElement('td'); td.textContent = value || '—'; if (className) td.className = className; return td;
}
function renderManagedDepartments() {
    const term = ($('#departmentManageSearch').value || '').trim().toLocaleLowerCase();
    const rows = managedDepartments.filter(item => [item.department_name, item.key_activities, item.description].join(' ').toLocaleLowerCase().includes(term));
    departmentRows.replaceChildren();
    if (!rows.length) {
        const tr = document.createElement('tr'), td = safeCell(term ? 'No departments matched your search.' : 'No departments saved yet.', 'empty-row'); td.colSpan = 4; tr.append(td); departmentRows.append(tr); return;
    }
    rows.forEach(item => {
        const tr = document.createElement('tr');
        tr.append(safeCell(item.department_name), safeCell(item.key_activities), safeCell(item.description, 'department-manage-description'));
        const actions = document.createElement('td'); actions.className = 'department-manage-actions';
        if (Number(item.can_edit_record) === 1 && window.canApp?.('employees', 'edit')) {
            const edit = document.createElement('button'); edit.type = 'button'; edit.className = 'button button-secondary'; edit.textContent = 'Edit'; edit.addEventListener('click', () => openDepartmentDialog(item)); actions.append(edit);
        } else actions.textContent = '—';
        tr.append(actions); departmentRows.append(tr);
    });
}
async function loadManagedDepartments() {
    departmentRows.replaceChildren();
    const loading = document.createElement('tr'), td = safeCell('Loading departments.', 'empty-row'); td.colSpan = 4; loading.append(td); departmentRows.append(loading);
    try { const data = await request('index.php?action=list_departments_manage'); managedDepartments = data.departments || []; renderManagedDepartments(); }
    catch (error) { const tr = document.createElement('tr'), cell = safeCell(error.message, 'empty-row'); cell.colSpan = 4; tr.append(cell); departmentRows.replaceChildren(tr); }
}
$('#departmentManageSearch').addEventListener('input', renderManagedDepartments);
const tabs = [$('#employeeInfoTab'), $('#departmentsTab')];
tabs.forEach(tab => tab.addEventListener('click', () => {
    tabs.forEach(button => button.setAttribute('aria-selected', String(button === tab)));
    $('.employee-tab-panel[role="tabpanel"]#employeeInfoPanel').hidden = tab.id !== 'employeeInfoTab';
    $('#departmentsPanel').hidden = tab.id !== 'departmentsTab';
    if (tab.id === 'departmentsTab') loadManagedDepartments();
}));
if (!window.canApp?.('employees', 'add')) { $('#addDepartmentFromTab').hidden = true; $('#openDepartmentModal').hidden = true; }

$('#closeDepartmentModal').addEventListener('click', () => departmentDialog.close());
$('#cancelDepartment').addEventListener('click', () => departmentDialog.close());

departmentForm.addEventListener('submit', async event => {
    event.preventDefault(); showMessage(departmentMessage);
    const button = $('button[type="submit"]', departmentForm); button.disabled = true;
    try {
        const body = new FormData(departmentForm);
        const id = body.get('id');
        const selecting = departmentForm.dataset.selectAfterSave === '1';
        const data = id ? await post('update_department', body) : await post('save_department', body);
        if (selecting && data.department) selectDepartment(data.department);
        departmentDialog.close();
        if (id) {
            showMessage(departmentManageMessage, data.message, 'success');
            await loadManagedDepartments();
        } else if (selecting) showMessage(message, data.message, 'success');
        else { showMessage(departmentManageMessage, data.message, 'success'); await loadManagedDepartments(); }
    } catch (error) { showMessage(departmentMessage, error.message, 'error'); }
    finally { button.disabled = false; }
});

form.addEventListener('submit', async event => {
    event.preventDefault(); showMessage(message);
    if (!departmentId.value) { showMessage(message, 'Search for a saved department or add a new department before saving this employee.', 'error'); departmentSearch.focus(); return; }
    const button = $('button[type="submit"]', form); button.disabled = true;
    try {
        await post('save_employee', new FormData(form));
        window.location.href = 'employees.php?saved=1';
    } catch (error) { showMessage(message, error.message, 'error'); }
    finally { button.disabled = false; }
});
document.addEventListener('click', event => { if (!event.target.closest('.department-field')) departmentResults.hidden = true; });

if (window.employeeEditId) {
    request(`index.php?action=get_employee&id=${encodeURIComponent(window.employeeEditId)}`).then(({ employee }) => {
        Object.entries(employee).forEach(([key, value]) => { if (form.elements[key]) form.elements[key].value = value ?? ''; });
        selectDepartment({ id: employee.department_id, department_name: employee.department_name });
    }).catch(error => showMessage(message, error.message, 'error'));
}
