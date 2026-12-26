(function(global){
    async function send(url,options){
        const response=await fetch(url,{credentials:'same-origin',...options});
        const data=await response.json();
        if(!response.ok||!data.success)throw new Error(data.message||'Could not save or load the display setting.');
        return data;
    }

    global.MTUiPreferences=Object.freeze({
        async get(scope,key){
            const url=new URL('index.php',document.baseURI);url.searchParams.set('action','get_ui_preference');url.searchParams.set('scope',String(scope));url.searchParams.set('key',String(key));
            const data=await send(url.href);return data.value;
        },
        async save(scope,key,value){
            const body=new URLSearchParams({action:'save_ui_preference',scope:String(scope),key:String(key),value:JSON.stringify(value)});
            await send('index.php',{method:'POST',body});
        }
    });
})(window);
