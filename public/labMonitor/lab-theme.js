// Light or dark for every Lab Monitor page. Loaded in <head>, before jQuery, so that the page is never painted in the wrong theme.
(function () {
    'use strict';

    const KEY = 'lab-reservoirs-theme'; // Name kept: it holds the choice already made on a device.
    const system = matchMedia('(prefers-color-scheme:dark)');
    let chosen = null;
    try { chosen = localStorage.getItem(KEY); } catch {}

    function apply() {
        const value = chosen ?? (system.matches ? 'dark' : 'light');
        document.documentElement.dataset.bsTheme = value;
        document.documentElement.style.colorScheme = value;
        document.dispatchEvent(new Event('lab:theme'));
    }

    apply();
    system.addEventListener('change', apply);
    window.addEventListener('storage', event => { if (event.key === KEY) { chosen = event.newValue; apply(); } });
    document.addEventListener('DOMContentLoaded', () => {
        document.getElementById('labTheme')?.addEventListener('click', () => {
            chosen = document.documentElement.dataset.bsTheme === 'dark' ? 'light' : 'dark';
            try { localStorage.setItem(KEY, chosen); } catch {}
            apply();
        });
        // On a phone the menu scrolls: start with the current page in view.
        const nav = document.querySelector('.lab-nav'), current = nav?.querySelector('[aria-current]');
        if (current) nav.scrollLeft = current.offsetLeft - nav.offsetLeft - (nav.clientWidth - current.offsetWidth) / 2;
    });
})();
