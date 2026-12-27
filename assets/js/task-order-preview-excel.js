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
        // Use the item text as the single font reference for the entire worksheet.
        const reference=main.tBodies?.[0]?.rows[0]&&[...main.tBodies[0].rows[0].cells].find(el=>!el.hidden&&getComputedStyle(el).display!=='none');
        const {font,size}=style(reference||main.tHead.rows[0].cells[0]);
        const edge={color:'737D8B',kind:'thin'},border={top:edge,bottom:edge,left:edge,right:edge};
        const visible=el=>!el.hidden&&getComputedStyle(el).display!=='none';
        function cell(el,start,end,value,overrides={},numberFormat){
            const st={...style(el),...overrides,font,size};if(numberFormat)st.numberFormat=numberFormat;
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
        function textWidth(value,bold=false){
            ctx.font=(bold?'bold ':'')+(size*4/3)+'px '+font;
            return Math.max(0,...String(value).split('\n').map(line=>ctx.measureText(line).width));
        }
        function compact(el,value=el.innerText.trim(),overrides={}){
            if(!value)return;
            const needed=textWidth(value,Boolean(overrides.bold))+12;
            let end=0,width=columnPixels[0];
            while(end<last&&width<needed)width+=columnPixels[++end];
            push([cell(el,0,end,value,{align:'left',edges:{},...overrides})]);
        }
        function labelValueCells(key,valueEl,value,start,end,cut){
            return [
                cell(key,start,cut-1,key.textContent.trim(),{bold:false,align:'left',edges:{}}),
                cell(valueEl,cut,end,value,{bold:true,align:'left',edges:{}})
            ];
        }
        function labelCut(key,start,end){
            const needed=textWidth(key.textContent.trim())+12;
            let cut=start+1,width=columnPixels[start];
            while(cut<end&&width<needed)width+=columnPixels[cut++];
            return cut;
        }
        function metaRows(entries,start,end){
            if(!entries.length)return [];
            const pairs=entries.map(el=>({
                el,key:el.querySelector(':scope > span'),value:el.querySelector(':scope > strong')
            }));
            if(start===end){
                return pairs.flatMap(({el,key,value})=>key&&value?[
                    [cell(key,start,end,key.textContent.trim(),{bold:false,align:'left',edges:{}})],
                    [cell(value,start,end,value.textContent.trim(),{bold:true,align:'left',edges:{}})]
                ]:[[cell(el,start,end)]]);
            }
            const needed=Math.max(...pairs.map(({key})=>key?textWidth(key.textContent.trim()):0))+12;
            let cut=start+1,width=columnPixels[start];
            while(cut<end&&width<needed)width+=columnPixels[cut++];
            return pairs.map(({el,key,value})=>key&&value?
                labelValueCells(key,value,value.textContent.trim(),start,end,cut):[cell(el,start,end)]);
        }
        function header(el){
            const title=el.querySelector('.to-view-title');if(title)full(title,{align:'center',bold:true,underline:true});
            const name=el.querySelector('.to-order-name-entry');if(name)metaRows([name],0,last).forEach(cells=>push(cells));
            const left=[...el.querySelectorAll('.to-order-details-two-col .to-order-meta-column:first-child .to-order-meta-entry')];
            const right=[...el.querySelectorAll('.to-order-details-two-col .to-order-meta-column:nth-child(2) .to-order-meta-entry')];
            if(count>=4){
                const split=boundary(.55,2,count-2);
                const a=metaRows(left,0,split-1),b=metaRows(right,split,last);
                for(let i=0;i<Math.max(a.length,b.length);i++)push([...(a[i]||[]),...(b[i]||[])]);
            }else{
                [...metaRows(left,0,last),...metaRows(right,0,last)].forEach(cells=>push(cells));
            }
            const bottom=[...el.querySelectorAll('.to-order-meta-bottom .to-order-meta-entry')];
            metaRows(bottom,0,last).forEach(cells=>push(cells));gap();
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
                        const lines=[],titles=[];let start=0;
                        parts.forEach((el,j)=>{const next=j===parts.length-1?count:boundary((j+1)/parts.length,start+1,count-(parts.length-j-1));
                            const title=el.querySelector('span')||el;
                            const available=columnPixels.slice(start,next).reduce((a,b)=>a+b,0)-12;
                            const lineWidth=Math.min(el.offsetWidth||180,available);
                            const mark='─',markWidth=Math.max(1,textWidth(mark));
                            const line=mark.repeat(Math.max(1,Math.floor(lineWidth/markWidth)));
                            const align=j===0?'left':'right';
                            lines.push(cell(title,start,next-1,line,{align,bold:false,underline:false,edges:{}}));
                            const space=Math.max(1,textWidth('   '));
                            const indent=Math.max(0,Math.min(15,Math.round((lineWidth-textWidth(title.innerText,true))/2/space)));
                            titles.push(cell(title,start,next-1,undefined,{align,bold:true,indent,edges:{}}));start=next;});
                        push(lines);push(titles);
                    }else parts.forEach(x=>full(x));continue;
                }
                if(block.matches('.to-requisition-summary')){
                    for(const group of block.children){
                        const title=group.querySelector('.to-requisition-number');
                        if(title)compact(title,title.textContent.trim(),{bold:true,underline:true,edges:{}});
                        const lines=[...group.querySelectorAll('.to-requisition-lines > *')];
                        for(let j=0;j<lines.length;j+=3){
                            compact(lines[j],lines.slice(j,j+3).map(x=>x.innerText.trim()).join(' '));
                        }
                    }gap();continue;
                }
                if(block.matches('.to-reference-document-group')){
                    const title=block.querySelector('.to-reference-document-title');
                    const values=block.querySelector('.to-reference-document-links');
                    const links=[...block.querySelectorAll('.to-reference-document-links a')];
                    if(title&&values&&count>1){
                        push(labelValueCells(title,values,links.map(a=>a.innerText.trim()).join(', '),0,last,labelCut(title,0,last)));
                    }else compact(block);
                    gap();continue;
                }
                compact(block);gap();
            }
        });
        return {rows,columnPixels,options:{...settings,breaks}};
    }
    global.TaskOrderPreviewExcel=Object.freeze({build});
})(window);
