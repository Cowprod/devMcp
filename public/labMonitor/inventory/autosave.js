'use strict';

(($) => {
    const forms=new WeakMap();
    const fields=new WeakMap();
    const phases=['bg-warning','bg-success','bg-danger'];
    const fieldSelector='input[type=text],input[type=number],textarea,select';

    function state(field) {
        if (!fields.has(field)) fields.set(field,{version:0,debounce:0,feedback:0,last:null});
        return fields.get(field);
    }

    function mark(field,phase) {
        const reading=state(field);
        clearTimeout(reading.feedback);
        field.classList.remove(...phases);
        if (phase) field.classList.add(phase);
        if (phase==='bg-success') reading.feedback=setTimeout(()=>mark(field),1500);
    }

    function schedule(field) {
        const reading=state(field);
        mark(field,'bg-warning');
        clearTimeout(reading.debounce);
        reading.debounce=setTimeout(()=>save(field),400);
    }

    function save(field) {
        const form=field.form;
        if (!form?.isConnected) return;
        const reading=state(field);
        clearTimeout(reading.debounce);
        if (reading.last===field.value && !field.classList.contains('bg-danger')) return;
        if (!field.checkValidity()) {
            mark(field,'bg-danger');
            form.querySelector('[role=status]').textContent=field.validationMessage;
            return;
        }
        reading.last=field.value;
        const changed=[field];
        // A zone belongs to a site. Clear it as part of the same move.
        if (form.elements.section.value==='equipment' && field.name==='N_SIT_ID') {
            const zone=form.elements.N_ZON_ID;
            zone.value='null';
            changed.push(zone);
        }
        const body=new URLSearchParams({section:form.elements.section.value,item:form.elements.namedItem('item').value,
            csrf:form.elements.csrf.value});
        if (form.elements.forEquipment) body.set('forEquipment',form.elements.forEquipment.value);
        const snapshots=changed.map(control=>{
            const current=state(control);
            current.last=control.value;
            mark(control,'bg-warning');
            body.set(control.name,control.value);
            return {control,version:++current.version,value:control.value};
        });
        const status=form.querySelector('[role=status]');
        status.textContent='';
        forms.set(form,(forms.get(form)??Promise.resolve()).then(async()=>{
            try {
                const response=await fetch(form.action,{method:'POST',headers:{Accept:'application/json'},body,keepalive:true});
                const result=await response.json().catch(()=>null);
                if (!response.ok || !result?.saved) {
                    throw new Error(result?.error??(response.status===401?'Session expirée. Recharge la fiche.':'Enregistrement indisponible.'));
                }
                for (const {control,version,value} of snapshots)
                    if (state(control).version===version && control.value===value) mark(control,'bg-success');
                const zoneList=document.getElementById(form.dataset.zoneList);
                if (form.isConnected && zoneList) updDiv(zoneList,form.dataset.zoneListUrl);
            } catch (error) {
                for (const {control,version,value} of snapshots) {
                    if (state(control).version!==version || control.value!==value) continue;
                    mark(control,'bg-danger');
                    status.textContent=error.message;
                }
            }
        }));
    }

    $(document).on('focusin','form[data-lab-autosave] :input',function () {
        if (!this.matches(fieldSelector) || fields.has(this)) return;
        state(this).last=this.value;
        if (this.matches('select,input[type=number]')) return;
        $(this).typing({start:()=>mark(this,'bg-warning'),stop:()=>save(this)});
    });

    // Also handle paste, dictation and mobile keyboards without key events.
    $(document).on('input','form[data-lab-autosave] input[type=text],form[data-lab-autosave] textarea',function (event) {
        if (!event.originalEvent?.isComposing) schedule(this);
    }).on('change','form[data-lab-autosave] :input',function () {
        if (this.matches(fieldSelector)) save(this);
    }).on('submit','form[data-lab-autosave]',function (event) {
        event.preventDefault();
        if (document.activeElement?.form===this && document.activeElement.matches(fieldSelector))
            save(document.activeElement);
    });
})(window.jQuery);
