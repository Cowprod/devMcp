'use strict';

(() => {
    document.addEventListener('change',event=>{
        if (event.target.id==='planPicker' && event.target.value!=='null')
            location.assign('/lab-monitor/plans?selection='+encodeURIComponent(event.target.value));
    });
    const canvas=document.getElementById('planCanvas'), form=document.getElementById('planGeometry');
    if (!canvas) return;
    const place=document.getElementById('planPlace');
    const equipment=()=>document.getElementById('planEquipment').value;
    const status=document.getElementById('planStatus');
    const model=JSON.parse(document.getElementById('planInitial').textContent);
    const columns={x:'N_X',y:'N_Y',width:'N_WIDTH',height:'N_HEIGHT',rotation:'N_ROTATION'};
    let placing=false, selected=null, drag=null, pending=false;

    function draw(piece,position) {
        piece.style.left=position.x+'%';
        piece.style.top=position.y+'%';
        piece.style.width=position.width+'%';
        piece.style.height=position.height+'%';
        piece.style.transform='rotate('+position.rotation+'deg)';
    }

    async function save(position,extra={}) {
        const values=Object.fromEntries(Object.entries(columns).map(([field,name])=>[name,String(position[field])]));
        const body=new URLSearchParams({section:'planItem',item:position.token??'',csrf:model.csrf,...values,...extra});
        pending=true;
        status.textContent='Enregistrement…';
        try {
            const r=await fetch('/lab-monitor/inventory/save',{method:'POST',headers:{Accept:'application/json'},body});
            const response=await r.json();
            if (!r.ok || !response.saved) throw new Error(response.error??'Enregistrement indisponible.');
            status.textContent='Plan enregistré.';
            return true;
        } catch (error) {
            status.textContent=error.message;
            return false;
        } finally {pending=false;}
    }

    function select(position,piece) {
        selected={position,piece};
        form.hidden=false;
        for (const key of Object.keys(columns)) form.elements[key].value=position[key];
        for (const button of canvas.querySelectorAll('button')) button.setAttribute('aria-pressed',String(button.parentNode===piece));
    }

    function render() {
        canvas.replaceChildren(...model.positions.map(position=>{
            const piece=document.createElement('div'), button=document.createElement('button');
            piece.className='lab-plan-piece';
            button.className='btn btn-secondary p-1';
            button.type='button';
            button.textContent=position.label;
            button.title=position.label;
            button.setAttribute('aria-pressed','false');
            draw(piece,position);
            piece.append(button);
            button.addEventListener('click',event=>{event.stopPropagation();select(position,piece);});
            button.addEventListener('pointerdown',event=>{
                if (placing || pending || event.button!==0) return;
                select(position,piece);
                const bounds=canvas.getBoundingClientRect();
                drag={button,piece,position,bounds,pointer:event.pointerId,x:event.clientX,y:event.clientY,newPosition:position};
                button.setPointerCapture(event.pointerId);
            });
            button.addEventListener('pointermove',event=>{
                if (drag?.button!==button || event.pointerId!==drag.pointer) return;
                drag.newPosition={...position,
                    x:Math.max(0,Math.min(100-position.width,position.x+(event.clientX-drag.x)*100/drag.bounds.width)),
                    y:Math.max(0,Math.min(100-position.height,position.y+(event.clientY-drag.y)*100/drag.bounds.height))};
                draw(piece,drag.newPosition);
            });
            button.addEventListener('pointerup',async event=>{
                if (drag?.button!==button || event.pointerId!==drag.pointer) return;
                const next=drag.newPosition;
                drag=null;
                if ((Math.abs(next.x-position.x)+Math.abs(next.y-position.y))<.25) {draw(piece,position);return;}
                next.x=Number(next.x.toFixed(1));next.y=Number(next.y.toFixed(1));
                if (await save(next)) Object.assign(position,next);
                draw(piece,position);select(position,piece);
            });
            button.addEventListener('pointercancel',()=>{drag=null;draw(piece,position);});
            return piece;
        }));
    }

    place.addEventListener('submit',event=>{
        event.preventDefault();
        if (equipment()==='null' || pending) return;
        placing=true;
        canvas.classList.add('placing');
        status.textContent='Clique sur la grille pour choisir la position.';
        canvas.focus();
    });
    async function add(x,y) {
        const placed=await save({x,y,width:16,height:11,rotation:0},{N_PLN_ID:model.plan,N_EQU_ID:equipment()});
        if (placed) location.reload();
    }
    canvas.addEventListener('click',event=>{
        if (!placing || pending) return;
        const bounds=canvas.getBoundingClientRect();
        const x=Math.max(0,Math.min(84,Math.round((event.clientX-bounds.left)*100/bounds.width)));
        const y=Math.max(0,Math.min(89,Math.round((event.clientY-bounds.top)*100/bounds.height)));
        add(x,y);
    });
    canvas.addEventListener('keydown',event=>{
        if (event.key==='Escape') {placing=false;canvas.classList.remove('placing');return;}
        if (event.target===canvas && (event.key==='Enter'||event.key===' ') && placing && !pending) {
            event.preventDefault();
            add(42,44);
        }
    });
    form.addEventListener('submit',async event=>{
        event.preventDefault();
        if (!selected || pending) return;
        const {position,piece}=selected;
        const next={...position,...Object.fromEntries(Object.keys(columns).map(field=>[field,Number(form.elements[field].value)]))};
        if (await save(next)) {Object.assign(position,next);draw(piece,position);}
    });
    document.getElementById('planArchive').addEventListener('click',async()=>{
        if (!selected || pending) return;
        if (await save(selected.position,{archive:'1'})) location.reload();
    });
    render();
})();
