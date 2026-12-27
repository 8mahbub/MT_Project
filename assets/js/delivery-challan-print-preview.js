(function(){
    'use strict';
    const $=selector=>document.querySelector(selector);
    const pageSizes={a4:[210,297],letter:[215.9,279.4],legal:[215.9,355.6]};
    const defaults={paper:'a4',orientation:'portrait',margin:'10',scale:100,pageNumbers:true,printLetterhead:true,letterheadSpace:30,widths:[5,18,30,13,10,10,14]};
    let settings={...defaults};
    let challan=null;
    let saveQueue=Promise.resolve();
    const scope=`delivery_challan:${Number(window.deliveryChallanId)}`;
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
            const letterhead=document.createElement('div');letterhead.className='dc-print-letterhead';
            const brand=document.createElement('div');brand.className='dc-print-brand';const template=$('#dcBrandTemplate');if(template)brand.append(...[...template.childNodes].map(node=>node.cloneNode(true)));
            const company=document.createElement('div');company.className='dc-print-company';const name=document.createElement('strong');name.textContent=window.deliveryCompanyName||'';company.append(name);
            if(String(window.deliveryCompanyAddress||'').trim()){const address=document.createElement('span');address.textContent=window.deliveryCompanyAddress;company.append(address);}
            letterhead.append(brand,company);fragment.append(letterhead);
        }else{
            const space=document.createElement('div');space.className='dc-print-letterhead-space';
            space.style.height=settings.letterheadSpace+'mm';fragment.append(space);
        }
        const top=document.createElement('div');top.className='dc-print-header';
        const left=document.createElement('div');left.className='dc-print-left-info';
        const toNumbers=(challan.task_orders||[]).map(ref=>ref.to_number||'').filter(Boolean).join(' / ');
        const date=document.createElement('div');date.className='dc-print-date';
        const dateLabel=document.createElement('strong');dateLabel.textContent='Date:';
        const dateValue=document.createElement('span');dateValue.textContent=formatDate(challan.created_at);
        date.append(dateLabel,dateValue);left.append(date);
        const recipient=document.createElement('div');recipient.className='dc-print-recipient';
        const to=document.createElement('div');to.textContent='To,';recipient.append(to);
        const company=document.createElement('div');company.textContent=String(challan.company_name||'').trim();recipient.append(company);
        const address=document.createElement('div');address.className='dc-print-address-attention';
        address.textContent=String(challan.client_address||'').trim();recipient.append(address);
        const attention=document.createElement('div');attention.className='dc-print-attention';
        if(String(challan.customer_name||'').trim())attention.textContent='Attention: '+String(challan.customer_name).trim();
        if(attention.textContent)recipient.append(attention);
        left.append(recipient);
        const right=document.createElement('div');right.className='dc-print-right-info';const heading=document.createElement('h1');heading.className='dc-print-title';heading.textContent='DELIVERY CHALLAN';right.append(heading);
        const refs=document.createElement('dl');refs.className='dc-print-ref-table';[['Challan No.',challan.challan_number],['PO Number',toNumbers]].forEach(([label,value])=>{const row=document.createElement('div');row.className='dc-print-ref-row';const term=document.createElement('dt');term.textContent=label;const detail=document.createElement('dd');detail.textContent=value||'';row.append(term,detail);refs.append(row);});right.append(refs);top.append(left,right);fragment.append(top);
        const subject=document.createElement('section');subject.className='dc-print-subject';const subjectLabel=document.createElement('strong');subjectLabel.textContent='Subject:';const subjectValue=document.createElement('div');subjectValue.textContent=text(challan.subject);subject.append(subjectLabel,subjectValue);fragment.append(subject);return fragment;
    }
    function makeTable(){
        const table=document.createElement('table');table.className='dc-print-items';
        const thead=document.createElement('thead');const row=document.createElement('tr');
        ['#','Item','Description','Size','Quantity','Unit','Total units'].forEach(label=>{const th=document.createElement('th');th.textContent=label;row.append(th);});
        thead.append(row);table.append(thead);table.append(document.createElement('tbody'));
        DocumentPreviewControls.columns(table,settings.widths,widths=>{settings.widths=widths;render();save();});
        return table;
    }
    function makePage(stage,width,height,margin){
        const page=document.createElement('article');page.className='dc-preview-page';page.style.width=`${width}mm`;page.style.height=`${height}mm`;page.style.padding=margin.css;
        const content=document.createElement('div');content.className='dc-preview-page-content';content.style.height=`${height-margin.box[0]-margin.box[2]}mm`;content.style.setProperty('--dc-print-scale',settings.scale/100);
        page.append(content);stage.append(page);return{page,content};
    }
    function signatures(){
        const box=document.createElement('div');box.className='dc-print-signatures';
        ['Prepared by','Delivered by','Received by / Seal'].forEach((label,index)=>{
            const signature=document.createElement('div');signature.className='dc-signature';
            const slot=['prepared','delivered',null][index],info=challan.signatories||{};
            const name=slot?info[slot+'_name']:'';
            if(name)signature.classList.add('dc-signature-assigned');
            const line=document.createElement('span');line.className='dc-signature-line';
            line.textContent=name||label;line.setAttribute('aria-hidden','true');signature.append(line);
            const caption=document.createElement(slot&&Number(challan.can_assign_signatories)?'button':'span');
            caption.className='dc-signature-caption';caption.textContent=label;
            if(caption.tagName==='BUTTON'){
                caption.type='button';caption.addEventListener('click',()=>chooseSignatory(slot,label));
            }
            signature.append(caption);
            if(name){
                const add=(className,value)=>{if(!value)return;const item=document.createElement('span');item.className=className;item.textContent=value;signature.append(item);};
                add('dc-signature-name',name);add('dc-signature-designation',info[slot+'_designation']);
                add('dc-signature-company',window.deliveryCompanyName);if(slot==='prepared')add('dc-signature-mobile',info.prepared_mobile);
            }
            box.append(signature);
        });return box;
    }
    async function chooseSignatory(slot,label){
        const dialog=document.createElement('dialog');dialog.className='dc-signature-dialog';
        const title=document.createElement('h2');title.textContent=label;
        const select=document.createElement('select');select.setAttribute('aria-label','Employee');select.add(new Option('No name',''));
        const status=document.createElement('p');status.setAttribute('role','status');status.textContent='Loading employees...';
        const actions=document.createElement('div'),cancel=document.createElement('button'),saveButton=document.createElement('button');
        cancel.type=saveButton.type='button';cancel.className='button button-secondary';saveButton.className='button button-primary';
        cancel.textContent='Cancel';saveButton.textContent='Save';saveButton.disabled=true;
        actions.append(cancel,saveButton);dialog.append(title,select,status,actions);document.body.append(dialog);
        cancel.onclick=()=>dialog.close();dialog.addEventListener('close',()=>dialog.remove(),{once:true});dialog.showModal();
        try{
            const response=await fetch('index.php?action=list_delivery_challan_signatories&challan_id='+encodeURIComponent(window.deliveryChallanId),{credentials:'same-origin'});
            const data=await response.json();if(!response.ok||!data.success)throw Error(data.message||'Could not load employees.');
            data.employees.forEach(e=>select.add(new Option([e.employee_name,e.designation].filter(Boolean).join(' / '),e.id)));
            select.value=String(challan.signatories?.[slot+'_employee_id']||'');status.textContent='';saveButton.disabled=false;
            saveButton.onclick=async()=>{
                saveButton.disabled=cancel.disabled=true;status.textContent='Saving...';
                try{
                    const body=new URLSearchParams({action:'save_delivery_challan_signatories',challan_id:String(window.deliveryChallanId),slot,employee_id:select.value||'0'});
                    const response=await fetch('index.php',{method:'POST',credentials:'same-origin',body});const result=await response.json();
                    if(!response.ok||!result.success)throw Error(result.message||'Could not save signature.');
                    const employee=data.employees.find(e=>String(e.id)===select.value);
                    challan.signatories=challan.signatories||{};
                    challan.signatories[slot+'_employee_id']=employee?.id||null;
                    challan.signatories[slot+'_name']=employee?.employee_name||'';
                    challan.signatories[slot+'_designation']=employee?.designation||'';
                    if(slot==='prepared')challan.signatories.prepared_mobile=employee?.mobile||'';
                    dialog.close();render();
                }catch(error){status.textContent=error.message;saveButton.disabled=cancel.disabled=false;}
            };
        }catch(error){status.textContent=error.message;}
    }
    function render(){
        const stage=$('[data-pages]');if(!stage||!challan)return;
        const margin=margins(settings.margin);if(!margin){$('[data-status]').textContent='Enter 1–4 valid margin values from 0 to 100.';return;}
        const [width,height]=pageDimensions();stage.replaceChildren();
        const pages=[];let current=makePage(stage,width,height,margin);pages.push(current);
        current.content.append(buildHeader());
        const title=current.content.querySelector('.dc-print-title');
        if(title){
            const size=parseFloat(getComputedStyle(title).fontSize);
            if(title.clientWidth&&title.scrollWidth>title.clientWidth){
                title.style.setProperty('font-size',(size*title.clientWidth/title.scrollWidth*0.99)+'px','important');
            }
        }
        let table=makeTable();current.content.append(table);
        const makeNextTablePage=()=>{current=makePage(stage,width,height,margin);pages.push(current);table=makeTable();current.content.append(table);};
        (challan.items||[]).forEach((item,index)=>{
            const row=document.createElement('tr');
            [index+1,item.item_name,item.item_description,item.size_text,formatNumber(item.quantity),item.unit,formatNumber(item.total_units)].forEach(value=>{const cell=document.createElement('td');cell.textContent=text(value);row.append(cell);});
            const body=table.tBodies[0];body.append(row);
            if(current.content.scrollHeight>current.content.clientHeight+2&&body.rows.length>1){body.removeChild(row);makeNextTablePage();table.tBodies[0].append(row);}
            if(current.content.scrollHeight>current.content.clientHeight+2)row.classList.add('dc-preview-clipped');
        });
        const sign=signatures();current.content.append(sign);
        if(current.content.scrollHeight>current.content.clientHeight+2){current.content.removeChild(sign);current=makePage(stage,width,height,margin);pages.push(current);current.content.append(sign);}
        if(settings.pageNumbers)pages.forEach((entry,index)=>{const number=document.createElement('span');number.className='dc-print-page-number';number.textContent=`Page ${index+1} of ${pages.length}`;number.style.cssText=`position:absolute;right:5mm;bottom:3mm;color:#768396;font-size:calc(12px * ${settings.scale/100})`;entry.page.append(number);});
        fitPages();$('[data-scale]').textContent=`${settings.scale}%`;
    }
    function fitPages(){const stage=$('.dc-preview-stage');if(!stage)return;const max=Math.max(240,stage.clientWidth-40);document.querySelectorAll('.dc-preview-page').forEach(page=>{const scale=Math.min(1,max/page.offsetWidth);page.style.transform=`scale(${scale})`;page.style.transformOrigin='top center';page.style.marginBottom=`${(scale-1)*page.offsetHeight}px`;});}
    function showLoadError(message){$('[data-status]').textContent=message;const notice=document.createElement('div');notice.className='dc-preview-load-error';notice.textContent=message;const stage=$('[data-pages]');if(stage)stage.replaceChildren(notice);}
    function save(){
        if(!window.MTUiPreferences)return Promise.resolve();const status=$('[data-status]');if(status)status.textContent='Saving print settings…';
        const snapshot={...settings};saveQueue=saveQueue.catch(()=>{}).then(()=>window.MTUiPreferences.save(scope,preferenceKey,snapshot)).then(()=>{if(status)status.textContent='Print settings saved to your account.';}).catch(error=>{console.error('Could not save Delivery Challan print settings:',error);if(status)status.textContent='Could not save settings. Check your connection.';});return saveQueue;
    }
    async function loadSettings(){
        const status=$('[data-status]');
        try{const saved=await window.MTUiPreferences.get(scope,preferenceKey);if(saved&&typeof saved==='object'){if(['a4','letter','legal'].includes(saved.paper))settings.paper=saved.paper;if(['portrait','landscape'].includes(saved.orientation))settings.orientation=saved.orientation;if(margins(saved.margin))settings.margin=String(saved.margin);if(Number.isFinite(Number(saved.scale)))settings.scale=Math.min(150,Math.max(80,Number(saved.scale)));if(typeof saved.pageNumbers==='boolean')settings.pageNumbers=saved.pageNumbers;if(typeof saved.printLetterhead==='boolean')settings.printLetterhead=saved.printLetterhead;if(Number.isFinite(Number(saved.letterheadSpace)))settings.letterheadSpace=Math.min(100,Math.max(0,Number(saved.letterheadSpace)));if(Array.isArray(saved.widths)&&saved.widths.length===7&&saved.widths.every(n=>Number.isFinite(n)&&n>0)&&Math.abs(saved.widths.reduce((a,b)=>a+b,0)-100)<0.1)settings.widths=saved.widths;}if(status)status.textContent='Print settings save to your account.';}
        catch(error){console.warn('Could not load Delivery Challan print settings:',error.message);if(status)status.textContent='Using default print settings.';}
        $('[data-letterhead]').checked=settings.printLetterhead;
        $('[data-letterhead-space]').value=settings.letterheadSpace;
        $('[data-letterhead-space]').disabled=settings.printLetterhead;
        $('[data-paper]').value=settings.paper;$('[data-orientation]').value=settings.orientation;$('[data-margin]').value=settings.margin;$('[data-page-numbers]').checked=settings.pageNumbers;
    }
    function printPages(){
        const pages=$('[data-pages]');if(!pages)return;
        document.querySelector('#dcSnapshotFrame')?.remove();
        const frame=document.createElement('iframe');frame.id='dcSnapshotFrame';frame.title='Delivery Challan print output';frame.style.cssText='position:fixed;inset:0;width:100%;height:100%;border:0;opacity:0;pointer-events:none;z-index:-1';document.body.append(frame);
        const target=frame.contentDocument;const [width,height]=pageDimensions();target.open();target.write(`<!doctype html><html><head><meta charset="utf-8"><base href="${window.location.href}"><link rel="stylesheet" href="assets/css/app.css?v=20261215-delivery-preview-4"></head><body class="delivery-challan-preview-source"></body></html>`);target.close();
        const style=target.createElement('style');style.textContent=`${[...document.querySelectorAll('style')].map(node=>node.textContent).join('\n')}\n@page{size:${width}mm ${height}mm;margin:0}@media print{html,body{height:auto!important;min-height:0!important;margin:0!important;overflow:visible!important;background:#fff!important}.dc-preview-pages{display:block!important}.dc-preview-page{transform:none!important;margin:0!important;box-shadow:none!important;break-after:page!important;page-break-after:always!important}.dc-preview-page:last-child{break-after:auto!important;page-break-after:auto!important}}`;
        target.head.append(style);const copy=pages.cloneNode(true);copy.querySelectorAll('.doc-column-handle').forEach(h=>h.remove());
        copy.querySelectorAll('button.dc-signature-caption').forEach(button=>{const label=target.createElement('span');label.className='dc-signature-caption';label.textContent=button.textContent;button.replaceWith(label);});target.body.append(copy);
        const invoke=()=>{const win=frame.contentWindow;if(!win)return;win.addEventListener('afterprint',()=>setTimeout(()=>frame.remove(),200),{once:true});win.focus();win.print();};
        const sheet=target.querySelector('link[rel=stylesheet]');sheet.addEventListener('load',invoke,{once:true});sheet.addEventListener('error',invoke,{once:true});if(sheet.sheet)invoke();
    }
    async function load(){
        const error=$('[data-load-error]');if(error){showLoadError(error.textContent);return;}
        try{await loadSettings();picker.sync();const response=await fetch(`index.php?action=get_delivery_challan&id=${encodeURIComponent(window.deliveryChallanId)}`,{credentials:'same-origin'});const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'Could not load this Delivery Challan.');challan=data.challan;render();}
        catch(error){showLoadError(error.message);}
    }
    $('[data-paper]').addEventListener('change',event=>{settings.paper=event.target.value;render();save();});
    $('[data-orientation]').addEventListener('change',event=>{settings.orientation=event.target.value;render();save();});
    const picker=DocumentPreviewControls.marginPicker($('[data-margin]'),()=>{const m=margins(settings.margin);return (m?m.box:[10,10,10,10]).join(',');},value=>{
        const box=margins(value)?.box;const [w,h]=pageDimensions();if(!box||box[0]+box[2]>=h||box[1]+box[3]>=w)return;
        settings.margin=value;render();save();
    });
    $('[data-down]').addEventListener('click',()=>{settings.scale=Math.max(80,settings.scale-5);render();save();});
    $('[data-up]').addEventListener('click',()=>{settings.scale=Math.min(150,settings.scale+5);render();save();});
    $('[data-letterhead]').addEventListener('change',event=>{
        settings.printLetterhead=event.target.checked;$('[data-letterhead-space]').disabled=settings.printLetterhead;render();save();
    });
    $('[data-letterhead-space]').addEventListener('change',event=>{
        const value=Number(event.target.value);
        settings.letterheadSpace=Number.isFinite(value)?Math.min(100,Math.max(0,value)):30;
        event.target.value=settings.letterheadSpace;render();save();
    });
    $('[data-page-numbers]').addEventListener('change',event=>{settings.pageNumbers=event.target.checked;render();save();});
    $('[data-print]').addEventListener('click',printPages);
    $('[data-export]').addEventListener('click',()=>{
        try{
            const pages=[...document.querySelectorAll('.dc-preview-page')];
            const model=window.DeliveryChallanPreviewExcel.build(pages,{...settings,margins:margins(settings.margin).box});
            window.PreviewXlsx.downloadGrid({...model,filename:'Delivery-Challan-'+Number(window.deliveryChallanId)+'.xlsx',sheetName:'Delivery Challan'});
        }catch(error){console.error('Delivery Challan export failed:',error);window.alert('Could not export the preview. '+error.message);}
    });
    $('[data-close]').addEventListener('click',()=>{location.href=`delivery-challan-view.php?id=${encodeURIComponent(window.deliveryChallanId)}`;});
    window.addEventListener('resize',fitPages);load();
})();
