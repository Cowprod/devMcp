'use strict';

(() => {
    const byId = id => document.getElementById(id);
    const area = byId('labMap');
    const viewport = byId('mapViewport');
    const canvas = byId('mapEdges');
    const details = byId('mapDetails');
    const controls = byId('mapFilters');
    const journal = byId('mapActivityFilters');
    const dialog = byId('mapPreferences');
    const buttons = Array.from(document.querySelectorAll('[data-layer]'));
    const active = new Set(['queued','preparing','leased','claimed','running']);
    const running = new Set(['claimed','running']);
    const errors = new Set(['failed','expired','timed_out','uncertain']);
    const states = {queued:'En file',preparing:'Préparation',leased:'Réservée',claimed:'Prise en charge',running:'En cours',
        succeeded:'Réussie',failed:'Échec',cancelled:'Annulée',expired:'Expirée',timed_out:'Délai dépassé',uncertain:'Indéterminée'};
    const palette = {
        hosting:['#91a5bc','Hébergement VM',[]], physical:['#55d6a1','Connexion physique',[]],
        virtual:['#7daaff','Liaison virtuelle',[4,4]], declared:['#bdc9d6','Relation déclarée',[2,5]],
        observed:['#68e6cf','Appareil observé par ADB',[3,3]], traffic:['#c7a5ff','Collecte HTTPS',[5,5]],
        work:['#64dcff','Tâche devMCP',[8,5]],
    };
    const defaultPrefs = {sites:true,details:true,activity:true,telemetry:true,alerts:true,order:'sites-first',density:'normal',
        vm:true,peripherals:true,networks:true,metrics:true,offline:true,unmonitored:true,layer:'overview',zoom:100};
    const storageKey = 'devmcp.lab.layout.v2';
    let prefs = {...defaultPrefs};
    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || '{}');
        for (const [key,value] of Object.entries(defaultPrefs))
            if (typeof saved[key]===typeof value) prefs[key]=saved[key];
    } catch {}
    const number = new Intl.NumberFormat('fr-FR',{maximumFractionDigits:1});
    const clock = new Intl.DateTimeFormat('fr-FR',{dateStyle:'short',timeStyle:'medium'});
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let data = JSON.parse(byId('topologyInitial').textContent);
    let selected = data.centre ?? data.nodes[0]?.id;
    let site = '', search = '';
    let mapLinks = [];
    let geometry = [];
    let scene = null;
    const elements = new Map();

    function element(tag,cls,value) {
        const el=document.createElement(tag);
        el.className=cls;
        if (value!==undefined) el.textContent=value;
        return el;
    }
    function date(value) {
        return value?Date.parse(value.includes('T')?value:value.replace(' ','T')+'Z'):NaN;
    }
    function time(value) {
        const timestamp=date(value);
        return Number.isFinite(timestamp)?clock.format(timestamp):'—';
    }
    function anchor(label,url,cls='') {
        const link=element('a',cls,label);
        link.href=url;
        return link;
    }
    function save() {
        try { localStorage.setItem(storageKey,JSON.stringify(prefs)); } catch {}
    }
    function value(item,key) { return item.machine?.metrics?.[key]?.value; }
    function gib(value) { return value==null?'—':number.format(value/1024**3)+' Gio'; }
    function status(item) {
        return item.adbLive?'Connecté ADB':item.state==='Non supervisé'&&item.disposition!=='in_service'?
            (item.dispositionLabel??item.state):item.state;
    }
    function kind(item) { return item.kind.toLowerCase(); }
    function ip(item) {
        const addresses=item.machine?.host?.facts.addresses??[];
        return addresses.find(a=>a.address.includes('.') && a.interface.startsWith('zt')) ??
            addresses.find(a=>a.address.includes('.') && !a.address.startsWith('127.') && a.interface!=='lo');
    }
    function rate(value) {
        if (value==null) return '—';
        return value>=1000000?number.format(value/1000000)+' Mo/s':number.format(value/1000)+' ko/s';
    }
    function network(item) {
        const rx=value(item,'network_rx_bytes_second'), tx=value(item,'network_tx_bytes_second');
        return rx==null && tx==null?null:'↓ '+rate(rx)+' · ↑ '+rate(tx);
    }
    function percent(used,total) { return used==null||!total?null:100*used/total; }
    function selectItem(id) {
        selected=id;
        for (const [key,el] of elements) el.setAttribute('aria-pressed',String(key===id));
        renderDetails();
        if (prefs.details && window.matchMedia('(max-width: 690px)').matches)
            details.scrollIntoView({block:'nearest'});
    }

    function applyPrefs() {
        const page=area.closest('.lab-topology'), layout=area.closest('.lab-layout');
        page.classList.toggle('compact',prefs.density==='compact');
        layout.classList.toggle('details-first',prefs.order==='details-first');
        layout.classList.toggle('no-sites',!prefs.sites);
        layout.classList.toggle('no-side',!prefs.details&&!prefs.telemetry&&!prefs.alerts);
        byId('mapSitePanel').hidden=!prefs.sites;
        details.hidden=!prefs.details;
        byId('mapTelemetry').hidden=!prefs.telemetry;
        byId('mapAlerts').hidden=!prefs.alerts;
        details.parentElement.hidden=!prefs.details&&!prefs.telemetry&&!prefs.alerts;
        byId('mapActivity').hidden=!prefs.activity;
        prefs.zoom=Math.max(75,Math.min(175,prefs.zoom));
        area.style.width=prefs.zoom>100?prefs.zoom+'%':'100%';
        area.style.fontSize=Math.min(1.2,prefs.zoom/100)+'rem';
        page.classList.toggle('compact',prefs.density==='compact'||prefs.zoom<100);
        for (const key of ['sites','details','activity','telemetry','alerts'])
            dialog.querySelector(`[name=${key}]`).checked=prefs[key];
        for (const key of ['order','density'])
            dialog.querySelector(`[name=${key}]`).value=prefs[key];
        for (const key of ['vm','peripherals','networks','metrics','offline','unmonitored'])
            controls.elements[key].checked=prefs[key];
        for (const button of buttons)
            button.setAttribute('aria-pressed',String(button.dataset.layer===prefs.layer));
    }

    function labelFor(id) { return data.nodes.find(item=>item.id===id)?.label; }
    function renderDetails() {
        const item=data.nodes.find(item=>item.id===selected);
        if (!item) {details.replaceChildren(element('p','mb-0','Sélectionne un équipement.'));return;}
        const machine=item.machine, facts=machine?.host?.facts??{};
        const fields=element('dl','mb-2');
        function field(label,values) {
            if (values==null || values==='' || (Array.isArray(values)&&!values.length)) return;
            fields.append(element('dt','',label));
            const dd=element('dd','');
            if (Array.isArray(values)) {
                const list=element('ul','');
                for (const value of values) list.append(element('li','',value));
                dd.append(list);
            } else dd.textContent=values;
            fields.append(dd);
        }
        field('Localisation',[item.siteLabel,item.zoneLabel].filter(Boolean).join(' / '));
        field('État',status(item));
        field('Situation',item.dispositionLabel);
        field('Propriétaire',item.owner);
        field('Utilisateur',item.user);
        field('Matériel',[item.brand,item.model].filter(Boolean).join(' · '));
        field('Description',item.description);
        field('Services',item.services.map(service=>[service.name,service.protocol,service.port].filter(Boolean).join(' · ')));
        if (item.adb) {
            field('Dernier relevé ADB',time(item.adb.at));
            field('Système',item.adb.os?'Android '+item.adb.os:null);
            field('Batterie',item.adb.battery==null?null:item.adb.battery+' %');
            field('Stockage disponible',item.adb.storage==null?null:number.format(item.adb.storage)+' Go');
        }
        if (machine) {
            field('Dernière mesure',machine.sample?time(machine.sample):null);
            field('Dernier relevé Proxmox',machine.proxmox?time(machine.proxmox.at):null);
            field('Dernier contact agent',machine.ping?time(machine.ping):null);
            field('Version de l’agent',machine.agent_version);
            field('Système',[facts.os??machine.registry_os,facts.architecture??machine.registry_architecture].filter(Boolean).join(' · '));
            const cpu=value(item,'cpu_percent'), ram=value(item,'memory_used'), total=value(item,'memory_total');
            field('CPU',[facts.cpu,cpu==null?null:number.format(cpu)+' %'].filter(Boolean).join(' · '));
            field('Mémoire',total==null?null:ram==null?gib(total)+' au total':gib(ram)+' sur '+gib(total));
            const disk=value(item,'disk_total');
            field('Disque racine',disk==null?null:gib(value(item,'disk_free'))+' libres sur '+gib(disk));
            field('GPU',(facts.gpus??[]).map(gpu=>gpu.name + (gpu.usage==null?'':' · '+number.format(gpu.usage)+' %')
                + (gpu.vram_total==null?'':' · VRAM '+gib(gpu.vram_used)+' / '+gib(gpu.vram_total))));
            field('Températures',(facts.temperatures??[]).map(sensor=>sensor.label+' · '+number.format(sensor.celsius)+' °C'));
            field('Débit réseau mesuré',network(item));
            field('Interfaces et IP',(facts.addresses??[]).map(ip=>ip.interface+' · '+ip.address+'/'+ip.prefix));
            field('Périphériques',[
                ...(facts.devices??[]).map(device=>device.type+' · '+device.name),
                ...(machine.android?.devices??[]).map(device=>'ADB · '+device.name+' · '+device.state),
            ]);
        }
        const relationships=data.relations.filter(rel=>rel.from===item.id||rel.to===item.id);
        field('Relations',relationships.map(rel=>rel.from===item.id?
            rel.name+' → '+labelFor(rel.to):(rel.inverse??rel.name)+' ← '+labelFor(rel.from)));
        field('Alertes actives',data.alerts.filter(alert=>alert.node===item.id).map(alert=>alert.label));
        field('Tâches en cours',data.jobs.filter(job=>job.node===item.id&&active.has(job.state))
            .map(job=>(job.project??'')+' · '+job.action+' · '+(states[job.state]??job.state)));
        const links=element('div','d-flex gap-2 flex-wrap mt-2');
        links.append(anchor('Modifier la fiche','/lab-monitor/inventory?section=equipment&edit='+encodeURIComponent(item.edit),'btn btn-sm btn-secondary'));
        if (machine) links.append(anchor('Historique des mesures','/lab-monitor/?equipment='+encodeURIComponent(item.history)+'#historyTitle','btn btn-sm btn-secondary'));
        const related=element('div','d-flex flex-wrap gap-2 mb-2');
        for (const link of item.links) related.append(anchor(link.name,link.url,'btn btn-sm btn-dark'));
        details.replaceChildren(element('h2','h5 mb-1',item.label),element('p','small lab-muted mb-1',item.kind),fields,related,links);
    }

    function card(item,children) {
        const wrapper=element('div','lab-node-wrapper');
        const button=element('button','lab-node');
        button.type='button';
        button.setAttribute('aria-pressed',String(item.id===selected));
        const current=status(item);
        const title=element('span','lab-node-main');
        const dot=element('span','lab-dot'+ (['En ligne','Connecté ADB'].includes(current)?' live':current==='Hors ligne'?' offline':''));
        dot.setAttribute('aria-hidden','true');
        title.append(dot,element('span','',item.label));
        const info=[item.kind,current];
        if (ip(item)) info.push(ip(item).address);
        if (prefs.metrics && item.machine) {
            const cpu=value(item,'cpu_percent'), ram=percent(value(item,'memory_used'),value(item,'memory_total'));
            const gpu=item.machine.host?.facts.gpus?.find(card=>card.usage!=null||card.vram_total!=null);
            const temperatures=item.machine.host?.facts.temperatures??[];
            if (cpu!=null) info.push('CPU '+number.format(cpu)+' %');
            if (ram!=null) info.push('RAM '+number.format(ram)+' %');
            if (gpu?.usage!=null) info.push('GPU '+number.format(gpu.usage)+' %');
            if (gpu?.vram_total!=null) info.push('VRAM '+gib(gpu.vram_used)+' / '+gib(gpu.vram_total));
            if (temperatures.length) info.push(number.format(Math.max(...temperatures.map(t=>t.celsius)))+' °C');
            if (network(item)) info.push(network(item));
            if (item.machine.sample) info.push('Mesure '+time(item.machine.sample));
        }
        const job=data.jobs.find(job=>job.node===item.id&&running.has(job.state));
        if (job) info.push(job.action);
        button.append(title,element('span','d-block lab-small lab-muted',info.join(' · ')));
        button.addEventListener('click',()=>selectItem(item.id));
        wrapper.append(button);
        elements.set(item.id,button);
        const nested=children.get(item.id)??[];
        const usb=prefs.peripherals?item.machine?.host?.facts.devices??[]:[];
        if (nested.length || usb.length) {
            const group=element('div','lab-children');
            nested.forEach(child=>group.append(card(child,children)));
            for (const device of usb) {
                const attached=element('button','btn btn-sm btn-dark text-start',device.type+' · '+device.name);
                attached.type='button';
                attached.addEventListener('click',()=>selectItem(item.id));
                group.append(attached);
            }
            wrapper.append(group);
        }
        return wrapper;
    }

    function filtered(item) {
        if (site && item.site!==site) return false;
        if (search && !(item.label+' '+item.kind+' '+(ip(item)?.address??'')).toLowerCase().includes(search)) return false;
        if (!prefs.vm && kind(item).includes('virtuelle')) return false;
        if (!prefs.peripherals && /tablette|téléphone|périphérique|imprimante/.test(kind(item))) return false;
        if (!prefs.networks && /switch|routeur|réseau|wi-fi/.test(kind(item))) return false;
        if (!prefs.offline && item.state==='Hors ligne') return false;
        return prefs.unmonitored || item.state!=='Non supervisé' || item.adbLive;
    }

    function renderSites() {
        const option=byId('mapSiteFilter');
        const hideFocus=document.activeElement===option;
        if (!hideFocus) {
            option.replaceChildren(new Option('Tous les sites',''),...data.sites.map(s=>new Option(s.label,s.id)));
            option.value=site;
        }
        const panel=byId('mapSiteList');
        const activeSite=panel.contains(document.activeElement)?document.activeElement.dataset.site:undefined;
        panel.replaceChildren(...[{id:'',label:'Tous les sites'},...data.sites].map(group=>{
            const count=group.id?data.nodes.filter(item=>item.site===group.id).length:data.nodes.length;
            const button=element('button','btn btn-sm btn-secondary lab-site-filter',group.label+' · '+count);
            button.type='button';
            button.dataset.site=group.id;
            button.setAttribute('aria-pressed',String(site===group.id));
            button.addEventListener('click',()=>{site=group.id;render();});
            return button;
        }));
        if (activeSite!==undefined) [...panel.children].find(el=>el.dataset.site===activeSite)?.focus({preventScroll:true});
    }

    function renderMap() {
        const focused=[...elements].find(([,el])=>el===document.activeElement)?.[0];
        elements.clear();
        const items=data.nodes.filter(filtered);
        const ids=new Set(items.map(item=>item.id));
        const children=new Map();
        const roots=items.filter(item=>{
            if (!item.parent || !ids.has(item.parent)) return true;
            if (!children.has(item.parent)) children.set(item.parent,[]);
            children.get(item.parent).push(item);
            return false;
        });
        function zoneContents(group,zoneId) {
            const list=element('div','lab-root-list');
            for (const item of roots.filter(item=>item.site===group.id&&item.zone===zoneId))
                list.append(card(item,children));
            for (const zone of data.zones.filter(zone=>zone.site===group.id&&zone.parent===zoneId)) {
                const field=element('section','lab-zone');
                field.append(element('h3','h6',zone.label),zoneContents(group,zone.id));
                list.append(field);
            }
            return list;
        }
        byId('mapSites').replaceChildren(...data.sites.filter(group=>!site||site===group.id).map(group=>{
            const section=element('section','lab-site');
            const contents=zoneContents(group,null);
            section.append(element('h2','mb-2',group.label),contents.children.length?contents:
                element('p','small lab-muted mb-0','Aucun équipement affiché.'));
            return section;
        }));
        if (focused) elements.get(focused)?.focus({preventScroll:true});
        updateLinks();
        requestAnimationFrame(measureEdges);
    }

    function updateLinks() {
        const visible=edge=>edge.from!==edge.to && elements.has(edge.from)&&elements.has(edge.to);
        const layer=prefs.layer;
        const work=[...new Set(data.jobs.filter(job=>running.has(job.state)).map(job=>job.node))]
            .map(to=>({from:data.centre,to,kind:'work',animated:true}));
        const traffic=data.traffic.filter(link=>link.bytes>0).map(link=>({
            from:link.node,to:data.centre,kind:'traffic',animated:Date.now()-date(link.last)<120000,
        }));
        mapLinks=[
            ...(['overview','relations'].includes(layer)?data.relations.filter(edge=>edge.kind!=='planned'):[]),
            ...(['overview','traffic'].includes(layer)?traffic:[]),
            ...(['overview','work'].includes(layer)?work:[]),
        ].filter(visible);
        const kinds=[...new Set(mapLinks.map(edge=>edge.kind))];
        const legend=byId('mapLegend');
        legend.replaceChildren(...kinds.map(kind=>{
            const [color,name]=palette[kind]??palette.declared;
            const el=element('span','',name);
            el.style.setProperty('--edge',color);
            return el;
        }));
        if (!kinds.length && layer!=='none') legend.textContent='Aucun flux visible avec ces filtres.';
        if (traffic.some(visible)&&['overview','traffic'].includes(layer)) {
            const bytes=data.traffic.reduce((sum,link)=>sum+link.bytes,0);
            legend.append(element('small','d-block w-100 lab-muted',number.format(bytes/1024)+' Kio de télémétrie reçus sur la dernière heure'));
        }
    }

    function measureEdges() {
        const rect=viewport.getBoundingClientRect();
        const map=area.getBoundingClientRect();
        const bounds={left:rect.left+viewport.clientLeft,top:rect.top+viewport.clientTop,
            width:viewport.clientWidth,height:viewport.clientHeight};
        canvas.style.left=(bounds.left-map.left)+'px';
        canvas.style.top=(bounds.top-map.top)+'px';
        canvas.style.width=bounds.width+'px';
        canvas.style.height=bounds.height+'px';
        const ratio=window.devicePixelRatio||1;
        if (canvas.width!==Math.round(bounds.width*ratio)) canvas.width=Math.round(bounds.width*ratio);
        if (canvas.height!==Math.round(bounds.height*ratio)) canvas.height=Math.round(bounds.height*ratio);
        scene={ratio,width:bounds.width,height:bounds.height};
        geometry=mapLinks.map(edge=>{
            const a=elements.get(edge.from).getBoundingClientRect();
            const b=elements.get(edge.to).getBoundingClientRect();
            const y0=a.top+a.height/2-bounds.top, y1=b.top+b.height/2-bounds.top;
            const aligned=Math.abs(a.left-b.left)<70;
            const x0=(aligned || a.left>b.left?a.left:a.right)-bounds.left;
            const x1=(aligned || a.left<b.left?b.left:b.right)-bounds.left;
            const mid=aligned?Math.max(3,Math.min(x0,x1)-8):(x0+x1)/2;
            return {edge,x0,y0,x1,y1,mid};
        });
        paintEdges(performance.now());
    }

    function paintEdges(now) {
        if (!scene?.width || !scene.height) return;
        const ctx=canvas.getContext('2d');
        ctx.setTransform(scene.ratio,0,0,scene.ratio,0,0);
        ctx.clearRect(0,0,scene.width,scene.height);
        for (const {edge,x0,y0,x1,y1,mid} of geometry) {
            const [color,,dash]=palette[edge.kind]??palette.declared;
            ctx.strokeStyle=color;ctx.fillStyle=color;ctx.lineWidth=edge.animated?2.5:1.5;
            ctx.lineDashOffset=edge.animated&&!motion.matches?-now/45:0;
            ctx.setLineDash(dash);
            ctx.beginPath();ctx.moveTo(x0,y0);ctx.lineTo(mid,y0);ctx.lineTo(mid,y1);ctx.lineTo(x1,y1);ctx.stroke();
            ctx.setLineDash([]);
            if (edge.kind!=='hosting') {
                const dx=mid<x1?-6:6;
                ctx.beginPath();ctx.moveTo(x1,y1);ctx.lineTo(x1+dx,y1-3);ctx.lineTo(x1+dx,y1+3);ctx.fill();
            }
        }
    }

    function figures() {
        const counts=Object.fromEntries(['En ligne','Hors ligne','Inconnu'].map(state=>[state,data.nodes.filter(item=>item.state===state).length]));
        const adb=data.nodes.find(item=>item.id===data.centre)?.machine?.android;
        const items=[
            [data.nodes.length,'Équipements'],[counts['En ligne']+' / '+counts['Hors ligne']+' / '+counts.Inconnu,'En ligne / hors ligne / inconnus'],
            [data.nodes.filter(item=>item.machine?.agent_live).length,'Agents disponibles'],
            [data.alerts.length,'Alertes actives'],[data.jobs.filter(job=>active.has(job.state)).length,'Tâches actives'],
            [adb?.fresh?adb.devices.filter(item=>item.state==='device').length:'—','Android connectés'],
        ];
        byId('mapSummary').replaceChildren(...items.map(([count,label])=>{
            const panel=element('div','lab-panel');panel.append(element('strong','',count),element('span','',label));return panel;
        }));
    }

    function telemetry() {
        const panel=byId('mapTelemetry');
        const fresh=data.nodes.filter(item=>item.machine?.sample && Date.now()-date(item.machine.sample)<180000);
        function mean(values) {
            const valid=values.filter(v=>v!=null);
            return valid.length?number.format(valid.reduce((sum,v)=>sum+v,0)/valid.length)+' % · '+valid.length+' machines':'—';
        }
        const list=element('dl','mb-0');
        const measured=fresh.filter(item=>network(item));
        const rows=[
            ['CPU',mean(fresh.map(item=>value(item,'cpu_percent')))],
            ['RAM',mean(fresh.map(item=>percent(value(item,'memory_used'),value(item,'memory_total'))))],
            ['Disque racine',mean(fresh.map(item=>{
                const free=value(item,'disk_free'),total=value(item,'disk_total');
                return free==null||total==null?null:percent(total-free,total);
            }))],
            ['Débits cumulés des VM mesurées',measured.length?
                '↓ '+rate(measured.reduce((s,item)=>s+(value(item,'network_rx_bytes_second')??0),0))
                +' · ↑ '+rate(measured.reduce((s,item)=>s+(value(item,'network_tx_bytes_second')??0),0))
                +' · '+measured.length+' VM':'—'],
        ];
        for (const [label,v] of rows) list.append(element('dt','small lab-muted',label),element('dd','small',v));
        panel.replaceChildren(element('h2','h5','Télémétrie'),list);
    }

    function renderJournal() {
        const name=journal.elements.machine.value.trim().toLowerCase(), project=journal.elements.project.value.trim().toLowerCase();
        const event=journal.elements.event.value;
        const matchesNode=id=>!site||data.nodes.find(item=>item.id===id)?.site===site;
        const tasks=data.jobs.filter(job=>!['inventory','infrastructure','alerts'].includes(event) &&
            (!name||(job.target??'').toLowerCase().includes(name)) && (!project||(job.project??'').toLowerCase().includes(project)) &&
            matchesNode(job.node) && (!event||(event==='active'?active.has(job.state):event==='error'?errors.has(job.state):job.state===event)))
            .map(job=>({title:(labelFor(data.centre)??'devMCP')+' → '+(labelFor(job.node)??job.target??'Destination inconnue'),
                at:job.finished_at??job.started_at??job.created_at, detail:[job.project,job.action,states[job.state]??job.state]}));
        const labels={inventory_created:'Fiche créée',inventory_updated:'Fiche modifiée',inventory_archived:'Fiche archivée',
            machine_online:'Machine démarrée',machine_offline:'Machine arrêtée',address_changed:'Adresses IP modifiées',
            usb_attached:'Périphérique USB connecté',usb_detached:'Périphérique USB déconnecté',
            alert_opened:'Alerte ouverte',alert_closed:'Alerte résolue'};
        const events=(data.events??[]).filter(item=>!project && matchesNode(item.node) &&
            (!name||(labelFor(item.node)??item.details.label??'').toLowerCase().includes(name)) &&
            (!event||(event==='inventory'?item.type.startsWith('inventory_'):event==='alerts'?item.type.startsWith('alert_'):
                event==='infrastructure'&&!/^(inventory|alert)_/.test(item.type))))
            .map(item=>({title:labels[item.type]??item.type,at:item.at,detail:[
                labelFor(item.node)??item.details.label,
                /^(usb|alert)_/.test(item.type)?item.details.label:null,
                item.details.actor,
                ...(item.details.added??[]).map(address=>'+ '+address),
                ...(item.details.removed??[]).map(address=>'− '+address),
            ]}));
        const entries=[...tasks,...events].sort((a,b)=>date(b.at)-date(a.at));
        byId('mapJobs').replaceChildren(...(entries.length?entries.slice(0,16).map(item=>{
            const div=element('div','lab-job');
            div.append(element('strong','',item.title),element('span','d-block lab-small lab-muted',
                [...item.detail,time(item.at)].filter(Boolean).join(' · ')));
            return div;
        }):[element('p','lab-muted mb-0','Aucune activité pour ces filtres.')]));
    }

    function renderAlerts() {
        const panel=byId('mapAlerts');
        panel.replaceChildren(element('h2','h5','Alertes actives'));
        for (const alert of data.alerts) {
            const entry=element('p','small mb-2');
            entry.append(element('strong','',labelFor(alert.node)??'Équipement'),element('span','d-block',
                alert.label+(alert.value==null?'':' · '+number.format(alert.value)+' '+alert.unit)));
            panel.append(entry);
        }
        if (!data.alerts.length) panel.append(element('p','small lab-muted mb-0','Aucune alerte ouverte.'));
    }

    function render() {
        byId('mapUpdated').textContent='Actualisé '+time(data.refreshed);
        renderSites();figures();renderMap();renderDetails();telemetry();renderAlerts();renderJournal();
    }
    function updatePrefs() { save();applyPrefs();render(); }
    byId('mapConfigure').addEventListener('click',()=>dialog.showModal());
    dialog.addEventListener('change',event=>{
        const input=event.target;
        prefs[input.name]=input.type==='checkbox'?input.checked:input.value;
        updatePrefs();
    });
    byId('mapReset').addEventListener('click',()=>{prefs={...defaultPrefs};updatePrefs();});
    controls.addEventListener('submit',event=>event.preventDefault());
    journal.addEventListener('submit',event=>event.preventDefault());
    controls.addEventListener('input',event=>{
        const input=event.target;
        if (input.name==='site') {site=input.value;render();}
        else if (input.name==='search') {search=input.value.trim().toLowerCase();renderMap();}
        else if (input.type==='checkbox') {prefs[input.name]=input.checked;updatePrefs();}
    });
    journal.addEventListener('input',renderJournal);
    for (const button of buttons) button.addEventListener('click',()=>{prefs.layer=button.dataset.layer;updatePrefs();});
    byId('mapZoomIn').addEventListener('click',()=>{prefs.zoom=Math.min(175,prefs.zoom+25);updatePrefs();});
    byId('mapZoomOut').addEventListener('click',()=>{prefs.zoom=Math.max(75,prefs.zoom-25);updatePrefs();});
    byId('mapRecenter').addEventListener('click',()=>{
        prefs.zoom=100;site='';search='';controls.elements.search.value='';
        viewport.scrollTo(0,0);updatePrefs();
    });
    viewport.addEventListener('scroll',measureEdges,{passive:true});
    new ResizeObserver(measureEdges).observe(viewport);
    setInterval(()=>{if (!document.hidden && !motion.matches && geometry.some(link=>link.edge.animated)) paintEdges(performance.now());},100);
    applyPrefs();
    render();
    const stream=new EventSource('/lab-monitor/topology/stream');
    stream.onmessage=event=>{
        data=JSON.parse(event.data);
        byId('mapLive').textContent='Direct connecté';
        render();
    };
    stream.onerror=()=>{byId('mapLive').textContent='Reconnexion au direct…';};
})();
