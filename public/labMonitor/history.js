'use strict';

(() => {
    const form = document.getElementById('labHistory');
    if (!form) return;
    const charts = document.getElementById('labHistoryCharts');
    const status = document.getElementById('labHistoryStatus');
    const collections = document.getElementById('labCollections');
    const collectionRows = document.getElementById('labCollectionRows');
    const moreCollections = document.getElementById('labCollectionsMore');
    const collectionStatus = document.getElementById('labCollectionsStatus');
    const collectionClock = new Intl.DateTimeFormat('fr-FR', {dateStyle:'short',timeStyle:'medium'});
    let before = null;
    const number = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 });
    const clock = new Intl.DateTimeFormat('fr-FR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    const definitions = [
        ['cpu_percent', 'Utilisation CPU', '%', '--cpu', 1],
        ['memory_used', 'RAM utilisée', 'Gio', '--ram', 1024 ** 3],
        ['disk_free', 'Espace disque libre', 'Gio', '--disk', 1024 ** 3],
        ['gpu_percent', 'Utilisation GPU', '%', '--violet', 1],
        ['temp_celsius', 'Température mesurée', '°C', '--red', 1],
        ['battery_percent', 'Batterie', '%', '--teal', 1],
        ['battery_temperature_celsius', 'Température de la batterie', '°C', '--red', 1],
    ];
    let pending;
    let snapshot;

    function draw(series, data, metric) {
        const [key, label, unit, ink, divisor] = metric;
        const { canvas, summary } = series;
        const points = data.points[key].map(([t, value, count]) => [t, value / divisor, count]);
        if (!points.length) {
            canvas.hidden = true;
            summary.textContent = 'Aucune mesure sur cette période.';
            return;
        }
        canvas.hidden = false;
        const latest = points.at(-1);
        summary.textContent = 'Dernière moyenne ' + number.format(latest[1]) + ' ' + unit
            + ' · ' + points.reduce((sum, point) => sum + point[2], 0) + ' mesures';
        canvas.setAttribute('aria-label', label + ', ' + summary.textContent);
        const width = canvas.clientWidth;
        const height = 168;
        const ratio = window.devicePixelRatio || 1;
        canvas.width = Math.round(width * ratio);
        canvas.height = Math.round(height * ratio);
        const ctx = canvas.getContext('2d');
        ctx.scale(ratio, ratio);
        const style = getComputedStyle(summary), foreground = style.color, color = style.getPropertyValue(ink);
        const left = 44;
        const bottom = height - 25;
        const plotWidth = Math.max(1, width - left - 10);
        const plotHeight = bottom - 12;
        const values = points.map(point => point[1]);
        const min = unit === '%' ? 0 : unit === '°C' ? Math.min(...values) - 0.5 : Math.max(0, Math.min(...values) - 0.5);
        const max = unit === '%' ? 100 : Math.max(min + 1, Math.max(...values) + 0.5);
        ctx.font = '11px system-ui, sans-serif';
        ctx.fillStyle = foreground;
        ctx.strokeStyle = foreground;
        ctx.globalAlpha = 0.25;
        for (const fraction of [0, 0.5, 1]) {
            const y = bottom - fraction * plotHeight;
            ctx.beginPath();
            ctx.moveTo(left, y);
            ctx.lineTo(left + plotWidth, y);
            ctx.stroke();
        }
        ctx.globalAlpha = 1;
        for (const fraction of [0, 0.5, 1]) {
            ctx.fillText(number.format(min + fraction * (max - min)), 0, bottom - fraction * plotHeight + 4);
        }
        const from = clock.format(data.from * 1000);
        const to = clock.format(data.until * 1000);
        ctx.fillText(from, left, height - 4);
        ctx.fillText(to, Math.max(left, width - ctx.measureText(to).width - 8), height - 4);

        ctx.strokeStyle = color;
        ctx.fillStyle = color;
        ctx.lineWidth = 2;
        let previous;
        for (const [time, value] of points) {
            const x = left + (time - data.from) / (data.until - data.from) * plotWidth;
            const y = bottom - (value - min) / (max - min) * plotHeight;
            ctx.beginPath();
            if (previous && time - previous[0] <= data.step) {
                ctx.moveTo(previous[1], previous[2]);
                ctx.lineTo(x, y);
                ctx.stroke();
            }
            ctx.beginPath();
            ctx.arc(x, y, 2, 0, 2 * Math.PI);
            ctx.fill();
            previous = [time, x, y];
        }
    }

    const series = definitions.map(([, label]) => {
        const column = document.createElement('div');
        column.className = 'col-12 col-lg-4';
        column.innerHTML = '<article class="card h-100"><div class="card-body"><h3 class="h6"></h3><p class="small"></p>'
            + '<canvas class="w-100" style="height:168px" role="img" hidden></canvas></div></article>';
        column.querySelector('h3').textContent = label;
        charts.append(column);
        return { canvas: column.querySelector('canvas'), summary: column.querySelector('p') };
    });

    function render() {
        if (snapshot) series.forEach((item, index) => draw(item, snapshot, definitions[index]));
    }

    function appendCollections(data) {
        for (const sample of data.collections) {
            const row = collectionRows.insertRow();
            row.insertCell().textContent = collectionClock.format(sample.at * 1000);
            row.insertCell().textContent = sample.label;
        }
        before = data.collections_before;
        moreCollections.hidden = before === null;
        collections.hidden = collectionRows.rows.length === 0;
    }

    moreCollections.addEventListener('click', async () => {
        const request = pending;
        const params = new URLSearchParams(new FormData(form));
        params.set('before',before);
        moreCollections.disabled = true;
        collectionStatus.textContent = '';
        try {
            const response = await fetch('/lab-monitor/history?' + params,{signal:request.signal,cache:'no-store'});
            if (!response.ok) throw Error('history');
            const data = await response.json();
            if (pending === request) appendCollections(data);
        } catch {
            if (!request.signal.aborted) collectionStatus.textContent = 'Impossible de charger les relevés précédents.';
        } finally {
            if (pending === request) moreCollections.disabled = false;
        }
    });

    async function load() {
        if (!form.elements.equipment.value) {
            status.textContent = 'Aucun équipement disponible.';
            return;
        }
        pending?.abort();
        const request = new AbortController();
        pending = request;
        collectionRows.replaceChildren();
        collections.hidden = true;
        moreCollections.disabled = false;
        collectionStatus.textContent = '';
        status.textContent = 'Chargement de l’historique…';
        try {
            const params = new URLSearchParams(new FormData(form));
            const response = await fetch('/lab-monitor/history?' + params, { signal: request.signal, cache: 'no-store' });
            if (!response.ok) throw Error('history');
            const data = await response.json();
            if (pending !== request) return;
            snapshot = data;
            appendCollections(data);
            render();
            status.textContent = 'Heures affichées dans le fuseau du navigateur.';
        } catch (error) {
            if (request.signal.aborted) return;
            snapshot = undefined;
            series.forEach(item => { item.canvas.hidden = true; item.summary.textContent = ''; });
            status.textContent = 'Historique indisponible.';
        }
    }

    form.addEventListener('change', load);
    form.addEventListener('submit', event => { event.preventDefault(); });
    window.addEventListener('resize', render);
    document.addEventListener('lab:theme', render);
    load();
})();
