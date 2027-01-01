// Active alerts: one wording for every Lab Monitor page, and the bell of the top bar. Loaded in <head>, where jQuery is not there yet.
window.LabAlerts = (function () {
    'use strict';

    const number = new Intl.NumberFormat('fr-FR', {maximumFractionDigits:1});
    const relative = new Intl.RelativeTimeFormat('fr', {numeric:'always'});
    const units = {disk_free_pct:' % libres', host_memory_pct:' % utilisés', temp_celsius:' °C'};
    let alerts = null, button, panel;

    function date(value) { return Date.parse(value.includes('T') ? value : value.replace(' ', 'T') + 'Z'); }
    function since(alert) {
        const seconds = Math.max(0, (Date.now() - date(alert.at)) / 1000);
        for (const [unit, size] of [['day', 86400], ['hour', 3600], ['minute', 60]])
            if (seconds >= size) return relative.format(-Math.floor(seconds / size), unit).replace('il y a', 'depuis');
        return 'à l’instant';
    }
    function value(alert) {
        // Certificates, tasks and backups are named rather than counted.
        if (alert.items?.length) return alert.items.slice(0, 3).join(', ') + (alert.count > 3 ? ' et ' + (alert.count - 3) + (alert.count > 4 ? ' autres' : ' autre') : '');
        if (alert.value == null || alert.unit == null || alert.unit === 's') return '';
        return number.format(alert.value) + (units[alert.kind] ?? ' ' + alert.unit);
    }
    function describe(alert) { return [alert.label, value(alert), since(alert)].filter(Boolean).join(' · '); }
    // An absent hypervisor is worth showing, not counting.
    function counted(list) { return list.filter(alert => alert.severity !== 'info'); }
    function look(severity) { return {critical:' is-critical', info:' is-info'}[severity] ?? ''; }
    function on(list, id) { return list.filter(alert => alert.node === id); }
    // Worst state of an equipment: '', 'info' (absent hypervisor), 'warning' or 'critical'.
    function level(list, id) {
        const own = on(list, id);
        return !own.length ? '' : ['critical', 'warning'].find(severity => own.some(alert => alert.severity === severity)) ?? 'info';
    }
    function create(tag, cls, text) {
        const element = document.createElement(tag);
        if (cls) element.className = cls;
        if (text) element.textContent = text;
        return element;
    }
    function icon(severity, cls) { const element = create('i', 'fa-solid fa-' + (severity === 'info' ? 'power-off ' : 'triangle-exclamation ') + cls); element.setAttribute('aria-hidden', 'true'); return element; }
    function mark(list, id) {
        const worst = level(list, id);
        if (!worst) return null;
        const element = icon(worst, 'lab-mark' + look(worst));
        element.removeAttribute('aria-hidden');
        element.setAttribute('role', 'img');
        element.setAttribute('aria-label', worst === 'info' ? 'Absent' : 'En alerte');
        element.title = on(list, id).map(describe).join('\n');
        return element;
    }
    function row(alert, name, open) {
        const element = create('button', 'lab-alert' + look(alert.severity)), body = create('span');
        element.type = 'button';
        body.append(create('strong', '', name), create('span', '', describe(alert)));
        element.append(icon(alert.severity, ''), body);
        element.addEventListener('click', open);
        return element;
    }

    // --- Bell
    function show(alert) {
        panel.close();
        // A page that draws the equipment opens it in place; the others go to Réservoirs.
        if (document.dispatchEvent(new CustomEvent('lab:show', {detail:alert.node, cancelable:true}))) location.assign('/lab-monitor/reservoirs#' + alert.node);
    }
    function paint() {
        const count = counted(alerts ?? []).length, absent = (alerts?.length ?? 0) - count;
        const label = alerts === null ? 'Alertes indisponibles' : (count ? count + (count > 1 ? ' alertes' : ' alerte') : 'Aucune alerte')
            + (absent ? ', ' + absent + (absent > 1 ? ' hyperviseurs absents' : ' hyperviseur absent') : '');
        button.classList.toggle('is-critical', !!alerts?.some(alert => alert.severity === 'critical'));
        button.classList.toggle('is-warning', count > 0);
        button.querySelector('span').textContent = alerts === null ? '?' : count || '';
        button.setAttribute('aria-label', label);
        button.title = label;
        const list = panel.querySelector('div'), focus = [...list.children].indexOf(document.activeElement);
        list.replaceChildren(...(count ? [] : [create('p', '', alerts === null ? 'Impossible de lire les alertes. Nouvel essai dans quelques secondes.' : 'Aucune alerte en ce moment.')]),
            ...(alerts ?? []).map(alert => row(alert, alert.name, () => show(alert))));
        if (focus >= 0) (list.children[focus] ?? panel.querySelector('button'))?.focus();
    }
    async function read() {
        if (document.hidden) return;
        try {
            const answer = await fetch('/lab-monitor/alerts', {headers:{Accept:'application/json'}});
            if (!answer.ok) throw new Error(answer.status);
            alerts = await answer.json();
        } catch { alerts = null; }
        paint();
    }
    document.addEventListener('DOMContentLoaded', () => {
        button = document.getElementById('labBell');
        panel = document.getElementById('labAlerts');
        if (!button || !panel) return;
        button.addEventListener('click', () => { panel.showModal(); read(); });
        panel.addEventListener('click', event => { if (event.target === panel || event.target.closest('[data-close]')) panel.close(); });
        document.addEventListener('visibilitychange', read);
        read();
        setInterval(read, 15000);
    });

    // Result of a ping, port or web test, in one line.
    function check(test) {
        const state = {ok:'OK', failing:'un échec, nouvel essai', waiting:'en attente du premier résultat', paused:'suspendu'}[test.status]
            ?? 'En échec ' + since({at:test.since}) + ' (' + test.detail + ')';
        return [state, test.status === 'ok' && test.latency != null ? test.latency + ' ms' : '',
            test.certificate ? 'certificat jusqu’au ' + new Date(date(test.certificate)).toLocaleDateString('fr-FR') : '', test.target].filter(Boolean).join(' · ');
    }

    return {describe, check, counted, on, level, mark, row};
})();
