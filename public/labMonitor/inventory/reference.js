'use strict';

const labAdminBody=document.getElementById('modalAdminBody');
const labAdminTitle=document.getElementById('adminModalLabel');
const labAdminBack=document.getElementById('labAdminBack');
const labAdminStack=[];
let labRefreshSelector=null;

labAdminBack.addEventListener('click',()=>{
    const previous=labAdminStack.pop();
    labAdminBody.replaceChildren(...previous.content);
    labAdminTitle.textContent=previous.title;
    labAdminBack.hidden=labAdminStack.length===0;
    previous.refresh();
});

document.addEventListener('click',event=>{
    const button=event.target.closest('[data-lab-admin]');
    if (button) {
        const host=button.closest('.input-group-text');
        const current=host.querySelector('select').value;
        const url=new URL(button.dataset.labSelector,location.origin);
        if (current!=='null') url.searchParams.set('selected',current);
        const refresh=()=>updDiv(host,url.href);
        if (labAdminBody.contains(button)) {
            labAdminStack.push({content:[...labAdminBody.childNodes],title:labAdminTitle.textContent,refresh});
            labAdminBody.replaceChildren();
            labAdminBack.hidden=false;
        } else {
            labRefreshSelector=refresh;
        }
        bootBoxAdmin(button.dataset.labTitle,button.dataset.labAdmin,()=>{
            labAdminStack.length=0;
            labAdminBack.hidden=true;
            labRefreshSelector?.();
        });
        return;
    }
    const link=event.target.closest('#modalAdminBody a[data-lab-modal-nav]');
    if (link) {
        event.preventDefault();
        updDiv('#modalAdminBody',link.href);
    }
});

document.addEventListener('submit',async event=>{
    const form=event.target;
    if (!form.matches('#modalAdminBody [data-lab-modal-form]')) return;
    event.preventDefault();
    const button=event.submitter??document.querySelector(`button[form="${form.id}"]`);
    const status=form.querySelector('[role=status]');
    button.disabled=true;
    status.textContent='Enregistrement…';
    try {
        const response=await fetch(form.action,{method:'POST',headers:{Accept:'application/json'},body:new FormData(form)});
        const result=await response.json();
        if (!response.ok || !result.saved) throw new Error(result.error??'Enregistrement indisponible.');
        if (form.isConnected) updDiv('#modalAdminBody',form.dataset.labModalForm);
    } catch (error) {
        status.textContent=error.message;
        button.disabled=false;
    }
});
