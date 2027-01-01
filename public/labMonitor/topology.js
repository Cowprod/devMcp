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
        hosting:['--soft','Hébergement VM',[]], physical:['--physical','Connexion physique',[]],
        virtual:['--accent','Liaison virtuelle',[4,4]], declared:['--soft','Relation déclarée',[2,5]],
        observed:['--observed','Appareil observé par ADB',[3,3]], traffic:['--traffic','Collecte HTTPS',[5,5]],
        work:['--work','Tâche distribuée par devMCP',[10,7]], proxy:['--proxy','Reverse proxy',[9,3]],
    };
    const defaultPrefs = {sites:true,details:true,activity:true,telemetry:true,alerts:true,health:true,machines:true,storage:true,order:'sites-first',density:'normal',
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
    const compactScreen=window.matchMedia('(max-width: 690px)');
    const shortClock=new Intl.DateTimeFormat('fr-FR',{timeStyle:'medium'});
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let data = JSON.parse(byId('topologyInitial').textContent);
    let selected = null;
    let site = '', zoneFilter = '', search = '';
    let showDetails = false;
    let taskRoute = null;
    let mapLinks = [];
    let geometry = [];
    let scene = null;
    let edgeFrame = null;
    const elements = new Map();

    function element(tag,cls,value) {
        const el=document.createElement(tag);
        el.className=cls;
        if (value!==undefined) el.textContent=value;
        return el;
    }
    function icon(name,cls='') {
        const graphic=element('i','fa-solid fa-'+name+' '+cls);
        graphic.setAttribute('aria-hidden','true');
        return graphic;
    }
    function heading(title,graphic) {
        const h=element('h2','lab-panel-title');
        h.append(icon(graphic),document.createTextNode(title));
        return h;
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
        const probe=item.networkProbe;
        if (probe?.fresh) return probe.service+(probe.reachable?' joignable':' injoignable');
        return item.adbLive?'Connecté ADB':item.state==='Non supervisé'&&item.disposition!=='in_service'?
            (item.dispositionLabel??item.state):item.state;
    }
    function testsOf(item) { return (data.checks??[]).filter(test=>test.node===item.id); }
    function kind(item) { return item.kind.toLowerCase(); }
    function ip(item) {
        if (item.managementIp) return {address:item.managementIp};
        const addresses=item.machine?.host?.facts.addresses??[];
        if (item.networkProbe?.fresh && item.networkProbe.ips.length)
            return {address:item.networkProbe.ips[0]};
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
    function recent(item,key) {
        const metric=item.machine?.metrics?.[key];
        return metric && Date.now()-date(metric.at)<180000 && item.state==='En ligne'?metric.value:null;
    }
    function usedDisk(item) {
        const free=recent(item,'disk_free'), total=recent(item,'disk_total');
        return free==null||!total?null:100*(total-free)/total;
    }
    function gpuUsage(item) {
        const usage=recent(item,'gpu_percent');
        if (usage!=null) return usage;
        const host=item.machine?.host;
        if (!host || Date.now()-date(host.at)>=180000) return null;
        const values=host.facts.gpus.map(gpu=>gpu.usage).filter(value=>value!=null);
        return values.length?Math.max(...values):null;
    }
    function temperature(item) {
        const reading=recent(item,'temp_celsius');
        if (reading!=null) return reading;
        const host=item.machine?.host;
        const sensors=host?.facts.temperatures??[];
        return host && Date.now()-date(host.at)<180000 && sensors.length?Math.max(...sensors.map(sensor=>sensor.celsius)):null;
    }
    function selectItem(id) {
        selected=id;
        for (const [key,el] of elements) el.setAttribute('aria-pressed',String(key===id));
        renderDetails();
        if (!details.hidden && compactScreen.matches)
            details.scrollIntoView({block:'nearest'});
    }

    function reveal(id) {
        if (!elements.has(id)) return false;
        selectItem(id);
        elements.get(id).scrollIntoView({block:'center',inline:'center'});
        elements.get(id).focus({preventScroll:true});
        return true;
    }
    document.addEventListener('lab:show',event=>{ if (reveal(event.detail)) event.preventDefault(); });

    function applyPrefs() {
        const page=area.closest('.lab-topology');
        area.closest('.lab-map-row').classList.toggle('details-first',prefs.order==='details-first');
        byId('mapSitePanel').hidden=!prefs.sites;
        byId('mapHealth').hidden=!prefs.health;
        byId('mapHealth').parentElement.hidden=!prefs.sites&&!prefs.health;
        byId('mapMachines').hidden=!prefs.machines;
        byId('mapTelemetry').hidden=!prefs.telemetry;
        byId('mapAlerts').hidden=!prefs.alerts;
        byId('mapStorage').hidden=!prefs.storage;
        byId('mapTelemetry').parentElement.hidden=!prefs.telemetry&&!prefs.alerts&&!prefs.storage;
        byId('mapActivity').hidden=!prefs.activity;
        prefs.zoom=Math.max(75,Math.min(175,prefs.zoom));
        area.style.width=prefs.zoom>100?prefs.zoom+'%':'100%';
        area.style.fontSize=Math.min(1.2,prefs.zoom/100)+'rem';
        page.classList.toggle('compact',prefs.density==='compact'||prefs.zoom<100);
        for (const key of ['sites','details','activity','telemetry','alerts','health','machines','storage'])
            dialog.querySelector(`[name=${key}]`).checked=prefs[key];
        for (const key of ['order','density'])
            dialog.querySelector(`[name=${key}]`).value=prefs[key];
        for (const key of ['vm','peripherals','networks','metrics','offline','unmonitored'])
            controls.elements[key].checked=prefs[key];
        byId('mapLayerCompact').value=prefs.layer;
        for (const button of buttons)
            button.setAttribute('aria-pressed',String(button.dataset.layer===prefs.layer));
    }

    function labelFor(id) { return data.nodes.find(item=>item.id===id)?.label; }
    function percentageReading(numerator,denominator) {
        if (!numerator || !denominator || denominator.value<=0 || numerator.value<0 || numerator.value>denominator.value)
            return null;
        return {value:100*numerator.value/denominator.value,
            at:date(numerator.at)<date(denominator.at)?numerator.at:denominator.at};
    }

    function storageReading(metrics) {
        const free=percentageReading(metrics.disk_free,metrics.disk_total);
        return free?{value:100-free.value,at:free.at}:null;
    }

    // Proxmox gives the assigned amounts; an agent only sees what its system can use.
    function cpuAmount(item) {
        const cpus=item.allocated?.cpus;
        return cpus==null?null:number.format(cpus)+(kind(item).includes('hyperviseur')?' threads':' vCPU');
    }
    function memoryAmount(item) {
        const memory=item.allocated?.memory??value(item,'memory_total');
        return memory==null?null:gib(memory);
    }
    function assigned(item,amount) {
        return amount!=null && item.allocated && !kind(item).includes('hyperviseur')?amount+' attribués':amount;
    }

    function volumeReadings(item) {
        const host=item.machine?.host;
        return (host?.facts.volumes??[]).map(volume=>[
            volume.mount==='/'?'Disque système':volume.mount,
            'hard-drive',{value:100*(1-volume.free/volume.total),at:host.at},'disk','%',
            gib(volume.free)+' libres sur '+gib(volume.total),
        ]);
    }

    function deviceReadings(item) {
        const metrics=item.machine?.metrics??{};
        const battery=metrics.battery_percent??(item.adb?.battery==null?null:{value:item.adb.battery,at:item.adb.at});
        return [
            ['Batterie','battery-half',battery,'teal'],
            ['Stockage utilisé','hard-drive',storageReading(metrics),'disk'],
            ['RAM utilisée','memory',percentageReading(metrics.memory_used,metrics.memory_total),'ram'],
        ].filter(([, , reading])=>Number.isFinite(reading?.value));
    }

    function machineReadings(item) {
        const metrics=item.machine?.metrics??{};
        return [
            ['CPU','microchip',metrics.cpu_percent,'cpu','%',assigned(item,cpuAmount(item))],
            ['RAM utilisée','memory',percentageReading(metrics.memory_used,metrics.memory_total),'ram','%',assigned(item,memoryAmount(item))],
            ...(volumeReadings(item).length?[]:[['Disque système','hard-drive',storageReading(metrics),'disk']]),
            ['GPU','display',metrics.gpu_percent,'purple'],
            ['Temp. max','temperature-half',metrics.temp_celsius,'red','°C'],
        ].filter(([, , reading])=>Number.isFinite(reading?.value));
    }

    function staleReading(at) {
        const timestamp=date(at);
        return !Number.isFinite(timestamp) || date(data.refreshed)-timestamp>=180000;
    }

    function equipmentGauges(readings) {
        const block=element('div','lab-gauges lab-equipment-gauges');
        for (const [label,graphic,reading,tone,unit='%',caption] of readings) {
            const at=date(reading.at);
            const stale=staleReading(reading.at);
            const card=gauge(label,graphic,reading.value,0,tone,unit,caption?(stale?caption+' · Dernier relevé':caption):(stale?'Dernier relevé':'Relevé récent'));
            if (Number.isFinite(at)) {
                card.title='Mesuré le '+time(reading.at);
                card.querySelector('[role=meter]').setAttribute('aria-description',card.title);
            }
            if (stale) card.classList.add('lab-equipment-reading-stale');
            block.append(card);
        }
        return block.childElementCount?block:null;
    }

    function positionLink(item,classes) {
        const link=anchor('','/lab-monitor/location?equipment='+encodeURIComponent(item.edit),classes);
        link.title='Afficher la position GPS récente';
        link.setAttribute('aria-label','Afficher la position GPS de '+item.label);
        link.append(icon('location-dot'));
        return link;
    }

    function proxmoxLink(item,classes,label='') {
        const link=anchor(label,item.managementUrl,classes);
        link.title='Ouvrir Proxmox pour '+item.label;
        link.setAttribute('aria-label',link.title);
        link.target='_blank';
        link.rel='noopener noreferrer';
        link.prepend(icon('arrow-up-right-from-square',label?'me-1':''));
        return link;
    }

    function runningJobs(id) {
        return data.jobs.filter(job=>job.node===id&&running.has(job.state));
    }

    function jobSpinner() {
        const spinner=element('span','spinner-border spinner-border-sm lab-job-spinner');
        spinner.setAttribute('aria-hidden','true');
        return spinner;
    }

    function leaveTaskRoute() {
        const {left,top}=taskRoute;
        taskRoute=null;
        if (document.activeElement===byId('mapCloseTaskRoute')) viewport.focus({preventScroll:true});
        requestAnimationFrame(()=>viewport.scrollTo(left,top));
    }

    function currentJobPanel(jobs) {
        if (!jobs.length) return null;
        const job=jobs[0];
        const panel=element('div','lab-current-job');
        const text=element('div','lab-current-job-text');
        const label=[job.project,job.action].filter(Boolean).join(' · ');
        const others=jobs.length>1?' · +'+(jobs.length-1):'';
        text.append(element('strong','d-block',label),element('span','lab-muted',(states[job.state]??job.state)+others));
        panel.append(jobSpinner(),text);
        if (job.routeKey && job.origin && job.origin!==job.node && data.nodes.some(node=>node.id===job.origin)) {
            const locate=element('button','btn btn-sm btn-dark ms-sm-auto','Voir le trajet');
            locate.type='button';
            locate.addEventListener('click',()=>{
                taskRoute={key:job.routeKey,from:job.origin,to:job.node,
                    left:taskRoute?.left??viewport.scrollLeft,top:taskRoute?.top??viewport.scrollTop};
                renderMap();
                viewport.scrollTo(0,0);
                area.closest('.lab-map-area').scrollIntoView({block:'start'});
                byId('mapCloseTaskRoute').focus({preventScroll:true});
            });
            panel.append(locate);
        }
        return panel;
    }

    function renderDetails() {
        const item=data.nodes.find(item=>item.id===selected);
        details.hidden=!prefs.details || !item;
        if (details.hidden) {
            details.replaceChildren();
            return;
        }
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
        field('Adresse de gestion Proxmox',item.managementIp);
        field('Services',item.services.map(service=>[service.name,service.protocol,service.port].filter(Boolean).join(' · ')));
        if (item.networkProbe) {
            const probe=item.networkProbe;
            field('Service réseau',probe.service+' · TCP '+probe.port);
            field('Adresses relevées',probe.ips);
            field('Vérifié',time(probe.at));
        }
        if (item.deviceReporting) {
            const battery=value(item,'battery_percent'), batteryTemp=value(item,'battery_temperature_celsius');
            const signal=value(item,'wifi_rssi_dbm'), charging=value(item,'charging'), link=value(item,'wifi_link_mbps');
            const reported=facts.mobile??{};
            const cpuTime=machine?.metrics?.app_cpu_time_ms_delta;
            const cpuInterval=machine?.metrics?.app_cpu_interval_ms;
            const appCpu=cpuTime?.at===cpuInterval?.at && cpuInterval?.value>0?100*cpuTime.value/cpuInterval.value:null;
            field('CPU de l’application',appCpu==null?null:number.format(appCpu)+' % d’un cœur');
            field('Dernière télémétrie reçue',machine?.received?time(machine.received):null);
            field('Déclencheur du dernier relevé',machine?.collectionTrigger);
            field('Modèle relevé',[reported.manufacturer,reported.model].filter(Boolean).join(' · '));
            field('Application de télémétrie',reported.app_version);
            field('Niveau API Android',reported.android_api);
            field('Batterie',battery==null?null:number.format(battery)+' %');
            field('Température batterie',batteryTemp==null?null:number.format(batteryTemp)+' °C');
            field('Charge',charging==null?null:charging?'En cours':'Inactive');
            field('Réseau',reported.network_transport);
            field('Signal Wi-Fi',signal==null?null:number.format(signal)+' dBm');
            field('Liaison Wi-Fi',link==null?null:number.format(link)+' Mbit/s');
        } else if (item.adb) {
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
            const given=[cpuAmount(item),item.allocated?.memory==null?null:gib(item.allocated.memory)+' de RAM'].filter(Boolean).join(' · ');
            if (kind(item).includes('hyperviseur')) {
                const guests=data.nodes.filter(node=>node.parent===item.id&&node.allocated&&node.state==='En ligne');
                const sum=key=>guests.reduce((total,node)=>total+(node.allocated[key]??0),0);
                field('Capacité',given);
                field('Attribué aux VM allumées',guests.length?number.format(sum('cpus'))+' vCPU · '+gib(sum('memory'))+' de RAM':null);
            } else field('Ressources attribuées',given);
            field('Mémoire',total==null?null:ram==null?gib(total)+' au total':gib(ram)+' sur '+gib(total));
            const disk=value(item,'disk_total');
            field(item.deviceReporting?'Stockage interne':'Disque racine',disk==null?null:gib(value(item,'disk_free'))+' libres sur '+gib(disk));
            field('GPU',(facts.gpus??[]).map(gpu=>gpu.name + (gpu.usage==null?'':' · '+number.format(gpu.usage)+' %')
                + (gpu.vram_total==null?'':' · VRAM '+gib(gpu.vram_used)+' / '+gib(gpu.vram_total))));
            const activity=gpuUsage(item);
            field('Activité GPU',activity==null?null:number.format(activity)+' %');
            const sensors=(facts.temperatures??[]).map(sensor=>sensor.label+' · '+number.format(sensor.celsius)+' °C');
            const hottest=temperature(item);
            field('Températures',sensors.length?sensors:hottest==null?null:number.format(hottest)+' °C (maximum des sondes disponibles)');
            field('Débit réseau mesuré',network(item));
            field('Interfaces et IP',(facts.addresses??[]).map(ip=>ip.interface+' · '+ip.address+'/'+ip.prefix));
            field('Périphériques',[
                ...(facts.devices??[]).map(device=>device.type+' · '+device.name),
                ...(machine.android?.devices??[]).map(device=>'ADB · '+device.name+' · '+device.state),
            ]);
        }
        const served=rel=>rel.kind==='proxy'?' : '+rel.note:'';
        const relationships=data.relations.filter(rel=>rel.from===item.id||rel.to===item.id);
        field('Relations',relationships.map(rel=>rel.from===item.id?
            rel.name+' → '+labelFor(rel.to)+served(rel):(rel.inverse??rel.name)+' ← '+labelFor(rel.from)+served(rel)));
        field('Alertes actives',LabAlerts.on(data.alerts,item.id).map(LabAlerts.describe));
        field('Tâches en cours',data.jobs.filter(job=>job.node===item.id&&active.has(job.state))
            .map(job=>(job.project??'')+' · '+job.action+' · '+(states[job.state]??job.state)));
        const links=element('div','d-flex gap-2 flex-wrap mt-2');
        if (item.managementUrl) links.append(proxmoxLink(item,'btn btn-sm btn-dark','Ouvrir Proxmox'));
        if (item.edit) links.append(anchor('Modifier la fiche','/lab-monitor/inventory?section=equipment&edit='+encodeURIComponent(item.edit),'btn btn-sm btn-secondary'));
        if (machine && item.history) links.append(anchor('Historique des mesures','/lab-monitor/?equipment='+encodeURIComponent(item.history)+'#historyTitle','btn btn-sm btn-secondary'));
        const related=element('div','d-flex flex-wrap gap-2 mb-2');
        for (const link of item.links) related.append(anchor(link.name,link.url,'btn btn-sm btn-dark'));
        const title=element('div','lab-equipment-heading');
        const name=element('div','');
        name.append(element('h2','lab-panel-title mb-0',item.label),element('div','small lab-muted',item.kind));
        title.append(icon(deviceIcon(item),'lab-equipment-icon'),name);
        if (item.positionRecent) title.append(positionLink(item,'btn btn-sm btn-dark text-success ms-auto'));
        const restoreCloseFocus=document.activeElement?.id==='mapCloseDetails';
        const close=element('button','btn btn-sm btn-secondary ms-auto');
        close.id='mapCloseDetails';
        close.type='button';
        close.title='Fermer la fiche';
        close.setAttribute('aria-label',close.title);
        close.append(icon('xmark'));
        close.addEventListener('click',()=>{
            selectItem(null);
            (elements.get(item.id)??viewport).focus({preventScroll:true});
        });
        title.append(close);
        const technical=element('details','lab-details-expander');
        technical.open=showDetails;
        technical.addEventListener('toggle',()=>{if (technical.isConnected) showDetails=technical.open;});
        technical.append(element('summary','small','Détails techniques'),fields,related);
        const readings=item.deviceReporting||item.adb?deviceReadings(item):machineReadings(item);
        const meters=equipmentGauges(readings);
        const volumeMeters=item.deviceReporting||item.adb?null:equipmentGauges(volumeReadings(item));
        if (volumeMeters) {
            volumeMeters.classList.add('lab-volume-gauges');
            volumeMeters.prepend(element('h3','h6 lab-volume-heading','Volumes de stockage'));
        }
        const tests=testsOf(item);
        const testList=tests.length?element('ul','lab-tests'):null;
        for (const test of tests) {
            const row=element('li','is-'+test.status), words=element('span','');
            words.append(element('strong','',test.name),element('small','d-block lab-muted',LabAlerts.check(test)));
            row.append(icon({ok:'circle-check',down:'circle-xmark',failing:'rotate',paused:'pause'}[test.status]??'hourglass-half'),words);
            testList.append(row);
        }
        const currentJob=currentJobPanel(runningJobs(item.id));
        details.replaceChildren(title,...[currentJob,testList,meters,volumeMeters].filter(Boolean),technical,links);
        if (restoreCloseFocus) close.focus({preventScroll:true});
    }

    function card(item,children) {
        const wrapper=element('div','lab-node-wrapper');
        const button=element('button','lab-node');
        button.type='button';
        button.setAttribute('aria-pressed',String(item.id===selected));
        const current=status(item);
        const title=element('span','lab-node-main');
        const dot=element('span','lab-dot'+ (['En ligne','Connecté ADB'].includes(current) || (item.networkProbe?.fresh&&item.networkProbe.reachable)
            ?' live':current==='Hors ligne' || (item.networkProbe?.fresh&&!item.networkProbe.reachable)?' offline':''));
        dot.setAttribute('aria-hidden','true');
        dot.title=current;
        title.append(icon(deviceIcon(item),'lab-node-icon'),element('span','lab-node-label',item.label),dot);
        button.append(title);
        button.setAttribute('aria-label',item.label+' · '+item.kind+' · '+current);
        if (ip(item)) button.append(element('span','lab-node-ip',ip(item).address));
        if (prefs.metrics && (item.machine || item.adb)) {
            const chips=element('span','lab-chips');
            const hasDeviceReadings=item.deviceReporting||item.adb;
            const readings=hasDeviceReadings
                ? deviceReadings(item).map(([label,graphic,reading,tone])=>[label,graphic,reading.value,'%',tone,reading.at])
                : [
                    ['CPU','microchip',recent(item,'cpu_percent'),'%','cpu',null,cpuAmount(item)],
                    ['RAM','memory',percent(recent(item,'memory_used'),recent(item,'memory_total')),'%','ram',null,memoryAmount(item)],
                    ['GPU','display',gpuUsage(item),'%','purple'],
                    ['Température','temperature-half',temperature(item),'°C','disk'],
                ];
            const descriptions=[];
            for (const [label,graphic,reading,unit,tone,at,amount] of readings) {
                if (reading==null && amount==null) continue;
                const stale=hasDeviceReadings && staleReading(at);
                const chip=element('span','lab-chip tone-'+tone+(stale?' lab-chip-stale':''));
                chip.title=[label,reading==null?null:number.format(reading)+' '+unit,assigned(item,amount??null)].filter(Boolean).join(' · ')
                    +(hasDeviceReadings&&Number.isFinite(date(at))?' · Relevé du '+time(at):'');
                descriptions.push(chip.title);
                chip.append(icon(graphic),document.createTextNode([reading==null?null:number.format(Math.round(reading))+' '+unit,amount].filter(Boolean).join(' · ')));
                if (stale) chip.append(icon('clock'));
                chips.append(chip);
            }
            if (chips.childElementCount) {
                button.append(chips);
                if (hasDeviceReadings) button.setAttribute('aria-description',descriptions.join(' · '));
            }
        }
        const mark=LabAlerts.mark(data.alerts,item.id);
        if (mark) {
            title.insertBefore(mark,dot);
            const level=LabAlerts.level(data.alerts,item.id);
            button.classList.toggle('is-alert',level!=='info');
            button.classList.toggle('is-critical',level==='critical');
            button.classList.toggle('is-absent',level==='info');
            button.setAttribute('aria-label',button.getAttribute('aria-label')+' · '+mark.getAttribute('aria-label'));
        }
        const jobs=runningJobs(item.id);
        if (jobs.length) {
            const summary=jobs.length===1?'1 tâche en cours':jobs.length+' tâches en cours';
            const spinner=jobSpinner();
            spinner.title=summary+' · '+jobs.map(job=>job.action).join(', ');
            title.append(spinner);
            button.setAttribute('aria-label',button.getAttribute('aria-label')+' · '+summary);
        }
        button.addEventListener('click',()=>selectItem(item.id));
        wrapper.append(button);
        if (item.positionRecent || item.managementUrl) {
            const actions=element('div','lab-node-actions');
            if (item.positionRecent) actions.append(positionLink(item,'lab-node-action lab-node-position'));
            if (item.managementUrl) actions.append(proxmoxLink(item,'lab-node-action lab-node-proxmox'));
            wrapper.classList.add('lab-node-has-actions');
            wrapper.append(actions);
        }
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

    function deviceIcon(item) {
        const type=kind(item);
        if (/hyperviseur|serveur/.test(type)) return 'server';
        if (/virtuelle|conteneur/.test(type)) return 'cube';
        if (/tablette|téléphone/.test(type)) return 'mobile-screen-button';
        if (/routeur|réseau|switch|wi-fi/.test(type)) return 'network-wired';
        if (type==='nas') return 'hard-drive';
        if (type.includes('imprimante')) return 'print';
        if (type.includes('ordinateur')) return 'computer';
        return 'microchip';
    }

    function filtered(item) {
        if (site && item.site!==site) return false;
        if (search && !(item.label+' '+item.kind+' '+(ip(item)?.address??'')).toLowerCase().includes(search)) return false;
        if (!prefs.vm && kind(item).includes('virtuelle')) return false;
        if (!prefs.peripherals && /tablette|téléphone|périphérique|imprimante/.test(kind(item))) return false;
        if (!prefs.networks && /switch|routeur|réseau|wi-fi/.test(kind(item))) return false;
        if (!prefs.offline && item.state==='Hors ligne') return false;
        return prefs.unmonitored || item.state!=='Non supervisé' || item.adbLive || item.networkProbe?.fresh;
    }

    function setSite(id) {
        taskRoute=null;
        if (site!==id) zoneFilter='';
        site=id;
        render();
    }

    function renderZoneFilter() {
        const select=byId('mapZoneFilter');
        const options=[['','Toutes les zones']];
        function addZones(group,parent,prefix) {
            for (const zone of data.zones.filter(zone=>zone.site===group.id&&zone.parent===parent)) {
                const label=prefix+zone.label;
                options.push([zone.id,label]);
                addZones(group,zone.id,label+' › ');
            }
        }
        for (const group of data.sites.filter(group=>!site||group.id===site))
            addZones(group,null,site?'':group.label+' › ');
        if (!options.some(([id])=>id===zoneFilter)) zoneFilter='';
        if (select.options.length!==options.length || options.some(([id,label],index)=>
            select.options[index].value!==id || select.options[index].text!==label))
            select.replaceChildren(...options.map(([id,label])=>new Option(label,id)));
        select.value=zoneFilter;
        select.disabled=options.length===1;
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
            const button=element('button','lab-site-filter');
            button.type='button';
            const label=element('span','lab-site-name',group.label);
            button.append(icon(group.id==='unplaced'?'cloud':group.id?'building':'layer-group'),label,element('span','lab-site-count',count));
            button.dataset.site=group.id;
            button.setAttribute('aria-pressed',String(site===group.id));
            button.addEventListener('click',()=>setSite(group.id));
            return button;
        }));
        if (activeSite!==undefined) [...panel.children].find(el=>el.dataset.site===activeSite)?.focus({preventScroll:true});
    }

    function renderMap() {
        const focused=[...elements].find(([,el])=>el===document.activeElement)?.[0];
        elements.clear();
        if (taskRoute && !runningJobs(taskRoute.to).some(job=>job.routeKey===taskRoute.key)) leaveTaskRoute();
        const route=taskRoute;
        const scope=!route&&zoneFilter;
        const zoneById=new Map(data.zones.map(zone=>[zone.id,zone]));
        const nodeById=new Map(data.nodes.map(item=>[item.id,item]));
        const zonesInScope=new Set();
        if (scope) {
            zonesInScope.add(scope);
            for (const id of zonesInScope)
                for (const zone of data.zones.filter(zone=>zone.parent===id))
                    zonesInScope.add(zone.id);
        }
        function location(item) {
            const parent=nodeById.get(item.parent);
            return item.zone ?? (parent?.site===item.site ? parent.zone : null);
        }
        const items=data.nodes.filter(item=>route?item.id===route.from||item.id===route.to:
            filtered(item)&&(!scope||zonesInScope.has(location(item))));
        const sitesWithEndpoints=new Set(items.map(item=>item.site));
        byId('mapTaskRoute').hidden=!route;
        byId('mapTaskRouteLabel').textContent=route?labelFor(route.from)+' → '+labelFor(route.to):'';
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
            for (const item of roots.filter(item=>item.site===group.id&&(scope?location(item):item.zone)===zoneId))
                list.append(card(item,children));
            for (const zone of data.zones.filter(zone=>zone.site===group.id&&zone.parent===zoneId)) {
                const contents=zoneContents(group,zone.id);
                if ((route||scope) && !contents.childElementCount && zone.id!==scope) continue;
                const field=element('section','lab-zone');
                field.append(element('h3','h6',zone.label),contents);
                list.append(field);
            }
            return list;
        }
        const visibleSite=scope?zoneById.get(scope)?.site:site;
        byId('mapSites').replaceChildren(...data.sites.filter(group=>route?sitesWithEndpoints.has(group.id):
            !visibleSite||visibleSite===group.id).map(group=>{
            const section=element('section','lab-site');
            const contents=zoneContents(group,null);
            section.append(element('h2','mb-2',group.label));
            if (contents.childElementCount) section.append(contents);
            if (scope ? !sitesWithEndpoints.has(group.id) : !contents.childElementCount)
                section.append(element('p','small lab-muted mb-0','Aucun équipement affiché.'));
            return section;
        }));
        if (focused) elements.get(focused)?.focus({preventScroll:true});
        updateLinks();
        scheduleEdgeMeasurement();
    }

    function updateLinks() {
        const visible=edge=>edge.from!==edge.to && elements.has(edge.from)&&elements.has(edge.to);
        const layer=taskRoute?'work':prefs.layer;
        const work=new Map();
        for (const job of data.jobs) {
            const edge={from:job.origin,to:job.node,kind:'work',animated:true};
            if (running.has(job.state) && visible(edge)) work.set(edge.from+':'+edge.to,edge);
        }
        const traffic=data.traffic.filter(link=>link.bytes>0).map(link=>({
            from:link.node,to:data.centre,kind:'traffic',animated:Date.now()-date(link.last)<120000,
        }));
        mapLinks=[
            ...(['overview','relations'].includes(layer)?data.relations.filter(edge=>!['planned','proxy'].includes(edge.kind)):[]),
            ...(['overview','proxy'].includes(layer)?data.relations.filter(edge=>edge.kind==='proxy'):[]),
            ...(['overview','traffic'].includes(layer)?traffic:[]),
            ...(['overview','work'].includes(layer)?work.values():[]),
        ].filter(visible);
        const kinds=[...new Set(mapLinks.map(edge=>edge.kind))];
        const legend=byId('mapLegend');
        legend.replaceChildren(...kinds.map(kind=>{
            const [color,name]=palette[kind]??palette.declared;
            const el=element('span','',name);
            el.style.setProperty('--edge','var('+color+')');
            return el;
        }));
        if (!kinds.length && layer!=='none') legend.textContent='Aucun flux visible avec ces filtres.';
        if (traffic.some(visible)&&['overview','traffic'].includes(layer)) {
            const bytes=data.traffic.reduce((sum,link)=>sum+link.bytes,0);
            legend.append(element('small','d-block w-100 lab-muted',number.format(bytes/1024)+' Kio de télémétrie reçus sur la dernière heure'));
        }
    }

    document.addEventListener('lab:theme',()=>paintEdges(performance.now()));

    function scheduleEdgeMeasurement() {
        if (edgeFrame===null) edgeFrame=requestAnimationFrame(()=>{
            edgeFrame=null;
            measureEdges();
        });
    }

    function measureEdges() {
        const rect=viewport.getBoundingClientRect();
        const top=Math.max(rect.top+viewport.clientTop,0);
        const height=Math.max(0,Math.min(rect.top+viewport.clientTop+viewport.clientHeight,window.innerHeight)-top);
        if (!height) {
            scene=null;
            canvas.style.height='0px';
            return;
        }
        // Keep the drawing surface within the visible part of the full-height map.
        const map=area.getBoundingClientRect();
        const bounds={left:rect.left+viewport.clientLeft,top,width:viewport.clientWidth,height};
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
        const ctx=canvas.getContext('2d'), inks=getComputedStyle(document.documentElement);
        ctx.setTransform(scene.ratio,0,0,scene.ratio,0,0);
        ctx.clearRect(0,0,scene.width,scene.height);
        for (const {edge,x0,y0,x1,y1,mid} of geometry) {
            const [ink,,dash]=palette[edge.kind]??palette.declared, color=inks.getPropertyValue(ink);
            const work=edge.kind==='work';
            ctx.lineCap=work?'round':'butt';
            ctx.beginPath();ctx.moveTo(x0,y0);ctx.lineTo(mid,y0);ctx.lineTo(mid,y1);ctx.lineTo(x1,y1);
            if (work) {
                ctx.setLineDash([]);
                ctx.strokeStyle=inks.getPropertyValue('--ground');ctx.lineWidth=8;
                ctx.stroke();
            }
            ctx.strokeStyle=color;ctx.fillStyle=color;ctx.lineWidth=work?4:edge.animated?2.5:1.5;
            ctx.lineDashOffset=edge.animated&&!motion.matches?-now/(work?17:45):0;
            ctx.setLineDash(dash);
            ctx.stroke();
            ctx.setLineDash([]);
            if (edge.kind!=='hosting') {
                const edgeArrow=work?5:3;
                const dx=(mid<x1?-1:1)*edgeArrow*2;
                ctx.beginPath();ctx.moveTo(x1,y1);ctx.lineTo(x1+dx,y1-edgeArrow);ctx.lineTo(x1+dx,y1+edgeArrow);ctx.fill();
            }
        }
    }

    function devicesForSite() {
        return site?data.nodes.filter(item=>item.site===site):data.nodes;
    }

    function figures() {
        const items=devicesForSite(), ids=new Set(items.map(item=>item.id));
        const adb=items.find(item=>item.id===data.centre)?.machine?.android;
        const tiles=[
            ['desktop','Équipements',items.length,'cpu'],['server','Hyperviseurs',items.filter(item=>kind(item).includes('hyperviseur')).length,'purple'],
            ['cube','VM / conteneurs',items.filter(item=>/virtuelle|conteneur/.test(kind(item))).length,'ram'],
            ['mobile-screen-button','Android ADB',site?items.filter(item=>item.adbLive).length:
                adb?.fresh?adb.devices.filter(item=>item.state==='device').length:'—','teal'],
            ['triangle-exclamation','Alertes',LabAlerts.counted(data.alerts).filter(alert=>!site||ids.has(alert.node)).length,'red'],
            ['bolt','Tâches actives',data.jobs.filter(job=>active.has(job.state)&&(!site||ids.has(job.node))).length,'disk'],
        ];
        byId('mapSummary').replaceChildren(...tiles.map(([graphic,label,count,tone])=>{
            const panel=element('div','lab-kpi tone-'+tone), text=element('div','');
            text.append(element('strong','lab-kpi-number',count),element('span','lab-kpi-label',label));
            panel.append(icon(graphic,'lab-kpi-icon'),text);
            return panel;
        }));
    }

    function renderHealth() {
        const items=devicesForSite(), count=items.length;
        const buckets=[
            ['En ligne / ADB','var(--good)',['En ligne','Connecté ADB']],
            ['Hors ligne','var(--bad)',['Hors ligne']],
            ['En maintenance','var(--warn)',['En maintenance']],
            ['Inconnus','var(--soft)',['Inconnu']],
        ];
        const legend=element('ul','lab-health-legend');
        let offset=0;
        const arcs=[];
        const states=items.map(item=>item.adbLive?'Connecté ADB':item.state);
        const slices=buckets.map(([label,color,statuses])=>[label,color,states.filter(state=>statuses.includes(state)).length]);
        slices.push(['Non supervisés / autres','var(--line)',count-slices.reduce((sum,slice)=>sum+slice[2],0)]);
        for (const [label,color,matching] of slices) {
            const item=element('li','');
            const dot=element('span','lab-health-dot');
            dot.style.backgroundColor=color;
            item.append(dot,element('span','',label),element('strong','',matching));
            legend.append(item);
            if (count && matching) {
                const next=offset+100*matching/count;
                arcs.push(color+' '+offset+'% '+next+'%');
                offset=next;
            }
        }
        const ring=element('div','lab-health-ring'), center=element('span','lab-ring-center');
        ring.setAttribute('aria-hidden','true');
        ring.style.setProperty('--ring-fill',arcs.length?'conic-gradient('+arcs.join(',')+')':'var(--track)');
        center.append(element('strong','',count),element('span','','Total'));
        ring.append(center);
        const wrap=element('div','lab-health-content');
        wrap.append(ring,legend);
        byId('mapHealth').replaceChildren(heading('État des équipements','chart-pie'),wrap);
    }

    function gauge(label,graphic,reading,count,tone,unit,captionText=count?count+' mesurées':'—') {
        const block=element('div','lab-gauge tone-'+tone);
        const dial=element('div','lab-gauge-dial');
        const displayed=reading==null?'—':number.format(reading)+' '+unit;
        if (reading!==null) {
            dial.style.setProperty('--fill',Math.max(0,Math.min(100,reading))+'%');
            dial.setAttribute('role','meter');
            dial.setAttribute('aria-label',label);
            dial.setAttribute('aria-valuemin','0');
            dial.setAttribute('aria-valuemax','100');
            dial.setAttribute('aria-valuenow',String(Math.max(0,Math.min(100,Math.round(reading)))));
            dial.setAttribute('aria-valuetext',displayed);
        } else dial.title='Mesure indisponible';
        dial.append(element('strong','lab-ring-center',displayed));
        const caption=element('div','lab-gauge-label');
        caption.append(icon(graphic),document.createTextNode(label));
        block.append(dial,caption,element('small','lab-muted',captionText));
        return block;
    }

    function telemetry() {
        const panel=byId('mapTelemetry'), items=devicesForSite();
        const gauges=element('div','lab-gauges');
        for (const [label,graphic,measure,tone,unit] of [
            ['CPU','microchip',item=>recent(item,'cpu_percent'),'cpu','%'],
            ['RAM','memory',item=>percent(recent(item,'memory_used'),recent(item,'memory_total')),'ram','%'],
            ['Disque système','hard-drive',usedDisk,'disk','%'],
            ['GPU','display',gpuUsage,'purple','%'],
            ['Temp. max','temperature-half',temperature,'red','°C'],
        ]) {
            const values=items.map(measure).filter(v=>v!=null);
            const reading=values.length?(unit==='°C'?Math.max(...values):values.reduce((sum,v)=>sum+v,0)/values.length):null;
            gauges.append(gauge(label,graphic,reading,values.length,tone,unit));
        }
        const measured=items.filter(item=>recent(item,'network_rx_bytes_second')!=null || recent(item,'network_tx_bytes_second')!=null);
        const network=element('div','lab-network');
        const caption=element('div','lab-network-label');
        caption.append(icon('network-wired'),document.createTextNode(' Débits relevés'),element('small','lab-muted',measured.length?' · '+measured.length+' sources':''));
        network.append(caption);
        for (const [direction,key,tone] of [['arrow-down','network_rx_bytes_second','cpu'],['arrow-up','network_tx_bytes_second','purple']]) {
            const sample=measured.map(item=>recent(item,key)).filter(v=>v!=null);
            const flow=element('span','lab-rate tone-'+tone);
            flow.title=direction==='arrow-down'?'Débit entrant':'Débit sortant';
            flow.append(icon(direction),element('strong','',sample.length?rate(sample.reduce((sum,v)=>sum+v,0)):'—'));
            network.append(flow);
        }
        const title=heading('Télémétrie','gauge-high');
        title.title='Moyennes des équipements ayant une mesure récente';
        panel.replaceChildren(title,gauges,network);
    }

    function renderMachines() {
        const panel=byId('mapMachines');
        const items=devicesForSite().filter(item=>item.machine);
        const table=element('table','lab-metrics-table');
        const head=element('thead',''), headers=element('tr','');
        for (const label of ['Machine','CPU','RAM','GPU','Disque système','Temp.']) headers.append(element('th','',label));
        head.append(headers);
        const body=element('tbody','');
        for (const item of items) {
            const row=element('tr','');
            const nameCell=element('td',''), pick=element('button','lab-machine-link');
            pick.type='button';
            const dot=element('span','lab-health-dot '+(item.state==='En ligne'?'is-online':item.state==='Hors ligne'?'is-offline':''));
            dot.title=item.state;
            pick.append(dot,element('span','',item.label));
            pick.addEventListener('click',()=>{selectItem(item.id); if(!details.hidden) details.scrollIntoView({block:'nearest'});});
            nameCell.append(pick);
            row.append(nameCell);
            for (const [reading,tone,amount] of [
                [recent(item,'cpu_percent'),'cpu',cpuAmount(item)],
                [percent(recent(item,'memory_used'),recent(item,'memory_total')),'ram',memoryAmount(item)],
                [gpuUsage(item),'purple'],[usedDisk(item),'disk'],
            ]) {
                const cell=element('td','');
                if (reading==null) cell.textContent=amount??'—';
                else {
                    const meter=element('meter','lab-meter tone-'+tone);
                    meter.min=0;meter.max=100;meter.value=reading;
                    meter.setAttribute('aria-label',item.label+' '+{cpu:'CPU',ram:'RAM',purple:'GPU',disk:'Disque'}[tone]);
                    cell.append(meter,element('span','',number.format(Math.round(reading))+' %'),...(amount?[element('small','d-block lab-muted',amount)]:[]));
                }
                row.append(cell);
            }
            const temp=temperature(item);
            row.append(element('td','',temp==null?'—':number.format(temp)+' °C'));
            body.append(row);
        }
        table.append(head,body);
        const container=element('div','table-responsive');
        container.append(table);
        panel.replaceChildren(heading('Machines','server'),items.length?container:element('p','small lab-muted mb-0','Aucune machine supervisée.'));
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

    function renderStorage() {
        const panel=byId('mapStorage');
        panel.replaceChildren(heading('NAS et réseau','server'));
        const list=element('div','lab-storage-list');
        const devices=devicesForSite().filter(item=>kind(item)==='nas');
        for (const item of devices) {
            const probe=item.networkProbe, tests=testsOf(item);
            const entry=element('button','lab-storage-row');
            entry.type='button';
            entry.addEventListener('click',()=>selectItem(item.id));
            const text=element('span','');
            text.append(element('strong','d-block',item.label),
                element('small','lab-muted',probe?.fresh?[status(item),probe.ips[0]].filter(Boolean).join(' · '):
                    tests.length?status(item)+' · '+tests.map(test=>test.name).join(', '):'Réseau non supervisé'));
            const dot=element('span','lab-health-dot '+(probe?.fresh?(probe.reachable?'is-online':'is-offline'):
                tests.length?({'En ligne':'is-online','Hors ligne':'is-offline'}[item.state]??''):''));
            entry.append(dot,text);
            list.append(entry);
        }
        panel.append(devices.length?list:element('p','small lab-muted mb-0','Aucun NAS sur ce site.'));
    }

    function renderAlerts() {
        const panel=byId('mapAlerts');
        panel.replaceChildren(heading('Alertes','triangle-exclamation'));
        for (const alert of data.alerts) {
            panel.append(LabAlerts.row(alert,labelFor(alert.node)??'Équipement',()=>reveal(alert.node)));
        }
        if (!LabAlerts.counted(data.alerts).length) {
            const empty=element('p','lab-alert-ok mb-0');
            empty.append(icon('circle-check'),document.createTextNode('Aucune alerte active'));
            panel.append(empty);
        }
    }

    function render() {
        const pending=byId('pendingDevices');
        pending.hidden=!data.pendingDevices;
        pending.textContent=data.pendingDevices+' en attente';
        const stamp=byId('mapUpdated');
        stamp.dateTime=data.refreshed;
        stamp.title=time(data.refreshed);
        const at=date(data.refreshed);
        stamp.textContent=Number.isFinite(at)?shortClock.format(at):'—';
        renderSites();renderZoneFilter();figures();renderHealth();renderMap();renderDetails();telemetry();renderAlerts();renderMachines();renderStorage();renderJournal();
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
        taskRoute=null;
        const input=event.target;
        if (input.name==='site') setSite(input.value);
        else if (input.name==='zone') {zoneFilter=input.value;renderMap();}
        else if (input.name==='search') {search=input.value.trim().toLowerCase();renderMap();}
        else if (input.type==='checkbox') {prefs[input.name]=input.checked;updatePrefs();}
    });
    journal.addEventListener('input',renderJournal);
    for (const button of buttons) button.addEventListener('click',()=>{taskRoute=null;prefs.layer=button.dataset.layer;updatePrefs();});
    byId('mapZoomIn').addEventListener('click',()=>{prefs.zoom=Math.min(175,prefs.zoom+25);updatePrefs();});
    byId('mapZoomOut').addEventListener('click',()=>{prefs.zoom=Math.max(75,prefs.zoom-25);updatePrefs();});
    byId('mapRecenter').addEventListener('click',()=>{
        taskRoute=null;
        prefs.zoom=100;site='';zoneFilter='';search='';controls.elements.search.value='';
        viewport.scrollTo(0,0);updatePrefs();
    });
    byId('mapCloseTaskRoute').addEventListener('click',()=>{
        leaveTaskRoute();
        renderMap();
    });
    viewport.addEventListener('scroll',scheduleEdgeMeasurement,{passive:true});
    window.addEventListener('scroll',scheduleEdgeMeasurement,{passive:true});
    window.addEventListener('resize',scheduleEdgeMeasurement);
    new ResizeObserver(scheduleEdgeMeasurement).observe(viewport);
    setInterval(()=>{if (!document.hidden && !motion.matches && geometry.some(link=>link.edge.animated)) paintEdges(performance.now());},33);
    motion.addEventListener('change',()=>paintEdges(performance.now()));
    applyPrefs();
    render();
    byId('mapLayerCompact').addEventListener('change',event=>{taskRoute=null;prefs.layer=event.target.value;updatePrefs();});
    const adaptLegend=()=>{byId('mapLegendBox').open=!compactScreen.matches;};
    compactScreen.addEventListener('change',adaptLegend);
    adaptLegend();
    function setupDiscovery() {
        const open = byId('mapDiscover');
        if (!open) return;
        const endpoint = '/lab-monitor/topology/discovery';
        const dialog = byId('mapDiscovery');
        const title = byId('mapDiscoveryTitle');
        const form = byId('mapDiscoveryForm');
        const fields = byId('mapDiscoveryFields');
        const status = byId('mapDiscoveryStatus');
        const device = byId('mapDiscoveryDevice');
        const scope = byId('mapDiscoveryScope');
        const equipment = byId('mapDiscoveryEquipment');
        const type = byId('mapDiscoveryType');
        const name = byId('mapDiscoveryName');
        const parent = byId('mapDiscoveryParent');
        const port = byId('mapDiscoveryPort');
        const refresh = byId('mapDiscoveryRefresh');
        let snapshot;
        const proposal = () => device.value === '' ? null : snapshot?.proposals[Number(device.value)];
        const options = (select, items, placeholder) => {
            select.replaceChildren(new Option(placeholder, ''), ...items.map(item => new Option(item.label, item.value)));
        };

        async function request(body) {
            const response = await fetch(endpoint, {method: body ? 'POST' : 'GET', body,
                headers: {Accept: 'application/json'}});
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'Découverte réseau indisponible.');
            return result;
        }

        function updateFields() {
            const creating = !equipment.value;
            byId('mapDiscoveryNew').classList.toggle('d-none', !creating);
            name.disabled = type.disabled = !creating;
            const item = proposal();
            const currentParent = equipment.value === item?.match ? item.parent || '' : '';
            port.value = equipment.value === item?.match ? item.port || '' : '';
            options(parent, snapshot.network.filter(option => option.value !== equipment.value), 'Laisser sans ajout de liaison');
            parent.value = currentParent;
            if (parent.selectedIndex === -1) parent.value = '';
            port.disabled = !parent.value;
            const linkMessages = {
                interface: 'Liaison proposée d’après l’interface enregistrée.',
                inventory: 'Liaison proposée d’après une connexion physique de l’inventaire.',
            };
            byId('mapDiscoveryLinkInfo').textContent = currentParent
                ? linkMessages[item.linkSource]
                : 'Renseigne le switch et le port si tu les connais.';
        }

        function selectProposal() {
            const item = proposal();
            fields.disabled = !item || item.conflict;
            byId('mapDiscoveryInfo').textContent = item ? [
                item.active ? 'Actif' : 'Connu de la Freebox',
                item.vendor, ...item.addresses, item.mac,
                item.conflict ? 'Adresse MAC associée à plusieurs interfaces ou à un autre site.'
                    : item.matchedByMac ? 'Fiche reconnue par son adresse MAC.'
                    : item.match ? 'Fiche proposée d’après son nom.' : '',
            ].filter(Boolean).join(' · ') : '';
            if (!item || item.conflict) return;
            options(equipment, snapshot.equipment, 'Créer une fiche');
            equipment.value = item.match || '';
            equipment.disabled = item.matchedByMac;
            options(type, snapshot.types, 'À préciser');
            type.value = item.type || '';
            name.value = item.name;
            updateFields();
        }

        function renderDevices(saved = false, preserveSelection = false) {
            const previous = device.value;
            const visible = snapshot.proposals.flatMap((item, index) => {
                if (scope.value === 'active' && !item.active) return [];
                const state = item.active ? 'Actif' : 'Inactif';
                const match = item.matchedByMac ? ' · fiche reconnue' : '';
                return [{label: item.name + ' · ' + state + match, value: String(index)}];
            });
            options(device, visible, 'Choisir un appareil');
            device.value = visible.some(item => item.value === previous) ? previous : '';
            if (!preserveSelection || device.value !== previous) selectProposal();
            const count = visible.length;
            const total = snapshot.proposals.length;
            status.textContent = [
                saved ? 'Enregistré dans l’inventaire.' : '',
                total === 0 ? 'Aucun appareil détecté.'
                    : scope.value === 'active' ? number.format(count) + ' sur ' + number.format(total) + ' signalés actifs.'
                    : number.format(total) + (total === 1 ? ' appareil détecté.' : ' appareils détectés.'),
            ].filter(Boolean).join(' ');
        }

        async function load(saved = false) {
            refresh.disabled = device.disabled = scope.disabled = fields.disabled = true;
            status.textContent = saved ? 'Enregistré. Actualisation des propositions…' : 'Lecture des appareils détectés…';
            try {
                snapshot = await request();
                title.textContent = 'Découverte réseau · ' + snapshot.site;
                device.value = '';
                renderDevices(saved);
            } catch (error) {
                status.textContent = (saved ? 'Enregistré. ' : '') + error.message;
            } finally {
                refresh.disabled = false;
                device.disabled = scope.disabled = !snapshot;
            }
        }

        open.addEventListener('click', () => {
            dialog.showModal();
            if (!snapshot && !refresh.disabled) void load();
        });
        if (new URLSearchParams(window.location.search).get('mode') === 'discovery') open.click();
        refresh.addEventListener('click', () => { void load(); });
        device.addEventListener('change', selectProposal);
        scope.addEventListener('change', () => renderDevices(false, true));
        equipment.addEventListener('change', updateFields);
        parent.addEventListener('change', () => { port.disabled = !parent.value; });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const item = proposal();
            if (!item || fields.disabled) return;
            const body = new URLSearchParams(new FormData(form));
            body.set('observation', item.token);
            body.set('equipment', equipment.value);
            refresh.disabled = device.disabled = scope.disabled = fields.disabled = true;
            status.textContent = 'Enregistrement…';
            try {
                await request(body);
            } catch (error) {
                status.textContent = error.message;
                refresh.disabled = device.disabled = scope.disabled = fields.disabled = false;
                return;
            }
            await load(true);
        });
    }

    setupDiscovery();

    const stream=new EventSource('/lab-monitor/topology/stream');
    stream.onmessage=event=>{
        data=JSON.parse(event.data);
        byId('mapLive').textContent='En direct';
        byId('mapLive').classList.add('online');
        render();
    };
    stream.onerror=()=>{byId('mapLive').textContent='Reconnexion…';byId('mapLive').classList.remove('online');};
})();
