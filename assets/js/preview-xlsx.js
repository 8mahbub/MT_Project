/* Styled, dependency-free XLSX export for paginated document previews. */
(function(global){
    'use strict';
    const enc=new TextEncoder();
    const xml=s=>String(s??'').replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g,'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&apos;');
    const decl='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    const main='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    const rel='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    const pkg='http://schemas.openxmlformats.org/package/2006/relationships';
    const crcTable=Uint32Array.from({length:256},(_,n)=>{for(let k=0;k<8;k++)n=n&1?0xedb88320^(n>>>1):n>>>1;return n>>>0;});
    function crc(bytes){let c=0xffffffff;for(const b of bytes)c=crcTable[(c^b)&255]^(c>>>8);return (c^0xffffffff)>>>0;}
    function zip(files){
        const parts=[],central=[];let offset=0,centralSize=0;
        for(const [name,data] of files){
            const n=enc.encode(name),b=typeof data==='string'?enc.encode(data):data,c=crc(b);
            const h=new Uint8Array(30+n.length),v=new DataView(h.buffer);
            v.setUint32(0,0x04034b50,true);v.setUint16(4,20,true);v.setUint16(6,0x800,true);v.setUint16(12,33,true);
            v.setUint32(14,c,true);v.setUint32(18,b.length,true);v.setUint32(22,b.length,true);v.setUint16(26,n.length,true);h.set(n,30);
            const d=new Uint8Array(46+n.length),w=new DataView(d.buffer);
            w.setUint32(0,0x02014b50,true);w.setUint16(4,20,true);w.setUint16(6,20,true);w.setUint16(8,0x800,true);w.setUint16(14,33,true);
            w.setUint32(16,c,true);w.setUint32(20,b.length,true);w.setUint32(24,b.length,true);w.setUint16(28,n.length,true);w.setUint32(42,offset,true);d.set(n,46);
            parts.push(h,b);central.push(d);offset+=h.length+b.length;centralSize+=d.length;
        }
        const end=new Uint8Array(22),v=new DataView(end.buffer);v.setUint32(0,0x06054b50,true);
        v.setUint16(8,files.length,true);v.setUint16(10,files.length,true);v.setUint32(12,centralSize,true);v.setUint32(16,offset,true);
        return new Blob([...parts,...central,end],{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'});
    }
    function col(n){let s='';for(n++;n;n=Math.floor((n-1)/26))s=String.fromCharCode(65+(n-1)%26)+s;return s;}
    function color(value){
        const m=String(value||'').match(/^rgba?\(\s*(\d+)[, ]+\s*(\d+)[, ]+\s*(\d+)(?:\s*[,/]\s*([\d.]+))?/);
        if(!m||m[4]!==undefined&&Number(m[4])===0)return '';
        return [m[1],m[2],m[3]].map(n=>Number(n).toString(16).padStart(2,'0')).join('').toUpperCase();
    }
    function styleOf(el){
        const s=getComputedStyle(el),edges={};
        for(const side of ['Top','Right','Bottom','Left']){
            const width=parseFloat(s['border'+side+'Width'])||0,kind=s['border'+side+'Style'];
            if(width&&kind!=='none'&&kind!=='hidden')edges[side.toLowerCase()]={color:color(s['border'+side+'Color'])||'737D8B',kind:kind==='dotted'?'dotted':kind==='dashed'?'dashed':width>=2?'medium':'thin'};
        }
        return {font:s.fontFamily.split(',')[0].replace(/["']/g,''),size:Math.max(6,Math.min(72,(parseFloat(s.fontSize)||12)*.75)),
            bold:Number(s.fontWeight)>=600,underline:s.textDecorationLine.includes('underline'),color:color(s.color)||'111827',
            fill:color(s.backgroundColor),align:['center','right','left'].includes(s.textAlign)?s.textAlign:'left',edges};
    }
    function registry(){
        const styles=[],keys=new Map();
        return {styles,add(s){const key=JSON.stringify(s);if(!keys.has(key)){keys.set(key,styles.length);styles.push(s);}return keys.get(key);}};
    }
    function stylesXml(styles){
        const fonts=[],fills=[null,'gray125'],borders=[],fontMap=new Map(),fillMap=new Map(),borderMap=new Map();
        const index=(arr,map,value)=>{const key=JSON.stringify(value);if(!map.has(key)){map.set(key,arr.length);arr.push(value);}return map.get(key);};
        const xfs=styles.map(s=>{
            const f=index(fonts,fontMap,[s.font,s.size,s.bold,s.underline,s.color]);
            let fill=0;if(s.fill)fill=index(fills,fillMap,s.fill);
            const b=index(borders,borderMap,s.edges||{});
            const indent=Number.isInteger(s.indent)&&s.indent>0&&s.indent<=15?' indent="'+s.indent+'"':'';
            return '<xf numFmtId="'+(s.numberFormat==='decimal'?164:0)+'" fontId="'+f+'" fillId="'+fill+'" borderId="'+b+'" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1" applyNumberFormat="1"><alignment horizontal="'+(s.align||'left')+'" vertical="center" wrapText="1"'+indent+'/></xf>';
        });
        const fontXml=fonts.map(([f,size,b,u,c])=>'<font><sz val="'+size+'"/><name val="'+xml(f)+'"/><color rgb="FF'+c+'"/>'+(b?'<b/>':'')+(u?'<u/>':'')+'</font>').join('');
        const fillXml=fills.map(f=>f===null?'<fill><patternFill patternType="none"/></fill>':f==='gray125'?'<fill><patternFill patternType="gray125"/></fill>':'<fill><patternFill patternType="solid"><fgColor rgb="FF'+f+'"/><bgColor indexed="64"/></patternFill></fill>').join('');
        const borderXml=borders.map(e=>'<border>'+['left','right','top','bottom','diagonal'].map(side=>e[side]?'<'+side+' style="'+e[side].kind+'"><color rgb="FF'+e[side].color+'"/></'+side+'>':'<'+side+'/>').join('')+'</border>').join('');
        return decl+'<styleSheet xmlns="'+main+'"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts><fonts count="'+fonts.length+'">'+fontXml+'</fonts><fills count="'+fills.length+'">'+fillXml+'</fills><borders count="'+borders.length+'">'+borderXml+'</borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="'+xfs.length+'">'+xfs.join('')+'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    function gridSheet(rows,widths,registry,options){
        const merges=[],rowXml=[],breaks=options.breaks||[];
        const grid=rows.map(()=>new Map());
        rows.forEach((row,r)=>{
            for(const cell of row.cells||[]){
                const start=cell.start,end=cell.end??start;
                const bottom=r+Math.max(1,cell.rowSpan||1)-1;
                if(start<0||end>=widths.length||end<start||bottom>=rows.length)throw Error('Invalid spreadsheet cell range.');
                if(end>start||bottom>r)merges.push(col(start)+(r+1)+':'+col(end)+(bottom+1));
                const base=cell.style||{font:'Arial',size:9,color:'111827',edges:{}};
                for(let y=r;y<=bottom;y++)for(let c=start;c<=end;c++){
                    const cells=grid[y];
                    if(cells.has(c))throw Error('Overlapping spreadsheet cells.');
                    const edges={};for(const side of ['top','bottom','left','right']){
                        if(base.edges?.[side]&&((side==='top'&&y===r)||(side==='bottom'&&y===bottom)||(side==='left'&&c===start)||(side==='right'&&c===end)))edges[side]=base.edges[side];
                    }
                    const style=registry.add({...base,edges}),value=c===start&&y===r?(cell.value??''):'';
                    const ref=col(c)+(y+1),a=' r="'+ref+'" s="'+style+'"';
                    cells.set(c,typeof value==='number'&&Number.isFinite(value)?'<c'+a+'><v>'+value+'</v></c>':
                        value===''?'<c'+a+'/>':'<c'+a+' t="inlineStr"><is><t xml:space="preserve">'+xml(value)+'</t></is></c>');
                }
            }
        });
        rows.forEach((row,r)=>{
            const cells=grid[r];
            rowXml.push('<row r="'+(r+1)+'" ht="'+Math.min(409,Math.max(1,row.height||15)).toFixed(2)+'" customHeight="1">'+[...cells].sort((a,b)=>a[0]-b[0]).map(x=>x[1]).join('')+'</row>');
        });
        const cols=widths.map((w,i)=>'<col min="'+(i+1)+'" max="'+(i+1)+'" width="'+Math.max(.1,w).toFixed(3)+'" customWidth="1"/>').join('');
        const m=options.margins||[10,10,10,10],paper={a4:9,letter:1,legal:5}[options.paper]||9;
        return decl+'<worksheet xmlns="'+main+'"><sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews><sheetFormatPr defaultRowHeight="15"/><cols>'+cols+'</cols><sheetData>'+rowXml.join('')+'</sheetData>'+
            (merges.length?'<mergeCells count="'+merges.length+'">'+merges.map(r=>'<mergeCell ref="'+r+'"/>').join('')+'</mergeCells>':'')+
            '<printOptions horizontalCentered="1"/><pageMargins left="'+m[3]/25.4+'" right="'+m[1]/25.4+'" top="'+m[0]/25.4+'" bottom="'+m[2]/25.4+'" header="0" footer="0"/>'+
            '<pageSetup paperSize="'+paper+'" orientation="'+(options.orientation==='landscape'?'landscape':'portrait')+'" scale="100"/>'+
            (options.pageNumbers?'<headerFooter><oddFooter>&amp;RPage &amp;P of &amp;N</oddFooter></headerFooter>':'')+
            (breaks.length?'<rowBreaks count="'+breaks.length+'" manualBreakCount="'+breaks.length+'">'+breaks.map(n=>'<brk id="'+n+'" max="16383" man="1"/>').join('')+'</rowBreaks>':'')+'</worksheet>';
    }
    function downloadGrid({rows,columnPixels,options={},filename='document.xlsx',sheetName='Document'}){
        if(!rows.length||!columnPixels.length)throw Error('There is no document to export.');
        const widths=columnPixels.map(px=>px<=12?px/12:(px-5)/7),reg=registry();
        reg.add({font:'Arial',size:9,color:'111827',edges:{}});
        const worksheet=gridSheet(rows,widths,reg,options);
        const name=Array.from(String(sheetName)).map(c=>'[]:*?/\\'.includes(c)?' ':c).join('').slice(0,31)||'Document';
        const files=[
            ['[Content_Types].xml',decl+'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'+
                '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'+
                '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>'],
            ['_rels/.rels',decl+'<Relationships xmlns="'+pkg+'"><Relationship Id="rId1" Type="'+rel+'/officeDocument" Target="xl/workbook.xml"/></Relationships>'],
            ['xl/workbook.xml',decl+'<workbook xmlns="'+main+'" xmlns:r="'+rel+'"><sheets><sheet name="'+xml(name)+'" sheetId="1" r:id="rId1"/></sheets></workbook>'],
            ['xl/_rels/workbook.xml.rels',decl+'<Relationships xmlns="'+pkg+'"><Relationship Id="rId1" Type="'+rel+'/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rIdStyles" Type="'+rel+'/styles" Target="styles.xml"/></Relationships>'],
            ['xl/worksheets/sheet1.xml',worksheet],['xl/styles.xml',stylesXml(reg.styles)]
        ];
        const url=URL.createObjectURL(zip(files)),a=document.createElement('a');a.href=url;a.download=filename;document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
    }
    function tableColumns(table,fallback=[]){
        if(!table)throw Error('The main table was not found.');
        const header=table.tHead?.rows[table.tHead.rows.length-1]||table.rows[0];
        if(!header)throw Error('The main table has no columns.');
        const labels=[],measured=[];
        for(const cell of header.cells){
            if(cell.hidden||getComputedStyle(cell).display==='none')continue;
            const span=cell.colSpan||1,rect=cell.getBoundingClientRect();
            for(let i=0;i<span;i++){labels.push(cell.innerText.trim());measured.push(rect.width/span);}
        }
        if(!labels.length)throw Error('The main table has no columns.');
        const weights=measured.every(n=>n>0)?measured:fallback.length===labels.length?fallback:labels.map(()=>1);
        return {count:labels.length,labels,weights};
    }
    global.PreviewXlsx=Object.freeze({downloadGrid,styleOf,tableColumns});
})(window);
