const $ = selector => document.querySelector(selector);
const form = $('#customerForm');
const message = $('#customerMessage');
const companySearch = $('#companySearch');
const companyId = $('#companyId');
const companyResults = $('#companyResults');
const companyDialog = $('#companyDialog');
const companyForm = $('#companyForm');
const companyMessage = $('#companyMessage');
const companyKeyboard = window.bindKeyboardSuggestions(companySearch, companyResults);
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
function selectCompany(company) {
    companySearch.value = company.company_name;
    companyId.value = company.id;
    companyResults.hidden = true;
    companyResults.replaceChildren();
}
function showCompanies(companies) {
    companyResults.replaceChildren();
    if (!companies.length) {
        const empty = document.createElement('div'); empty.className = 'suggestion-empty'; empty.textContent = 'No saved company found. Double-click to add it.'; companyResults.append(empty);
    } else companies.forEach(company => {
        const option = document.createElement('button'); option.type = 'button'; option.className = 'suggestion-option'; option.textContent = company.company_name; option.dataset.value = company.company_name; option.setAttribute('role', 'option'); option.addEventListener('click', () => selectCompany(company)); companyResults.append(option);
    });
    companyResults.hidden = false;
}

companySearch.addEventListener('input', () => {
    companyId.value = '';
    clearTimeout(searchTimer);
    const term = companySearch.value.trim();
    if (!term) { companyResults.hidden = true; return; }
    searchTimer = setTimeout(async () => {
        try {
            const data = await request(`index.php?action=search_companies&q=${encodeURIComponent(term)}`);
            const exact = data.companies.find(company => companyKeyboard.normalize(company.company_name) === companyKeyboard.normalize(term));
            if (exact) selectCompany(exact); else showCompanies(data.companies);
        }
        catch (error) { showMessage(message, error.message, 'error'); }
    }, 220);
});
function openCompanyDialog() { showMessage(companyMessage); companyForm.reset(); companyDialog.showModal(); companyForm.elements.company_name.focus(); }
$('#openCompanyModal').addEventListener('click', openCompanyDialog);
companySearch.addEventListener('dblclick', openCompanyDialog);
$('#closeCompanyModal').addEventListener('click', () => companyDialog.close());
$('#cancelCompany').addEventListener('click', () => companyDialog.close());

companyForm.addEventListener('submit', async event => {
    event.preventDefault(); showMessage(companyMessage);
    const button = $('button[type="submit"]', companyForm); button.disabled = true;
    try {
        const data = await post('save_company', new FormData(companyForm));
        selectCompany(data.company); companyDialog.close(); showMessage(message, data.message, 'success');
    } catch (error) { showMessage(companyMessage, error.message, 'error'); }
    finally { button.disabled = false; }
});

form.addEventListener('submit', async event => {
    event.preventDefault(); showMessage(message);
    if (!companyId.value) { showMessage(message, 'Search for a saved company or add a new company before saving this client.', 'error'); companySearch.focus(); return; }
    const button = $('button[type="submit"]', form); button.disabled = true;
    try {
        await post('save_customer', new FormData(form));
        window.location.href = 'clients.php?saved=1';
    } catch (error) { showMessage(message, error.message, 'error'); }
    finally { button.disabled = false; }
});
document.addEventListener('click', event => { if (!event.target.closest('.company-field')) companyResults.hidden = true; });

if (window.clientEditId) {
    request(`index.php?action=get_customer&id=${encodeURIComponent(window.clientEditId)}`).then(({ customer }) => {
        Object.entries(customer).forEach(([key, value]) => { if (form.elements[key]) form.elements[key].value = value ?? ''; });
        selectCompany({ id: customer.company_id, company_name: customer.company_name });
    }).catch(error => showMessage(message, error.message, 'error'));
}
