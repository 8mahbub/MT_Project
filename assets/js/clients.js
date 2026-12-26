const $ = selector => document.querySelector(selector);
let clients = [];
let searchTimer;
const clientRows = $('#clientRows');
let companies = [];
let companySearchTimer;
let companiesLoaded = false;
const companyRows = $('#companyRows');
const companyDialog = $('#companyDirectoryDialog');
const companyForm = $('#companyDirectoryForm');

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
    const td = document.createElement('td');
    if (className) td.className = className;
    td.textContent = text || '—';
    return td;
}

function companyCan(capability) { return Boolean(window.appPermissions?.clients?.[capability]); }
function renderCompanies() {
    const term = $('#companyDirectorySearch').value.trim().normalize('NFKC').toLocaleLowerCase();
    const visible = companies.filter(company => !term || [company.company_name,company.contact_person,company.phone,company.email,company.address,company.website,company.notes].some(value => String(value || '').normalize('NFKC').toLocaleLowerCase().includes(term)));
    $('#companyCount').textContent = `${visible.length} ${visible.length === 1 ? 'company' : 'companies'}`;
    companyRows.replaceChildren();
    if (!visible.length) {
        const row=document.createElement('tr'), empty=cell(term ? 'No companies matched your search.' : 'No companies saved yet.','empty-row'); empty.colSpan=8; row.append(empty); companyRows.append(row); return;
    }
    visible.forEach(company => {
        const row=document.createElement('tr');
        row.append(cell(company.company_name),cell(company.contact_person),cell(company.phone),cell(company.email),cell(company.address,'company-long-cell'),cell(company.website),cell(company.notes,'company-long-cell'));
        const actions=document.createElement('td'); actions.className='row-actions company-directory-actions';
        if (Number(company.can_edit_record) && companyCan('edit')) {
            const edit=document.createElement('button'); edit.type='button'; edit.className='text-action'; edit.textContent='Edit'; edit.dataset.editCompany=company.id; actions.append(edit);
        }
        row.append(actions); companyRows.append(row);
    });
}
async function loadCompanies() {
    companyRows.replaceChildren();
    const loading=document.createElement('tr'), message=cell('Loading companies.','empty-row'); message.colSpan=8; loading.append(message); companyRows.append(loading);
    try {
        const data=await request('index.php?action=list_company_directory');
        companies=data.companies || []; companiesLoaded=true; renderCompanies();
    } catch(error) {
        const row=document.createElement('tr'), empty=cell(error.message,'empty-row'); empty.colSpan=8; row.append(empty); companyRows.replaceChildren(row);
    }
}
function openCompanyDialog(company = null) {
    companyForm.reset();
    companyForm.elements.id.value=company?.id || '';
    ['company_name','contact_person','phone','email','address','website','notes'].forEach(field => { companyForm.elements[field].value=company?.[field] || ''; });
    const editing=Boolean(company);
    $('#companyDirectoryTitle').textContent=editing?'Edit company':'Add a company';
    $('#companyDirectorySubmitLabel').textContent=editing?'Update company':'Save company';
    $('#companyDirectoryFormMessage').textContent='';
    $('#companyDirectoryFormMessage').className='form-message';
    companyDialog.showModal();
    companyForm.elements.company_name.focus();
}

async function loadClients() {
    try {
        const term = $('#clientSearch').value.trim();
        const data = await request(`index.php?action=list_customers&q=${encodeURIComponent(term)}`);
        clients = data.customers;
        $('#clientCount').textContent = `${clients.length} ${clients.length === 1 ? 'client' : 'clients'}`;
        clientRows.replaceChildren();
        if (!clients.length) {
            const row = document.createElement('tr');
            const empty = cell(term ? 'No clients matched your search.' : 'No clients saved yet.', 'empty-row');
            empty.colSpan = 5; row.append(empty); clientRows.append(row); return;
        }
        clients.forEach(client => {
            const row = document.createElement('tr');
            const nameCell = document.createElement('td');
            const name = document.createElement('span'); name.className = 'client-name'; name.textContent = client.customer_name;
            const designation = document.createElement('small'); designation.className = 'client-designation'; designation.textContent = client.designation || '';
            nameCell.append(name, designation);
            row.append(nameCell, cell(client.company_name), cell(client.phone), cell(client.email));
            const actions = document.createElement('td'); actions.className = 'row-actions';
            [['View', 'viewClient', 'text-action'], ...(Number(client.can_edit_record) ? [['Edit', 'editClient', 'text-action']] : []), ...(Number(client.can_delete_record) ? [['Delete', 'deleteClient', 'text-action danger-action']] : [])].forEach(([label, key, css]) => {
                const button = document.createElement('button'); button.type = 'button'; button.className = css; button.textContent = label; button.dataset[key] = client.id; actions.append(button);
            });
            row.append(actions); clientRows.append(row);
        });
    } catch (error) {
        const row = document.createElement('tr'); const empty = cell(error.message, 'empty-row'); empty.colSpan = 5; row.append(empty); clientRows.replaceChildren(row);
    }
}

