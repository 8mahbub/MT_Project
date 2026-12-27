/* Delivery Challan preview export, constrained to the visible item columns. */
(function(global){
    'use strict';
    function build(pages,settings){
        const main=pages.map(p=>p.querySelector('.dc-print-items')).find(Boolean);
        const {count,labels,weights}=global.PreviewXlsx.tableColumns(main,settings.widths||[]);
        const sizes={a4:[210,297],letter:[215.9,279.4],legal:[215.9,355.6]};
        const paper=sizes[settings.paper]||sizes.a4,m=settings.margins||[10,10,10,10];
        const px=((settings.orientation==='landscape'?paper[1]:paper[0])-m[1]-m[3])*96/25.4;
        const sum=weights.reduce((a,b)=>a+b,0),columnPixels=weights.map(w=>px*w/sum),last=count-1;
        const rows=[],breaks=[],style=global.PreviewXlsx.styleOf,ctx=document.createElement('canvas').getContext('2d');
        const reference=main.tBodies?.[0]?.rows[0]?.cells[0]||main.tHead.rows[0].cells[0];
        const {font,size}=style(reference);
        const edge={color:'737D8B',kind:'thin'},border={top:edge,bottom:edge,left:edge,right:edge};
        function cell(el,start,end,value,overrides={},numberFormat){
            const st={...style(el),...overrides,font,size};if(numberFormat)st.numberFormat=numberFormat;
            return {start,end,value:value??el.innerText.trim(),style:st};
        }
        function measure(value,bold=false){
            ctx.font=(bold?'bold ':'')+(size*4/3)+'px '+font;
            return Math.max(0,...String(value).split('\n').map(s=>ctx.measureText(s).width));
        }
        function push(cells,min=15){
            let height=min;
            for(const c of cells){
                const width=Math.max(8,columnPixels.slice(c.start,c.end+1).reduce((a,b)=>a+b,0)-8);
                ctx.font=(c.style.bold?'bold ':'')+(size*4/3)+'px '+font;
                let lines=0;for(const part of String(c.value??'').split('\n')){
                    lines++;let line='';for(const ch of part){if(line&&ctx.measureText(line+ch).width>width){lines++;line='';}line+=ch;}
                }
                height=Math.max(height,lines*size*1.22+5);
            }
            rows.push({cells,height:Math.min(409,height)});
        }
        const gap=()=>rows.push({cells:[],height:6});
        function boundary(f,min,max){
            let best=min,dist=Infinity;for(let i=min;i<=max;i++){
                const d=Math.abs(columnPixels.slice(0,i).reduce((a,b)=>a+b,0)/px-f);
                if(d<dist){dist=d;best=i;}
            }return best;
        }
        function compact(el,value=el.innerText.trim(),overrides={}){
            if(!value)return;let end=0,width=columnPixels[0],needed=measure(value,Boolean(overrides.bold))+12;
            while(end<last&&width<needed)width+=columnPixels[++end];
            push([cell(el,0,end,value,{align:'left',edges:{},...overrides})]);
        }
        function header(content){
            const top=content.querySelector('.dc-print-header');
            if(top){
                const left=top.querySelector('.dc-print-left-info'),right=top.querySelector('.dc-print-right-info');
                const split=boundary(.55,1,count-2),refCut=boundary(.76,split+1,last);
                const date=left?.querySelector('.dc-print-date'),recipient=left?.querySelector('.dc-print-recipient');
                const title=right?.querySelector('.dc-print-title'),refs=[...(right?.querySelectorAll('.dc-print-ref-row')||[])];
                const leftRows=[];
                if(date){const a=date.querySelector('strong'),b=date.querySelector('span');if(a&&b)leftRows.push({a,b});}
                if(recipient)for(const el of recipient.children)if(el.innerText.trim())leftRows.push({el});
                const rightRows=refs.map(r=>({a:r.querySelector('dt'),b:r.querySelector('dd')}));
                for(let i=0;i<Math.max(leftRows.length,rightRows.length+1);i++){
                    const cells=[],l=leftRows[i],r=rightRows[i-1];
                    if(l){if(l.a)cells.push(cell(l.a,0,0,l.a.innerText.replace(/:$/,''),{bold:true}),cell(l.b,1,split-1));else cells.push(cell(l.el,0,split-1));}
                    if(i===0&&title)cells.push(cell(title,split,last,undefined,{bold:true,align:'center'}));
                    if(r?.a&&r.b)cells.push(cell(r.a,split,refCut-1,undefined,{bold:true,edges:border}),cell(r.b,refCut,last,undefined,{edges:border}));
                    if(cells.length)push(cells);
                }
                gap();
            }
            const subject=content.querySelector('.dc-print-subject');
            if(subject){const a=subject.querySelector('strong'),b=subject.querySelector('div');if(a&&b)push([cell(a,0,0,a.innerText.replace(/:$/,''),{bold:true}),cell(b,1,last)]);gap();}
        }
        function itemTable(table){
            for(const row of table.rows){
                const cells=[];let start=0;
                for(const el of row.cells){
                    const end=start+(el.colSpan||1)-1,raw=el.innerText.trim(),n=Number(raw.replace(/,/g,''));
                    if(end>last)throw Error('Delivery table columns do not match.');
                    const numeric=el.tagName==='TD'&&/^(#|quantity|total units)$/i.test(labels[start]||'')&&raw!==''&&Number.isFinite(n);
                    const align=el.tagName==='TH'||/^(#|quantity|unit|total units)$/i.test(labels[start]||'')?'center':'left';
                    cells.push(cell(el,start,end,numeric?n:raw,{align,edges:border,bold:el.tagName==='TH'}));start=end+1;
                }
                if(start!==count)throw Error('Delivery table columns do not match.');push(cells,18);
            }
        }
        function signatures(box){
            const parts=[...box.children];if(!parts.length)return;gap();gap();
            const sequences=[];let start=0;
            parts.forEach((part,i)=>{
                const next=i===parts.length-1?count:boundary((i+1)/parts.length,start+1,count-(parts.length-i-1));
                const available=columnPixels.slice(start,next).reduce((a,b)=>a+b,0)-12;
                const mark='\u2500';
                const sequence=new Map();
                for(const el of part.children){
                    const row=parseInt(getComputedStyle(el).gridRowStart)||1;
                    const lineWidth=Math.min(el.offsetWidth||measure(el.textContent||'',true),available);
                    const line=mark.repeat(Math.max(1,Math.floor(lineWidth/Math.max(1,measure(mark,true)))));
                    sequence.set(row,el.classList.contains('dc-signature-line')?
                        cell(el,start,next-1,line,{align:'center',bold:false,underline:false,edges:{}}):
                        cell(el,start,next-1,el.innerText.trim(),{align:'center',edges:{}}));
                }
                sequences.push(sequence);
                start=next;
            });
            for(let row=1;row<=6;row++){
                const cells=sequences.map(s=>s.get(row)).filter(Boolean);
                if(cells.length)push(cells);
            }
        }
        pages.forEach((page,i)=>{
            if(i)breaks.push(rows.length);
            const content=page.querySelector('.dc-preview-page-content');if(!content)return;
            header(content);
            const table=content.querySelector('.dc-print-items');if(table)itemTable(table);
            const sign=content.querySelector('.dc-print-signatures');if(sign)signatures(sign);
        });
        return {rows,columnPixels,options:{...settings,breaks}};
    }
    global.DeliveryChallanPreviewExcel=Object.freeze({build});
})(window);
