(function(){
'use strict';
function marginPicker(input, initial, changed){
    const label=input.parentElement;
    const picker=document.createElement('div');picker.className='doc-margin-picker';
    const caption=document.createElement('span');caption.textContent='Margins (mm)';
    const trigger=document.createElement('button');trigger.type='button';trigger.setAttribute('aria-expanded','false');
    const panel=document.createElement('div');panel.className='doc-margin-panel';panel.hidden=true;
    const fields=['Top','Left','Right','Bottom'].map(name=>{
        const label=document.createElement('label');label.textContent=name;
        const field=document.createElement('input');field.type='number';field.min='0';field.max='100';field.step='0.5';field.setAttribute('aria-label',name+' margin in mm');label.append(field);panel.append(label);return field;
    });
    input.type='hidden';label.replaceWith(picker);picker.append(caption,trigger,input,panel);
    const parse=value=>{const a=String(value).split(',').map(Number);if(a.length!==4||a.some(n=>!Number.isFinite(n)||n<0||n>100))return [10,10,10,10];return a;};
    const sync=()=>{input.value=initial();const a=parse(input.value);[a[0],a[3],a[1],a[2]].forEach((v,i)=>fields[i].value=v);trigger.textContent=a.join(' / ')+' mm';};
    const close=()=>{panel.hidden=true;trigger.setAttribute('aria-expanded','false');};
    trigger.addEventListener('click',()=>{if(!panel.hidden){close();return;}sync();panel.hidden=false;trigger.setAttribute('aria-expanded','true');fields[0].focus();fields[0].select();});
    fields.forEach(field=>field.addEventListener('input',()=>{
        if(fields.some(f=>f.value===''||!f.validity.valid))return;
        const v=fields.map(f=>Number(f.value));const css=[v[0],v[2],v[3],v[1]].join(',');
        input.value=css;trigger.textContent=css.split(',').join(' / ')+' mm';changed(css);
    }));
    document.addEventListener('pointerdown',e=>{if(!picker.contains(e.target))close();});
    picker.addEventListener('keydown',e=>{if(e.key==='Escape'){e.stopPropagation();close();trigger.focus();}});
    sync();return {sync};
}
function columns(table, widths, onChange){
    const head=table.tHead?.rows[0];if(!head||head.cells.length!==widths.length)return;
    let group=table.querySelector('colgroup');
    if(!group){group=document.createElement('colgroup');widths.forEach(()=>group.append(document.createElement('col')));table.prepend(group);}
    [...group.children].forEach((col,i)=>col.style.setProperty('width',widths[i]+'%','important'));
    [...head.cells].slice(0,-1).forEach((cell,i)=>{
        if(cell.querySelector('.doc-column-handle'))return;
        const handle=document.createElement('span');handle.className='doc-column-handle';handle.title='Drag to resize';cell.style.position='relative';cell.append(handle);
        handle.addEventListener('pointerdown',e=>{
            e.preventDefault();e.stopPropagation();if(e.button!==0)return;const rect=table.getBoundingClientRect();if(!rect.width)return;
            const root=table.parentElement?.closest('[data-pages]')||document.querySelector('[data-pages]');
            const current=[...widths];const left=current[i],right=current[i+1],sum=left+right,start=e.clientX;
            handle.setPointerCapture(e.pointerId);
            const move=ev=>{
                const min=Math.min(2.5,sum/3);const next=Math.max(min,Math.min(sum-min,left+(ev.clientX-start)/rect.width*100));
                current[i]=next;current[i+1]=sum-next;
                root.querySelectorAll('table').forEach(t=>{const g=t.querySelector('colgroup');if(g&&g.children.length===current.length)[...g.children].forEach((col,j)=>col.style.setProperty('width',current[j]+'%','important'));});
            };
            const finish=()=>{handle.removeEventListener('pointermove',move);handle.removeEventListener('pointerup',finish);handle.removeEventListener('pointercancel',finish);widths.splice(0,widths.length,...current);onChange([...current]);};
            handle.addEventListener('pointermove',move);handle.addEventListener('pointerup',finish);handle.addEventListener('pointercancel',finish);
        });
    });
}
window.DocumentPreviewControls={marginPicker,columns};
})();
