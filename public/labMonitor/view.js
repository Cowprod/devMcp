$(function () {
    'use strict';

    const screen = $('#screen'), root = document.documentElement, address = location.pathname.replace(/\/$/, '') + '/data';
    const icons = {ok:'circle-check', warning:'triangle-exclamation', critical:'circle-xmark', off:'power-off', unknown:'circle-question'};
    const testIcons = {ok:'check', failing:'rotate', down:'xmark', waiting:'hourglass-half', paused:'pause'};
    let data = null, last = Date.now(), gone = false;

    const text = (tag, cls, value) => $('<' + tag + '>').addClass(cls).text(value);
    const icon = name => $('<i aria-hidden="true">').addClass('fa-solid fa-' + name);

    // --- Theme chosen in the settings, or the one of the screen
    const system = matchMedia('(prefers-color-scheme:dark)');
    function paintTheme() {
        const theme = data?.theme ?? screen.data('theme');
        root.dataset.bsTheme = root.style.colorScheme = theme === 'auto' ? (system.matches ? 'dark' : 'light') : theme;
    }
    system.addEventListener('change', paintTheme);

    function tile(item) {
        const box = $('<li class="sc-tile">').addClass('is-' + item.level);
        box.append($('<div class="sc-name">').append(icon(icons[item.level]), text('b', '', item.name)),
            $('<div class="sc-state">').append(text('span', '', item.kind), text('strong', '', item.state)));
        if (item.meters.length) box.append($('<dl class="sc-meters">').toggleClass('is-many', item.meters.length > 2).append(item.meters.map(meter => $('<div>').append(text('dt', '', meter.label), text('dd', '', meter.value + ' %'),
            $('<i>').css('--v', meter.value + '%').toggleClass('is-high', meter.value >= 90 && meter.label !== 'Batterie')))));
        if (item.tests.length) box.append($('<ul class="sc-tests">').append(item.tests.map(test => $('<li>').addClass('is-' + test.level).append(icon(testIcons[test.level]), text('span', '', test.name), text('em', '', test.state)))));
        return box;
    }
    function render() {
        paintTheme();
        const alerts = data.alerts.filter(alert => alert.severity !== 'info'), serious = alerts.some(alert => alert.severity === 'critical');
        const count = data.groups.reduce((sum, group) => sum + group.tiles.length, 0);
        document.title = (alerts.length ? '(' + alerts.length + ') ' : '') + data.name;
        $('.sc-top h1').text(data.name);
        $('#scSummary').attr('class', alerts.length ? serious ? 'is-critical' : 'is-warning' : 'is-ok').empty().append(icon(alerts.length ? 'triangle-exclamation' : 'circle-check'),
            document.createTextNode(alerts.length ? alerts.length + (alerts.length > 1 ? ' alertes' : ' alerte') : 'Aucune alerte'));
        // The screen stays readable when everything fails at once: the worst first, then the number of the others.
        const shown = data.alerts.slice(0, 8), rest = data.alerts.length - shown.length;
        $('#scAlerts').empty().append(shown.map(alert => $('<li>').addClass('is-' + alert.severity).append(icon(alert.severity === 'info' ? 'power-off' : 'triangle-exclamation'), text('b', '', alert.name), text('span', '', LabAlerts.describe(alert)))),
            rest > 0 ? text('li', 'is-info', 'et ' + rest + (rest > 1 ? ' autres' : ' autre')) : []);
        $('#scGroups').empty().append(count ? data.groups.map(group => $('<section class="sc-group">').css('--n', group.tiles.length).append(data.groups.length > 1 ? text('h2', '', group.title) : [], $('<ul class="sc-tiles">').append(group.tiles.map(tile))))
            : text('p', 'sc-empty', 'Aucun élément surveillé dans cette vue. Ajoutez-en depuis Lab Monitor, page Écrans.'));
        fit();
    }
    // Largest text for which everything holds on the screen. A phone scrolls instead.
    function fit() {
        const size = value => screen[0].style.setProperty('--size', value + 'px');
        if (innerWidth < 700) { size(16); return; }
        let low = 11, high = Math.max(14, Math.min(34, innerWidth / 30));
        for (let turn = 0; turn < 8; turn++) {
            const middle = (low + high) / 2;
            size(middle);
            if (screen[0].scrollHeight > innerHeight || screen[0].scrollWidth > innerWidth) high = middle; else low = middle;
        }
        size(low);
    }

    function tick() {
        $('#scClock').text(new Date().toLocaleTimeString('fr-FR', {hour:'2-digit', minute:'2-digit'}));
        // A frozen screen must never look like a healthy one.
        const stale = gone || Date.now() - last > 45000;
        if (stale !== screen.hasClass('is-stale')) { screen.toggleClass('is-stale', stale); setTimeout(fit); }
        $('#scStale').prop('hidden', !stale).text(gone ? 'Cette vue n’est plus disponible : son lien a changé ou elle a été archivée.' : 'Connexion perdue. Dernières données reçues à ' + new Date(last).toLocaleTimeString('fr-FR') + '.');
    }
    function read() {
        $.ajax({url:address, dataType:'json', cache:false, timeout:15000}).done(answer => {
            if (answer.version !== screen.data('version')) { location.reload(); return; }
            gone = false;
            last = Date.now();
            data = answer;
            render();
        }).fail(answer => { gone = answer.status === 404; }).always(() => { tick(); setTimeout(read, gone ? 60000 : 10000); });
    }

    // Keep the screen on where the browser allows it.
    async function awake() { try { if (!document.hidden) await navigator.wakeLock?.request('screen'); } catch { /* refused: the device decides */ } }
    document.addEventListener('visibilitychange', awake);
    $(window).on('resize', () => { if (data) fit(); });
    document.fonts?.ready.then(() => { if (data) fit(); });
    awake();
    paintTheme();
    tick();
    setInterval(tick, 1000);
    read();
});
