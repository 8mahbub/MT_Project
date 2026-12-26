const $ = selector => document.querySelector(selector);
const money = value => Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const quantity = value => Number(value || 0).toLocaleString('en-US', { maximumFractionDigits: 3 });
function dateTime(value) {
    const date = new Date(String(value || '').replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? (value || '-') : date.toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}
function cell(row, value, className = '') {
    const td = document.createElement('td');
    td.textContent = value ?? '-';
    if (className) td.className = className;
    row.append(td);
    return td;
}
function referenceLabel(group) {
    const refs = group.reference_items || [];
    if (group.reference_scope === 'all_items') return `All Task Order items${refs.length ? ` (${refs.length})` : ''}`;
    return refs.length ? refs.map(item => item.item_name).join(', ') : 'Selected Task Order items';
}
async function loadTaskOrderRequisitions() {
    const container = $('#taskOrderRequisitionContent');
    try {
        const response = await fetch(`index.php?action=get_task_order_requisitions&task_order_id=${encodeURIComponent(window.taskOrderRequisitionId)}`);
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error(data.message || 'Could not load requisitions for this Task Order.');
        const order = data.task_order;
        container.replaceChildren();

        const headerCard = document.createElement('section');
        headerCard.className = 'form-card requisition-view-card';
        const toolbar = document.createElement('div');
        toolbar.className = 'requisition-view-toolbar screen-only';
        const back = document.createElement('a');
        back.className = 'button button-secondary button-link';
        back.href = 'task-orders.php';
        back.textContent = 'Back to Task Orders';
        const actions = document.createElement('div');
        actions.className = 'requisition-view-actions';
        if (window.canApp('requisitions', 'add')) {
            const add = document.createElement('a');
            add.className = 'button button-secondary button-link';
            add.href = `requisition-form.php?task_order_id=${encodeURIComponent(order.id)}`;
            add.textContent = 'Create Requisition';
            actions.append(add);
        }
        const print = document.createElement('button');
        print.type = 'button';
        print.className = 'button button-primary';
        print.textContent = 'Print';
        print.addEventListener('click', () => window.print());
        actions.append(print);
        toolbar.append(back, actions);
        headerCard.append(toolbar);

        const heading = document.createElement('div');
        heading.className = 'requisition-view-heading';
        const title = document.createElement('h2');
        title.textContent = `Task Order ${order.to_number || `TO-${order.id}`}`;
        const count = document.createElement('span');
        count.textContent = `${order.requisition_count || 0} requisition group${Number(order.requisition_count) === 1 ? '' : 's'}`;
        heading.append(title, count);
        headerCard.append(heading);

        const meta = document.createElement('div');
        meta.className = 'requisition-view-meta';
        [
            ['Task Order', order.to_number || `TO-${order.id}`],
            ['Project / Client', [order.project_name, [order.customer_name, order.company_name].filter(Boolean).join(' - ')].filter(Boolean).join(' - ') || '-'],
            ['Requisition groups', String(order.requisition_count || 0)]
        ].forEach(([label, value]) => {
            const item = document.createElement('div');
            item.className = 'requisition-view-meta-item';
            item.append(Object.assign(document.createElement('span'), { textContent: label }), Object.assign(document.createElement('strong'), { textContent: value }));
            meta.append(item);
        });
        headerCard.append(meta);
        container.append(headerCard);

        const section = document.createElement('section');
        section.className = 'form-card requisition-view-card requisition-all-groups';
        const sectionTitle = document.createElement('h2');
        sectionTitle.textContent = 'All Requisitions — Materials and Costs';
        section.append(sectionTitle);
        if (!order.requisitions?.length) {
            const empty = document.createElement('p');
            empty.className = 'requisition-empty-state';
            empty.textContent = 'No requisitions have been recorded for this Task Order.';
            section.append(empty);
            container.append(section);
            return;
        }

        const wrap = document.createElement('div');
        wrap.className = 'table-wrap requisition-all-groups-wrap';
        const table = document.createElement('table');
        table.className = 'requisition-cost-table requisition-grouped-cost-table';
        const thead = document.createElement('thead');
        const headRow = document.createElement('tr');
        ['#', 'ITEM', 'DESCRIPTION', 'SIZE', 'QUANTITY', 'UNIT', 'TOTAL UNITS', 'UNIT PRICE', 'AMOUNT'].forEach(label => {
            const th = document.createElement('th');
            th.textContent = label;
            headRow.append(th);
        });
        thead.append(headRow);
        table.append(thead);
        const tbody = document.createElement('tbody');
        let serial = 0;

        for (const group of order.requisitions) {
            const groupRow = document.createElement('tr');
            groupRow.className = 'requisition-group-heading-row';
            const groupCell = document.createElement('td');
            groupCell.colSpan = 9;
            const groupLine = document.createElement('div');
            groupLine.className = 'requisition-group-heading-line';
            const groupTitle = document.createElement('strong');
            groupTitle.textContent = `${group.requisition_number || `REQ-${group.id}`} · ${referenceLabel(group)}`;
            groupLine.append(groupTitle);
            const groupDate = document.createElement('span');
            groupDate.textContent = `Submitted ${dateTime(group.created_at)}`;
            groupLine.append(groupDate);

            const canEdit = Boolean(Number(group.can_edit_record)) && window.canApp('requisitions', 'edit');
            const canDelete = Boolean(Number(group.can_delete_record)) && window.canApp('requisitions', 'delete');
            if (canEdit || canDelete) {
                const groupActions = document.createElement('span');
                groupActions.className = 'requisition-group-actions screen-only';
                if (canEdit) {
                    const edit = document.createElement('a');
                    edit.href = `requisition-form.php?edit_id=${encodeURIComponent(group.id)}`;
                    edit.textContent = 'Edit';
                    groupActions.append(edit);
                }
                if (canDelete) {
                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.textContent = 'Delete';
                    remove.addEventListener('click', async () => {
                        if (!window.confirm(`Delete ${group.requisition_number || `REQ-${group.id}`} and all its items?`)) return;
                        const form = new FormData();
                        form.set('action', 'delete_requisition');
                        form.set('id', group.id);
                        try {
                            const result = await fetch('index.php', { method: 'POST', body: form });
                            const payload = await result.json();
                            if (!result.ok || !payload.success) throw new Error(payload.message || 'Could not delete this requisition.');
                            await loadTaskOrderRequisitions();
                        } catch (error) {
                            const message = $('#requisitionViewMessage');
                            message.textContent = error.message;
                            message.hidden = false;
                        }
                    });
                    groupActions.append(remove);
                }
                groupLine.append(groupActions);
            }
            groupCell.append(groupLine);
            groupRow.append(groupCell);
            tbody.append(groupRow);

            for (const line of (group.lines || [])) {
                serial += 1;
                const row = document.createElement('tr');
                row.className = 'requisition-group-item-row';
                cell(row, serial);
                const name = cell(row, '');
                if (line.material_id && window.canApp('materials_details', 'view')) {
                    const link = document.createElement('a');
                    link.href = `material-details-view.php?id=${encodeURIComponent(line.material_id)}`;
                    link.textContent = line.item_name || '-';
                    name.append(link);
                } else name.textContent = line.item_name || '-';
                cell(row, line.description || '-');
                cell(row, line.size_text || '-');
                cell(row, quantity(line.quantity), 'requisition-number-cell');
                cell(row, line.unit || '-');
                cell(row, quantity(line.total_units), 'requisition-number-cell');
                cell(row, money(line.unit_price), 'requisition-number-cell');
                cell(row, money(line.line_total), 'requisition-number-cell');
                tbody.append(row);
            }
            const subtotal = document.createElement('tr');
            subtotal.className = 'requisition-group-subtotal-row';
            const label = document.createElement('td');
            label.colSpan = 8;
            label.textContent = `Subtotal — ${group.requisition_number || `REQ-${group.id}`}`;
            subtotal.append(label);
            cell(subtotal, money(group.subtotal), 'requisition-number-cell');
            tbody.append(subtotal);
            if (group.note) {
                const noteRow = document.createElement('tr');
                noteRow.className = 'requisition-group-note-row';
                const noteCell = document.createElement('td');
                noteCell.colSpan = 9;
                noteCell.textContent = `Note: ${group.note}`;
                noteRow.append(noteCell);
                tbody.append(noteRow);
            }
        }
        table.append(tbody);
        wrap.append(table);
        section.append(wrap);

        const grandTotal = document.createElement('div');
        grandTotal.className = 'requisition-grand-total requisition-order-grand-total';
        grandTotal.append(Object.assign(document.createElement('span'), { textContent: 'Task Order requisition grand total' }), Object.assign(document.createElement('strong'), { textContent: money(order.requisition_grand_total) }));
        section.append(grandTotal);
        container.append(section);
    } catch (error) {
        const message = $('#requisitionViewMessage');
        message.textContent = error.message;
        message.hidden = false;
        container.replaceChildren();
    }
}
loadTaskOrderRequisitions();
