// Shared by the lab views: live data, wording, detail sheet.
window.Lab = (function () {
    'use strict';

    const GIB = 1024 ** 3;
    const number = new Intl.NumberFormat('fr-FR', {maximumFractionDigits:1});
    const whole = new Intl.NumberFormat('fr-FR', {maximumFractionDigits:0});
    const relative = new Intl.RelativeTimeFormat('fr', {numeric:'auto'});
    const icons = {hyperviseur:'server', serveur:'server', 'machine virtuelle':'cube', conteneur:'box', ordinateur:'computer', routeur:'network-wired', switch:'network-wired',
        'réseau':'network-wired', 'wi-fi':'wifi', nas:'hard-drive', imprimante:'print', tablette:'tablet-screen-button', 'téléphone':'mobile-screen-button', audio:'music',
        domotique:'house-signal', prise:'plug', fabrication:'screwdriver-wrench'};
    const Lab = {data:null, simulate:null};
    let opened = null, lastMessage = 0;

    // --- Small helpers
    function text(tag, cls, value) { return $('<' + tag + '>').addClass(cls).text(value ?? ''); }
    function icon(name) { return $('<i aria-hidden="true">').addClass('fa-solid fa-' + name); }
    function date(value) { return value ? Date.parse(value.includes('T') ? value : value.replace(' ', 'T') + 'Z') : NaN; }
    function ago(value) {
        const seconds = (date(value) - Date.now()) / 1000;
        if (!Number.isFinite(seconds)) return '';
        for (const [unit, size] of [['day',86400], ['hour',3600], ['minute',60]])
            if (Math.abs(seconds) >= size) return relative.format(Math.round(seconds / size), unit);
        return 'à l’instant';
    }
    function metric(item, key) { return item.machine?.metrics?.[key]?.value ?? null; }
    function gio(bytes) { return number.format(bytes / GIB) + ' Gio'; }
    function used(item) {
        const total = metric(item, 'memory_total'), value = metric(item, 'memory_used');
        return total && value != null ? 100 * value / total : null;
    }
    function isHost(item) { return item.kind === 'Hyperviseur'; }
    function isGuest(item) { return /virtuelle|conteneur/i.test(item.kind); }
    function isOn(item) { return item.state === 'En ligne' || item.adbLive || (item.networkProbe?.fresh && item.networkProbe.reachable); }
    function iconFor(item) { return icon(icons[item.kind.toLowerCase()] ?? 'microchip'); }
    function mark(item) { return LabAlerts.mark(Lab.data.alerts, item.id); }
    function shortName(item) { return item.label.replace(/ \(\d+\)$/, ''); }
    function hostName(item) { return item.label.split(' / ').pop(); }
    function sizeOf(item, key) {
        if (key === 'cpus') return item.allocated?.cpus ?? null;
        const bytes = item.allocated?.memory ?? (isHost(item) ? metric(item, 'memory_total') : null);
        return bytes == null ? null : bytes / GIB;
    }

    function hosts() {
        return Lab.data.nodes.filter(isHost).map(item => {
            const guests = Lab.data.nodes.filter(node => node.parent === item.id);
            const on = item.state === 'En ligne';
            // Guests of a silent hypervisor keep their last known place.
            const placed = guests.filter(node => node.allocated && (node.state === 'En ligne' || (!on && node.state === 'Inconnu')));
            const sum = key => placed.reduce((total, node) => total + (sizeOf(node, key) ?? 0), 0);
            return {item, on, placed, parked:guests.filter(node => !placed.includes(node)),
                memory:sizeOf(item, 'memory') ?? 0, cpus:sizeOf(item, 'cpus') ?? 0, givenMemory:sum('memory'), givenCpus:sum('cpus')};
        }).sort((left, right) => right.on - left.on || right.memory - left.memory);
    }

    function meter(label, value) {
        return $('<div class="rv-meter">').append(text('span', '', label), $('<span class="rv-bar">').append($('<i>').css('--used', value)), text('span', '', whole.format(value) + ' %'));
    }
    function meters(item) {
        const disk = metric(item, 'disk_total'), free = metric(item, 'disk_free');
        return [['CPU', metric(item, 'cpu_percent')], ['Mémoire', used(item)], ['Disque', disk && free != null ? 100 * (disk - free) / disk : null], ['Batterie', metric(item, 'battery_percent')]]
            .filter(([, value]) => value != null).map(([label, value]) => meter(label, value));
    }

    function rate(value) {
        return value == null ? '—' : value >= 1e6 ? number.format(value / 1e6) + ' Mo/s' : number.format(value / 1e3) + ' ko/s';
    }
    function network(item) {
        const down = metric(item, 'network_rx_bytes_second'), up = metric(item, 'network_tx_bytes_second');
        return down == null && up == null ? null : '↓ ' + rate(down) + ', ↑ ' + rate(up);
    }

    // --- Places and flows, with the same rules as the topology page
    const running = new Set(['claimed', 'running']);
    const active = new Set(['queued', 'preparing', 'leased', 'claimed', 'running']);
    const jobStates = {queued:'en file', preparing:'en préparation', leased:'réservée', claimed:'prise en charge', running:'en cours', succeeded:'réussie',
        failed:'échec', cancelled:'annulée', expired:'expirée', timed_out:'délai dépassé', uncertain:'indéterminée'};
    const layers = {overview:'Tous les flux', relations:'Relations', work:'Tâches', traffic:'Collecte HTTPS', proxy:'Reverse proxy', none:'Masquer les flux'};
    const linkKinds = {physical:'Connexion physique', virtual:'Liaison virtuelle', declared:'Relation déclarée', observed:'Appareil observé par ADB', traffic:'Collecte HTTPS', work:'Tâche en cours', proxy:'Reverse proxy'};
    function node(id) { return Lab.data.nodes.find(item => item.id === id); }
    function zoneOf(item) {
        const parent = item.zone ? null : node(item.parent);
        return item.zone ?? (parent?.site === item.site ? parent.zone : null);
    }
    function zonesIn(site, parent = null) { return Lab.data.zones.filter(zone => zone.site === site && (zone.parent ?? null) === parent); }
    function links(layer = 'overview') {
        const found = [], tasks = new Map(), shows = kind => layer === 'overview' || layer === kind;
        if (shows('relations')) found.push(...Lab.data.relations.filter(edge => !['planned', 'hosting', 'proxy'].includes(edge.kind)));
        if (shows('proxy')) found.push(...Lab.data.relations.filter(edge => edge.kind === 'proxy'));
        if (shows('traffic')) found.push(...Lab.data.traffic.filter(link => link.bytes > 0 && link.node).map(link => ({from:link.node, to:Lab.data.centre, kind:'traffic', bytes:link.bytes, last:link.last, animated:Date.now() - date(link.last) < 120000})));
        if (shows('work')) {
            for (const job of Lab.data.jobs) if (running.has(job.state) && job.node) tasks.set(job.origin + job.node, {from:job.origin, to:job.node, kind:'work', animated:true});
            found.push(...tasks.values());
        }
        return found.filter(edge => edge.from && edge.to && edge.from !== edge.to);
    }

    // --- Detail sheet
    function renderSheet() {
        const item = Lab.data.nodes.find(node => node.id === opened);
        if (!item) return;
        const parent = Lab.data.nodes.find(node => node.id === item.parent), facts = item.machine?.host?.facts ?? {};
        const fields = $('<dl>');
        const field = (label, value) => { if (value != null && value !== '') fields.append(text('dt', '', label), text('dd', '', value)); };
        const memory = sizeOf(item, 'memory'), ram = metric(item, 'memory_used'), total = metric(item, 'memory_total'), uptime = metric(item, 'uptime'), temp = metric(item, 'temp_celsius');
        if (isHost(item)) {
            const host = hosts().find(host => host.item.id === item.id);
            field('Capacité', [memory ? number.format(memory) + ' Gio' : null, host.cpus ? host.cpus + ' threads' : null].filter(Boolean).join(', '));
            field('Donné aux VM', number.format(host.givenMemory) + ' Gio, ' + host.givenCpus + ' vCPU');
        } else if (item.allocated) field('Attribué', number.format(memory) + ' Gio, ' + item.allocated.cpus + ' vCPU');
        if (ram != null && total) field('Mémoire utilisée', gio(ram) + ' sur ' + gio(total));
        if (metric(item, 'disk_total')) field('Disque libre', gio(metric(item, 'disk_free') ?? 0) + ' sur ' + gio(metric(item, 'disk_total')));
        if (temp != null) field('Température', whole.format(temp) + ' °C');
        if (uptime) field('Allumé depuis', uptime >= 172800 ? whole.format(uptime / 86400) + ' jours' : whole.format(uptime / 3600) + ' h');
        field('Réseau', network(item));
        field('Système', facts.os);
        field('Carte graphique', (facts.gpus ?? []).map(gpu => gpu.name).join(', '));
        field('Adresse', item.managementIp ?? [...new Set([...(facts.addresses ?? []).filter(row => row.address.includes('.') && row.interface !== 'lo' && !row.address.startsWith('127.')).map(row => row.address), ...(item.networkProbe?.ips ?? [])])].join(', '));
        for (const test of (Lab.data.checks ?? []).filter(test => test.node === item.id)) field('Test ' + test.name, LabAlerts.check(test));
        field('Sur', parent?.label);
        field('Lieu', [item.zoneLabel, item.siteLabel].filter(Boolean).join(', '));
        field('Modèle', [item.brand, item.model].filter(Boolean).join(' '));
        for (const edge of Lab.data.relations.filter(edge => edge.kind !== 'hosting' && (edge.from === item.id || edge.to === item.id)))
            field(edge.from === item.id ? edge.name : edge.inverse, node(edge.from === item.id ? edge.to : edge.from)?.label);
        for (const job of Lab.data.jobs.filter(job => job.node === item.id && active.has(job.state)))
            field('Tâche ' + jobStates[job.state], [job.project, job.action].filter(Boolean).join(', '));
        field('Note', item.description);
        const actions = $('<div class="rv-act">');
        if (Lab.simulate && isGuest(item) && item.allocated && item.state === 'Hors ligne') actions.append($('<button type="button" class="btn">').text('Simuler son démarrage').on('click', () => {
            $('#rvSheet')[0].close();
            Lab.simulate({size:Math.round(memory), host:item.parent, name:item.label});
        }));
        const link = (label, url) => actions.append($('<a class="btn" target="_blank" rel="noopener noreferrer">').attr('href', url).text(label));
        if (item.managementUrl) link('Ouvrir Proxmox', item.managementUrl);
        for (const entry of item.links) link(entry.name, entry.url);
        if (item.edit) link('Modifier la fiche', '/lab-monitor/inventory?section=equipment&edit=' + encodeURIComponent(item.edit));
        $('#rvSheetBody').empty().append($('<header>').append($('<div>').append($('<h2 id="rvSheetTitle">').text(item.label), text('p', '', item.kind + ' · ' + (isOn(item) ? 'En ligne' : item.state))),
            $('<button type="button" class="btn lab-icon" aria-label="Fermer">').append(icon('xmark')).on('click', () => $('#rvSheet')[0].close())),
            LabAlerts.on(Lab.data.alerts, item.id).map(alert => $('<p class="rv-warn">').toggleClass('is-critical', alert.severity === 'critical').toggleClass('is-info', alert.severity === 'info').append(icon(alert.severity === 'info' ? 'power-off' : 'triangle-exclamation'), document.createTextNode(LabAlerts.describe(alert)))), meters(item), fields, actions);
    }
    function openSheet(id) { opened = id; renderSheet(); if (!$('#rvSheet')[0].open) $('#rvSheet')[0].showModal(); }

    function refreshSheet() {
        if (!$('#rvSheet')[0].open || document.activeElement?.closest?.('.rv-act')) return;
        const back = document.activeElement?.getAttribute('aria-label') === 'Fermer';
        renderSheet();
        if (back) $('#rvSheet header .btn').trigger('focus');
    }

    function live() {
        const fresh = Date.now() - lastMessage < 30000;
        $('#rvLive').toggleClass('online', fresh).text(!lastMessage ? 'Connexion…' : fresh ? 'En direct' : 'Connexion perdue, nouvel essai…');
    }

    // Address of an alert opened from another page: /lab-monitor/reservoirs#equipment
    let asked = location.hash.slice(1) || null;
    document.addEventListener('lab:show', event => { if (Lab.data && node(event.detail)) { event.preventDefault(); openSheet(event.detail); } });

    Lab.start = function (render) {
        const stream = new EventSource('/lab-monitor/topology/stream');
        stream.onmessage = event => { Lab.data = JSON.parse(event.data); lastMessage = Date.now(); render(); refreshSheet(); live(); if (asked) { const id = asked; asked = null; if (node(id)) openSheet(id); } };
        setInterval(live, 3000);
    };

    $('#rvSheet').on('click', function (event) { if (event.target === this) this.close(); }).on('close', () => { opened = null; });

    return Object.assign(Lab, {number, whole, text, icon, ago, metric, gio, used, isHost, isGuest, isOn, iconFor, mark, shortName, hostName, sizeOf, hosts, meters, openSheet,
        rate, network, node, zoneOf, zonesIn, links, layers, linkKinds, jobStates, running, active});
})();
