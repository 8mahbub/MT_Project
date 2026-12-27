/* Map a bill preview onto the nine real invoice columns. */
(function(global){
    'use strict';
    function build(pages,settings){
        const sizes={a4:[210,297],letter:[215.9,279.4],legal:[215.9,355.6]};
        const paper=sizes[settings.paper]||sizes.a4,margin=settings.margins||[10,10,10,10];
        const pageWidth=settings.orientation==='landscape'?paper[1]:paper[0];
        const px=(pageWidth-margin[1]-margin[3])*96/25.4;
        const weights=settings.widths,sum=weights.reduce((a,b)=>a+b,0);
        const columnPixels=weights.map(w=>px*w/sum);
        const rows=[],breaks=[],style=global.PreviewXlsx.styleOf;
        const ctx=document.createElement('canvas').getContext('2d');
        function boundary(fraction,min,max){
            let best=min,dist=Infinity;
            for(let i=min;i<=max;i++){
                const f=columnPixels.slice(0,i).reduce((a,b)=>a+b,0)/px;
                if(Math.abs(f-fraction)<dist){best=i;dist=Math.abs(f-fraction);}
            }
            return best;
        }
        const split=boundary(.63,3,7),refMid=boundary(.63+.37*.45,split+1,8);
        const sig1=boundary(1/3,1,6),sig2=boundary(2/3,sig1+1,8);
        const sigRanges=[[0,sig1-1],[sig1,sig2-1],[sig2,8]];
        const edge={color:'737D8B',kind:'thin'},border={top:edge,bottom:edge,left:edge,right:edge};
        function cell(el,start,end,value,overrides={},numberFormat){
            const st={...style(el),...overrides};if(numberFormat)st.numberFormat=numberFormat;
            return {start,end,value:value??el.innerText.trim(),style:st};
        }
        function height(cells,min=15){
            let result=min;
            for(const c of cells){
                const width=Math.max(8,columnPixels.slice(c.start,c.end+1).reduce((a,b)=>a+b,0)-8);
                const st=c.style,fs=st.size||9;
                ctx.font=(st.bold?'bold ':'')+(fs*4/3)+'px '+(st.font||'Arial');
                let lines=0;
                for(const part of String(c.value??'').split('\n')){
                    if(!part){lines++;continue;}
                    let line='';
                    for(const ch of part){
                        if(line&&ctx.measureText(line+ch).width>width){lines++;line='';}
                        line+=ch;
                    }
                    if(line)lines++;
                }
                result=Math.max(result,lines*fs*1.22+5);
            }
            return Math.min(409,result);
        }
        const push=(cells,min=15)=>rows.push({cells,height:height(cells,min)});
        const gap=()=>rows.push({cells:[],height:6});
        function header(page){
            const title=page.querySelector('.bp-print-bill-title');
            if(title)push([cell(title,0,8,undefined,{align:'center',bold:true,underline:true})],25);
            const left=[...page.querySelectorAll('.bp-print-left-info > *')].filter(el=>el.innerText.trim());
            const right=[];
            page.querySelectorAll('.bp-print-ref-table .bp-print-ref-row:not(.bp-payment-row)').forEach(row=>{
                const a=row.querySelector('dt'),b=row.querySelector('dd');
                if(a&&b)right.push([cell(a,split,refMid-1,undefined,{bold:true,edges:border}),cell(b,refMid,8,undefined,{edges:border})]);
            });
            const payments=page.querySelector('.bp-print-payment-methods');
            if(payments){
                const heading=payments.querySelector(':scope > strong');
                if(heading)right.push([cell(heading,split,8,undefined,{bold:true,edges:{top:edge,left:edge,right:edge}})]);
                const methods=[...payments.querySelectorAll('.bp-print-payment-method')];
                methods.forEach((el,i)=>{
                    const parts=[...el.children].map(x=>x.innerText.trim()).filter(Boolean);
                    right.push([cell(el,split,8,parts.join('\n'),{edges:{left:edge,right:edge,...(i===methods.length-1?{bottom:edge}:{})}})]);
                });
                if(heading&&!methods.length&&right.length)right[right.length-1][0].style.edges.bottom=edge;
            }
            for(let i=0;i<Math.max(left.length,right.length);i++){
                const cells=right[i]?[...right[i]]:[];
                if(left[i])cells.unshift(cell(left[i],0,split-1));
                push(cells);
            }
            if(left.length||right.length)gap();
        }
        function table(page){
            page.querySelectorAll('.bp-print-items').forEach(table=>{
                [...table.rows].forEach(row=>{
                    let index=0;const cells=[],foot=Boolean(row.closest('tfoot'));
                    for(const el of row.cells){
                        const span=el.colSpan||1,start=index,end=index+span-1;
                        if(end>8)throw Error('The bill table must contain nine columns.');
                        const raw=el.innerText.trim(),n=Number(raw.replace(/,/g,''));
                        const numeric=el.tagName==='TD'&&(foot?start===8:[0,4,6,7,8].includes(start))&&raw!==''&&Number.isFinite(n);
                        const align=foot?'right':el.tagName==='TH'?'center':[0,4,5,6].includes(start)?'center':start>=7?'right':'left';
                        cells.push(cell(el,start,end,numeric?n:raw,{align,edges:border,bold:foot||el.tagName==='TH'},numeric&&(foot||start>=7)?'decimal':undefined));
                        index+=span;
                    }
                    if(index!==9)throw Error('The bill table must contain nine columns.');
                    push(cells,18);
                });
            });
        }
        function notes(page){
            page.querySelectorAll('.bp-print-summary > :not(.bp-bill-signatures)').forEach(el=>{gap();push([cell(el,0,8)]);});
            const signatures=[...page.querySelectorAll('.bp-bill-signature')];
            if(!signatures.length)return;
            gap();gap();
            const sequences=signatures.map(el=>[...el.children].sort((a,b)=>{
                const rank=x=>Number.parseInt(getComputedStyle(x).gridRowStart)||0;
                return rank(a)-rank(b);
            }));
            for(let i=0;i<Math.max(...sequences.map(s=>s.length));i++){
                const cells=[];
                sequences.forEach((seq,j)=>{
                    const el=seq[i];if(!el||!sigRanges[j])return;
                    const [a,b]=sigRanges[j],align=['left','center','right'][j];
                    if(el.classList.contains('bp-signature-signline'))cells.push(cell(el,a,b,'',{align,edges:{top:edge}}));
                    else cells.push(cell(el,a,b,el.innerText.trim(),{align,edges:{}}));
                });
                push(cells,15);
            }
        }
        pages.forEach((page,i)=>{
            if(i)breaks.push(rows.length);
            header(page);table(page);notes(page);
        });
        return {rows,columnPixels,options:{...settings,breaks}};
    }
    global.BillPreviewExcel=Object.freeze({build});
})(window);
