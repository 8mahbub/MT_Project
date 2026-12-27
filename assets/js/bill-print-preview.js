(function(){
    'use strict';
    const $=selector=>document.querySelector(selector);
    const pageSizes={a4:[210,297],letter:[215.9,279.4],legal:[215.9,355.6]};
    const defaults={paper:'a4',orientation:'portrait',margin:'10',scale:100,pageNumbers:true,showVatBreakdown:false,applyVat:null,printLetterhead:true,letterheadSpace:30,showSignatures:true,showPaymentMethod:true,widths:[5,14,25,10,9,8,10,9,10]};
    let settings={...defaults};
    let challan=null;
    let saveQueue=Promise.resolve();
    const scope=`bill:${Number(window.billPreviewId)}`;
    const preferenceKey='print_preview.settings.v1';

    function margins(value){
        const parts=String(value).split(',').map(part=>part.trim());
        if(parts.length<1||parts.length>4||parts.some(part=>part===''||!/^(?:\d+(?:\.\d*)?|\.\d+)$/.test(part)))return null;
        const n=parts.map(Number);if(n.some(x=>!Number.isFinite(x)||x<0||x>100))return null;
        const [top,right=top,bottom=top,left=right]=n;
        const box=parts.length===1?[top,top,top,top]:parts.length===2?[top,right,top,right]:parts.length===3?[top,right,bottom,right]:[top,right,bottom,left];
        return{box,css:box.map(x=>`${x}mm`).join(' ')};
    }
    function pageDimensions(){const size=pageSizes[settings.paper]||pageSizes.a4;return settings.orientation==='landscape'?[size[1],size[0]]:size;}
    function text(value){return value===null||value===undefined||String(value).trim()===''?'-':String(value);}
    function formatNumber(value){const number=Number(value||0);return Number.isFinite(number)?number.toLocaleString('en-US',{maximumFractionDigits:3}):'0';}
    function formatDate(value){if(!value)return'';const date=new Date(String(value).replace(' ','T'));return Number.isNaN(date.getTime())?'':date.toLocaleDateString();}
    function buildHeader(){
        const fragment=document.createDocumentFragment();
        if(settings.printLetterhead){
            const letterhead=document.createElement('div');letterhead.className='bp-print-letterhead';
            const brand=document.createElement('div');brand.className='bp-print-brand';const template=$('#bpBrandTemplate');if(template)brand.append(...[...template.childNodes].map(node=>node.cloneNode(true)));
            const company=document.createElement('div');company.className='bp-print-company';const name=document.createElement('strong');name.textContent=window.billCompanyName||'';company.append(name);
            if(window.billCompanyAddress){const address=document.createElement('span');address.textContent=window.billCompanyAddress;company.append(address);}
            letterhead.append(brand,company);fragment.append(letterhead);
        }else{
            const space=document.createElement('div');space.className='bp-print-letterhead-space';
            space.style.height=settings.letterheadSpace+'mm';fragment.append(space);
        }
        const title=document.createElement('h1');title.className='bp-print-bill-title';
        title.textContent='Bill'+(challan.bill_number?' - '+challan.bill_number:'');fragment.append(title);
        const top=document.createElement('div');top.className='bp-print-header';
        const left=document.createElement('div');left.className='bp-print-left-info';
        const addLeft=(className,value)=>{const line=document.createElement('div');line.className=className;line.textContent=value;left.append(line);};
        addLeft('bp-bill-date','Date: '+formatDate(challan.bill_date||challan.created_at));
        addLeft('bp-bill-to','To,');
        addLeft('bp-bill-client',challan.company_name||challan.customer_name||'');
        if(challan.company_address)addLeft('bp-bill-address',challan.company_address);
        if(challan.customer_name)addLeft('bp-bill-attention','Attention: '+challan.customer_name);
        if(challan.subject)addLeft('bp-bill-subject','Subject: '+challan.subject);
        const right=document.createElement('div');right.className='bp-print-right-info';
        const refs=[...new Set((challan.items||[]).map(item=>item.to_number).filter(Boolean))];
        const refTable=document.createElement('dl');refTable.className='bp-print-ref-table';
        for(const [label,value] of [...(String(challan.po_number||'').trim()?[['PO Number',challan.po_number]]:[]),...(refs.length?[['Ref. No:',refs.join(', ')]]:[])]){
            const row=document.createElement('div');row.className='bp-print-ref-row';
            const key=document.createElement('dt'),val=document.createElement('dd');key.textContent=label;val.textContent=value;row.append(key,val);refTable.append(row);
        }
        if(refTable.children.length)right.append(refTable);
        if(settings.showPaymentMethod&&(challan.receiving_methods||[]).length){
            const payments=document.createElement('div');payments.className='bp-print-payment-methods';
            const heading=document.createElement('strong');heading.textContent='Payment method';payments.append(heading);
            for(const method of challan.receiving_methods){
                const entry=document.createElement('div');entry.className='bp-print-payment-method';
                const name=document.createElement('div');name.className='bp-payment-name';
                name.textContent=method.method_type==='bank'?(method.bank_name||method.label)+' Account Details':method.label;
                entry.append(name);
                if(method.method_type==='bank'){
                    for(const [key,label] of [['account_name','A/C Name'],['account_number','A/C Number'],['branch','Branch'],['routing_number','Routing Number']]){
                        if(!method[key])continue;
                        const line=document.createElement('div');line.textContent=label+': '+method[key];entry.append(line);
                    }
                }else{
                    for(const [key,label] of [['wallet_provider','Wallet'],['account_name','A/C Name'],['account_number','A/C Number']]){
                        if(!method[key])continue;
                        const line=document.createElement('div');line.textContent=label+': '+method[key];entry.append(line);
                    }
                    if(method.instructions){const line=document.createElement('div');line.className='bp-print-payment-instructions';line.textContent=method.instructions;entry.append(line);}
                }
                payments.append(entry);
            }
            const paymentRow=document.createElement('div');paymentRow.className='bp-print-ref-row bp-payment-row';
            const paymentCell=document.createElement('div');paymentCell.className='bp-payment-cell';paymentCell.append(payments);paymentRow.append(paymentCell);
            right.append(paymentRow);
        }
        top.append(left,right);fragment.append(top);
        return fragment;
    }
    function makeTable(){
        const table=document.createElement('table');table.className='bp-print-items';
        const thead=document.createElement('thead');const row=document.createElement('tr');
        ['#','Item','Description','Size','Bill qty','Unit','Total units','Unit rate','Amount'].forEach(label=>{const th=document.createElement('th');th.textContent=label;row.append(th);});
        thead.append(row);table.append(thead);table.append(document.createElement('tbody'));
        DocumentPreviewControls.columns(table,settings.widths,widths=>{settings.widths=widths;render();save();});return table;
    }
    function combinedItems(){
        const groups=new Map();
        for(const item of challan.items||[]){
            const key=JSON.stringify([item.item_name,item.item_description,item.size_text,item.unit].map(v=>String(v||'').trim().replace(/\s+/g,' ').toLowerCase()));
            if(!groups.has(key))groups.set(key,{...item,quantity:0,total_units:0,unit_rate:0,line_total:0});
            const g=groups.get(key);g.quantity+=Number(item.quantity);g.total_units+=Number(item.total_units);g.unit_rate=Math.max(g.unit_rate,Number(item.unit_rate));g.line_total+=Number(item.line_total);
        }
        return [...groups.values()];
    }
    function money(value){return Number(value||0).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});}
    function previewAmounts(){
        const items=combinedItems().map(item=>({...item}));
        const storedCents=Math.round(Number(challan.total_amount||0)*100);
        const storedIncluded=Number(challan.vat_included)===1;
        const netCents=storedIncluded?Math.round(storedCents/1.15):storedCents;
        const grossCents=storedIncluded?storedCents:storedCents+Math.round(storedCents*0.15);
        const showGross=settings.applyVat&&!settings.showVatBreakdown;
        const multiplier=storedIncluded?(showGross?1:1/1.15):(showGross?1.15:1);
        let running=0,previous=0;
        items.forEach(item=>{
            const originalCents=Math.round(Number(item.line_total||0)*100);
            running+=originalCents;
            const next=multiplier===1?running:Math.round(running*multiplier);
            item.line_total=(next-previous)/100;previous=next;
            item.unit_rate=Number(item.unit_rate||0)*multiplier;
        });
        const totalCents=settings.applyVat?grossCents:netCents;
        return {items,totalCents,baseCents:netCents,vatCents:settings.applyVat?grossCents-netCents:0};
    }
    function syncVatControls(){
        const include=$('[data-apply-vat]'),breakdown=$('[data-vat-breakdown]');
        include.checked=Boolean(settings.applyVat);
        breakdown.checked=Boolean(settings.applyVat&&settings.showVatBreakdown);
        breakdown.disabled=!settings.applyVat;
    }
    function rateMoney(value){
        return Number(value||0).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});
    }
    function makePage(stage,width,height,margin){
        const page=document.createElement('article');page.className='bp-preview-page';page.style.width=`${width}mm`;page.style.height=`${height}mm`;page.style.padding=margin.css;
        const content=document.createElement('div');content.className='bp-preview-page-content';content.style.height=`${height-margin.box[0]-margin.box[2]}mm`;content.style.setProperty('--bp-print-scale',settings.scale/100);
        page.append(content);stage.append(page);return{page,content};
    }
    function amountInWords(value){
        const small=['Zero','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
        const tens=['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
        function words(n){
            if(n<20)return small[n];
            if(n<100)return tens[Math.floor(n/10)]+(n%10?'-'+small[n%10]:'');
            for(const [size,name] of [[10000000,'Crore'],[100000,'Lakh'],[1000,'Thousand'],[100,'Hundred']]){
                if(n>=size)return words(Math.floor(n/size))+' '+name+(n%size?' '+words(n%size):'');
            }
            return '';
        }
        const paisa=Math.round(Number(value||0)*100);if(!Number.isSafeInteger(paisa)||paisa<0)return '';
        const taka=Math.floor(paisa/100),fraction=paisa%100;
        return words(taka)+' Taka'+(fraction?' and '+words(fraction)+' Paisa':'')+' Only';
    }
    function totalsFooter(table,amounts){
        const foot=table.createTFoot();
        const addRow=(label,cents)=>{
            const row=foot.insertRow();
            const name=row.insertCell();name.colSpan=9-1;name.textContent=label;
            const amount=row.insertCell();amount.textContent=money(cents/100);
        };
        if(settings.applyVat&&settings.showVatBreakdown){
            addRow('Total amount',amounts.baseCents);
            addRow('VAT (15%)',amounts.vatCents);
            addRow('Grand total',amounts.totalCents);
        }else{
            addRow('Total amount',amounts.totalCents);
        }
        return foot;
    }
    function billNotes(amounts){
        const box=document.createElement('div');box.className='bp-print-summary';
        const words=document.createElement('div');words.className='bp-print-words';
        words.textContent='In words: '+amountInWords(amounts.totalCents/100);box.append(words);
        if(!(settings.applyVat&&settings.showVatBreakdown)){
            const label=document.createElement('div');label.className='bp-print-note-label';label.textContent='Note';box.append(label);
            const note=document.createElement('div');note.className='bp-print-vat-note';
            note.textContent=settings.applyVat?'Including VAT':'Excluding VAT';box.append(note);
        }
        if(settings.showSignatures){
            const signatures=document.createElement('div');signatures.className='bp-bill-signatures';
            const labels=['Prepared by','Checked by','Received by'];
            labels.forEach((label,index)=>{
                const signature=document.createElement('div');signature.className='bp-bill-signature bp-signature-'+index;
                const slot=index===0?'prepared':index===1?'checked':null;
                const info=slot?challan.signatories||{}:{};
                const name=slot?info[slot+'_name']:'';
                if(name)signature.classList.add('bp-signature-assigned');
                const line=document.createElement('span');line.className='bp-signature-signline';line.setAttribute('aria-hidden','true');signature.append(line);
                const caption=document.createElement(slot&&Number(challan.can_edit_record)?'button':'span');
                caption.className='bp-signature-caption';caption.textContent=label;
                if(caption.tagName==='BUTTON'){
                    caption.type='button';caption.classList.add('bp-signature-caption-button');
                    caption.addEventListener('click',()=>chooseSignatory(slot,label));
                }
                signature.append(caption);
                if(name){
                    const person=document.createElement('span');person.className='bp-signature-name';person.textContent=name;signature.append(person);
                    if(window.billCompanyName){const company=document.createElement('span');company.className='bp-signature-company';company.textContent=window.billCompanyName;signature.append(company);}
                    if(info[slot+'_designation']){const designation=document.createElement('span');designation.className='bp-signature-designation';designation.textContent=info[slot+'_designation'];signature.append(designation);}
                    if(slot==='prepared'&&info.prepared_mobile){const mobile=document.createElement('span');mobile.className='bp-signature-mobile';mobile.textContent=info.prepared_mobile;signature.append(mobile);}
                }
                signatures.append(signature);
            });
            box.append(signatures);
        }
        return box;
    }
    async function chooseSignatory(slot,label){
        const dialog=document.createElement('dialog');dialog.className='bp-signature-dialog';
        const title=document.createElement('h2');title.textContent=label;
        const select=document.createElement('select');select.setAttribute('aria-label','Employee');select.add(new Option('No name',''));
        const error=document.createElement('p');error.className='bp-signature-error';error.setAttribute('role','status');error.textContent='Loading employees...';
        const actions=document.createElement('div');actions.className='bp-signature-dialog-actions';
        const cancel=document.createElement('button');cancel.type='button';cancel.className='button button-secondary';cancel.textContent='Cancel';
        const saveButton=document.createElement('button');saveButton.type='button';saveButton.className='button button-primary';saveButton.textContent='Save';saveButton.disabled=true;
        actions.append(cancel,saveButton);dialog.append(title,select,error,actions);document.body.append(dialog);
        cancel.onclick=()=>dialog.close();dialog.addEventListener('close',()=>dialog.remove(),{once:true});dialog.showModal();
        try{
            const response=await fetch('index.php?action=list_bill_signatories&bill_id='+encodeURIComponent(window.billPreviewId),{credentials:'same-origin'});
            const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'Could not load employees.');
            data.employees.forEach(employee=>select.add(new Option([employee.employee_name,employee.designation].filter(Boolean).join(' / '),employee.id)));
            select.value=String(challan.signatories?.[slot+'_employee_id']||'');error.textContent='';saveButton.disabled=false;
            saveButton.onclick=async()=>{
                saveButton.disabled=true;cancel.disabled=true;error.textContent='Saving...';
                try{
                    const body=new URLSearchParams({action:'save_bill_signatories',bill_id:String(window.billPreviewId),slot,employee_id:select.value||'0'});
                    const saved=await fetch('index.php',{method:'POST',credentials:'same-origin',body});const result=await saved.json();
                    if(!saved.ok||!result.success)throw new Error(result.message||'Could not save signature.');
                    const employee=data.employees.find(e=>String(e.id)===select.value);
                    challan.signatories=challan.signatories||{};
                    challan.signatories[slot+'_employee_id']=employee?.id||null;
                    challan.signatories[slot+'_name']=employee?.employee_name||'';
                    challan.signatories[slot+'_designation']=employee?.designation||'';
                    if(slot==='prepared')challan.signatories.prepared_mobile=employee?.mobile||'';
                    dialog.close();render();
                }catch(e){error.textContent=e.message;saveButton.disabled=false;cancel.disabled=false;}
            };
        }catch(e){error.textContent=e.message;}
    }
    function render(){
        const stage=$('[data-pages]');if(!stage||!challan)return;
        const margin=margins(settings.margin);if(!margin){$('[data-status]').textContent='Enter 1–4 valid margin values from 0 to 100.';return;}
        const [width,height]=pageDimensions();stage.replaceChildren();
        const pages=[];let current=makePage(stage,width,height,margin);pages.push(current);
        current.content.append(buildHeader());
        let table=makeTable();current.content.append(table);
        const makeNextTablePage=()=>{current=makePage(stage,width,height,margin);pages.push(current);table=makeTable();current.content.append(table);};
        const amounts=previewAmounts();
        amounts.items.forEach((item,index)=>{
            const row=document.createElement('tr');
            [index+1,item.item_name,item.item_description,item.size_text,formatNumber(item.quantity),item.unit,formatNumber(item.total_units),rateMoney(item.unit_rate),money(item.line_total)].forEach(value=>{const cell=document.createElement('td');cell.textContent=text(value);row.append(cell);});
            const body=table.tBodies[0];body.append(row);
            if(current.content.scrollHeight>current.content.clientHeight+2&&body.rows.length>1){body.removeChild(row);makeNextTablePage();table.tBodies[0].append(row);}
            if(current.content.scrollHeight>current.content.clientHeight+2)row.classList.add('bp-preview-clipped');
        });
        let foot=totalsFooter(table,amounts);
        const notes=billNotes(amounts);current.content.append(notes);
        if(current.content.scrollHeight>current.content.clientHeight+2){
            notes.remove();foot.remove();
            const last=table.tBodies[0].lastElementChild;
            const moveLast=last&&table.tBodies[0].rows.length>1;
            if(moveLast)last.remove();
            makeNextTablePage();
            if(moveLast)table.tBodies[0].append(last);
            foot=totalsFooter(table,amounts);current.content.append(notes);
        }
        if(settings.pageNumbers)pages.forEach((entry,index)=>{const number=document.createElement('span');number.className='bp-print-page-number';number.textContent=`Page ${index+1} of ${pages.length}`;number.style.cssText=`position:absolute;right:5mm;bottom:3mm;color:#768396;font-size:calc(12px * ${settings.scale/100})`;entry.page.append(number);});
        fitPages();$('[data-scale]').textContent=`${settings.scale}%`;$('[data-export-excel]').disabled=false;
    }
    function fitPages(){const stage=$('.bp-preview-stage');if(!stage)return;const max=Math.max(240,stage.clientWidth-40);document.querySelectorAll('.bp-preview-page').forEach(page=>{const scale=Math.min(1,max/page.offsetWidth);page.style.transform=`scale(${scale})`;page.style.transformOrigin='top center';page.style.marginBottom=`${(scale-1)*page.offsetHeight}px`;});}
    function showLoadError(message){$('[data-status]').textContent=message;const notice=document.createElement('div');notice.className='bp-preview-load-error';notice.textContent=message;const stage=$('[data-pages]');if(stage)stage.replaceChildren(notice);}
    function save(){
        if(!window.MTUiPreferences)return Promise.resolve();const status=$('[data-status]');if(status)status.textContent='Saving print settings…';
        const snapshot={...settings};saveQueue=saveQueue.catch(()=>{}).then(()=>window.MTUiPreferences.save(scope,preferenceKey,snapshot)).then(()=>{if(status)status.textContent='Print settings saved to your account.';}).catch(error=>{console.error('Could not save Bill print settings:',error);if(status)status.textContent='Could not save settings. Check your connection.';});return saveQueue;
    }
    async function loadSettings(){
        const status=$('[data-status]');
        try{const saved=await window.MTUiPreferences.get(scope,preferenceKey);if(saved&&typeof saved==='object'){if(['a4','letter','legal'].includes(saved.paper))settings.paper=saved.paper;if(['portrait','landscape'].includes(saved.orientation))settings.orientation=saved.orientation;if(margins(saved.margin))settings.margin=String(saved.margin);if(Number.isFinite(Number(saved.scale)))settings.scale=Math.min(150,Math.max(80,Number(saved.scale)));if(typeof saved.pageNumbers==='boolean')settings.pageNumbers=saved.pageNumbers;if(typeof saved.showVatBreakdown==='boolean')settings.showVatBreakdown=saved.showVatBreakdown;if(typeof saved.applyVat==='boolean')settings.applyVat=saved.applyVat;if(typeof saved.printLetterhead==='boolean')settings.printLetterhead=saved.printLetterhead;if(typeof saved.showSignatures==='boolean')settings.showSignatures=saved.showSignatures;if(typeof saved.showPaymentMethod==='boolean')settings.showPaymentMethod=saved.showPaymentMethod;if(Number.isFinite(Number(saved.letterheadSpace)))settings.letterheadSpace=Math.min(100,Math.max(0,Number(saved.letterheadSpace)));if(Array.isArray(saved.widths)&&saved.widths.length===9&&saved.widths.every(n=>Number.isFinite(n)&&n>0)&&Math.abs(saved.widths.reduce((a,b)=>a+b,0)-100)<0.1)settings.widths=saved.widths;}if(status)status.textContent='Print settings save to your account.';}
        catch(error){console.warn('Could not load Bill print settings:',error.message);if(status)status.textContent='Using default print settings.';}
        $('[data-letterhead]').checked=settings.printLetterhead;
        $('[data-letterhead-space]').value=settings.letterheadSpace;
        $('[data-letterhead-space]').disabled=settings.printLetterhead;
        $('[data-signatures]').checked=settings.showSignatures;$('[data-payment-method]').checked=settings.showPaymentMethod;
        $('[data-paper]').value=settings.paper;$('[data-orientation]').value=settings.orientation;$('[data-margin]').value=settings.margin;$('[data-page-numbers]').checked=settings.pageNumbers;
    }
    function printPages(){
        const pages=$('[data-pages]');if(!pages)return;
        document.querySelector('#billSnapshotFrame')?.remove();
        const frame=document.createElement('iframe');frame.id='billSnapshotFrame';frame.title='Bill print output';frame.style.cssText='position:fixed;inset:0;width:100%;height:100%;border:0;opacity:0;pointer-events:none;z-index:-1';document.body.append(frame);
        const target=frame.contentDocument;const [width,height]=pageDimensions();target.open();target.write(`<!doctype html><html><head><meta charset="utf-8"><base href="${window.location.href}"><link rel="stylesheet" href="assets/css/app.css?v=20261215-delivery-preview-4"></head><body class="bill-preview-source"></body></html>`);target.close();
        const style=target.createElement('style');style.textContent=`${[...document.querySelectorAll('style')].map(node=>node.textContent).join('\n')}\n@page{size:${width}mm ${height}mm;margin:0}@media print{html,body{height:auto!important;min-height:0!important;margin:0!important;overflow:visible!important;background:#fff!important}.bp-preview-pages{display:block!important}.bp-preview-page{transform:none!important;margin:0!important;box-shadow:none!important;break-after:page!important;page-break-after:always!important}.bp-preview-page:last-child{break-after:auto!important;page-break-after:auto!important}}`;
        target.head.append(style);const copy=pages.cloneNode(true);copy.querySelectorAll('.doc-column-handle').forEach(h=>h.remove());copy.querySelectorAll('.bp-signature-caption-button').forEach(button=>{const label=target.createElement('span');label.className='bp-signature-caption';label.textContent=button.textContent;button.replaceWith(label);});target.body.append(copy);
        const invoke=()=>{const win=frame.contentWindow;if(!win)return;win.addEventListener('afterprint',()=>setTimeout(()=>frame.remove(),200),{once:true});win.focus();win.print();};
        const sheet=target.querySelector('link[rel=stylesheet]');sheet.addEventListener('load',invoke,{once:true});sheet.addEventListener('error',invoke,{once:true});if(sheet.sheet)invoke();
    }
    async function load(){
        const error=$('[data-load-error]');if(error){showLoadError(error.textContent);return;}
        try{await loadSettings();picker.sync();const response=await fetch(`index.php?action=get_bill&id=${encodeURIComponent(window.billPreviewId)}`,{credentials:'same-origin'});const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'Could not load this Bill.');challan=data.bill;
            if(settings.applyVat===null)settings.applyVat=Number(challan.vat_included)===1||settings.showVatBreakdown;
            if(!settings.applyVat)settings.showVatBreakdown=false;
            $('[data-apply-vat]').parentElement.hidden=false;
            $('[data-vat-breakdown]').parentElement.hidden=false;syncVatControls();render();}
        catch(error){showLoadError(error.message);}
    }
    $('[data-paper]').addEventListener('change',event=>{settings.paper=event.target.value;render();save();});
    $('[data-orientation]').addEventListener('change',event=>{settings.orientation=event.target.value;render();save();});
    const picker=DocumentPreviewControls.marginPicker($('[data-margin]'),()=>{const m=margins(settings.margin);return (m?m.box:[10,10,10,10]).join(',');},value=>{
        const box=margins(value)?.box;const [w,h]=pageDimensions();if(!box||box[0]+box[2]>=h||box[1]+box[3]>=w)return;
        settings.margin=value;render();save();
    });
    $('[data-letterhead]').addEventListener('change',event=>{
        settings.printLetterhead=event.target.checked;$('[data-letterhead-space]').disabled=settings.printLetterhead;render();save();
    });
    $('[data-letterhead-space]').addEventListener('change',event=>{
        const value=Number(event.target.value);
        settings.letterheadSpace=Number.isFinite(value)?Math.min(100,Math.max(0,value)):30;
        event.target.value=settings.letterheadSpace;render();save();
    });
    $('[data-payment-method]').addEventListener('change',event=>{settings.showPaymentMethod=event.target.checked;render();save();});
    $('[data-signatures]').addEventListener('change',event=>{settings.showSignatures=event.target.checked;render();save();});
    $('[data-apply-vat]').addEventListener('change',event=>{
        settings.applyVat=event.target.checked;
        if(!settings.applyVat)settings.showVatBreakdown=false;
        syncVatControls();render();save();
    });
    $('[data-vat-breakdown]').addEventListener('change',event=>{
        settings.showVatBreakdown=Boolean(settings.applyVat&&event.target.checked);
        syncVatControls();render();save();
    });
    $('[data-down]').addEventListener('click',()=>{settings.scale=Math.max(80,settings.scale-5);render();save();});
    $('[data-up]').addEventListener('click',()=>{settings.scale=Math.min(150,settings.scale+5);render();save();});
    $('[data-page-numbers]').addEventListener('change',event=>{settings.pageNumbers=event.target.checked;render();save();});
    $('[data-print]').addEventListener('click',printPages);
    $('[data-export-excel]').addEventListener('click',async()=>{
        const button=$('[data-export-excel]'),status=$('[data-status]');
        if(!challan)return;
        button.disabled=true;status.textContent='Preparing Excel file...';
        try{
            const safe=String(challan.bill_number||challan.id||'Bill').replace(/[<>:"/\\|?*\x00-\x1f]/g,'_').slice(0,100);
            const model=window.BillPreviewExcel.build([...document.querySelectorAll('.bp-preview-page')],{
                paper:settings.paper,orientation:settings.orientation,margins:margins(settings.margin)?.box,
                pageNumbers:settings.pageNumbers,widths:settings.widths
            });
            window.PreviewXlsx.downloadGrid({...model,filename:'Bill-'+safe+'.xlsx',sheetName:'Bill'});
            status.textContent='Excel file downloaded.';
        }catch(error){status.textContent='Excel export failed: '+error.message;console.error(error);}
        finally{button.disabled=false;}
    });
    $('[data-close]').addEventListener('click',()=>{location.href=`bill-view.php?id=${encodeURIComponent(window.billPreviewId)}`;});
    window.addEventListener('resize',fitPages);load();
})();
