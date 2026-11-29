'use strict';

(($) => {
    const form=document.getElementById('inventoryForm');
    if (!form?.elements.item.value || !$?.fn.typing) return;
    const status=document.getElementById('inventoryStatus');
    const phase=['bg-warning','bg-success','bg-danger'];
    let queue=Promise.resolve();
    const mark=(field,style)=>{
        field.classList.remove(...phase);
        if (style) field.classList.add(style);
    };
    const fields=[...form.querySelectorAll('input[type=text],textarea')];
    for (const field of fields) {
        let previous=field.value;
        $(field).typing({
            start:()=>{mark(field,'bg-warning');},
            stop:()=>{
                const value=field.value;
                if (value===previous) {mark(field);return;}
                if (!field.checkValidity()) {mark(field,'bg-danger');return;}
                queue=queue.then(async()=>{
                    const body=new URLSearchParams({section:form.elements.section.value,item:form.elements.item.value,
                        csrf:form.elements.csrf.value,[field.name]:value});
                    try {
                        const response=await fetch(form.action,{method:'POST',headers:{Accept:'application/json'},body});
                        const result=await response.json();
                        if (!response.ok || !result.saved) throw new Error(result.error??'Enregistrement indisponible.');
                        previous=value;
                        if (field.value!==value) return;
                        status.textContent='Champ enregistré.';
                        mark(field,'bg-success');
                        window.setTimeout(()=>{if (field.classList.contains('bg-success')) mark(field);},1500);
                    } catch (error) {
                        if (field.value!==value) return;
                        status.textContent=error.message;
                        mark(field,'bg-danger');
                    }
                });
            },delay:650,
        });
    }
})(window.jQuery);
