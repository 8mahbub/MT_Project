const $ = selector => document.querySelector(selector);
const form = $('#itemForm');
const message = $('#itemMessage');
const priceField = form.elements.price;
function parseMoney(value) {
    const normalized = String(value ?? '').replace(/,/g, '').trim();
    return normalized === '' ? NaN : Number(normalized);
}
function formatMoney(value) {
    const amount = Number(value);
    return Number.isFinite(amount) ? amount.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '';
}
priceField.inputMode = 'decimal';
priceField.addEventListener('focus', () => { priceField.value = priceField.value.replace(/,/g, ''); });
priceField.addEventListener('blur', () => {
    const amount = parseMoney(priceField.value);
    if (Number.isFinite(amount)) priceField.value = formatMoney(amount);
});
function showMessage(text, type = '') {
    message.textContent = text;
    message.className = `form-message${type ? ` ${type}` : ''}`;
}
async function request(url, options = {}) {
    const response = await fetch(url, options);
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.message || 'The request could not be completed.');
    return data;
}
form.addEventListener('submit', async event => {
    event.preventDefault(); showMessage('');
    const price = parseMoney(priceField.value);
    if (!Number.isFinite(price) || price < 0) { showMessage('Enter a valid non-negative price.', 'error'); priceField.focus(); return; }
    const button = $('button[type="submit"]', form); button.disabled = true;
    try {
        const data = new FormData(form); data.set('price', price.toFixed(2)); data.set('action', 'save_item');
        await request('index.php', { method: 'POST', body: data });
        window.location.href = 'items.php?saved=1';
    } catch (error) { showMessage(error.message, 'error'); }
    finally { button.disabled = false; }
});
if (window.itemEditId) {
    request(`index.php?action=get_item&id=${encodeURIComponent(window.itemEditId)}`).then(({ item }) => {
        Object.entries(item).forEach(([key, value]) => {
            if (!form.elements[key]) return;
            form.elements[key].value = key === 'price' ? formatMoney(value) : (value ?? '');
        });
    }).catch(error => showMessage(error.message, 'error'));
}
