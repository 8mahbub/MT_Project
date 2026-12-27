/* Collect the visible bill preview blocks for the shared XLSX exporter. */
(function(global){
    'use strict';
    function collect(page){
        const entries=[];
        const add=(el,extra={})=>{if(el&&el.getBoundingClientRect().width&&el.getBoundingClientRect().height)entries.push({el,...extra});};
        const all=selector=>page.querySelectorAll(selector);
        const letterhead=page.querySelector('.bp-print-letterhead');
        if(letterhead){
            const brand=letterhead.querySelector('.bp-print-brand'),image=brand?.querySelector('img');
            if(image)add(image,{image,value:''});else add(brand);
            letterhead.querySelectorAll('.bp-print-company > *').forEach(el=>add(el));
            add(letterhead,{slice:'bottom',value:''});
        }
        add(page.querySelector('.bp-print-bill-title'));
        all('.bp-print-left-info > *').forEach(el=>add(el));
        all('.bp-print-ref-table .bp-print-ref-row:not(.bp-payment-row) dt, .bp-print-ref-table .bp-print-ref-row:not(.bp-payment-row) dd').forEach(el=>add(el));
        const payments=page.querySelector('.bp-print-payment-methods');
        if(payments){
            const heading=payments.querySelector(':scope > strong');
            const edge={color:'737D8B',kind:'thin'};
            add(heading,{edges:{top:edge,left:edge,right:edge}});
            const methods=[...payments.querySelectorAll('.bp-print-payment-method')];
            methods.forEach((method,i)=>{
                const parts=[...method.children].map(el=>el.innerText.trim()).filter(Boolean);
                add(method,{value:parts.length>1?parts[0]+'\n'+parts.slice(1).join('; '):parts[0]||'',
                    edges:{left:edge,right:edge,...(i===methods.length-1?{bottom:edge}:{})}});
            });
        }
        all('.bp-print-items th, .bp-print-items td').forEach(el=>{
            const row=el.parentElement,foot=Boolean(el.closest('tfoot')),index=[...row.cells].indexOf(el);
            const numeric=el.tagName==='TD'&&(foot?index===1:[0,4,6,7,8].includes(index));
            const raw=el.innerText.trim(),n=Number(raw.replace(/,/g,''));
            if(numeric&&raw!==''&&Number.isFinite(n))add(el,{value:n,...(foot||[7,8].includes(index)?{numberFormat:'decimal'}:{})});
            else add(el,{value:raw});
        });
        all('.bp-print-summary > :not(.bp-bill-signatures)').forEach(el=>add(el));
        all('.bp-bill-signature > *').forEach(el=>{
            if(el.classList.contains('bp-signature-signline'))add(el,{slice:'line',value:''});
            else add(el,{value:el.innerText.trim()});
        });
        return entries;
    }
    global.BillPreviewExcel=Object.freeze({collect});
})(window);