$('#clientSearch').addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(loadClients, 200); });
clientRows.addEventListener('click', async event => {
    const viewButton = event.target.closest('[data-view-client]');
    const editButton = event.target.closest('[data-edit-client]');
    const deleteButton = event.target.closest('[data-delete-client]');
    if (viewButton) {
        const client = clients.find(row => row.id == viewButton.dataset.viewClient);
        if (!client) return;
        const details = $('#clientDetails'); details.replaceChildren();
        [['Name', client.customer_name], ['Designation', client.designation], ['Company', client.company_name], ['Mobile number', client.phone], ['Alternate mobile', client.alternate_phone], ['Email address', client.email], ['Notes', client.notes]].forEach(([label, value]) => {
            const term = document.createElement('dt'); term.textContent = label;
            const description = document.createElement('dd'); description.textContent = value || '—';
            details.append(term, description);
        });
        $('#clientViewDialog').showModal();
    }
    if (editButton) window.location.href = `client-form.php?id=${encodeURIComponent(editButton.dataset.editClient)}`;
    if (deleteButton) {
        const client = clients.find(row => row.id == deleteButton.dataset.deleteClient);
        if (!client || !confirm(`Delete client “${client.customer_name}”? This cannot be undone.`)) return;
        const body = new FormData(); body.set('id', client.id);
        try { await post('delete_customer', body); await loadClients(); }
        catch (error) { alert(error.message); }
    }
});
document.addEventListener('click', event => { const button = event.target.closest('[data-close]'); if (button) $(`#${button.dataset.close}`).close(); });

const clientsTabButton=$('#clientsTabButton'), companiesTabButton=$('#companiesTabButton');
function setClientTab(tab) {
    const companiesActive=tab==='companies';
    $('#clientsTabPanel').hidden=companiesActive; $('#companiesTabPanel').hidden=!companiesActive;
    clientsTabButton.classList.toggle('is-active',!companiesActive); companiesTabButton.classList.toggle('is-active',companiesActive);
    clientsTabButton.setAttribute('aria-selected',String(!companiesActive)); companiesTabButton.setAttribute('aria-selected',String(companiesActive));
    if(companiesActive&&!companiesLoaded)loadCompanies();
}
clientsTabButton.addEventListener('click',()=>setClientTab('clients'));
companiesTabButton.addEventListener('click',()=>setClientTab('companies'));
$('#addCompanyButton').hidden=!companyCan('add');
$('#addCompanyButton').addEventListener('click',()=>openCompanyDialog());
$('#companyDirectorySearch').addEventListener('input',()=>{clearTimeout(companySearchTimer);companySearchTimer=setTimeout(renderCompanies,150);});
companyRows.addEventListener('click',event=>{const button=event.target.closest('[data-edit-company]');if(!button)return;const company=companies.find(item=>Number(item.id)===Number(button.dataset.editCompany));if(company)openCompanyDialog(company);});
companyForm.addEventListener('submit',async event=>{
    event.preventDefault();
    const id=companyForm.elements.id.value;
    if(id&&!companyCan('edit'))return;
    if(!id&&!companyCan('add'))return;
    const submit=$('button[type="submit"]',companyForm);submit.disabled=true;
    const message=$('#companyDirectoryFormMessage');message.textContent='';message.className='form-message';
    try{
        const data=new FormData(companyForm);data.set('action',id?'update_company':'save_company');
        const result=await request('index.php',{method:'POST',body:data});
        companyDialog.close();await loadCompanies();
        const notice=$('#companyDirectoryMessage');notice.textContent=result.message||'Company saved.';notice.className='form-message success';
    }catch(error){message.textContent=error.message;message.className='form-message error';}
    finally{submit.disabled=false;}
});
$('#closeCompanyDirectoryDialog').addEventListener('click',()=>companyDialog.close());
$('#cancelCompanyDirectory').addEventListener('click',()=>companyDialog.close());

loadClients();
