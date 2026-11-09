(() => {
    'use strict';
    const install = document.querySelector('[data-pwa-install]');
    const ios = document.querySelector('[data-pwa-ios]');
    const update = document.querySelector('[data-pwa-update]');
    const status = document.querySelector('[data-pwa-status]');
    const standalone = () => window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    const announce = message => { if (status) { status.textContent = message; status.hidden = false; } };
    let prompt;
    window.addEventListener('beforeinstallprompt', event => {
        event.preventDefault();
        if (standalone() || !window.isSecureContext || !install) return;
        prompt = event;
        install.hidden = false;
    });
    install?.addEventListener('click', async () => {
        if (!prompt) return;
        const request = prompt;
        prompt = null;
        install.hidden = true;
        try { await request.prompt(); await request.userChoice; }
        catch { announce('Utilisez le menu de votre navigateur pour installer l’application.'); }
    });
    window.addEventListener('appinstalled', () => {
        prompt = null;
        if (install) install.hidden = true;
        if (ios) ios.hidden = true;
    });
    const isIOS = /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    if (ios) ios.hidden = !isIOS || standalone() || !window.isSecureContext;

    const markOffline = () => {
        if (navigator.onLine && !document.documentElement.hasAttribute('data-pwa-offline')) return;
        const notice = document.getElementById('pwa-offline-notice');
        if (notice) notice.hidden = false;
        document.querySelectorAll('[data-pwa-alerts]').forEach(node => { node.hidden = true; });
        document.querySelectorAll('.data-badge').forEach(node => { node.textContent = 'Données anciennes · hors connexion'; });
        document.querySelectorAll('form[action*="/weather/sections/"] button').forEach(button => { button.disabled = true; });
    };
    markOffline();
    window.addEventListener('offline', markOffline);
    window.addEventListener('online', () => {
        if (document.documentElement.hasAttribute('data-pwa-offline')) announce('Connexion rétablie. Rechargez la page pour consulter la météo en ligne.');
    });
    if (!('serviceWorker' in navigator) || !window.isSecureContext) return;

    const snapshot = () => {
        if (document.body.dataset.weatherPage !== 'true' || document.documentElement.hasAttribute('data-pwa-offline') || !navigator.onLine) return null;
        const page = document.documentElement.cloneNode(true);
        page.setAttribute('data-pwa-offline', 'true');
        page.querySelector('#pwa-offline-notice')?.removeAttribute('hidden');
        page.querySelectorAll('[data-pwa-alerts]').forEach(node => { node.hidden = true; node.replaceChildren(); });
        page.querySelectorAll('form[action*="/weather/sections/"]').forEach(node => node.remove());
        page.querySelectorAll('[name="lat"], [name="lon"], [name="_token"]').forEach(node => node.remove());
        page.querySelectorAll('.data-badge').forEach(node => { node.textContent = 'Données anciennes · hors connexion'; });
        page.querySelectorAll('[data-pwa-install], [data-pwa-ios], [data-pwa-update], [data-pwa-status]').forEach(node => { node.hidden = true; });
        page.querySelector('#loading-status')?.setAttribute('hidden', '');
        page.querySelector('body')?.classList.remove('is-loading');
        page.querySelector('#main-content')?.removeAttribute('aria-busy');
        return '<!DOCTYPE html>\n' + page.outerHTML;
    };
    // Capture before any await: later UI actions must not change the saved city.
    const html = snapshot();
    const url = window.location.href;
    const icons = [...document.querySelectorAll('img[src]')].map(image => image.src);
    let requestedUpdate = false;
    navigator.serviceWorker.addEventListener('controllerchange', () => {
        if (update) update.hidden = true;
        if (requestedUpdate) window.location.reload();
    });
    navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' }).then(async registration => {
        const showUpdate = () => { if (update) update.hidden = !(registration.waiting && navigator.serviceWorker.controller); };
        showUpdate();
        registration.addEventListener('updatefound', () => {
            const worker = registration.installing;
            worker?.addEventListener('statechange', () => { if (worker.state === 'installed') showUpdate(); });
        });
        update?.addEventListener('click', () => {
            if (!registration.waiting) return;
            requestedUpdate = true;
            update.disabled = true;
            registration.waiting.postMessage({ type: 'ACTIVATE_UPDATE' });
        });
        const ready = await navigator.serviceWorker.ready;
        if (html) ready.active?.postMessage({ type: 'SAVE_WEATHER', url, html, icons });
    }).catch(() => announce('Le mode hors connexion n’est pas disponible. Le site reste utilisable en ligne.'));
})();
