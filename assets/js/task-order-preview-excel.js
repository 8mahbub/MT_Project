/* Export the rendered Task Order preview using its visible item columns. */
(function(global){
    'use strict';
    function build(pages,settings){
        const main=pages.map(p=>p.querySelector('.to-view-items .to-view-table')).find(Boolean);
        const {count,labels,weights}=global.PreviewXlsx.tableColumns(main,settings.widths||[]);
        const sizes={a4:[210,297],letter:[215.9,279.4],legal:[215.9,355.6]};
        const paper=sizes[settings.paper]||sizes.a4,m=settings.margins||[10,10,10,10];
        const px=((settings.orientation==='landscape'?paper[1]:paper[0])-m[1]-m[3])*96/25.4;
        const sum=weights.reduce((a,b)=>a+b,0),columnPixels=weights.map(w=>px*w/sum),last=count-1;
        const rows=[],breaks=[],style=global.PreviewXlsx.styleOf,ctx=document.createElement('canvas').getContext('2d');
        const edge={color:'737D8B',kind:'thin'},border={top:edge,bottom:edge,left:edge,right:edge};
        const visible=el=>!el.hidden&&getComputedStyle(el).display!=='none';
        function cell(el,start,end,value,overrides={},numberFormat){
            const st={...style(el),...overrides};if(numberFormat)st.numberFormat=numberFormat;
            return {start,end,value:value??el.innerText.trim(),style:st};
        }
        function push(cells,min=15){
            let height=min;
            for(const c of cells){
                const width=Math.max(8,columnPixels.slice(c.start,c.end+1).reduce((a,b)=>a+b,0)-8);
                const st=c.style,fs=st.size||9;ctx.font=(st.bold?'bold ':'')+(fs*4/3)+'px '+(st.font||'Arial');
                let lines=0;for(const part of String(c.value??'').split('\n')){
                    let line='';lines++;for(const ch of part){if(line&&ctx.measureText(line+ch).width>width){lines++;line='';}line+=ch;}
                }
                height=Math.max(height,lines*fs*1.22+5);
            }
            rows.push({cells,height:Math.min(409,height)});
        }
        const gap=()=>rows.push({cells:[],height:6});
        function boundary(f,min,max){
            let best=min,dist=Infinity;
            for(let i=min;i<=max;i++){const d=Math.abs(columnPixels.slice(0,i).reduce((a,b)=>a+b,0)/px-f);if(d<dist){best=i;dist=d;}}
            return best;
        }
        function full(el,overrides={}){if(el&&el.innerText.trim())push([cell(el,0,last,undefined,overrides)]);}
        function header(el){
            const title=el.querySelector('.to-view-title');if(title)full(title,{align:'center',bold:true,underline:true});
            const name=el.querySelector('.to-order-name-entry');if(name)full(name);
            const left=[...el.querySelectorAll('.to-order-details-two-col .to-order-meta-column:first-child .to-order-meta-entry')];
            const right=[...el.querySelectorAll('.to-order-details-two-col .to-order-meta-column:nth-child(2) .to-order-meta-entry')];
            const split=count>1?boundary(.55,1,last):0;
            for(let i=0;i<Math.max(left.length,right.length);i++){
                const a=left[i],b=right[i];
                if(count===1){if(a)full(a);if(b)full(b);continue;}
                const cells=[];if(a)cells.push(cell(a,0,split-1));if(b)cells.push(cell(b,split,last));push(cells);
            }
            el.querySelectorAll('.to-order-meta-bottom .to-order-meta-entry').forEach(x=>full(x));gap();
        }
        function itemTable(table){
            const head=table.tHead?.rows[0];if(!head)return;
            const indices=[...head.cells].map((c,i)=>visible(c)?i:-1).filter(i=>i>=0);
            for(const row of table.rows){
                if(row.parentElement===table.tFoot){
                    let index=0;const cells=[];
                    for(const el of row.cells){const end=index+(el.colSpan||1)-1;if(end>last)throw Error('Task Order footer columns do not match.');
                        const raw=el.innerText.trim(),n=Number(raw.replace(/,/g,''));
                        const numeric=index===end&&/^(quantity|total units|amount)$/i.test(labels[index]||'')&&raw!==''&&Number.isFinite(n);
                        cells.push(cell(el,index,end,numeric?n:raw,{bold:true,edges:border,align:index===0?'right':/^amount$/i.test(labels[index]||'')?'right':'center'},numeric&&/^amount$/i.test(labels[index]||'')?'decimal':undefined));index=end+1;
                    }
                    if(index!==count)throw Error('Task Order footer columns do not match.');push(cells,18);continue;
                }
                const cells=[];
                indices.forEach((original,i)=>{
                    const el=row.cells[original];if(!el||!visible(el))return;
                    const raw=el.innerText.trim(),n=Number(raw.replace(/,/g,'')),label=labels[i]||'';
                    const numeric=el.tagName==='TD'&&/^(serial|quantity|total units|unit rate|amount)$/i.test(label)&&raw!==''&&Number.isFinite(n);
                    const align=el.tagName==='TH'?'center':/^(unit rate|amount)$/i.test(label)?'right':/^(serial|quantity|size|unit|total units)$/i.test(label)?'center':'left';
                    const c=cell(el,i,i,numeric?n:raw,{align,edges:border,bold:el.tagName==='TH'},numeric&&/^(unit rate|amount)$/i.test(label)?'decimal':undefined);
                    if(el.rowSpan>1)c.rowSpan=Math.min(el.rowSpan,row.parentElement.rows.length-row.sectionRowIndex);
                    cells.push(c);
                });
                push(cells,18);
            }
        }
        function otherTable(table){
            for(const row of table.rows){
                const els=[...row.cells].filter(visible),cells=[];
                if(!els.length)continue;
                if(els.length>count){full(row);continue;}
                let start=0;
                els.forEach((el,i)=>{
                    const next=i===els.length-1?count:boundary((i+1)/els.length,start+1,count-(els.length-i-1));
                    cells.push(cell(el,start,next-1,undefined,{edges:border,bold:el.tagName==='TH'}));start=next;
                });push(cells,18);
            }
        }
        pages.forEach((page,i)=>{
            if(i)breaks.push(rows.length);
            const content=page.querySelector('.to-print-preview-page-content');if(!content)return;
            for(const block of content.children){
                if(block.matches('.to-company-letterhead'))continue;
                if(block.matches('.to-view-header')){header(block);continue;}
                if(block.matches('.to-view-items')){const table=block.querySelector('table');if(table)itemTable(table);gap();continue;}
                if(block.matches('.to-view-assignments')){
                    for(const child of block.children){const table=child.querySelector('table');if(table)otherTable(table);else if(!child.matches('.to-assignment-department-filters'))full(child);}
                    gap();continue;
                }
                if(block.matches('.to-requisition-signatures')){
                    const parts=[...block.children];if(!parts.length)continue;gap();gap();
                    if(parts.length<=count){
                        const cells=[];let start=0;
                        parts.forEach((el,j)=>{const next=j===parts.length-1?count:boundary((j+1)/parts.length,start+1,count-(parts.length-j-1));
                            const title=el.querySelector('span')||el;cells.push(cell(title,start,next-1,undefined,{align:j===0?'left':'right',edges:{top:edge}}));start=next;});
                        push(cells,20);
                    }else parts.forEach(x=>full(x));continue;
                }
                if(block.matches('.to-requisition-summary')){
                    for(const group of block.children){
                        const title=group.querySelector('.to-requisition-number');if(title)full(title,{bold:true});
                        const lines=[...group.querySelectorAll('.to-requisition-lines > *')];
                        for(let j=0;j<lines.length;j+=3){if(count>1){const cut=boundary(.75,1,last);push([cell(lines[j],0,cut-1),cell(lines[j+2]||lines[j],cut,last,lines.slice(j+1,j+3).map(x=>x.innerText).join(' '),{align:'right'})]);}else full(lines[j]);}
                    }gap();continue;
                }
                full(block);gap();
            }
        });
        return {rows,columnPixels,options:{...settings,breaks}};
    }
    global.TaskOrderPreviewExcel=Object.freeze({build});
})(window);
