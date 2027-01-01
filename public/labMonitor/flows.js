'use strict';

(() => {
    const status = document.getElementById('flowStatus');
    const filter = document.getElementById('flowTarget');
    const lanes = document.getElementById('flowLanes');
    const table = document.getElementById('flowJobs');
    const traffic = document.getElementById('flowTraffic');
    const clock = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'medium' });
    const number = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 });
    const active = new Set(['queued', 'claimed', 'running', 'preparing', 'leased']);
    const states = {
        queued: 'En attente', claimed: 'Pris en charge', preparing: 'Préparation',
        running: 'En cours', leased: 'Réservé', succeeded: 'Réussi', failed: 'Échec',
        cancelled: 'Annulé', timed_out: 'Délai dépassé', expired: 'Expiré', uncertain: 'Résultat inconnu',
    };
    let view;

    function element(tag, className, value) {
        const node = document.createElement(tag);
        node.className = className;
        if (value !== undefined) node.textContent = value;
        return node;
    }

    function labelTime(value) {
        const timestamp = value ? Date.parse(value.replace(' ', 'T') + 'Z') : NaN;
        return Number.isNaN(timestamp) ? '—' : clock.format(timestamp);
    }

    function formatBytes(bytes) {
        return bytes < 1024 ? number.format(bytes) + ' o' : number.format(bytes / 1024) + ' Kio';
    }

    function path(source, destination, detail) {
        const column = element('div', 'col-12 col-lg-4');
        const card = element('article', 'card h-100');
        const body = element('div', 'card-body');
        const route = element('h3', 'h6 d-flex align-items-center gap-2 flex-wrap mb-2');
        const arrow = element('i', 'fa-solid fa-arrow-right');
        arrow.setAttribute('aria-hidden', 'true');
        route.append(element('span', '', source), arrow, element('span', '', destination));
        body.append(route, element('p', 'small mb-0', detail));
        card.append(body);
        column.append(card);
        return column;
    }

    function render() {
        const seen = new Map();
        for (const row of view.jobs) {
            const target = row.target ?? 'Destination inconnue';
            if (!seen.has(target)) seen.set(target, { active: 0, finished: 0 });
            const counts = seen.get(target);
            if (active.has(row.state)) counts.active++;
            else counts.finished++;
        }
        const selected = filter.value;
        filter.replaceChildren(new Option('Toutes', ''), ...Array.from(seen.keys(), target => new Option(target, target)));
        if (seen.has(selected)) filter.value = selected;
        lanes.replaceChildren(...Array.from(seen, ([target, count]) => path(view.centre, target,
            count.active + ' en file ou en cours · ' + count.finished + ' terminées')));
        const displayed = view.jobs.filter(row => !filter.value || (row.target ?? 'Destination inconnue') === filter.value);
        if (!displayed.length) {
            const row = element('tr', '');
            const cell = element('td', 'text-secondary', 'Aucune tâche sur cette période.');
            cell.colSpan = 5;
            row.append(cell);
            table.replaceChildren(row);
        } else {
            table.replaceChildren(...displayed.map(row => {
                const tr = element('tr', '');
                const values = [
                    labelTime(row.finished_at ?? row.started_at ?? row.created_at),
                    row.target ?? '—', row.project ?? '—', row.action ?? '—',
                ];
                tr.append(...values.map(value => element('td', '', value)));
                const cell = element('td', '');
                const tone = row.state === 'succeeded' ? 'success' : row.state === 'failed' ? 'danger'
                    : active.has(row.state) ? 'warning' : 'secondary';
                cell.append(element('span', 'badge text-bg-' + tone, states[row.state] ?? row.state));
                tr.append(cell);
                return tr;
            }));
        }
        traffic.replaceChildren(...(view.traffic.length ? view.traffic.map(link => path(link.source ?? 'Agent', view.centre,
            formatBytes(link.bytes) + ' reçus · ' + link.requests + ' requêtes · ' + labelTime(link.last)))
            : [element('p', 'col-12 text-secondary', 'Aucune réception mesurée sur cette période.')]));
    }

    filter.addEventListener('change', () => { if (view) render(); });
    const feed = new EventSource('/lab-monitor/flows/stream');
    feed.onmessage = ({ data }) => {
        view = JSON.parse(data);
        render();
        status.textContent = 'En direct';
        status.classList.add('online');
    };
    feed.onerror = () => { status.textContent = 'Reconnexion…'; status.classList.remove('online'); };
})();
