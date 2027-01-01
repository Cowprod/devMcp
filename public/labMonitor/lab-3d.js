$(function () {
    'use strict';

    const {number, whole, text, icon, metric, used, isHost, isGuest, isOn, iconFor, shortName, hostName, sizeOf, hosts, openSheet,
        zoneOf, zonesIn, links, layers, linkKinds} = Lab;
    // Pixels per unit: height is memory, depth is vCPU, on one scale for the whole lab.
    const GIO = 10, CPU = 9, WIDE = 160, STEP = 215, TILE = 34, PITCH = 48, PARK = 30;
    const home = {rx:27, ry:-28}, DEPTH = 2400;
    const camera = {...home, s:1, cx:0, cy:0, cz:0};
    const world = $('#l3World'), stage = $('#l3Stage'), canvas = $('#l3Flows')[0], anchors = new Map();
    const still = matchMedia('(prefers-reduced-motion:reduce)').matches;
    const large = matchMedia('(min-width:760px) and (min-height:560px)');
    // The view opens on the last filters used on this device, or on the whole lab.
    const saved = (() => { try { return JSON.parse(localStorage.getItem('lab-3d')) || {}; } catch { return {}; } })();
    let places = [], sized = '', focus = saved.site || null, zone = saved.zone || '', layer = Object.hasOwn(layers, saved.layer ?? '') ? saved.layer : 'overview', hover = null, tall = false, shape = 2, edges = [], drag = null, signature = '', fitted = 1;

    function box(cls, size, faces = ['top', 'front', 'back', 'left', 'right']) {
        const vars = {};
        for (const key in size) vars['--' + key] = size[key];
        return $('<div class="l3-box">').addClass(cls).css(vars).append(faces.map(face => $('<div>').addClass('f-' + face)));
    }
    function pressable(element, item, label) {
        return element.attr({role:'button', tabindex:0, 'data-id':item.id, 'aria-label':label, title:label});
    }

    // --- Scene: sites hold zones, zones hold towers, equipment and smaller zones
    function shelve(blocks, limit) {
        let x = 0, z = 0, deep = 0, wide = 0;
        for (const block of blocks) {
            if (x && x + block.w > limit) { z += deep + 16; x = deep = 0; }
            Object.assign(block, {x, z});
            x += block.w + 16; deep = Math.max(deep, block.d); wide = Math.max(wide, x - 16);
        }
        return {w:wide, d:z + deep};
    }
    function measure(site, entry, towers) {
        const own = towers.filter(host => host.item.site === site.id && (host.item.zone ?? null) === (entry?.id ?? null));
        const placed = new Set(towers.flatMap(host => [...host.placed, ...host.parked].map(item => item.id)));
        const things = Lab.data.nodes.filter(item => item.site === site.id && !isHost(item) && !placed.has(item.id) && zoneOf(item) === (entry?.id ?? null))
            .sort((left, right) => !!isOn(right) - !!isOn(left) || left.kind.localeCompare(right.kind, 'fr') || left.label.localeCompare(right.label, 'fr', {numeric:true}));
        const blocks = zonesIn(site.id, entry?.id ?? null).map(child => measure(site, child, towers)).sort((left, right) => right.tower - left.tower || right.d - left.d);
        if (own.length || things.length) {
            const columns = Math.max(1, Math.ceil(Math.sqrt(things.length * Math.max(1.8, shape * .9))), own.length ? Math.floor((own.length * STEP - 20) / PITCH) : 1);
            const front = own.length ? Math.max(...own.map(host => Math.max(host.cpus * CPU, 36))) + 8 : 0;
            const deep = own.length ? front + Math.max(...own.map(host => host.parked.length)) * PARK + 26 : 0;
            blocks.unshift({own, things, columns, front, deep, tower:own.length, w:Math.max(own.length * STEP - 30, Math.min(columns, things.length) * PITCH - 14), d:deep + Math.ceil(things.length / columns) * PITCH});
        }
        const pad = entry ? 14 : 22, strip = entry ? 28 : 44;
        const area = blocks.reduce((sum, block) => sum + (block.w + 16) * (block.d + 16), 0);
        const inner = shelve(blocks, Math.max(...blocks.map(block => block.w), Math.sqrt(area * shape), 0));
        return {id:entry?.id, label:(entry ?? site).label, blocks, pad, tower:blocks.some(block => block.tower) ? 1 : 0,
            w:Math.max(inner.w + 2 * pad, (entry ?? site).label.length * (entry ? 9 : 13) + 2 * pad), d:Math.max(inner.d, 20) + pad + strip};
    }
    function layout() {
        const towers = hosts();
        let along = 0;
        return Lab.data.sites.map(site => ({...measure(site, null, towers), site:site.id})).filter(site => site.blocks.length)
            .sort((left, right) => right.tower - left.tower || left.label.localeCompare(right.label, 'fr')).map(site => {
                // Side by side on a wide screen, one behind the other on a phone.
                site.x = tall ? -site.w / 2 : along;
                site.z = tall ? along : -site.d / 2;
                along += (tall ? site.d : site.w) + 90;
                site.areas = []; site.towers = []; site.things = []; site.h = 60;
                (function put(area, x, z, level) {
                    site.areas.push({id:area.id ?? '', label:area.label, x, z, w:area.w, d:area.d, y:level * 2});
                    for (const block of area.blocks) {
                        const left = x + area.pad + block.x, back = z + area.pad + block.z;
                        if (block.blocks) { put(block, left, back, level + 1); continue; }
                        block.own.forEach((host, index) => {
                            const deep = Math.max(host.cpus * CPU, 36);
                            site.h = Math.max(site.h, host.memory * GIO + 80);
                            site.towers.push({host, deep, x:left + index * STEP, y:level * 2, z:back + block.front - deep, area:area.id ?? ''});
                        });
                        block.things.forEach((item, index) => site.things.push({item, x:left + index % block.columns * PITCH, y:level * 2, z:back + block.deep + Math.floor(index / block.columns) * PITCH}));
                    }
                })(site, site.x, site.z, 0);
                return site;
            });
    }
    function build() {
        let order = 0;
        anchors.clear();
        const groups = places.map(site => {
            const parts = [];
            const floor = box('l3-floor', {x:site.x, y:-16, z:site.z, w:site.w, h:16, d:site.d}).attr({'data-place':site.site, 'data-zone':''});
            floor.children('.f-top').append(text('span', '', site.label));
            parts.push(floor);
            for (const area of site.areas.slice(1)) {
                const ground = box('l3-zone', {x:area.x, y:area.y, z:area.z, w:area.w, h:0, d:area.d}, ['top']).attr({'data-place':site.site, 'data-zone':area.id, title:area.label});
                ground.children().append(text('span', '', area.label));
                parts.push(ground);
            }
            for (const {host, deep, x, y:ground, z} of site.towers) {
                const high = Math.max(host.memory * GIO, 30);
                // One plinth per hypervisor: its stopped guests lie at the foot of its tower.
                parts.push(box('l3-plinth', {x:x - 8, y:ground + .5, z:z - 8, w:WIDE + 16, h:0, d:deep + 16 + host.parked.length * PARK}, ['top']));
                host.parked.forEach((item, index) => {
                    const why = item.allocated ? 'arrêtée' : 'non suivie';
                    const flat = pressable(box('l3-parked', {x, y:ground + 1.5, z:z + deep + 6 + index * PARK, w:WIDE, h:0, d:PARK - 4}, ['top']), item, item.label + ', VM ' + why + ' sur ' + hostName(host.item));
                    flat.children().append(icon(item.allocated ? 'power-off' : 'circle-question'), text('b', '', item.label));
                    anchors.set(item.id, {x:x + WIDE / 2, y:ground + 2, z:z + deep + 6 + index * PARK + PARK / 2});
                    parts.push(flat);
                });
                parts.push(box('', {x:x - 25, y:ground + .8, z:z - 25, w:WIDE + 50, h:0, d:deep + 50}, ['top']).addClass('l3-glass l3-shade'));
                let y = ground + 1;
                for (const item of [...host.placed].sort((left, right) => sizeOf(right, 'memory') - sizeOf(left, 'memory'))) {
                    const size = sizeOf(item, 'memory') ?? 0, cpus = item.allocated.cpus, d = Math.min(deep - 8, Math.max(10, cpus * CPU));
                    const label = item.label + ', ' + number.format(size) + ' Gio et ' + cpus + ' vCPU attribués';
                    const block = pressable(box('l3-vm', {x:x + 4, y, z:z + deep - 4 - d, w:WIDE - 8, h:Math.max(6, size * GIO - 2), d, n:order++, used:0}), item, label).toggleClass('is-unknown', item.state === 'Inconnu');
                    if (size * GIO >= 18) block.children('.f-front,.f-back').append(text('b', '', shortName(item)), '<em class="fst-normal"></em>');
                    parts.push(block);
                    anchors.set(item.id, {x:x + WIDE / 2, y:y + size * GIO / 2, z:z + deep - 4});
                    y += size * GIO;
                }
                parts.push(box('l3-glass', {x, y:ground, z, w:WIDE, h:high, d:deep}, ['back', 'left', 'right', 'front']).toggleClass('is-off', !host.on));
                anchors.set(host.item.id, {x:x + WIDE / 2, y:high, z:z + deep / 2});
                parts.push($('<div class="l3-tag">').toggleClass('is-off', !host.on).css({'--x':x + WIDE / 2, '--y':Math.max(high, y) + 30, '--z':z + deep / 2}).append($('<button type="button">').attr('data-id', host.item.id)
                    .append(document.createTextNode(hostName(host.item)), text('small', '', host.on ? number.format(Math.max(0, host.memory - host.givenMemory)) + ' Gio libres' : 'éteint'))));
            }
            for (const {item, x, y, z} of site.things) {
                const on = isOn(item), h = on ? 20 : 3;
                const tile = pressable(box('l3-tile', {x, y:y + 1, z, w:TILE, h, d:TILE}, on ? undefined : ['top']), item, item.label + ', ' + item.kind + (on ? ', en ligne' : ''));
                tile.toggleClass('is-on', !!on).children('.f-top').append(iconFor(item));
                anchors.set(item.id, {x:x + TILE / 2, y:y + h, z:z + TILE / 2});
                parts.push(tile);
            }
            return $('<div class="l3-site">').attr('data-site', site.site).append(parts);
        });
        const active = document.activeElement?.closest?.('#l3World') ? $(document.activeElement).attr('data-id') : null;
        world.empty().append(groups);
        if (active) world.find('[data-id="' + active + '"]').trigger('focus');
    }
    function update() {
        world.find('[data-id]').each(function () {
            const level = LabAlerts.level(Lab.data.alerts, $(this).attr('data-id'));
            $(this).toggleClass('is-alert', !!level && level !== 'info').toggleClass('is-critical', level === 'critical');
        });
        for (const item of Lab.data.nodes.filter(isGuest)) {
            const block = world.find('.l3-vm[data-id="' + item.id + '"]'), fill = used(item);
            if (!block.length) continue;
            block.css('--used', fill ?? 0).find('em').text(fill == null ? '' : whole.format(fill) + ' %');
            const cpu = metric(item, 'cpu_percent');
            block.attr('title', item.label + ' · ' + number.format(sizeOf(item, 'memory')) + ' Gio, ' + item.allocated.cpus + ' vCPU' + (fill == null ? '' : ' · RAM ' + whole.format(fill) + ' %') + (cpu == null ? '' : ' · CPU ' + whole.format(cpu) + ' %'));
        }
    }

    // --- Flows: arcs drawn over the model with the same camera
    function project(point, view = camera, width = stage.width(), height = stage.height()) {
        const a = view.ry * Math.PI / 180, b = -view.rx * Math.PI / 180;
        const x = point.x - view.cx, y = view.cy - point.y, z = point.z - view.cz;
        const deep = -x * Math.sin(a) + z * Math.cos(a), side = x * Math.cos(a) + z * Math.sin(a);
        const near = DEPTH / (DEPTH - view.s * (y * Math.sin(b) + deep * Math.cos(b)));
        return [width / 2 + side * view.s * near, height / 2 + (y * Math.cos(b) - deep * Math.sin(b)) * view.s * near];
    }
    const looks = {physical:['--physical', [], .05, 10], virtual:['--soft', [6, 5], .05, 10], declared:['--soft', [2, 6], .16, 40], observed:['--physical', [3, 4], .16, 30], traffic:['--traffic', [], .24, 50], work:['--work', [], .32, 80], proxy:['--proxy', [9, 3], .28, 60]};
    function collect() {
        edges = links(layer).filter(edge => anchors.has(edge.from) && anchors.has(edge.to) && (!focus || shown(edge.from) || shown(edge.to)));
        const legend = [...new Set(edges.map(edge => edge.kind))].map(kind => $('<span>').append($('<i class="l3-line">').toggleClass('is-dashed', looks[kind][1].length > 0).css('--edge-color', 'var(' + looks[kind][0] + ')'), document.createTextNode(linkKinds[kind])));
        const bytes = edges.reduce((sum, edge) => sum + (edge.bytes ?? 0), 0);
        $('#l3Legend').empty().append(legend.length ? legend : layer === 'none' ? [] : text('span', '', 'Aucun flux de ce type ici en ce moment.'), bytes ? text('span', '', whole.format(bytes / 1024) + ' Kio collectés sur la dernière heure') : null);
    }
    function shown(id) { return Lab.data.nodes.find(item => item.id === id)?.site === focus; }
    function paint(now) {
        const ratio = window.devicePixelRatio || 1, wide = stage.width(), high = stage.height(), ctx = canvas.getContext('2d');
        if (canvas.width !== Math.round(wide * ratio) || canvas.height !== Math.round(high * ratio)) { canvas.width = Math.round(wide * ratio); canvas.height = Math.round(high * ratio); }
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        ctx.clearRect(0, 0, wide, high);
        const style = getComputedStyle(document.body), ground = style.getPropertyValue('--ground');
        const lit = hover && edges.some(edge => edge.from === hover || edge.to === hover) ? hover : null;
        for (const edge of edges) {
            const a = anchors.get(edge.from), b = anchors.get(edge.to), [name, dash, bend, lift] = looks[edge.kind] ?? looks.declared, color = style.getPropertyValue(name);
            const rise = lift + Math.hypot(a.x - b.x, a.z - b.z) * bend;
            const at = t => project({x:a.x + (b.x - a.x) * t, y:a.y + (b.y - a.y) * t + 4 * t * (1 - t) * rise, z:a.z + (b.z - a.z) * t});
            ctx.globalAlpha = lit && edge.from !== lit && edge.to !== lit ? .12 : .9;
            ctx.beginPath();
            for (let step = 0; step <= 48; ++step) ctx.lineTo(...at(step / 48));
            ctx.setLineDash(dash); ctx.lineWidth = edge.kind === 'work' ? 3.5 : 2; ctx.strokeStyle = color; ctx.stroke(); ctx.setLineDash([]);
            if (!edge.animated) continue;
            for (let dot = 0; dot < 3; ++dot) {
                ctx.beginPath(); ctx.arc(...at(still ? (dot + .5) / 3 : (now / (edge.kind === 'work' ? 1600 : 3600) + dot / 3) % 1), 4, 0, 7);
                ctx.fillStyle = color; ctx.fill(); ctx.lineWidth = 2; ctx.strokeStyle = ground; ctx.stroke();
            }
        }
        ctx.globalAlpha = 1;
    }
    let painted = 0, due = true;
    (function loop(now) {
        // Camera moves are painted at once; travelling dots are fine at 30 images per second.
        if (due || (!still && now - painted > 32 && edges.some(edge => edge.animated))) { due = false; painted = now; paint(now); }
        requestAnimationFrame(loop);
    })(0);

    // --- Camera
    function look() {
        world.css({'--rx':camera.rx, '--ry':camera.ry, '--s':camera.s, '--cx':camera.cx, '--cy':camera.cy, '--cz':camera.cz});
        stage.toggleClass('is-far', camera.s < .5).toggleClass('is-all', !focus);
        due = true;
    }
    let trip = 0;
    function glide(target) {
        const from = {...camera}, start = performance.now(), mine = ++trip;
        from.ry = ((from.ry - target.ry + 180) % 360 + 360) % 360 - 180 + target.ry;
        (function step(now) {
            if (mine !== trip) return;
            const t = Math.min(1, Math.max(0, (now - start) / 700)), ease = 1 - (1 - t) ** 3;
            for (const key in target) camera[key] = from[key] + (target[key] - from[key]) * ease;
            look();
            if (t < 1) requestAnimationFrame(step);
        })(start);
    }
    // Everything that must stay visible: the floors, and the towers with their names.
    function corners(sites, area) {
        const inside = tower => !area || (tower.x >= area.x && tower.x < area.x + area.w && tower.z >= area.z && tower.z < area.z + area.d);
        const block = ({x, z, w, d}, y) => [[x, z], [x + w, z], [x, z + d], [x + w, z + d]].map(([x, z]) => ({x, y, z}));
        return [...(area ? [area] : sites).flatMap(part => block(part, -16)),
            ...sites.flatMap(site => site.towers.filter(inside).flatMap(({x, z, deep, host}) => block({x, z, w:WIDE, d:deep}, host.memory * GIO + 30)))];
    }
    // The part of the screen left free by the buttons and the legend.
    function room() {
        const top = stage[0].getBoundingClientRect().top, tools = $('.l3-tools')[0].getBoundingClientRect().bottom - top, height = stage.height();
        const low = large.matches ? $('#l3Help')[0].getBoundingClientRect().top - top - 8 : height - (tall ? 56 : 10);
        return {left:16, right:stage.width() - 16, top:tools + 34, bottom:Math.max(low, tools + 100), width:stage.width(), height};
    }
    // Largest scale, and centre, for which these points fill the free part of the screen.
    function fit(points, angles, free = room()) {
        const view = {...angles, s:.1, cx:0, cy:0, cz:0}, a = view.ry * Math.PI / 180, b = view.rx * Math.PI / 180;
        for (let turn = 0; turn < 14; turn++) {
            const seen = points.map(point => project(point, view, free.width, free.height)), xs = seen.map(at => at[0]), ys = seen.map(at => at[1]);
            const left = Math.min(...xs), right = Math.max(...xs), top = Math.min(...ys), bottom = Math.max(...ys);
            const side = ((left + right) - (free.left + free.right)) / 2 / view.s, rise = ((top + bottom) - (free.top + free.bottom)) / 2 / view.s;
            view.cx += side * Math.cos(a); view.cz += side * Math.sin(a); view.cy -= rise / Math.cos(b);
            view.s = Math.min(1.5, view.s * Math.min((free.right - free.left) / (right - left), (free.bottom - free.top) / (bottom - top)));
        }
        return view;
    }
    // Spread the zones in width or in depth, whichever shows the lab largest on this screen.
    function arrange() {
        let best = null;
        const free = room();
        for (const ratio of tall ? [1, .6, 1.6] : [2, 1.2, 3.2, 5]) {
            shape = ratio;
            const scale = fit(corners(layout()), {rx:home.rx, ry:tall ? home.ry : -18}, free).s;
            if (!best || scale > best.scale * 1.04) best = {ratio, scale};
        }
        shape = best.ratio;
    }
    function frame(smooth) {
        const open = places.filter(site => !focus || site.site === focus);
        if (!open.length) return;
        const area = zone && open[0].areas.find(area => area.id === zone), parts = area ? [area] : open;
        world.children().each(function () { $(this).prop('hidden', !!focus && $(this).attr('data-site') !== focus); });
        const points = corners(open, area), turns = tall ? [focus ? home.ry : -28] : focus ? [-28, -20, -36] : [-18, -12, -26];
        // Among a few close points of view, keep the one that shows the model largest.
        const target = turns.flatMap(ry => (tall ? [home.rx] : [home.rx, 22]).map(rx => fit(points, {rx, ry}))).reduce((best, view) => view.s > best.s * 1.04 ? view : best);
        fitted = target.s;
        collect();
        drag = null;
        if (smooth && !still) glide(target); else { ++trip; Object.assign(camera, target); look(); }
        stage.removeClass('is-moving');
        $('#l3Drag').attr('aria-pressed', false).find('i').attr('class', 'fa-solid fa-rotate');
        $('#l3Drag span').text('Tourner');
    }
    // Slide along the ground so that it follows the pointer, without leaving the model.
    function slide(x, y) {
        const a = camera.ry * Math.PI / 180, side = -x / camera.s, deep = -y / camera.s / Math.max(.3, Math.sin(camera.rx * Math.PI / 180));
        const open = places.filter(site => !focus || site.site === focus);
        const within = (value, low, high) => Math.min(Math.max(value, low), high);
        camera.cx = within(camera.cx + side * Math.cos(a) - deep * Math.sin(a), Math.min(...open.map(site => site.x)), Math.max(...open.map(site => site.x + site.w)));
        camera.cz = within(camera.cz + side * Math.sin(a) + deep * Math.cos(a), Math.min(...open.map(site => site.z)), Math.max(...open.map(site => site.z + site.d)));
        look();
    }
    // The point under the pointer stays in place while zooming.
    function zoom(factor, x, y) {
        const before = camera.s, rect = stage[0].getBoundingClientRect();
        ++trip;
        camera.s = Math.min(Math.max(camera.s * factor, fitted * .5), fitted * 5);
        const grown = camera.s / before;
        if (x === undefined) look(); else slide((x - rect.left - rect.width / 2) * (1 - grown), (y - rect.top - rect.height / 2) * (1 - grown));
        showDrag();
    }
    // Once zoomed in, dragging moves the model; the button switches back to turning it.
    function moves() { return drag ? drag === 'move' : camera.s > fitted * 1.15; }
    function showDrag() {
        const move = moves();
        stage.toggleClass('is-moving', move);
        $('#l3Drag').attr('aria-pressed', move).find('i').attr('class', 'fa-solid fa-' + (move ? 'up-down-left-right' : 'rotate'));
        $('#l3Drag span').text(move ? 'Déplacer' : 'Tourner');
    }
    function turn(x, y) { camera.ry += x; camera.rx = Math.min(85, Math.max(4, camera.rx + y)); look(); }
    function short(label) { return label ? label.split(' — ')[0].replace(' déclaré', '') : 'Tout'; }
    function remember() { try { localStorage.setItem('lab-3d', JSON.stringify({site:focus, zone, layer})); } catch { /* private browsing */ } }
    function go(site, area) {
        focus = site || null; zone = area || '';
        remember();
        renderSites();
        $('#l3Sites [aria-pressed=true]')[0]?.scrollIntoView({inline:'nearest', block:'nearest'});
        frame(true);
    }
    function renderSites() {
        $('#l3Sites').empty().append([null, ...places].map(site => $('<button type="button" class="btn">').attr('aria-pressed', focus === (site?.site ?? null)).text(short(site?.label)).on('click', () => go(site?.site))),
            $('<button type="button" class="btn" aria-label="Recentrer la vue">').append(icon('expand')).on('click', () => frame(true)));
        const options = [];
        for (const site of places.filter(site => !focus || site.site === focus)) (function add(parent, path) {
            for (const entry of zonesIn(site.site, parent)) {
                options.push($('<option>').val(site.site + '|' + entry.id).text((focus ? '' : short(site.label) + ' › ') + path + entry.label));
                add(entry.id, path + entry.label + ' › ');
            }
        })(null, '');
        $('#l3Zone').empty().append($('<option value="">').text('Toutes les zones'), options).val(zone ? focus + '|' + zone : '').prop('disabled', !options.length);
    }
    $('#l3Zone').on('change', function () { const [site, area] = this.value.split('|'); go(this.value ? site : focus, area); });
    $('#l3Drag').on('click', () => { drag = moves() ? 'turn' : 'move'; showDrag(); });
    $('#l3Layer').append(Object.entries(layers).map(([key, label]) => $('<option>').val(key).text(label))).val(layer).on('change', function () { layer = this.value; remember(); collect(); due = true; });
    stage.on('pointerover', '[data-id]', function (event) { if (event.pointerType === 'mouse') { hover = $(this).attr('data-id'); due = true; } })
        .on('pointerout', '[data-id]', () => { hover = null; due = true; })
        .on('focusin', '[data-id]', function () { hover = $(this).attr('data-id'); due = true; }).on('focusout', () => { hover = null; due = true; });
    $(document).on('lab:theme', () => { due = true; });

    // On a phone the legend lies under the model: this button leads to it.
    $('#l3ToHelp').on('click', () => $('#l3Help')[0].scrollIntoView({behavior:still ? 'auto' : 'smooth', block:'end'}));

    const fingers = new Map();
    let moved = 0, spin = 0, spread = 0, pan = false;
    function middle() { const [one, two] = [...fingers.values()]; return {x:(one.x + two.x) / 2, y:(one.y + two.y) / 2}; }
    function gap() { const [one, two] = [...fingers.values()]; return Math.hypot(one.x - two.x, one.y - two.y); }
    stage.on('pointerdown', event => {
        if (!fingers.size) moved = 0;
        fingers.set(event.pointerId, {x:event.clientX, y:event.clientY});
        spin = 0;
        // Right button, or Shift, does the other movement.
        pan = moves() !== (event.button === 2 || event.shiftKey);
        if (fingers.size === 2) spread = gap();
    });
    $(window).on('pointermove', event => {
        const last = fingers.get(event.pointerId);
        if (!last) return;
        const x = event.clientX - last.x, y = event.clientY - last.y, old = fingers.size === 2 ? middle() : null;
        fingers.set(event.pointerId, {x:event.clientX, y:event.clientY});
        moved += Math.abs(x) + Math.abs(y);
        if (fingers.size === 2) {
            const now = gap(), at = middle();
            slide(at.x - old.x, at.y - old.y);
            if (spread) zoom(now / spread, at.x, at.y);
            spread = now;
            return;
        }
        if (moved < 7) return;
        ++trip;
        stage.addClass('is-turning');
        if (pan) { slide(x, y); return; }
        spin = x * .35;
        turn(spin, y * .25);
    }).on('pointerup pointercancel', event => {
        if (!fingers.delete(event.pointerId) || fingers.size) return;
        stage.removeClass('is-turning');
        if (!still && moved >= 7) requestAnimationFrame(coast);
    }).on('resize', () => {
        // The browser bars come and go while scrolling: the view only changes with the size of the model.
        if (!Lab.data || sized === stage.width() + 'x' + stage.height()) return;
        draw();
        frame();
    });
    function coast() { if (fingers.size || Math.abs(spin) < .05) return; spin *= .93; turn(spin, 0); requestAnimationFrame(coast); }
    stage[0].addEventListener('wheel', event => { event.preventDefault(); zoom(Math.exp(-event.deltaY * .0015), event.clientX, event.clientY); }, {passive:false});
    stage.on('contextmenu', event => event.preventDefault());
    stage.on('click', '[data-zone]', function () { if (moved < 7) go($(this).attr('data-place'), $(this).attr('data-zone')); });
    stage.on('click', '[data-id]', function () { if (moved < 7) openSheet($(this).attr('data-id')); });
    stage.on('keydown', event => {
        if (['Enter', ' '].includes(event.key) && $(event.target).is('[role=button]')) { event.preventDefault(); openSheet($(event.target).attr('data-id')); return; }
        const step = {ArrowLeft:[60, 0], ArrowRight:[-60, 0], ArrowUp:[0, 60], ArrowDown:[0, -60]}[event.key];
        if (step && moves() !== event.shiftKey) { event.preventDefault(); ++trip; slide(...step); return; }
        const act = {ArrowLeft:() => turn(-8, 0), ArrowRight:() => turn(8, 0), ArrowUp:() => turn(0, 6), ArrowDown:() => turn(0, -6), '+':() => zoom(1.2), '-':() => zoom(1 / 1.2)}[event.key];
        if (act) { event.preventDefault(); act(); }
    });

    function draw() {
        tall = stage.width() < stage.height();
        const size = stage.width() + 'x' + stage.height();
        if (size !== sized && Lab.data.sites.length) { sized = size; arrange(); }
        places = layout();
        // Rebuild only when something appears, moves, stops or changes size.
        const next = JSON.stringify([tall, shape, ...places.map(site => [site.site, site.label, site.areas, site.things.map(({item, x, z}) => [item.id, item.label, !!isOn(item), x, z]),
            site.towers.map(({host}) => [host.item.id, host.on, host.memory, host.cpus, [...host.placed, ...host.parked].map(item => [item.id, item.label, item.state, item.allocated])])])]);
        if (next !== signature) {
            const first = !signature;
            signature = next;
            if (!places.some(site => site.site === focus && (!zone || site.areas.some(area => area.id === zone)))) { focus = null; zone = ''; }
            build();
            if (first) { world.addClass('is-new'); setTimeout(() => world.removeClass('is-new'), 2500); frame(); }
            renderSites();
        }
        update();
        collect();
        due = true;
    }
    Lab.start(draw);
});
