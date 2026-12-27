(() => {
    const dialog=document.querySelector('#receivingMethodsDialog');
    if(!dialog)return;
    const form=dialog.querySelector('#receivingMethodForm');
    const list=dialog.querySelector('#receivingMethodsList');
    const companies=dialog.querySelector('#receivingCompanyList');
    const feedback=dialog.querySelector('#receivingFeedback');
    const search=dialog.querySelector('#receivingCompanySearch');
    let methods=[], companyData=[];
    const types={bank:'Bank transfer',wallet:'Mobile wallet',cash:'Cash',other:'Other'};
    const element=(tag,text)=>{const node=document.createElement(tag);node.textContent=text;return node;};
    async function request(action,body){
        const response=await fetch('index.php?action='+action,body?{method:'POST',body}:{cache:'no-store'});
        const data=await response.json();
        if(!response.ok||!data.success)throw new Error(data.message||'Could not complete the request.');
        return data;
    }
    function message(text,error=false){feedback.textContent=text;feedback.style.color=error?'#b42318':'#315d49';}
    function syncType(){
        const type=form.elements.method_type.value;
        form.querySelectorAll('[data-types]').forEach(group=>{group.hidden=!group.dataset.types.split(' ').includes(type);});
    }
    function renderCompanies(selected=[]){
        companies.replaceChildren();
        for(const company of companyData){
            const label=document.createElement('label'),check=document.createElement('input');
            check.type='checkbox';check.name='company_ids[]';check.value=company.id;check.checked=selected.includes(Number(company.id));
            label.append(check,element('span',company.company_name));companies.append(label);
        }
        if(!companyData.length)companies.append(element('small','No companies available.'));
        filterCompanies();
    }
    function filterCompanies(){
        const term=search.value.trim().toLocaleLowerCase();
        companies.querySelectorAll('label').forEach(label=>{label.hidden=Boolean(term&&!label.textContent.toLocaleLowerCase().includes(term));});
    }
    function edit(method=null){
        form.reset();search.value='';
        form.elements.id.value=method?.id||0;
        for(const key of ['label','method_type','account_name','account_number','bank_name','branch','routing_number','wallet_provider','instructions']){
            if(method&&form.elements[key])form.elements[key].value=method[key]||'';
        }
        form.elements.is_active.checked=method?Number(method.is_active)===1:true;
        dialog.querySelector('#receivingFormTitle').textContent=method?'Edit payment method':'Add payment method';
        dialog.querySelector('[data-delete-receiving]').hidden=!method;
        renderCompanies((method?.company_ids||[]).map(Number));syncType();message('');
    }
    function copyText(method){
        const fields=[method.label,types[method.method_type]];
        for(const [key,label] of [['bank_name','Bank'],['account_name','Account name'],['account_number','Account number'],['branch','Branch'],['routing_number','Routing number'],['wallet_provider','Wallet']]){
            if(method[key])fields.push(label+': '+method[key]);
        }
        if(method.instructions)fields.push(method.instructions);
        return fields.filter(Boolean).join('\n');
    }
    async function copyMethod(method){
        const value=copyText(method);
        try{
            if(navigator.clipboard?.writeText)await navigator.clipboard.writeText(value);
            else {const input=document.createElement('textarea');input.value=value;dialog.append(input);input.select();const ok=document.execCommand('copy');input.remove();if(!ok)throw new Error('Copy failed.');}
            message('Payment details copied.');
        }catch(error){message(error.message||'Could not copy details.',true);}
    }
    function renderList(){
        list.replaceChildren();
        if(!methods.length){list.append(element('p','No payment methods saved.'));return;}
        for(const method of methods){
            const card=document.createElement('article');card.className='receiving-method-card';
            card.append(element('strong',method.label),element('small',types[method.method_type]+(Number(method.is_active)?'':' · Inactive')));
            const names=companyData.filter(company=>(method.company_ids||[]).map(Number).includes(Number(company.id))).map(company=>company.company_name);
            card.append(element('small',names.join(', ')||'No companies assigned'));
            const actions=document.createElement('div');
            const editButton=element('button','Edit'),copyButton=element('button','Copy');
            for(const button of [editButton,copyButton]){button.type='button';button.className='button button-secondary';}
            editButton.addEventListener('click',()=>edit(method));copyButton.addEventListener('click',()=>copyMethod(method));
            actions.append(editButton,copyButton);card.append(actions);list.append(card);
        }
    }
    async function refresh(){
        const data=await request('list_receiving_methods');methods=data.methods||[];companyData=data.companies||[];renderList();
    }
    document.querySelector('#openReceivingMethods').addEventListener('click',async()=>{
        dialog.showModal();message('Loading...');form.hidden=true;
        try{await refresh();form.hidden=false;edit();}catch(error){message(error.message,true);}
    });
    dialog.querySelector('[data-close-receiving]').addEventListener('click',()=>dialog.close());
    dialog.querySelector('[data-new-receiving]').addEventListener('click',()=>edit());
    form.elements.method_type.addEventListener('change',syncType);search.addEventListener('input',filterCompanies);
    form.addEventListener('submit',async event=>{
        event.preventDefault();const button=form.querySelector('[type=submit]');button.disabled=true;
        try{await request('save_receiving_method',new FormData(form));await refresh();edit();message('Payment method saved.');}
        catch(error){message(error.message,true);}finally{button.disabled=false;}
    });
    dialog.querySelector('[data-delete-receiving]').addEventListener('click',async()=>{
        const id=form.elements.id.value;if(!id||!window.confirm('Delete this payment method and its company assignments?'))return;
        const body=new FormData();body.set('id',id);
        try{await request('delete_receiving_method',body);await refresh();edit();message('Payment method deleted.');}
        catch(error){message(error.message,true);}
    });
})();
