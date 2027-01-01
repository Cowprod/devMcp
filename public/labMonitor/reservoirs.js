$(function () {
    'use strict';

    const {number, whole, text, icon, ago, metric, gio, used, isHost, isGuest, isOn, iconFor, shortName, hostName, sizeOf, meters, openSheet,
        rate, node, zoneOf, zonesIn, links, jobStates, running, mark} = Lab;

    // Kept aside for Proxmox itself when checking whether a new VM fits.
    const RESERVE = 2;
    const plurals = {Tablette:'tablettes', Imprimante:'imprimantes', Switch:'switchs', NAS:'NAS', 'Wi-Fi':'bornes Wi-Fi', Domotique:'objets domotiques', Audio:'appareils audio', Ordinateur:'ordinateurs', 'Téléphone':'téléphones'};
    const news = {inventory_created:['plus','Fiche créée'], inventory_updated:['pen','Fiche modifiée'], inventory_archived:['box-archive','Fiche archivée'],
        machine_online:['play','Démarrage'], machine_offline:['stop','Arrêt'], address_changed:['network-wired','Nouvelle adresse IP'],
        usb_attached:['plug','Périphérique USB branché'], usb_detached:['plug-circle-xmark','Périphérique USB débranché'],
        alert_opened:['triangle-exclamation','Alerte'], alert_closed:['check','Alerte résolue']};
    let lens = 'memory', sim = null, site = '';
    const expanded = new Set();
    function here(item) { return !site || item?.site === site; }
    function hosts() { return Lab.hosts().filter(host => here(host.item)); }

    function amount(value) { return lens === 'memory' ? number.format(value) + ' Gio' : whole.format(value) + ' vCPU'; }

    function room(host) { return host.memory - host.givenMemory - RESERVE; }

    // --- Headline
    function renderHero(list) {
        const on = list.filter(host => host.on);
        const free = on.reduce((total, host) => total + Math.max(0, host.memory - host.givenMemory), 0);
        const best = [...on].sort((left, right) => room(right) - room(left))[0];
        $('#rvHeadline').text(on.length ? 'Il reste ' + whole.format(Math.floor(free)) + ' Gio à distribuer.' : 'Aucun hyperviseur allumé ici.');
        $('#rvPlace').prop('hidden', !list.length);
        const guests = on.reduce((total, host) => total + host.placed.length, 0);
        let summary = on.length ? guests + ' VM allumées sur ' + on.length + ' hyperviseur' + (on.length > 1 ? 's' : '') + '. ' : '';
        if (best) summary += room(best) >= 1
            ? 'La plus grande VM que vous puissiez encore ajouter ferait ' + whole.format(Math.floor(room(best))) + ' Gio, sur ' + hostName(best.item) + '.'
            : 'Plus aucun n’a de place confortable pour une nouvelle VM.';
        $('#rvSummary').text(summary);
        $('#rvAlerts').empty().append(Lab.data.alerts.filter(alert => here(node(alert.node))).map(alert =>
            LabAlerts.row(alert, node(alert.node)?.label ?? 'Équipement', () => node(alert.node) && openSheet(alert.node))));
    }

    // --- Tanks: one unit of height is the same amount everywhere
    function slab(item) {
        const size = sizeOf(item, lens) ?? 0;
        const fill = lens === 'memory' ? used(item) : metric(item, 'cpu_percent');
        const label = fill == null ? '' : whole.format(fill) + ' %';
        const button = $('<button type="button" class="rv-slab">').attr('data-id', item.id).css({'--size':size, '--used':fill ?? 0})
            .attr('aria-label', item.label + ', ' + amount(size) + ' attribués' + (label ? ', ' + label + ' utilisés' : ''))
            .attr('title', item.label + ' · ' + amount(size) + ' attribués' + (label ? ' · ' + label + ' utilisés' : ''))
            .append($('<span>').append(text('b', '', shortName(item)).prepend(mark(item)), text('em', 'fst-normal', label)));
        if (size * (lens === 'memory' ? 13 : 24) >= 46) button.append($('<span class="rv-more">').append(text('b', '', amount(size))));
        return button.on('click', () => openSheet(item.id));
    }
    function tank(host) {
        const memory = lens === 'memory';
        const cap = memory ? host.memory : host.cpus, given = memory ? host.givenMemory : host.givenCpus;
        const trying = sim && memory && host.on && (!sim.host || sim.host === host.item.id);
        const fits = trying && sim.size <= room(host);
        const vessel = $('<div class="rv-vessel">').css({'--cap':cap, '--high':Math.max(cap, given)})
            .append([...host.placed].sort((left, right) => (sizeOf(right, lens) ?? 0) - (sizeOf(left, lens) ?? 0)).map(slab));
        if (fits) vessel.append($('<div class="rv-slab rv-ghost">').css('--size', sim.size).text('+ ' + amount(sim.size)));
        const left = cap - given - (fits ? sim.size : 0);
        if (given > cap) vessel.append('<div class="rv-rim"></div>');
        else if (!host.on) vessel.append(text('div', 'rv-free', 'éteint'));
        else if (cap) vessel.append($('<div class="rv-free">').append(left * (memory ? 13 : 24) >= 36
            ? [text('strong', '', memory ? number.format(left) + ' Gio' : whole.format(left)), text('span', '', memory ? 'libres' : 'threads libres')] : []));
        const foot = $('<div class="rv-foot">').append($('<button type="button" class="rv-name">').attr('data-id', host.item.id).append(mark(host.item), document.createTextNode(hostName(host.item))).on('click', () => openSheet(host.item.id)));
        if (!host.on) foot.append(text('small', '', 'Éteint ou injoignable. Dernier relevé ' + ago(host.item.machine?.proxmox?.at) + '.'));
        else if (trying) foot.append($('<small class="rv-verdict">').addClass(fits ? 'rv-yes' : 'rv-no').append(icon(fits ? 'check' : 'xmark'),
            document.createTextNode(fits ? ' Ça rentre' : ' Il manque ' + number.format(sim.size - room(host)) + ' Gio')));
        else foot.append(text('small', '', memory ? number.format(given) + ' Gio donnés sur ' + number.format(cap)
            : given + ' vCPU pour ' + cap + ' threads' + (given > cap ? ' : partagés' : '')));
        foot.append(text('small', '', [host.item.zoneLabel, host.item.siteLabel].filter(Boolean).join(' · ')));
        if (host.parked.length) foot.append($('<div class="rv-parked">').append(host.parked.map(item => $('<button type="button" class="rv-pill">').attr('data-id', item.id)
            .text(item.label + (item.allocated ? ' · arrêtée' : ' · non suivie')).on('click', () => openSheet(item.id)))));
        return $('<article class="rv-tank">').toggleClass('is-off', !host.on).append(vessel, foot);
    }
    function renderTanks(list) {
        const focus = document.activeElement?.closest?.('#rvTanks') ? $(document.activeElement).attr('data-id') : null;
        $('#rvTanks').toggleClass('lens-cpus', lens === 'cpus').empty().append(list.map(tank));
        if (focus) $('#rvTanks [data-id="' + focus + '"]').trigger('focus');
        $('#rvLegend').toggleClass('lens-cpus', lens === 'cpus').empty().append(
            $('<span>').append('<i class="rv-key used"></i>', document.createTextNode('utilisé')), $('<span>').append('<i class="rv-key"></i>', document.createTextNode('attribué à la VM')),
            text('span', '', lens === 'memory' ? 'Le vide, c’est ce qu’il reste. Tous les réservoirs sont à la même échelle.' : 'Un réservoir qui déborde a donné plus de vCPU qu’il n’a de threads : les VM se les partagent.'));
        if (sim) {
            const possible = list.filter(host => host.on && (!sim.host || sim.host === host.item.id) && sim.size <= room(host));
            $('#rvSimResult').text(possible.length ? 'Elle rentre sur ' + possible.map(host => hostName(host.item)).join(' et ') + ', en gardant ' + RESERVE + ' Gio pour Proxmox.'
                : 'Elle ne rentre nulle part' + (sim.host ? ' sur son hyperviseur' : '') + ' en gardant ' + RESERVE + ' Gio pour Proxmox.');
        }
        $('#rvRows').empty().append(list.flatMap(host => [host.item, ...host.placed, ...host.parked]).map(item => {
            const memory = sizeOf(item, 'memory'), cpu = metric(item, 'cpu_percent'), ram = metric(item, 'memory_used'), live = item.state === 'En ligne';
            return $('<tr>').append(text(isHost(item) ? 'th' : 'td', '', item.label), text('td', '', isHost(item) ? '' : hostName(Lab.data.nodes.find(node => node.id === item.parent))), text('td', '', item.state),
                text('td', 'text-end', live && ram != null ? gio(ram) : '—'), text('td', 'text-end', memory == null ? '—' : number.format(memory) + ' Gio'),
                text('td', 'text-end', item.allocated?.cpus ?? '—'), text('td', 'text-end', live && cpu != null ? whole.format(cpu) + ' %' : '—'));
        }));
    }

    // --- Other equipment
    function isFollowed(item) { return !isHost(item) && !isGuest(item) && item.machine && meters(item).length; }
    function renderMachines() {
        $('#rvMachines').empty().append(Lab.data.nodes.filter(item => here(item) && isFollowed(item)).map(item => $('<button type="button" class="rv-machine">').append(
            $('<strong>').append(iconFor(item), document.createTextNode(item.label), mark(item)), meters(item),
            isOn(item) ? null : text('small', 'd-block mt-2', item.state + ', dernier relevé ' + ago(item.machine.sample))).on('click', () => openSheet(item.id))));
    }
    function thing(item) {
        return $('<button type="button" class="rv-thing">').append(iconFor(item), document.createTextNode(item.label), mark(item),
            isOn(item) ? icon('circle').addClass('is-good').removeAttr('aria-hidden').attr({role:'img', 'aria-label':'en ligne'}) : null).on('click', () => openSheet(item.id));
    }
    function things(members, key, open) {
        const kinds = new Map(), box = $('<div class="rv-things">');
        for (const item of members) kinds.set(item.kind, [...(kinds.get(item.kind) ?? []), item]);
        for (const [kind, same] of kinds) {
            const id = key + kind;
            if (same.length < 4 || open) { box.append(same.map(thing)); continue; }
            box.append($('<button type="button" class="rv-thing">').attr('aria-expanded', expanded.has(id)).append(iconFor(same[0]), document.createTextNode(same.length + ' ' + (plurals[kind] ?? kind)))
                .on('click', () => { expanded.has(id) ? expanded.delete(id) : expanded.add(id); renderAround(); }));
            if (expanded.has(id)) box.append(same.map(thing));
        }
        return box;
    }
    function renderAround() {
        const query = $('#rvSearch').val().trim().toLowerCase();
        const items = Lab.data.nodes.filter(item => here(item) && (query ? [item.label, item.kind, item.zoneLabel, item.siteLabel].join(' ').toLowerCase().includes(query) : !isGuest(item)));
        function zone(place, entry) {
            const own = items.filter(item => item.site === place.id && zoneOf(item) === (entry?.id ?? null));
            const inner = zonesIn(place.id, entry?.id ?? null).map(child => zone(place, child)).filter(Boolean);
            if (query && !own.length && !inner.length) return null;
            return $('<div class="rv-zone">').toggleClass('is-site', !entry).append(entry ? text('h4', '', entry.label) : text('h3', '', place.label), own.length ? things(own, place.id + entry?.id, !!query) : null, inner);
        }
        const blocks = Lab.data.sites.filter(place => !site || place.id === site).map(place => zone(place, null)).filter(Boolean);
        $('#rvAround').empty().append(blocks.length ? blocks : text('p', '', 'Aucun équipement ne correspond. Essayez un nom, un type ou une zone.'));
    }

    // --- Flows
    function renderFlows() {
        const centre = node(Lab.data.centre), sent = new Map(links('traffic').map(link => [link.from, link]));
        const rows = Lab.data.nodes.filter(item => here(item) && (sent.has(item.id) || metric(item, 'network_rx_bytes_second') != null))
            .sort((left, right) => (sent.get(right.id)?.bytes ?? 0) - (sent.get(left.id)?.bytes ?? 0));
        const most = Math.max(1, ...[...sent.values()].map(link => link.bytes));
        $('#rvTrafficTitle').text('Collecte HTTPS vers ' + (centre?.label ?? 'le collecteur'));
        $('#rvTraffic').empty().append(rows.map(item => {
            const link = sent.get(item.id);
            return $('<button type="button" class="rv-flow">').append(text('strong', '', item.label),
                $('<span class="rv-wire">').toggleClass('is-live', !!link?.animated).append(link ? $('<i>').css('--used', 100 * link.bytes / most) : null),
                text('span', 'rv-sent', link ? whole.format(link.bytes / 1024) + ' Kio/h' : item === centre ? 'collecteur' : '—'),
                text('small', '', '↓ ' + rate(metric(item, 'network_rx_bytes_second')) + '  ↑ ' + rate(metric(item, 'network_tx_bytes_second')))).on('click', () => openSheet(item.id));
        }), rows.length ? null : text('p', '', 'Aucune machine de ce lieu ne mesure son réseau.'));

        // Wiring is a tree grown from the router; remaining cables are written beside the equipment.
        const wires = links('relations').filter(edge => ['physical', 'virtual'].includes(edge.kind) && here(node(edge.from)) && here(node(edge.to)));
        const rank = item => ['Routeur', 'Réseau', 'Switch'].indexOf(item.kind) + 1 || 9;
        const seen = new Set(), drawn = new Set();
        function branch(item, by) {
            seen.add(item.id);
            const nexts = [], extra = [];
            for (const edge of wires.filter(edge => !drawn.has(edge) && (edge.from === item.id || edge.to === item.id))) {
                const other = node(edge.from === item.id ? edge.to : edge.from);
                drawn.add(edge);
                if (seen.has(other.id)) extra.push(other.label + ' (' + how(edge) + ')'); else { seen.add(other.id); nexts.push([other, edge]); }
            }
            nexts.sort(([left], [right]) => rank(left) - rank(right) || left.label.localeCompare(right.label, 'fr'));
            return $('<li>').append(thing(item), by ? text('small', '', how(by)) : null, extra.length ? text('small', '', 'aussi relié à ' + extra.join(', ')) : null,
                nexts.length ? $('<ul>').append(nexts.map(([next, edge]) => branch(next, edge))) : null);
        }
        const wired = [...new Set(wires.flatMap(edge => [edge.from, edge.to]))].map(node).sort((left, right) => rank(left) - rank(right));
        const trees = [];
        for (const item of wired) if (!seen.has(item.id)) trees.push(branch(item));
        $('#rvWires').empty().append(trees.length ? trees : text('li', '', 'Aucun branchement déclaré pour ce lieu.'));

        const said = new Map();
        for (const edge of links('relations').filter(edge => !['physical', 'virtual'].includes(edge.kind) && (here(node(edge.from)) || here(node(edge.to))))) {
            const key = node(edge.from)?.label + ' · ' + edge.name;
            said.set(key, [...(said.get(key) ?? []), node(edge.to)?.label]);
        }
        const published = links('proxy').filter(edge => here(node(edge.from)) || here(node(edge.to)));
        $('#rvProxies').empty().append(published.map(edge => text('p', 'rv-proxy', node(edge.from)?.label + ' → ' + node(edge.to)?.label + ' : ' + edge.note)));
        $('#rvProxies').prev('h3').prop('hidden', !published.length);
        $('#rvRelations').empty().append([...said].map(([key, ends]) => text('p', '', key + ' : ' + ends.join(', '))));

        const jobs = [...Lab.data.jobs].filter(job => !site || here(node(job.node))).sort((left, right) => running.has(right.state) - running.has(left.state)).slice(0, 6);
        $('#rvJobs').empty().append(jobs.map(job => $('<li>').append(icon(running.has(job.state) ? 'bolt' : job.state === 'succeeded' ? 'check' : ['failed', 'expired', 'timed_out', 'uncertain'].includes(job.state) ? 'xmark' : 'clock'),
            text('span', '', [job.project, job.action].filter(Boolean).join(' · ') + ' → ' + (node(job.node)?.label ?? job.target) + ', ' + (jobStates[job.state] ?? job.state)), text('time', '', ago(job.finished_at ?? job.started_at ?? job.created_at)))),
            jobs.length ? null : text('li', '', 'Aucune tâche récente.'));
    }
    function how(edge) { return edge.kind === 'virtual' ? 'réseau' : /USB/.test(edge.name) ? 'USB' : /Ethernet/.test(edge.name) ? 'Ethernet' : 'réseau'; }
    function renderSites() {
        $('#rvSites').empty().append([{id:'', label:'Tous les lieux'}, ...Lab.data.sites].map(place => $('<button type="button" class="btn">').attr('aria-pressed', site === place.id).text(place.label)
            .on('click', () => { site = place.id; render(true); })));
    }
    function renderNews() {
        $('#rvNews').empty().append(Lab.data.events.slice(0, 8).map(event => {
            const [graphic, label] = news[event.type] ?? ['circle-info', event.type];
            const item = Lab.data.nodes.find(node => node.id === event.node);
            const detail = /^(usb|alert)_/.test(event.type) ? event.details?.label : null;
            return $('<li>').append(icon(graphic), text('span', '', [item?.label ?? event.details?.label, label, detail && detail !== item?.label ? detail : null].filter(Boolean).join(' · ')),
                text('time', '', ago(event.at)).attr('datetime', event.at));
        }));
        if (!Lab.data.events.length) $('#rvNews').append(text('li', '', 'Rien de récent.'));
    }

    // --- Simulator
    function startSim(next) {
        sim = next; lens = 'memory';
        $('#rvSim').prop('hidden', !sim);
        $('#rvSimToggle').attr('aria-expanded', !!sim);
        if (sim) {
            $('#rvSimSize').val(sim.size);
            $('#rvSimValue').text(sim.size + ' Gio');
            $('#rvSimName').text(sim.name ? '(' + sim.name + ')' : '');
            $('#rvSim')[0].scrollIntoView({block:'nearest'});
        }
        showLens();
    }
    Lab.simulate = startSim;
    function showLens() {
        $('.rv-lens').each(function () { $(this).attr('aria-pressed', $(this).data('lens') === lens); });
        if (Lab.data) renderTanks(hosts());
    }

    function render(all) {
        const list = hosts();
        renderHero(list); renderTanks(list); renderMachines(); renderNews();
        if (all === true || !document.activeElement?.closest?.('#rvFlows')) renderFlows();
        if (all === true || !document.activeElement?.closest?.('#rvSites')) renderSites();
        // Typing and expanded groups must survive live updates.
        if (all === true || !document.activeElement?.closest?.('#rvAround')) renderAround();
    }
    $('.rv-lens').on('click', function () { lens = $(this).data('lens'); if (lens === 'cpus' && sim) { startSim(null); lens = 'cpus'; } showLens(); });
    $('#rvSimToggle').on('click', () => startSim(sim ? null : {size:4}));
    $('#rvSimSize').on('input', function () { startSim({size:Number(this.value)}); });
    $('#rvSearch').on('input', () => Lab.data && renderAround());
    Lab.start(render);
});
