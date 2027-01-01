'use strict';

const status = document.getElementById('liveStatus');
const equipment = document.getElementById('equipment');
const feed = new EventSource('/lab-monitor/stream');
const date = value => value ? new Date(value.replace(' ', 'T') + 'Z').toLocaleString('fr-FR') : '—';
const number = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 });
const size = value => value === undefined ? '—' : number.format(value / (1024 ** 3)) + ' Gio';

function element(tag, classes, value) {
    const node = document.createElement(tag);
    node.className = classes;
    if (value !== undefined) node.textContent = value;
    return node;
}

feed.onmessage = ({ data }) => {
    const rows = JSON.parse(data);
    const cards = rows.map(item => {
        const col = element('div', 'col-12 col-md-6 col-xl-4');
        const card = element('article', 'card h-100');
        const body = element('div', 'card-body');
        const value = key => item.metrics[key]?.value;
        const cpu = value('cpu_percent');
        const ram = value('memory_used') === undefined
            ? size(value('memory_total')) + ' au total'
            : size(value('memory_used')) + ' sur ' + size(value('memory_total'));
        const root = value('disk_free') === undefined ? '—' : size(value('disk_free')) + ' libres';
        const load = value('load_1');
        const badge = item.state === 'En ligne' ? 'text-bg-success' : item.state === 'Hors ligne' ? 'text-bg-danger' : 'text-bg-secondary';
        body.append(element('h2', 'h5', item.name), element('span', 'badge mb-3 ' + badge, item.state));
        const metrics = element('dl', 'row mb-2');
        const entries = [
            ['CPU', cpu === undefined ? '—' : number.format(cpu) + ' %'],
            ['Charge', load === undefined ? '—' : number.format(load)],
            ['RAM', value('memory_total') === undefined ? '—' : ram],
            ['Disque racine', root],
        ];
        for (const [label, reading] of entries) {
            metrics.append(element('dt', 'col-6', label), element('dd', 'col-6', reading));
        }
        body.append(metrics, element('p', 'small mb-1', 'Dernière mesure ' + date(item.sample)),
            element('p', 'small mb-0', 'Dernier contact agent ' + date(item.ping)));
        card.append(body);
        col.append(card);
        return col;
    });
    equipment.replaceChildren(...cards);
    status.textContent = 'En direct';
    status.classList.add('online');
};
feed.onerror = () => { status.textContent = 'Reconnexion…'; status.classList.remove('online'); };
