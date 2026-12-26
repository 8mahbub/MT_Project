const $ = selector => document.querySelector(selector);
const money = value => Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
function dateLabel(value) {
    const date = new Date(`${String(value || '').slice(0,10)}T00:00:00`);
    return Number.isNaN(date.getTime()) ? value || '-' : date.toLocaleDateString('en-GB',{day:'2-digit',month:'long',year:'numeric'});
}
function createDeleteDialog(receipt) {
    const dialog=document.createElement('dialog');dialog.className='company-dialog receipt-delete-dialog';
    const form=document.createElement('form');form.method='dialog';
    const heading=document.createElement('div');heading.className='dialog-heading';
    const headingCopy=document.createElement('div');const title=document.createElement('h2');title.textContent='Delete money receipt';
    const description=document.createElement('p');description.textContent=`Receipt ${receipt.receipt_number||receipt.id} will be marked deleted. Its payment will be reversed from bill balances; the reason and original allocation will remain in Deleted Receipts.`;headingCopy.append(title,description);
    const close=document.createElement('button');close.className='close-dialog';close.type='button';close.setAttribute('aria-label','Close');close.textContent='×';close.addEventListener('click',()=>dialog.close());heading.append(headingCopy,close);
    const field=document.createElement('label');field.className='field';const label=document.createElement('span');label.textContent='Reason for deletion *';
    const textarea=document.createElement('textarea');textarea.name='delete_reason';textarea.required=true;textarea.maxLength=2000;textarea.rows=4;textarea.placeholder='Write why this receipt is being deleted';field.append(label,textarea);
    const actions=document.createElement('div');actions.className='dialog-actions';const cancel=document.createElement('button');cancel.className='button button-secondary';cancel.type='button';cancel.textContent='Cancel';cancel.addEventListener('click',()=>dialog.close());
    const submit=document.createElement('button');submit.className='button button-primary';submit.type='submit';submit.textContent='Delete receipt';actions.append(cancel,submit);
    form.append(heading,field,actions);dialog.append(form);document.body.append(dialog);
    form.addEventListener('submit',async event=>{
        event.preventDefault();const reason=textarea.value.trim();if(!reason){textarea.focus();return;}
        submit.disabled=true;submit.textContent='Deleting…';
        try{
            const body=new FormData();body.set('action','delete_money_receipt');body.set('id',String(receipt.id));body.set('delete_reason',reason);
            const response=await fetch('index.php',{method:'POST',body});const result=await response.json();
            if(!response.ok||!result.success)throw new Error(result.message||'Could not delete the receipt.');
            dialog.close();await loadReceipt();
        }catch(error){const message=$('#receiptMessage');message.textContent=error.message;message.hidden=false;}
        finally{submit.disabled=false;submit.textContent='Delete receipt';}
    });
    dialog.addEventListener('close',()=>dialog.remove(),{once:true});dialog.showModal();
}
async function loadReceipt() {
    try {
        const response=await fetch(`index.php?action=get_money_receipt&id=${encodeURIComponent(window.moneyReceiptId)}`);
        const data=await response.json(); if(!response.ok||!data.success) throw new Error(data.message||'Could not load receipt.');
        const receipt=data.receipt, card=$('#receiptContent'); card.replaceChildren();
        const toolbar=document.createElement('div'); toolbar.className='receipt-toolbar screen-only';
        const back=document.createElement('a'); back.className='button button-secondary button-link'; back.href='payment-history.php'; back.textContent='Back to Payment History';
        const toolbarActions=document.createElement('div');toolbarActions.className='receipt-toolbar-actions';toolbarActions.append(back);
        if(receipt.deleted_at){const deleted=document.createElement('span');deleted.className='receipt-deleted-label';deleted.textContent='Deleted';toolbarActions.append(deleted);}
        else{
            const print=document.createElement('button'); print.className='button button-secondary'; print.type='button'; print.textContent='Print Receipt'; print.addEventListener('click',()=>window.print()); toolbarActions.append(print);
            if(window.canApp?.('payments','delete')){const remove=document.createElement('button');remove.className='button button-danger';remove.type='button';remove.textContent='Delete Receipt';remove.addEventListener('click',()=>createDeleteDialog(receipt));toolbarActions.append(remove);}
        }
        toolbar.append(toolbarActions);card.append(toolbar);
        if(receipt.deleted_at){const deletedNotice=document.createElement('div');deletedNotice.className='notice notice-error receipt-deleted-notice';deletedNotice.textContent=`This receipt was deleted on ${new Date(String(receipt.deleted_at).replace(' ','T')).toLocaleString('en-GB')}. Reason: ${receipt.delete_reason||'No reason recorded.'} (by ${receipt.deleted_by_name||'Unknown user'}). The payment was reversed from the bill balances.`;card.append(deletedNotice);}
        const profile=window.companyProfile||{};const brand=document.createElement('div');brand.className='bill-document-brand';const logo=document.createElement('span');logo.className='brand-mark';if(profile.logo_path){const image=document.createElement('img');image.src=profile.logo_path;image.alt=`${profile.company_name||'Company'} logo`;logo.append(image)}else logo.textContent='MT';const brandText=document.createElement('div');const companyName=document.createElement('strong');companyName.textContent=profile.company_name||'Media Trade';const documentType=document.createElement('small');documentType.textContent='Money Receipt';brandText.append(companyName,documentType);const contact=document.createElement('span');contact.className='bill-document-contact';contact.textContent=[profile.address,profile.phone,profile.email].filter(Boolean).join('  |  ');brand.append(logo,brandText,contact);card.append(brand);
        const meta=document.createElement('div'); meta.className='receipt-meta';
        const heading=document.createElement('div'); const title=document.createElement('h2'); title.textContent=receipt.receipt_number||`Receipt ${receipt.id}`; const date=document.createElement('p'); date.textContent=`Date: ${dateLabel(receipt.payment_date)}`; heading.append(title,date);
        const received=document.createElement('div'); received.className='receipt-client'; const label=document.createElement('span'); label.textContent='Received from'; const name=document.createElement('strong'); name.textContent=receipt.customer_name; const company=document.createElement('small'); company.textContent=receipt.company_name||''; received.append(label,name,company); meta.append(heading,received); card.append(meta);
        const paymentInfo=document.createElement('div'); paymentInfo.className='receipt-payment-info'; const methodLabel=document.createElement('span'); methodLabel.textContent='Payment method'; const method=document.createElement('strong'); method.textContent=receipt.payment_method; paymentInfo.append(methodLabel,method);
        if(receipt.note){const noteLabel=document.createElement('span');noteLabel.textContent='Note';const note=document.createElement('strong');note.textContent=receipt.note;paymentInfo.append(noteLabel,note)} card.append(paymentInfo);
        const wrap=document.createElement('div');wrap.className='table-wrap';const table=document.createElement('table');table.className='payment-allocation-table receipt-allocation-table';
        const head=document.createElement('thead');const headRow=document.createElement('tr');['BILL NUMBER','BILL / PROJECT','BILL TOTAL','AMOUNT RECEIVED'].forEach(text=>{const th=document.createElement('th');th.textContent=text;headRow.append(th)});head.append(headRow);table.append(head);
        const body=document.createElement('tbody');(receipt.allocations||[]).forEach(item=>{const row=document.createElement('tr');const bill=document.createElement('td');const link=document.createElement('a');link.href=`bill-view.php?id=${encodeURIComponent(item.bill_id)}`;link.textContent=item.bill_number;bill.append(link);const project=document.createElement('td');project.textContent=item.bill_name||'-';const total=document.createElement('td');total.textContent=money(item.total_amount);const amount=document.createElement('td');amount.className='payment-amount';amount.textContent=money(item.payment_amount);row.append(bill,project,total,amount);body.append(row)});table.append(body);wrap.append(table);card.append(wrap);
        const total=document.createElement('div');total.className='bill-document-total';const totalLabel=document.createElement('span');totalLabel.textContent='Total received';const totalAmount=document.createElement('strong');totalAmount.textContent=money(receipt.amount_total);total.append(totalLabel,totalAmount);card.append(total);
        const thankyou=document.createElement('p');thankyou.className='receipt-thankyou';thankyou.textContent='Thank you for your payment.';card.append(thankyou);
    } catch(error) { const message=$('#receiptMessage');message.textContent=error.message;message.hidden=false;$('#receiptContent').replaceChildren(); }
}
loadReceipt();
