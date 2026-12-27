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
            return '<xf numFmtId="'+(s.numberFormat==='decimal'?164:0)+'" fontId="'+f+'" fillId="'+fill+'" borderId="'+b+'" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1" applyNumberFormat="1"><alignment horizontal="'+(s.align||'left')+'" vertical="center" wrapText="1"/></xf>';
        });
        const fontXml=fonts.map(([f,size,b,u,c])=>'<font><sz val="'+size+'"/><name val="'+xml(f)+'"/><color rgb="FF'+c+'"/>'+(b?'<b/>':'')+(u?'<u/>':'')+'</font>').join('');
        const fillXml=fills.map(f=>f===null?'<fill><patternFill patternType="none"/></fill>':f==='gray125'?'<fill><patternFill patternType="gray125"/></fill>':'<fill><patternFill patternType="solid"><fgColor rgb="FF'+f+'"/><bgColor indexed="64"/></patternFill></fill>').join('');
        const borderXml=borders.map(e=>'<border>'+['left','right','top','bottom','diagonal'].map(side=>e[side]?'<'+side+' style="'+e[side].kind+'"><color rgb="FF'+e[side].color+'"/></'+side+'>':'<'+side+'/>').join('')+'</border>').join('');
        return decl+'<styleSheet xmlns="'+main+'"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts><fonts count="'+fonts.length+'">'+fontXml+'</fonts><fills count="'+fills.length+'">'+fillXml+'</fills><borders count="'+borders.length+'">'+borderXml+'</borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="'+xfs.length+'">'+xfs.join('')+'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
    function measure(page,entries){
        const pr=page.getBoundingClientRect(),scale=pr.width/page.offsetWidth||1;
        const content=page.querySelector('.bp-preview-page-content')||page,origin=content.getBoundingClientRect();
        const round=n=>Math.round(n/2)*2;
        const width=round(content.offsetWidth);
        const rect=(el,slice)=>{const r=el.getBoundingClientRect();let x1=round((r.left-origin.left)/scale),x2=round((r.right-origin.left)/scale),y1=round((r.top-origin.top)/scale),y2=round((r.bottom-origin.top)/scale);
            if(slice==='bottom'){y2=Math.max(y1+2,y2);y1=y2-2;}
            if(slice==='line'&&y2<=y1)y2=y1+2;
            return {x1:Math.max(0,x1),x2:Math.min(width,x2),y1:Math.max(0,y1),y2};};
        const cells=entries.map(e=>({...e,box:rect(e.el,e.slice)})).filter(e=>e.box.x2>e.box.x1&&e.box.y2>e.box.y1);
        const xs=[...new Set([0,width,...cells.flatMap(e=>[e.box.x1,e.box.x2])])].sort((a,b)=>a-b);
        const ys=[...new Set([0,...cells.flatMap(e=>[e.box.y1,e.box.y2])])].sort((a,b)=>a-b);
        return {cells,xs,ys};
    }
    function sheet(layout,registry,options,pageIndex,totalPages,hasImage){
        const {cells,xs,ys}=layout,rows=new Map(),merges=[];
        const put=(r,c,value,style,number=false)=>{if(!rows.has(r))rows.set(r,new Map());rows.get(r).set(c,{value,style,number});};
        for(const entry of cells){
            const {box}=entry,x1=xs.indexOf(box.x1),x2=xs.indexOf(box.x2),y1=ys.indexOf(box.y1),y2=ys.indexOf(box.y2);
            const st=styleOf(entry.el);if(entry.edges)st.edges=entry.edges;if(entry.numberFormat)st.numberFormat=entry.numberFormat;
            const value=entry.value??entry.el.innerText??'';
            if(x2-x1>1||y2-y1>1)merges.push(col(x1)+(y1+1)+':'+col(x2-1)+y2);
            for(let y=y1;y<y2;y++)for(let x=x1;x<x2;x++){
                const edges={};for(const side of ['top','right','bottom','left']){
                    if(st.edges[side]&&((side==='top'&&y===y1)||(side==='bottom'&&y===y2-1)||(side==='left'&&x===x1)||(side==='right'&&x===x2-1)))edges[side]=st.edges[side];
                }
                const style=registry.add({...st,edges});put(y,x,y===y1&&x===x1?value:'',style,y===y1&&x===x1&&typeof value==='number');
            }
        }
        const rowXml=[];
        for(let r=0;r<ys.length-1;r++){
            const data=rows.get(r)||new Map(),values=[...data].sort((a,b)=>a[0]-b[0]).map(([c,cell])=>{
                const ref=col(c)+(r+1),a=' r="'+ref+'" s="'+cell.style+'"';
                return cell.number?'<c'+a+'><v>'+cell.value+'</v></c>':cell.value===''?'<c'+a+'/>':'<c'+a+' t="inlineStr"><is><t xml:space="preserve">'+xml(cell.value)+'</t></is></c>';
            }).join('');
            rowXml.push('<row r="'+(r+1)+'" ht="'+Math.max(1,(ys[r+1]-ys[r])*.75).toFixed(2)+'" customHeight="1">'+values+'</row>');
        }
        const cols=xs.slice(1).map((x,i)=>{
            const px=x-xs[i],width=px<=12?px/12:(px-5)/7;
            return '<col min="'+(i+1)+'" max="'+(i+1)+'" width="'+Math.max(.1,width).toFixed(3)+'" customWidth="1"/>';
        }).join('');
        const m=options.margins||[10,10,10,10],paper={a4:9,letter:1,legal:5}[options.paper]||9;
        return decl+'<worksheet xmlns="'+main+'" xmlns:r="'+rel+'"><sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews><sheetFormatPr defaultRowHeight="15"/><cols>'+cols+'</cols><sheetData>'+rowXml.join('')+'</sheetData>'+
            (merges.length?'<mergeCells count="'+merges.length+'">'+merges.map(r=>'<mergeCell ref="'+r+'"/>').join('')+'</mergeCells>':'')+
            '<printOptions horizontalCentered="1"/><pageMargins left="'+m[3]/25.4+'" right="'+m[1]/25.4+'" top="'+m[0]/25.4+'" bottom="'+m[2]/25.4+'" header="0" footer="0"/>'+
            '<pageSetup paperSize="'+paper+'" orientation="'+(options.orientation==='landscape'?'landscape':'portrait')+'" scale="100"/>'+
            (options.pageNumbers?'<headerFooter><oddFooter>&amp;RPage &amp;P of &amp;N</oddFooter></headerFooter>':'')+
            (hasImage?'<drawing r:id="rId1"/>':'')+
            (options.breaks?.length?'<rowBreaks count="'+options.breaks.length+'" manualBreakCount="'+options.breaks.length+'">'+options.breaks.map(n=>'<brk id="'+n+'" max="16383" man="1"/>').join('')+'</rowBreaks>':'')+'</worksheet>';
    }
    async function imageData(image){
        if(!image)return null;
        if(!image.complete)await image.decode();
        const canvas=document.createElement('canvas');canvas.width=image.naturalWidth;canvas.height=image.naturalHeight;
        if(!canvas.width||!canvas.height)throw Error('The letterhead image could not be loaded.');
        canvas.getContext('2d').drawImage(image,0,0);
        return await new Promise((resolve,reject)=>canvas.toBlob(async b=>b?resolve(new Uint8Array(await b.arrayBuffer())):reject(Error('Could not export the letterhead image.')),'image/png'));
    }
    function drawing(pictures,layout){
        const {xs,ys}=layout;
        const marker=(name,x,y)=>{let c=xs.indexOf(x),r=ys.indexOf(y);if(c<0)c=0;if(r<0)r=0;return '<xdr:'+name+'><xdr:col>'+c+'</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>'+r+'</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:'+name+'>';};
        return decl+'<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="'+rel+'">'+pictures.map(({box},i)=>'<xdr:twoCellAnchor>'+marker('from',box.x1,box.y1)+marker('to',box.x2,box.y2)+'<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="'+(i+1)+'" name="Letterhead logo '+(i+1)+'"/><xdr:cNvPicPr/></xdr:nvPicPr><xdr:blipFill><a:blip r:embed="rId'+(i+1)+'"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill><xdr:spPr><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:twoCellAnchor>').join('')+'</xdr:wsDr>';
    }
    async function download({pages,collect,options={},filename='document.xlsx',sheetName='Document'}){
        if(!pages.length)throw Error('There are no preview pages to export.');
        const layouts=pages.map(page=>measure(page,collect(page)));
        const xs=[...new Set(layouts.flatMap(l=>l.xs))].sort((a,b)=>a-b),ys=[0],cells=[],breakY=[];
        let offset=0;
        layouts.forEach((layout,i)=>{
            if(i){breakY.push(offset);ys.push(offset);}
            layout.ys.forEach(y=>ys.push(y+offset));
            layout.cells.forEach(e=>cells.push({...e,box:{...e.box,y1:e.box.y1+offset,y2:e.box.y2+offset}}));
            offset+=layout.ys[layout.ys.length-1]+12;
        });
        const layout={xs,ys:[...new Set(ys)].sort((a,b)=>a-b),cells};
        const breaks=breakY.map(y=>layout.ys.indexOf(y)).filter(n=>n>0);
        const reg=registry();reg.add({font:'Arial',size:9,color:'111827',edges:{}});
        const files=[],pictures=[];
        for(const cell of cells.filter(e=>e.image)){
            const bytes=await imageData(cell.image);if(bytes)pictures.push({box:cell.box,bytes});
        }
        const hasImage=pictures.length>0;
        if(hasImage){
            pictures.forEach((pic,i)=>files.push(['xl/media/image'+(i+1)+'.png',pic.bytes]));
            files.push(['xl/drawings/drawing1.xml',drawing(pictures,layout)],
                ['xl/drawings/_rels/drawing1.xml.rels',decl+'<Relationships xmlns="'+pkg+'">'+pictures.map((p,i)=>'<Relationship Id="rId'+(i+1)+'" Type="'+rel+'/image" Target="../media/image'+(i+1)+'.png"/>').join('')+'</Relationships>'],
                ['xl/worksheets/_rels/sheet1.xml.rels',decl+'<Relationships xmlns="'+pkg+'"><Relationship Id="rId1" Type="'+rel+'/drawing" Target="../drawings/drawing1.xml"/></Relationships>']);
        }
        files.push(['xl/worksheets/sheet1.xml',sheet(layout,reg,{...options,breaks},0,pages.length,hasImage)]);
        const name=String(sheetName).replace(/[\[\]:*?/\\]/g,' ').slice(0,31)||'Document';
        files.push(['[Content_Types].xml',decl+'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'+
            (hasImage?'<Default Extension="png" ContentType="image/png"/>':'')+
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'+
            '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'+
            (hasImage?'<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>':'')+'</Types>'],
            ['_rels/.rels',decl+'<Relationships xmlns="'+pkg+'"><Relationship Id="rId1" Type="'+rel+'/officeDocument" Target="xl/workbook.xml"/></Relationships>'],
            ['xl/workbook.xml',decl+'<workbook xmlns="'+main+'" xmlns:r="'+rel+'"><sheets><sheet name="'+xml(name)+'" sheetId="1" r:id="rId1"/></sheets></workbook>'],
            ['xl/_rels/workbook.xml.rels',decl+'<Relationships xmlns="'+pkg+'"><Relationship Id="rId1" Type="'+rel+'/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rIdStyles" Type="'+rel+'/styles" Target="styles.xml"/></Relationships>'],
            ['xl/styles.xml',stylesXml(reg.styles)]);
        const url=URL.createObjectURL(zip(files)),a=document.createElement('a');a.href=url;a.download=filename;document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
    }
    global.PreviewXlsx=Object.freeze({download});
})(window);
