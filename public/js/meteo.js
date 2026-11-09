(() => {
    'use strict';
    const dialog = document.querySelector('[data-weather-details-modal]');
    const opener = document.querySelector('[data-weather-details-open]');
    const fallback = document.querySelector('[data-weather-details-fallback]');
    const content = document.querySelector('[data-weather-details-content]');
    const slot = dialog?.querySelector('[data-weather-details-slot]');
    if (!dialog || typeof dialog.showModal !== 'function' || !opener || !fallback || !content || !slot) return;

    slot.append(content);
    fallback.hidden = true;
    opener.hidden = false;
    opener.addEventListener('click', () => {
        if (!dialog.open) dialog.showModal();
    });
    dialog.querySelector('[data-weather-details-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => opener.focus({preventScroll: true}));
    const outside = event => {
        const bounds = dialog.getBoundingClientRect();
        return event.clientX < bounds.left || event.clientX > bounds.right
            || event.clientY < bounds.top || event.clientY > bounds.bottom;
    };
    let backdropPointer = false;
    dialog.addEventListener('pointerdown', event => { backdropPointer = event.target === dialog && outside(event); });
    dialog.addEventListener('click', event => {
        if (backdropPointer && event.target === dialog && outside(event)) dialog.close();
        backdropPointer = false;
    });
})();

(() => {
    'use strict';
    const themeControl = document.querySelector('[data-theme-control]');
    const themeChoice = document.getElementById('theme-choice');
    const validThemes = ['system', 'light', 'dark'];
    const applyTheme = (choice) => {
        if (choice === 'system') document.documentElement.removeAttribute('data-theme');
        else document.documentElement.dataset.theme = choice;
    };
    let storedTheme = 'system';
    try {
        const saved = localStorage.getItem('meteo-v2-theme');
        if (validThemes.includes(saved)) storedTheme = saved;
    } catch (_) { /* Private browsing may disable storage; the selector still works. */ }
    applyTheme(storedTheme);
    if (themeControl && themeChoice) {
        themeChoice.value = storedTheme;
        themeControl.hidden = false;
        themeChoice.addEventListener('change', () => {
            const choice = validThemes.includes(themeChoice.value) ? themeChoice.value : 'system';
            applyTheme(choice);
            try { localStorage.setItem('meteo-v2-theme', choice); } catch (_) { /* Non-persistent preference. */ }
        });
    }
    const main = document.getElementById('main-content');
    const loading = document.getElementById('loading-status');
    let navigationTimer;
    const setLoading = (active) => {
        document.body.classList.toggle('is-loading', active);
        if (main) main.setAttribute('aria-busy', String(active));
        if (loading) loading.hidden = !active;
        document.querySelectorAll('[data-weather-search] button[type="submit"]').forEach(button => { button.disabled = active; });
        clearTimeout(navigationTimer);
        if (active) navigationTimer = setTimeout(() => setLoading(false), 20000);
    };
    document.querySelectorAll('[data-weather-search]').forEach(form => {
        form.addEventListener('submit', () => setLoading(true));
    });
    window.addEventListener('pageshow', () => setLoading(false));
})();

(() => {
    'use strict';
    const panel = document.querySelector('[data-favorites]');
    if (!panel) return;
    const list = panel.querySelector('[data-favorites-list]');
    const status = panel.querySelector('[data-favorites-status]');
    const add = document.querySelector('[data-save-favorite]');
    const trigger = panel.querySelector('summary');
    const key = 'meteo-v2-favorites';
    const valid = entry => entry && typeof entry.id === 'string' && entry.id.length > 0 && entry.id.length <= 200
        && typeof entry.name === 'string' && entry.name.trim().length >= 2 && entry.name.length <= 50
        && /^[a-zA-ZÀ-ÿ\s\-']+$/u.test(entry.name);
    let favorites = [];
    try {
        const stored = JSON.parse(localStorage.getItem(key) || '[]');
        if (Array.isArray(stored)) favorites = stored.filter(valid).filter((item, index, rows) => rows.findIndex(row => row.id === item.id) === index).slice(0, 10);
    } catch (_) { /* Storage unavailable or invalid: retain a usable in-memory list. */ }
    const persist = () => {
        try { localStorage.setItem(key, JSON.stringify(favorites)); return true; }
        catch (_) { status.textContent = 'Le stockage local est indisponible. Ces favoris seront conservés uniquement sur cette page.'; return false; }
    };
    const render = () => {
        list.replaceChildren();
        favorites.forEach(favorite => {
            const item = document.createElement('li');
            const link = document.createElement('a');
            link.textContent = favorite.name;
            link.href = '/?' + new URLSearchParams({ville: favorite.name});
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'button';
            remove.textContent = 'Retirer';
            remove.setAttribute('aria-label', 'Retirer ' + favorite.name + ' des favoris');
            remove.addEventListener('click', () => {
                favorites = favorites.filter(row => row.id !== favorite.id);
                if (persist()) status.textContent = favorite.name + ' retirée des favoris.';
                render();
                (list.querySelector('a') || trigger).focus();
            });
            item.append(link, remove);
            list.append(item);
        });
        if (!favorites.length && !status.textContent) status.textContent = 'Aucune ville favorite pour le moment.';
        if (add) {
            const saved = favorites.some(row => row.id === add.dataset.locationId);
            add.disabled = !saved && favorites.length >= 10;
            add.setAttribute('aria-pressed', String(saved));
            add.setAttribute('aria-label', saved ? 'Retirer ' + add.dataset.city + ' des favoris' : 'Ajouter ' + add.dataset.city + ' aux favoris');
            add.title = add.disabled ? 'Limite de 10 villes favorites atteinte' : add.getAttribute('aria-label');
            add.hidden = false;
        }
    };
    add?.addEventListener('click', () => {
        const favorite = {id: add.dataset.locationId, name: add.dataset.city};
        const saved = favorites.some(row => row.id === favorite.id);
        if (!valid(favorite) || (!saved && favorites.length >= 10)) return;
        if (saved) favorites = favorites.filter(row => row.id !== favorite.id);
        else favorites.push(favorite);
        if (persist()) status.textContent = favorite.name + (saved ? ' retirée des favoris.' : ' ajoutée aux favoris.');
        render();
        const announcement = document.getElementById('interaction-status');
        if (announcement) {
            announcement.textContent = status.textContent;
            announcement.hidden = false;
        }
    });
    panel.addEventListener('keydown', event => {
        if (event.key === 'Escape' && panel.open) {
            panel.open = false;
            trigger.focus();
            event.preventDefault();
        } else if (event.key === 'ArrowDown' && event.target === trigger) {
            panel.open = true;
            list.querySelector('a')?.focus();
            event.preventDefault();
        }
    });
    document.addEventListener('click', event => {
        if (!panel.contains(event.target)) panel.open = false;
    });
    panel.hidden = false;
    render();
})();
