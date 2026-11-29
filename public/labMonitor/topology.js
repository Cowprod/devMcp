'use strict';

(() => {
    const sites = document.getElementById('mapSites');
    const summary = document.getElementById('mapSummary');
    const area = document.getElementById('labMap');
    const details = document.getElementById('mapDetails');
    const jobs = document.getElementById('mapJobs');
    const canvas = document.getElementById('mapEdges');
    const live = document.getElementById('mapLive');
    const legend = document.getElementById('mapLegend');
    const buttons = Array.from(document.querySelectorAll('[data-layer]'));
    const active = new Set(['queued', 'preparing', 'leased', 'claimed', 'running']);
    const states = {queued:'En file',preparing:'Préparation',leased:'Réservée',claimed:'Prise en charge',running:'En cours',
        succeeded:'Réussie',failed:'Échec',cancelled:'Annulée',expired:'Expirée',timed_out:'Délai dépassé',uncertain:'Indéterminée'};
    const format = new Intl.NumberFormat('fr-FR', {maximumFractionDigits:1});
    const clock = new Intl.DateTimeFormat('fr-FR',{dateStyle:'short',timeStyle:'short'});
    let snapshot = JSON.parse(document.getElementById('topologyInitial').textContent);
    let selected = snapshot.centre ?? snapshot.nodes[0]?.id;
    let layer = 'traffic';
    const elements = new Map();

    function node(tag, cls, value) {
        const el = document.createElement(tag);
        el.className = cls;
        if (value !== undefined) el.textContent = value;
        return el;
    }
    function time(value) {
        if (!value) return '—';
        const at = Date.parse(value.includes('T') ? value : value.replace(' ', 'T') + 'Z');
        return Number.isNaN(at) ? '—' : clock.format(at);
    }
    function metric(machine, name) { return machine?.metrics?.[name]?.value; }
    function gib(value) { return value===undefined ? '—' : format.format(value / 1024 ** 3) + ' Gio'; }
    function state(item) { return item.machine?.state ?? (item.observed?.state ? 'Constat ' + item.observed.state : 'Non supervisé'); }

    function peripherals(machine) {
        const usb=(machine?.host?.facts.devices??[]).filter(device=>device.type==='USB');
        const android=(machine?.android?.devices??[]).map(device=>({...device,type:'Android'}));
        return [...android,...usb];
    }

    function renderNode(item, children) {
        const wrap = node('div','lab-node-wrapper');
        const button = node('button','lab-node');
        button.type='button';
        button.setAttribute('aria-pressed', String(item.id===selected));
        const label = node('span','lab-node-main');
        const dot = node('span','lab-dot' + (item.machine?.state==='En ligne'?' live':item.machine?.state==='Hors ligne'?' offline':''));
        dot.setAttribute('aria-hidden','true');
        label.append(dot,node('span','',item.label));
        const cpu=metric(item.machine,'cpu_percent');
        const ram=metric(item.machine,'memory_used');
        const free=metric(item.machine,'disk_free');
        const deviceCount=peripherals(item.machine).length;
        const info=[state(item)];
        if (cpu!==undefined) info.push('CPU '+format.format(cpu)+' %');
        if (ram!==undefined) info.push('RAM '+gib(ram));
        if (free!==undefined) info.push('Libre '+gib(free));
        if (deviceCount) info.push(deviceCount+' périph.');
        button.append(label,node('span','d-block lab-small lab-muted',info.join(' · ')));
        button.addEventListener('click',() => {
            selected=item.id;
            for (const [id, el] of elements) el.setAttribute('aria-pressed',String(id===selected));
            renderDetails();
            if (window.matchMedia('(max-width: 900px)').matches) details.scrollIntoView({block:'nearest'});
        });
        elements.set(item.id,button);
        wrap.append(button);
        const nested=children.get(item.id)??[];
        const attached=peripherals(item.machine);
        if (nested.length || attached.length) {
            const group=node('div','lab-children');
            for (const child of nested) group.append(renderNode(child,children));
            for (const device of attached.slice(0,5))
                group.append(node('span','lab-small lab-muted',device.type+' · '+device.name));
            if (attached.length>5) group.append(node('span','lab-small lab-muted','+'+(attached.length-5)+' périphériques dans la fiche'));
            wrap.append(group);
        }
        return wrap;
    }

    function renderDetails() {
        const item=snapshot.nodes.find(item=>item.id===selected);
        if (!item) return;
        const machine=item.machine;
        const host=machine?.host;
        const facts=host?.facts??{};
        const fields=node('dl','mb-0');
        function field(label, values) {
            fields.append(node('dt','',label));
            const dd=node('dd','');
            if (Array.isArray(values) && values.length) {
                const list=node('ul','');
                values.forEach(value=>list.append(node('li','',value)));
                dd.append(list);
            } else {
                dd.textContent=Array.isArray(values)?'—':(values??'—');
            }
            fields.append(dd);
        }
        field('État',state(item));
        if (item.observed) field('Constat d’infrastructure',time(item.observed.at));
        if (machine) {
            field('Dernière mesure',time(machine.sample));
            field('Dernier contact agent',time(machine.ping));
            const os=[facts.os??machine.registry_os,facts.architecture??machine.registry_architecture].filter(Boolean).join(' · ');
            field('Système',os||null);
            if (machine.agent_version) field('Version de l’agent',machine.agent_version);
            const cpu=metric(machine,'cpu_percent');
            field('CPU',[facts.cpu,cpu===undefined?null:format.format(cpu)+' %'].filter(Boolean).join(' · ')||null);
            const ram=metric(machine,'memory_used');
            const total=metric(machine,'memory_total');
            field('Mémoire',total===undefined?null:(ram===undefined?gib(total)+' au total':gib(ram)+' sur '+gib(total)));
            const disk=metric(machine,'disk_total');
            const free=metric(machine,'disk_free');
            field('Disque racine',disk===undefined?null:gib(free)+' libres sur '+gib(disk));
            field('GPU',(facts.gpus??[]).map(gpu=>gpu.name + (gpu.usage===undefined?'':' · '+format.format(gpu.usage)+' %')
                + (gpu.vram_total===undefined?'':' · VRAM '+gib(gpu.vram_used)+' / '+gib(gpu.vram_total))));
            field('Températures',(facts.temperatures??[]).map(sensor=>sensor.label+' · '+format.format(sensor.celsius)+' °C'));
            field('Adresses IP',(facts.addresses??[]).map(ip=>ip.interface+' · '+ip.address+'/'+ip.prefix));
            field('Périphériques',peripherals(machine).map(device=>[
                device.type+' · '+device.name,
                device.os?'Android '+device.os:null,
                device.battery==null?null:device.battery+' % batterie',
                device.storage==null?null:format.format(device.storage)+' Go libres',
                device.state,
            ].filter(Boolean).join(' · ')));
            if (machine.android) field('Dernier inventaire ADB',time(machine.android.at));
            field('Observations système et périphériques',time(host?.at));
        } else if (item.note) field('Inventaire',item.note);
        details.replaceChildren(node('h2','h5 mb-1',item.label),node('span','lab-small lab-muted',item.kind),fields);
    }

    function renderEdges() {
        const bounds=area.getBoundingClientRect();
        if (bounds.width===0 || bounds.height===0) return;
        const ratio=window.devicePixelRatio || 1;
        canvas.width=Math.round(bounds.width*ratio);
        canvas.height=Math.round(bounds.height*ratio);
        const context=canvas.getContext('2d');
        context.scale(ratio,ratio);
        const links=layer==='work'
            ? [...new Set(snapshot.jobs.filter(job=>job.node&&active.has(job.state)).map(job=>job.node))].map(id=>[snapshot.centre,id])
            : snapshot.traffic.filter(traffic=>traffic.node&&traffic.bytes>0).map(traffic=>[traffic.node,snapshot.centre]);
        for (const [source,target] of links) {
            if (!elements.has(source) || !elements.has(target) || source===target) continue;
            const a=elements.get(source).getBoundingClientRect();
            const b=elements.get(target).getBoundingClientRect();
            const y0=a.top+a.height/2-bounds.top, y1=b.top+b.height/2-bounds.top;
            const sameColumn=Math.abs(a.left-b.left)<75;
            const x0=(sameColumn || a.left>b.left?a.left:a.right)-bounds.left;
            const x1=(sameColumn || a.left<b.left?b.left:b.right)-bounds.left;
            const mid=sameColumn?Math.max(2,Math.min(x0,x1)-6):(x0+x1)/2;
            context.strokeStyle=layer==='work'?'#64dcff':'#c7a5ff';
            context.fillStyle=context.strokeStyle;
            context.lineWidth=2;
            context.setLineDash(layer==='traffic'?[5,4]:[]);
            context.beginPath();
            context.moveTo(x0,y0);context.lineTo(mid,y0);context.lineTo(mid,y1);context.lineTo(x1,y1);
            context.stroke();
            context.setLineDash([]);
            context.beginPath();
            const sign=mid<x1?-1:1;
            context.moveTo(x1,y1);context.lineTo(x1+sign*7,y1-4);context.lineTo(x1+sign*7,y1+4);context.closePath();
            context.fill();
        }
    }

    function render() {
        const focused=[...elements].find(([,el])=>el===document.activeElement)?.[0];
        elements.clear();
        const children=new Map();
        for (const item of snapshot.nodes) {
            if (!item.parent) continue;
            if (!children.has(item.parent)) children.set(item.parent,[]);
            children.get(item.parent).push(item);
        }
        const panels=snapshot.sites.map(site=>{
            const section=node('section','lab-site');
            section.append(node('h2','mb-2',site.label));
            const list=node('div','lab-root-list');
            snapshot.nodes.filter(item=>item.site===site.id&&!item.parent).forEach(item=>list.append(renderNode(item,children)));
            section.append(list);
            return section;
        });
        sites.replaceChildren(...panels);
        if (focused) elements.get(focused)?.focus({preventScroll:true});
        const figures=[
            [snapshot.nodes.filter(item=>item.machine?.state==='En ligne').length,'Machines en ligne'],
            [snapshot.jobs.filter(job=>active.has(job.state)).length,'Tâches actives'],
            [snapshot.nodes.reduce((total,item)=>total+(item.machine?.android?.devices?.length??0),0),'Appareils ADB observés'],
        ];
        summary.replaceChildren(...figures.map(([count,label])=>{
            const cell=node('div','lab-panel');cell.append(node('strong','',String(count)),node('span','',label));return cell;
        }));
        if (layer==='traffic') {
            legend.textContent=snapshot.traffic.length
                ? snapshot.traffic.map(link=>link.source+' · '+format.format(link.bytes/1024)+' Kio reçus').join(' / ')
                : 'Aucune collecte HTTPS reçue sur la dernière heure.';
        } else {
            legend.textContent=snapshot.jobs.some(job=>job.node&&active.has(job.state))
                ? 'Les traits indiquent des tâches actives.' : 'Aucune tâche active entre les équipements de la carte.';
        }
        jobs.replaceChildren(...(snapshot.jobs.length?snapshot.jobs.slice(0,12).map(job=>{
            const flow=node('div','lab-job');
            flow.append(node('strong','',snapshot.nodes.find(item=>item.id===snapshot.centre)?.label+' → '+(job.target??'Destination inconnue')),
                node('span','d-block lab-small lab-muted',(job.project??'Projet inconnu')+' · '+job.action+' · '+(states[job.state]??job.state)+' · '+time(job.finished_at??job.started_at??job.created_at)));
            return flow;
        }):[node('p','lab-muted','Aucune activité récente.')]));
        renderDetails();
        requestAnimationFrame(renderEdges);
    }
    for (const button of buttons) button.addEventListener('click',()=>{
        layer=button.dataset.layer;
        for (const peer of buttons) peer.setAttribute('aria-pressed',String(peer===button));
        render();
    });
    new ResizeObserver(renderEdges).observe(area);
    render();
    const stream=new EventSource('/lab-monitor/topology/stream');
    stream.onmessage=event=>{ snapshot=JSON.parse(event.data); live.textContent='Direct connecté';render(); };
    stream.onerror=()=>{ live.textContent='Reconnexion au direct…'; };
})();
