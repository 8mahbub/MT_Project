const $=(selector,root=document)=>root.querySelector(selector);
async function request(url,options={}){const response=await fetch(url,options);const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'The request could not be completed.');return data;}
function displayDate(value){if(!value)return '-';const date=new Date(value.replace(' ','T'));return Number.isNaN(date.getTime())?value:date.toLocaleString('en-GB',{dateStyle:'medium',timeStyle:'short'});}
function detailList(entries){const list=document.createElement('dl');list.className='detail-list to-detail-list';entries.forEach(([label,value])=>{const term=document.createElement('dt');term.textContent=label;const detail=document.createElement('dd');detail.textContent=value||'-';list.append(term,detail);});return list;}
function orderMetaEntry(label,value,className=''){const item=document.createElement('div');item.className=`to-order-meta-entry ${className}`.trim();const key=document.createElement('span');key.textContent=label;const separator=document.createElement('i');separator.textContent=':';const detail=document.createElement('strong');detail.textContent=value||'-';item.append(key,separator,detail);return item;}
function cell(row,value){const td=document.createElement('td');td.textContent=value||'-';row.append(td);return td;}
function formatMoney(value){const amount=Number(value);return Number.isFinite(amount)?amount.toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2}):'0.00';}
function formatQuantity(value){return Number(value).toLocaleString('en-US',{maximumFractionDigits:2,useGrouping:false});}
function formatUnits(value){return Number(value).toLocaleString('en-US',{maximumFractionDigits:3});}
async function renderAssignmentSection(orderId,root){
    const section=document.createElement('section');section.className='to-view-assignments';const heading=document.createElement('div');heading.className='card-heading';heading.innerHTML='<div><h2>Department assignments</h2><p class="muted-copy">Employees assigned to this Task Order, grouped by department and item.</p></div>';section.append(heading);
    const wrap=document.createElement('div');wrap.className='table-wrap';
    try{
        const data=await request(`index.php?action=list_task_order_assignments&task_order_id=${encodeURIComponent(orderId)}`);
        const assignments=data.assignments.filter(item=>item.status!=='Completed');
        if(!assignments.length){const empty=document.createElement('p');empty.className='muted-copy';empty.textContent=data.assignments.length?'No active department assignments.':'No employees have been assigned to this Task Order yet.';section.append(empty);root.append(section);return;}
        const departments=[...new Set(assignments.map(item=>item.department_name))];const filters=document.createElement('div');filters.className='to-assignment-department-filters';filters.style.cssText='display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px';const table=document.createElement('table');table.className='to-view-table';const head=document.createElement('thead');const hr=document.createElement('tr');['DEPARTMENT','ITEM','EMPLOYEE','STATUS','DUE DATE','PROGRESS / HISTORY'].forEach(text=>{const th=document.createElement('th');th.textContent=text;hr.append(th);});head.append(hr);table.append(head);const body=document.createElement('tbody');table.append(body);wrap.append(table);
        let selectedDepartment=departments[0];const renderRows=()=>{body.replaceChildren();assignments.filter(item=>selectedDepartment==='*'||item.department_name===selectedDepartment).forEach(item=>{const row=document.createElement('tr');[item.department_name,`${item.serial_no?item.serial_no+'. ':''}${item.item_name||item.title}${item.size_text?' / '+item.size_text:''}`,item.employee_name,item.status,displayDate(item.due_at)].forEach(value=>{const td=document.createElement('td');td.textContent=value||'-';row.append(td);});const action=document.createElement('td');const button=document.createElement('button');button.type='button';button.className='button button-secondary';button.textContent='View / update';button.dataset.assignmentProgress=item.id;action.append(button);row.append(action);body.append(row);});};
        const addFilter=(label,department)=>{const button=document.createElement('button');button.type='button';button.className='button button-secondary';button.textContent=label;button.setAttribute('aria-pressed',String(selectedDepartment===department));button.addEventListener('click',()=>{selectedDepartment=department;filters.querySelectorAll('button').forEach(item=>{item.className='button button-secondary';item.setAttribute('aria-pressed','false');});button.className='button button-primary';button.setAttribute('aria-pressed','true');renderRows();});filters.append(button);};
        addFilter('All departments','*');departments.forEach(department=>addFilter(department,department));filters.querySelectorAll('button').forEach(button=>{button.className=button.getAttribute('aria-pressed')==='true'?'button button-primary':'button button-secondary';});section.append(filters);renderRows();section.append(wrap);
    }catch(error){const message=document.createElement('p');message.className='notice notice-error';message.textContent=error.message;section.append(message);}
    root.append(section);
}
let printCellChanges=[];
function restorePrintCells(){
    printCellChanges.forEach(({cell,rowSpan,hidden,display})=>{if(rowSpan===null)cell.removeAttribute('rowspan');else cell.setAttribute('rowspan',rowSpan);cell.hidden=hidden;cell.style.display=display;});
    printCellChanges=[];
}
function preparePrintCells(){
    restorePrintCells();
    const rows=[...document.querySelectorAll('.to-view-items .to-view-table tbody tr')];
    const read=(row,index)=>String(row.cells[index]?.textContent||'').replace(/\s+/g,' ').trim();
    [2,11].forEach(columnIndex=>{
        for(let start=0;start<rows.length;){
            const value=read(rows[start],columnIndex);
            let end=start+1;
            while(value!==''&&end<rows.length&&read(rows[end],columnIndex)===value)end++;
            if(end-start>1){
                const firstCell=rows[start].cells[columnIndex];
                printCellChanges.push({cell:firstCell,rowSpan:firstCell.getAttribute('rowspan'),hidden:firstCell.hidden,display:firstCell.style.display});
                firstCell.rowSpan=end-start;
                for(let rowIndex=start+1;rowIndex<end;rowIndex++){
                    const cell=rows[rowIndex].cells[columnIndex];
                    printCellChanges.push({cell,rowSpan:cell.getAttribute('rowspan'),hidden:cell.hidden,display:cell.style.display});
                    cell.style.display='none';
                }
            }
            start=end;
        }
    });
}
window.addEventListener('beforeprint',preparePrintCells);
window.addEventListener('afterprint',()=>{restorePrintCells();document.body.classList.remove('to-only-print');document.querySelector('#taskOrderPrintPageSettings')?.remove();});
let taskOrderPreview={mode:'only',paper:'a4',orientation:'portrait',margin:'10',textScale:100,showPageNumbers:true,columnWidths:{details:null,only:null},preferencesLoaded:false,preferencesLoading:null};
let taskOrderPreviewSaveQueue=Promise.resolve();
const previewPaperSizes={a4:[210,297],letter:[215.9,279.4],legal:[215.9,355.6]};
function parseTaskOrderMargins(value){
    const parts=String(value).split(',').map(part=>part.trim());
    if(parts.length<1||parts.length>4||parts.some(part=>part===''||!/^\d+(?:\.\d+)?$/.test(part)))return null;
    const numbers=parts.map(Number);if(numbers.some(number=>!Number.isFinite(number)||number<0||number>100))return null;
    const [top,second=top,third=top,fourth=second]=numbers;
    const values=parts.length===1?[top,top,top,top]:parts.length===2?[top,second,top,second]:parts.length===3?[top,second,third,second]:[top,second,third,fourth];
    return{values,css:values.map(value=>`${value}mm`).join(' ')};
}
function collapsePreviewCells(container){
    const rows=[...container.querySelectorAll('.to-view-items tbody tr')];
    [2,11].forEach(index=>{for(let start=0;start<rows.length;){const value=String(rows[start].cells[index]?.textContent||'').replace(/\s+/g,' ').trim();let end=start+1;while(value&&end<rows.length&&String(rows[end].cells[index]?.textContent||'').replace(/\s+/g,' ').trim()===value)end++;if(end-start>1){rows[start].cells[index].rowSpan=end-start;for(let i=start+1;i<end;i++)rows[i].cells[index].style.display='none';}start=end;}});
}
function previewVisibleColumns(mode){return mode==='only'?[0,1,2,3,4,7,8,11]:[0,1,2,3,4,7,8,9,10,11];}
function taskOrderPreviewPreferenceScope(){return`task_order:${Number(window.taskOrderViewId)}`;}
function taskOrderPreviewPreferenceKey(mode){return`print_preview.columns.v1.${mode}`;}
async function loadTaskOrderPreviewPreferences(){
    if(taskOrderPreview.preferencesLoaded)return;if(taskOrderPreview.preferencesLoading)return taskOrderPreview.preferencesLoading;
    taskOrderPreview.preferencesLoading=(async()=>{const status=document.querySelector('[data-column-save-status]');let failed=false;if(status)status.textContent='Loading saved column sizes…';
        await Promise.all(['only','details'].map(async mode=>{try{const value=await window.MTUiPreferences.get(taskOrderPreviewPreferenceScope(),taskOrderPreviewPreferenceKey(mode));const expected=previewVisibleColumns(mode).length;if(Array.isArray(value)&&value.length===expected&&value.every(width=>Number.isFinite(Number(width))&&Number(width)>0)){const numbers=value.map(Number);const total=numbers.reduce((sum,width)=>sum+width,0);taskOrderPreview.columnWidths[mode]=numbers.map(width=>width*100/total);}}catch(error){failed=true;console.warn('Could not load saved Task Order preview columns:',error.message);}}));
        taskOrderPreview.preferencesLoaded=true;if(status)status.textContent=failed?'Could not load saved sizes; using default widths.':'Column sizes save to your account for this TO and tab.';
    })();return taskOrderPreview.preferencesLoading;
}
function saveTaskOrderPreviewColumns(mode,widths){
    const snapshot=[...widths];taskOrderPreviewSaveQueue=taskOrderPreviewSaveQueue.catch(()=>{}).then(()=>window.MTUiPreferences.save(taskOrderPreviewPreferenceScope(),taskOrderPreviewPreferenceKey(mode),snapshot));return taskOrderPreviewSaveQueue;
}
function applyPreviewColumnWidths(table,mode,widths){
    const visible=previewVisibleColumns(mode);const header=table.tHead?.rows[0];if(!header)return;
    table.style.setProperty('width','100%','important');table.style.setProperty('table-layout','fixed','important');
    visible.forEach((index,position)=>{const cell=header.cells[index];if(cell)cell.style.setProperty('width',`${widths[position]}%`,'important');});
}
function attachPreviewColumnResizers(table,mode,stage){
    const visible=previewVisibleColumns(mode);const header=table.tHead?.rows[0];if(!header)return;
    if(taskOrderPreview.columnWidths[mode])applyPreviewColumnWidths(table,mode,taskOrderPreview.columnWidths[mode]);
    const cells=visible.map(index=>header.cells[index]).filter(Boolean);
    cells.slice(0,-1).forEach((cell,position)=>{
        if(cell.querySelector('.to-preview-column-resize-handle'))return;
        const handle=document.createElement('span');handle.className='to-preview-column-resize-handle';handle.title='Drag to resize columns';handle.setAttribute('aria-label','Drag to resize this column');cell.append(handle);
        handle.addEventListener('pointerdown',event=>{event.preventDefault();event.stopPropagation();const tableWidth=table.getBoundingClientRect().width;if(!tableWidth)return;let widths;if(Array.isArray(taskOrderPreview.columnWidths[mode])){widths=[...taskOrderPreview.columnWidths[mode]];}else{const measured=visible.map(index=>header.cells[index].getBoundingClientRect().width);const total=measured.reduce((sum,value)=>sum+value,0)||tableWidth;widths=measured.map(value=>value*100/total);taskOrderPreview.columnWidths[mode]=widths;}const startX=event.clientX;const startLeft=widths[position];const startRight=widths[position+1];const pairWidth=startLeft+startRight;handle.setPointerCapture?.(event.pointerId);
            const move=moveEvent=>{const min=2.5;const delta=(moveEvent.clientX-startX)/tableWidth*100;widths[position]=Math.max(min,Math.min(pairWidth-min,startLeft+delta));widths[position+1]=pairWidth-widths[position];taskOrderPreview.columnWidths[mode]=[...widths];stage.querySelectorAll('.to-view-items .to-view-table').forEach(target=>applyPreviewColumnWidths(target,mode,widths));};
            const finish=endEvent=>{handle.removeEventListener('pointermove',move);handle.removeEventListener('pointerup',finish);handle.removeEventListener('pointercancel',finish);taskOrderPreview.columnWidths[mode]=[...widths];if(endEvent.type==='pointerup'||endEvent.type==='pointercancel'){const status=document.querySelector('[data-column-save-status]');if(status)status.textContent='Saving column sizes…';saveTaskOrderPreviewColumns(mode,widths).then(()=>{if(status)status.textContent='Column sizes saved to your account.';}).catch(error=>{console.error('Could not save Task Order preview columns:',error);if(status)status.textContent='Could not save column sizes. Check your connection and try again.';});}};
            handle.addEventListener('pointermove',move);handle.addEventListener('pointerup',finish);handle.addEventListener('pointercancel',finish);
        });
    });
}
function setupTaskOrderMarginPicker(dialog){
    const input=dialog.querySelector('[data-margin]');
    const label=input.parentElement;
    dialog.querySelector('[data-margin-error]')?.remove();
    const picker=document.createElement('div');picker.className='to-margin-picker';
    const title=document.createElement('span');title.className='to-margin-caption';title.textContent='Margins (mm)';
    const trigger=document.createElement('button');trigger.type='button';trigger.className='to-margin-trigger';trigger.setAttribute('aria-expanded','false');trigger.setAttribute('aria-controls','toMarginPanel');
    const panel=document.createElement('div');panel.id='toMarginPanel';panel.className='to-margin-panel';panel.hidden=true;
    const names=['Top','Left','Right','Bottom'];
    const controls=names.map(name=>{const field=document.createElement('label');field.textContent=name;const number=document.createElement('input');number.type='number';number.min='0';number.max='100';number.step='0.5';number.setAttribute('aria-label',name+' margin in mm');field.append(number);panel.append(field);return number;});
    input.type='hidden';label.replaceWith(picker);picker.append(title,trigger,input,panel);
    const summary=values=>values.join(' / ')+' mm';
    const sync=()=>{const values=parseTaskOrderMargins(input.value)?.values||[10,10,10,10];controls.forEach((field,i)=>field.value=values[[0,3,1,2][i]]);trigger.textContent=summary(values);};
    const close=()=>{panel.hidden=true;trigger.setAttribute('aria-expanded','false');};
    trigger.addEventListener('click',()=>{if(!panel.hidden){close();return;}sync();panel.hidden=false;trigger.setAttribute('aria-expanded','true');controls[0].focus();controls[0].select();});
    controls.forEach(field=>field.addEventListener('input',()=>{
        const values=controls.map(control=>control.value);
        const cssValues=[values[0],values[2],values[3],values[1]];
        const parsed=parseTaskOrderMargins(cssValues.join(','));
        if(!parsed){field.setAttribute('aria-invalid','true');return;}
        const box=parsed.values;const sizes=previewPaperSizes[taskOrderPreview.paper];const height=taskOrderPreview.orientation==='landscape'?sizes[0]:sizes[1];const width=taskOrderPreview.orientation==='landscape'?sizes[1]:sizes[0];
        if(box[0]+box[2]>=height||box[1]+box[3]>=width){field.setAttribute('aria-invalid','true');return;}
        controls.forEach(control=>control.removeAttribute('aria-invalid'));
        input.value=cssValues.join(',');taskOrderPreview.margin=input.value;trigger.textContent=summary(box);renderTaskOrderPreview(dialog);
    }));
    document.addEventListener('pointerdown',event=>{if(!picker.contains(event.target))close();});
    picker.addEventListener('keydown',event=>{if(event.key==='Escape'){event.stopPropagation();close();trigger.focus();}});
    sync();
}
async function openTaskOrderPreview(){
    if(!document.body.classList.contains('task-order-preview-source')){const previewUrl=new URL('task-order-print-preview.php',window.location.href);previewUrl.searchParams.set('task_order_id',window.taskOrderViewId);const previewWindow=window.open(previewUrl.href,'_blank');if(!previewWindow)window.location.href=previewUrl.href;return;}
    let dialog=document.querySelector('.to-print-preview-overlay');
    if(!dialog){
        dialog=document.createElement('div');dialog.className='to-print-preview-overlay';dialog.setAttribute('role','dialog');dialog.setAttribute('aria-modal','true');dialog.innerHTML='<div class="to-print-preview-window"><header class="to-print-preview-toolbar"><div><h2>Task Order Print Preview</h2><div class="to-print-preview-tabs"><button type="button" data-mode="only">Only TO Print</button><button type="button" data-mode="details">Details TO Print</button></div><small class="to-preview-column-save-status" data-column-save-status>Loading saved column sizes…</small></div><div class="to-print-preview-settings"><label>Paper size<select data-paper><option value="a4">A4</option><option value="letter">Letter</option><option value="legal">Legal</option></select></label><label>Orientation<select data-orientation><option value="portrait">Portrait</option><option value="landscape">Landscape</option></select></label><label>Margins (mm)<input data-margin type="text" inputmode="decimal" value="10" placeholder="10 or 10,20,5,8" aria-describedby="toMarginHelp"></label><div class="to-preview-text-scale"><span>Text size</span><button type="button" data-scale-down aria-label="Decrease text size">-</button><strong data-scale-value>100%</strong><button type="button" data-scale-up aria-label="Increase text size">+</button></div><label class="to-preview-page-number-toggle"><input data-page-numbers type="checkbox" checked> Page numbers</label><button type="button" class="button button-secondary" data-export>Export Excel</button><button type="button" class="button button-primary" data-print>Print</button><button type="button" class="button button-secondary" data-close>Close</button><small id="toMarginHelp" data-margin-error>Use 1-4 comma-separated values: top, right, bottom, left.</small></div></header><div class="to-print-preview-stage"><div class="to-print-preview-pages"></div></div></div>';
        document.body.append(dialog);
        const closePreview=()=>{if(document.body.classList.contains('task-order-preview-source')){if(window.parent!==window)window.parent.postMessage({type:'close-task-order-print-preview'},window.location.origin);else if(window.opener)window.close();else window.history.back();}else dialog.hidden=true;};
        dialog.querySelector('[data-close]').addEventListener('click',closePreview);
        dialog.addEventListener('click',event=>{if(event.target===dialog)closePreview();});
        dialog.querySelectorAll('[data-mode]').forEach(button=>button.addEventListener('click',()=>{taskOrderPreview.mode=button.dataset.mode;renderTaskOrderPreview(dialog);}));
        dialog.querySelector('[data-paper]').addEventListener('change',event=>{taskOrderPreview.paper=event.target.value;renderTaskOrderPreview(dialog);});
        dialog.querySelector('[data-orientation]').addEventListener('change',event=>{taskOrderPreview.orientation=event.target.value;renderTaskOrderPreview(dialog);});
        setupTaskOrderMarginPicker(dialog);
        dialog.querySelector('[data-scale-down]').addEventListener('click',()=>{taskOrderPreview.textScale=Math.max(80,taskOrderPreview.textScale-5);renderTaskOrderPreview(dialog);});
        dialog.querySelector('[data-scale-up]').addEventListener('click',()=>{taskOrderPreview.textScale=Math.min(150,taskOrderPreview.textScale+5);renderTaskOrderPreview(dialog);});
        dialog.querySelector('[data-page-numbers]').addEventListener('change',event=>{taskOrderPreview.showPageNumbers=event.target.checked;renderTaskOrderPreview(dialog);});
        dialog.querySelector('[data-print]').addEventListener('click',()=>printTaskOrderPreview());
        dialog.querySelector('[data-export]').addEventListener('click',()=>{
            try{
                const pages=[...dialog.querySelectorAll('.to-print-preview-page')];
                const model=window.TaskOrderPreviewExcel.build(pages,{
                    paper:taskOrderPreview.paper,orientation:taskOrderPreview.orientation,
                    margins:parseTaskOrderMargins(taskOrderPreview.margin).values,
                    pageNumbers:taskOrderPreview.showPageNumbers,widths:taskOrderPreview.columnWidths[taskOrderPreview.mode]
                });
                window.PreviewXlsx.downloadGrid({...model,filename:'Task-Order-'+Number(window.taskOrderViewId)+'-'+taskOrderPreview.mode+'.xlsx',sheetName:'Task Order'});
            }catch(error){console.error('Task Order export failed:',error);window.alert('Could not export the preview. '+error.message);}
        });
        window.addEventListener('resize',()=>{if(!dialog.hidden)fitPreviewSheets(dialog);});
    }
    dialog.hidden=false;
    dialog.querySelector('[data-paper]').value=taskOrderPreview.paper;dialog.querySelector('[data-orientation]').value=taskOrderPreview.orientation;dialog.querySelector('[data-margin]').value=taskOrderPreview.margin;dialog.querySelector('[data-page-numbers]').checked=taskOrderPreview.showPageNumbers;
    await loadTaskOrderPreviewPreferences();renderTaskOrderPreview(dialog);
}
function renderTaskOrderPreview(dialog){
    const margins=parseTaskOrderMargins(taskOrderPreview.margin);if(!margins)return;const stage=dialog.querySelector('.to-print-preview-pages');stage.replaceChildren();
    dialog.querySelectorAll('[data-mode]').forEach(button=>{const active=button.dataset.mode===taskOrderPreview.mode;button.classList.toggle('active',active);button.setAttribute('aria-pressed',String(active));});
    dialog.querySelector('[data-scale-value]').textContent=`${taskOrderPreview.textScale}%`;dialog.querySelector('[data-scale-down]').disabled=taskOrderPreview.textScale<=80;dialog.querySelector('[data-scale-up]').disabled=taskOrderPreview.textScale>=150;
    const size=previewPaperSizes[taskOrderPreview.paper]||previewPaperSizes.a4;const paperWidth=taskOrderPreview.orientation==='portrait'?size[0]:size[1];const paperHeight=taskOrderPreview.orientation==='portrait'?size[1]:size[0];
    stage.style.setProperty('--preview-paper-width',`${paperWidth}mm`);stage.style.setProperty('--preview-paper-height',`${paperHeight}mm`);
    const source=document.querySelector('#taskOrderViewContent .to-view-document');if(!source)return;
    const letterhead=document.querySelector('.to-company-letterhead')?.cloneNode(true);
    const doc=source.cloneNode(true);doc.classList.add('to-preview-document');if(taskOrderPreview.mode==='only')doc.classList.add('to-preview-only-mode');doc.querySelectorAll('.to-view-actions,.screen-only').forEach(node=>node.remove());
    if(taskOrderPreview.mode==='only')doc.querySelectorAll('.to-view-assignments,.to-references-section').forEach(node=>node.remove());
    collapsePreviewCells(doc);
    doc.querySelectorAll('.to-view-items thead th:nth-child(6),.to-view-items tbody td:nth-child(6),.to-view-items thead th:nth-child(7),.to-view-items tbody td:nth-child(7)').forEach(cell=>cell.style.display='none');
    if(taskOrderPreview.mode==='only'){
        doc.querySelectorAll('.to-view-items thead th:nth-child(10),.to-view-items tbody td:nth-child(10),.to-view-items thead th:nth-child(11),.to-view-items tbody td:nth-child(11)').forEach(cell=>cell.style.display='none');
    }
    // Rebuild the footer from logical columns so hidden columns cannot shift totals.
    const sourceFooter=doc.querySelector('.to-view-items .to-view-table tfoot');
    if(sourceFooter){
        for(const row of sourceFooter.rows){
            const byColumn=new Map();let column=0;
            for(const cell of row.cells){for(let n=0;n<cell.colSpan;n++)byColumn.set(column+n,cell);column+=cell.colSpan;}
            const label=byColumn.get(0)?.cloneNode(true);if(!label)continue;
            label.colSpan=4;const cells=[label];
            for(const index of previewVisibleColumns(taskOrderPreview.mode).filter(index=>index>=4)){
                const cell=byColumn.get(index)?.cloneNode(true)||document.createElement('td');
                cell.colSpan=1;cell.style.display='';cell.style.textAlign=index===10?'right':'center';
                if(index===10)cell.style.whiteSpace='nowrap';
                cells.push(cell);
            }
            row.replaceChildren(...cells);
        }
    }
    const pages=[];let current=createPreviewPage();pages.push(current);
function createPreviewPage(){const page=document.createElement('article');page.className='to-print-preview-page';page.style.width=`${paperWidth}mm`;page.style.height=`${paperHeight}mm`;page.style.padding=margins.css;const content=document.createElement('div');content.className='to-print-preview-page-content';content.style.setProperty('--to-print-text-scale',taskOrderPreview.textScale/100);content.style.height=`${paperHeight-margins.values[0]-margins.values[2]}mm`;page.append(content);stage.append(page);return{page,content};}
    function exceeds(page){return page.content.scrollHeight>page.content.clientHeight+2;}
    function addBlock(node){current.content.append(node);if(exceeds(current)){current.content.removeChild(node);if(current.content.childElementCount===0){node.classList.add('to-preview-clipped');current.content.append(node);return;}current=createPreviewPage();pages.push(current);current.content.append(node);if(exceeds(current))node.classList.add('to-preview-clipped');}}
    if(letterhead)addBlock(letterhead);
    const header=doc.querySelector('.to-view-header');if(header)addBlock(header.cloneNode(true));
    const items=doc.querySelector('.to-view-items');
    if(items){
        const originalTable=items.querySelector('.to-view-table');const bodyRows=[...(originalTable?.tBodies[0]?.rows||[])];const headerRows=[...(originalTable?.tHead?.rows||[])];const footerRows=[...(originalTable?.tFoot?.rows||[])];
        const makeItemsPart=()=>{const section=items.cloneNode(false);section.classList.add('to-preview-items-part');if(taskOrderPreview.mode==='only')section.classList.add('to-preview-only-mode');const wrap=document.createElement('div');wrap.className='to-items-wrap';const table=originalTable.cloneNode(false);table.style.minWidth='0';if(headerRows.length){const thead=document.createElement('thead');headerRows.forEach(row=>thead.append(row.cloneNode(true)));table.append(thead);}const tbody=document.createElement('tbody');table.append(tbody);wrap.append(table);section.append(wrap);current.content.append(section);attachPreviewColumnResizers(table,taskOrderPreview.mode,stage);return{section,table,tbody};};
        let part=makeItemsPart();
        for(const row of bodyRows){const copy=row.cloneNode(true);part.tbody.append(copy);if(exceeds(current)&&part.tbody.rows.length>1){part.tbody.removeChild(copy);current=createPreviewPage();pages.push(current);part=makeItemsPart();part.tbody.append(copy);}else if(exceeds(current)&&part.section.previousElementSibling){current.content.removeChild(part.section);current=createPreviewPage();pages.push(current);part=makeItemsPart();part.tbody.append(copy);}if(exceeds(current))copy.classList.add('to-preview-clipped');}
        for(const foot of footerRows){const footSection=part.section;const footTable=part.table;let tfoot=footTable.tFoot;if(!tfoot){tfoot=document.createElement('tfoot');footTable.append(tfoot);}const copy=foot.cloneNode(true);tfoot.append(copy);if(exceeds(current)&&part.tbody.rows.length>0){tfoot.removeChild(copy);current=createPreviewPage();pages.push(current);part=makeItemsPart();tfoot=part.table.tFoot||document.createElement('tfoot');if(!part.table.tFoot)part.table.append(tfoot);tfoot.append(copy);}}
        const req=items.querySelector('.to-requisition-summary');if(req){for(const group of [...req.children]){const summary=document.createElement('section');summary.className='to-requisition-summary';summary.append(group.cloneNode(true));addBlock(summary);}}
    }
    const assignments=doc.querySelector('.to-view-assignments');
    if(assignments){
        const originalTable=assignments.querySelector('table');const rows=[...(originalTable?.tBodies[0]?.rows||[])];const heads=[...(originalTable?.tHead?.rows||[])];
        const makeAssignmentPart=(repeatIntro)=>{const section=assignments.cloneNode(false);const intro=[...assignments.children].filter(child=>!child.contains(originalTable));intro.forEach((child,index)=>{if(repeatIntro||index===0)section.append(child.cloneNode(true));});const wrap=document.createElement('div');wrap.className='table-wrap';const table=originalTable.cloneNode(false);table.style.minWidth='0';if(heads.length){const thead=document.createElement('thead');heads.forEach(row=>thead.append(row.cloneNode(true)));table.append(thead);}const tbody=document.createElement('tbody');table.append(tbody);wrap.append(table);section.append(wrap);current.content.append(section);return{section,tbody};};
        if(originalTable&&rows.length){let part=makeAssignmentPart(true);for(const row of rows){const copy=row.cloneNode(true);part.tbody.append(copy);if(exceeds(current)&&part.tbody.rows.length>1){part.tbody.removeChild(copy);current=createPreviewPage();pages.push(current);part=makeAssignmentPart(false);part.tbody.append(copy);}else if(exceeds(current)&&part.section.previousElementSibling){current.content.removeChild(part.section);current=createPreviewPage();pages.push(current);part=makeAssignmentPart(false);part.tbody.append(copy);}if(exceeds(current))copy.classList.add('to-preview-clipped');}}
        else addBlock(assignments.cloneNode(true));
    }
    const references=doc.querySelector('.to-references-section');if(references){for(const child of [...references.children])addBlock(child.cloneNode(true));}
    const signatures=doc.querySelector('.to-requisition-signatures');if(signatures)addBlock(signatures.cloneNode(true));
    taskOrderPreview.pageCount=pages.length;if(taskOrderPreview.showPageNumbers)stage.querySelectorAll('.to-print-preview-page').forEach((page,index)=>{const label=document.createElement('span');label.className='to-print-preview-page-number';label.textContent=`Page ${index+1} of ${pages.length}`;page.append(label);});
    fitPreviewSheets(dialog);
}
function fitPreviewSheets(dialog){
    const stage=dialog.querySelector('.to-print-preview-stage');if(!stage)return;const maxWidth=Math.max(240,stage.clientWidth-32);const pages=stage.querySelectorAll('.to-print-preview-page');pages.forEach(page=>{const baseWidth=page.offsetWidth;const scale=Math.min(1,maxWidth/baseWidth);page.style.transform=`scale(${scale})`;page.style.transformOrigin='top center';page.style.marginBottom=`${(scale-1)*page.offsetHeight}px`;});
}
function printTaskOrderPreview(){
    const pages=document.querySelector('.to-print-preview-pages');if(!pages)return;
    document.querySelector('#taskOrderSnapshotPrintFrame')?.remove();
    const frame=document.createElement('iframe');frame.id='taskOrderSnapshotPrintFrame';frame.title='Task Order print output';frame.style.cssText='position:fixed;inset:0;width:100%;height:100%;border:0;opacity:0;pointer-events:none;z-index:-1';document.body.append(frame);
    const printDocument=frame.contentDocument;const stylesheet=new URL('assets/css/app.css?v=20261214-to-column-resize-1',window.location.href).href;const base=window.location.href;const size=previewPaperSizes[taskOrderPreview.paper]||previewPaperSizes.a4;const paperWidth=taskOrderPreview.orientation==='portrait'?size[0]:size[1];const paperHeight=taskOrderPreview.orientation==='portrait'?size[1]:size[0];
    printDocument.open();printDocument.write(`<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><base href="${base}"></head><body class="to-print-preview-snapshot"></body></html>`);printDocument.close();
    const link=printDocument.createElement('link');link.rel='stylesheet';link.href=stylesheet;let didPrint=false;
    const runPrint=()=>{if(didPrint)return;didPrint=true;const printWindow=frame.contentWindow;if(!printWindow)return;printWindow.addEventListener('afterprint',()=>setTimeout(()=>frame.remove(),150),{once:true});printWindow.focus();printWindow.print();};
    link.addEventListener('load',runPrint,{once:true});link.addEventListener('error',runPrint,{once:true});printDocument.head.append(link);
    const style=printDocument.createElement('style');style.textContent=`@page{size:${paperWidth}mm ${paperHeight}mm;margin:0}@media print{html,body{width:auto!important;height:auto!important;min-height:0!important;margin:0!important;padding:0!important;overflow:visible!important;background:#fff!important}.to-print-preview-pages{display:block!important;gap:0!important;padding:0!important;overflow:visible!important}.to-print-preview-page{display:block!important;transform:none!important;transform-origin:top left!important;margin:0!important;box-shadow:none!important;break-after:page!important;page-break-after:always!important}.to-print-preview-page:last-child{break-after:auto!important;page-break-after:auto!important}}`;printDocument.head.append(style);
    const printPages=pages.cloneNode(true);printPages.querySelectorAll('.to-preview-column-resize-handle').forEach(handle=>handle.remove());printDocument.body.append(printPages);
}
async function loadOrder(){
    try{
        const {task_order:order}=await request(`index.php?action=get_task_order&id=${encodeURIComponent(window.taskOrderViewId)}`);const root=$('#taskOrderViewContent');root.replaceChildren();const documentSection=document.createElement('section');documentSection.className='form-card to-view-document';root.append(documentSection);
        const heading=document.createElement('section');heading.className='to-view-header';const actions=document.createElement('div');actions.className='to-view-toolbar-actions';const label=document.createElement('div');label.className='to-view-title';const title=document.createElement('h2');title.textContent=`Task Order - ${order.to_number||'TO-'+order.id}`;label.append(title);const buttonGroup=document.createElement('div');buttonGroup.className='to-view-actions';
        const printControls=document.createElement('div');printControls.className='to-print-controls screen-only';const print=document.createElement('button');print.className='button button-secondary';print.type='button';print.textContent='Print';printControls.append(print);print.addEventListener('click',openTaskOrderPreview);const delivery=document.createElement('a');delivery.className='button button-secondary button-link screen-only';delivery.href=`delivery-challan-form.php?task_order_id=${encodeURIComponent(order.id)}`;delivery.textContent='Create Delivery Challan';buttonGroup.append(printControls,delivery);
        if(typeof window.canApp!=='function'||window.canApp('requisitions','add')){const requisition=document.createElement('a');requisition.className='button button-secondary button-link screen-only';requisition.href=`requisition-form.php?task_order_id=${encodeURIComponent(order.id)}`;requisition.textContent='Create Requisition';buttonGroup.append(requisition);}if(Number(order.requisition_count)>0){const viewRequisitions=document.createElement('a');viewRequisitions.className='button button-secondary button-link screen-only';viewRequisitions.href=`task-order-requisition-view.php?task_order_id=${encodeURIComponent(order.id)}`;viewRequisitions.textContent=`View Requisitions (${order.requisition_count})`;buttonGroup.append(viewRequisitions);}
        const hasPending=(order.items||[]).some(item=>Number(item.pending_quantity)>0);if(hasPending&&(typeof window.canApp!=='function'||window.canApp('bills','add'))){const bill=document.createElement('a');bill.className='button button-secondary button-link screen-only';bill.href=`bill-form.php?task_order_id=${encodeURIComponent(order.id)}`;bill.textContent='Create Bill';buttonGroup.append(bill);}const edit=document.createElement('a');edit.className='button button-primary button-link';edit.href=`task-order-form.php?id=${encodeURIComponent(order.id)}`;edit.textContent='Edit Task Order';if(Number(order.can_edit_record))buttonGroup.append(edit);actions.append(buttonGroup,label);heading.append(actions);
        const meta=document.createElement('div');meta.className='to-order-header-meta';
        meta.append(orderMetaEntry('TO Name',order.project_name,'to-order-name-entry'));
        const details=document.createElement('div');details.className='to-order-details-two-col';
        const clientDetails=document.createElement('div');clientDetails.className='to-order-meta-column';clientDetails.append(orderMetaEntry('Client Name',[order.customer_name,order.company_name].filter(Boolean).join(' - ')),orderMetaEntry('Client Address',order.client_address));
        const deliveryDetails=document.createElement('div');deliveryDetails.className='to-order-meta-column';deliveryDetails.append(orderMetaEntry('Created Date',displayDate(order.created_at)),orderMetaEntry('Delivery Date',displayDate(order.delivery_at)),orderMetaEntry('Delivery Location',order.delivery_location));
        details.append(clientDetails,deliveryDetails);meta.append(details);
        const bottomDetails=document.createElement('div');bottomDetails.className='to-order-meta-bottom';bottomDetails.append(orderMetaEntry('Departments',(order.departments||[]).join(', ')),orderMetaEntry('Task Order Type',order.order_type));meta.append(bottomDetails);heading.append(meta);documentSection.append(heading);
        const section=document.createElement('section');section.className='to-view-items';const wrap=document.createElement('div');wrap.className='to-items-wrap';const table=document.createElement('table');table.className='to-view-table';const thead=document.createElement('thead');const header=document.createElement('tr');['Serial','Item','Description','Size','Quantity','Billed qty','Pending qty','Unit','Total units','Unit rate','Amount','Note'].forEach(text=>{const th=document.createElement('th');th.textContent=text;header.append(th);});thead.append(header);table.append(thead);const tbody=document.createElement('tbody');let quantityTotal=0,unitsTotal=0,amountTotal=0;
        order.items.forEach(item=>{const row=document.createElement('tr');cell(row,item.serial_no);cell(row,item.item_name);cell(row,item.item_description);cell(row,item.size_text);cell(row,formatQuantity(item.quantity));cell(row,formatQuantity(item.billed_quantity));cell(row,formatQuantity(item.pending_quantity));cell(row,item.unit);cell(row,formatUnits(item.total_units));cell(row,formatMoney(item.unit_rate));cell(row,formatMoney(item.line_total));cell(row,item.item_note);quantityTotal+=Number(item.quantity);unitsTotal+=Number(item.total_units);amountTotal+=Number(item.line_total)||0;tbody.append(row);});table.append(tbody);const tfoot=document.createElement('tfoot');const totalRow=document.createElement('tr');const totalLabel=document.createElement('th');totalLabel.colSpan=4;totalLabel.textContent='Total';totalLabel.style.textAlign='right';totalRow.append(totalLabel);const quantityCell=document.createElement('td');quantityCell.textContent=formatQuantity(quantityTotal);totalRow.append(quantityCell);for(let i=0;i<3;i++){totalRow.append(document.createElement('td'));}const unitsCell=document.createElement('td');unitsCell.textContent=formatUnits(unitsTotal);totalRow.append(unitsCell);totalRow.append(document.createElement('td'));const amountCell=document.createElement('td');amountCell.textContent=formatMoney(amountTotal);amountCell.style.textAlign='right';amountCell.style.whiteSpace='nowrap';totalRow.append(amountCell,document.createElement('td'));tfoot.append(totalRow);table.append(tfoot);wrap.append(table);section.append(wrap);documentSection.append(section);
        const requisitionLines=order.requisition_lines||[];
        if(requisitionLines.length){
            const requisitionSection=document.createElement('section');requisitionSection.className='to-requisition-summary';
            const requisitionGroups=new Map();requisitionLines.forEach(line=>{const key=String(line.requisition_id);if(!requisitionGroups.has(key))requisitionGroups.set(key,{id:line.requisition_id,number:line.requisition_number||`REQ-${line.requisition_id}`,lines:[]});requisitionGroups.get(key).lines.push(line);});
            requisitionGroups.forEach(group=>{const groupElement=document.createElement('div');groupElement.className='to-requisition-group';const number=document.createElement('a');number.className='to-requisition-number';number.href=`requisition-view.php?id=${encodeURIComponent(group.id)}`;number.textContent=requisitionGroups.size===1?'Primary Requisition':group.number;number.setAttribute('aria-label',`Open ${group.number}`);groupElement.append(number);const items=document.createElement('div');items.className='to-requisition-lines';group.lines.forEach(line=>{const itemName=document.createElement('span');itemName.className='to-requisition-item-name';itemName.textContent=line.item_name||'-';const separator=document.createElement('span');separator.className='to-requisition-separator';separator.textContent='-';const amount=document.createElement('span');amount.className='to-requisition-item-amount';amount.textContent=formatMoney(line.line_total);items.append(itemName,separator,amount);});groupElement.append(items);requisitionSection.append(groupElement);});
            section.append(requisitionSection);
        }
        await renderAssignmentSection(order.id,documentSection);
        const referenceSection=document.createElement('section');referenceSection.className='to-references-section';const referenceHeading=document.createElement('div');referenceHeading.className='card-heading';referenceHeading.innerHTML='<div><h2>Bill / Challan / Costing references</h2><p class="muted-copy">Documents linked to this Task Order.</p></div>';referenceSection.append(referenceHeading);
        const addReferenceGroup=(label,records,urlFor,numberFor)=>{if(!records.length)return;const group=document.createElement('div');group.className='to-reference-document-group';const title=document.createElement('strong');title.className='to-reference-document-title';title.textContent=label;const links=document.createElement('div');links.className='to-reference-document-links';records.forEach(record=>{const link=document.createElement('a');link.href=urlFor(record);link.textContent=numberFor(record);links.append(link);});group.append(title,links);referenceSection.append(group);};
        const bills=order.bills||[];const challans=order.delivery_challans||[];const requisitions=order.requisition_references||[];
        if(typeof window.canApp!=='function'||window.canApp('bills','view'))addReferenceGroup('Bills',bills,record=>`bill-view.php?id=${encodeURIComponent(record.id)}`,record=>record.bill_number);
        addReferenceGroup('Delivery Challans',challans,record=>`delivery-challan-view.php?id=${encodeURIComponent(record.id)}`,record=>record.challan_number);
        if(requisitions.length&&(typeof window.canApp!=='function'||window.canApp('requisitions','view'))){const group=document.createElement('div');group.className='to-reference-document-group';const title=document.createElement('strong');title.className='to-reference-document-title';title.textContent='Costing / Requisitions';const links=document.createElement('div');links.className='to-reference-document-links';const link=document.createElement('a');link.href='task-order-requisition-view.php?task_order_id='+encodeURIComponent(order.id);link.textContent='View all Requisitions ('+requisitions.length+')';links.append(link);group.append(title,links);referenceSection.append(group);}
        if(!referenceSection.querySelector('.to-reference-document-group')){const empty=document.createElement('p');empty.className='muted-copy';empty.textContent='No Bill, Delivery Challan, or costing references yet.';referenceSection.append(empty);}documentSection.append(referenceSection);
        const signatures=document.createElement('div');signatures.className='to-requisition-signatures';[['Order By','to-requisition-ordered'],['Approve By','to-requisition-approved']].forEach(([label,className])=>{const signature=document.createElement('div');signature.className=`to-requisition-signature ${className}`;const line=document.createElement('i');const title=document.createElement('span');title.textContent=label;signature.append(line,title);signatures.append(signature);});documentSection.append(signatures);
        if(document.body.classList.contains('task-order-preview-source'))openTaskOrderPreview();
    }catch(error){const banner=$('#taskOrderViewMessage');banner.textContent=error.message;banner.hidden=false;}
}
loadOrder();
window.addEventListener('assignment-progress-saved',loadOrder);
