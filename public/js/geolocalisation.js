(() => {
    'use strict';
    const button = document.querySelector('[data-geolocation]');
    const status = document.getElementById('interaction-status');
    if (!button || !status) return;
    button.hidden = false;
    const announce = message => {
        status.textContent = message;
        status.hidden = false;
    };
    button.addEventListener('click', () => {
        if (!navigator.geolocation || typeof navigator.geolocation.getCurrentPosition !== 'function') {
            announce('La géolocalisation n’est pas disponible. Vous pouvez rechercher votre ville.');
            return;
        }
        button.disabled = true;
        announce('Recherche de votre position…');
        navigator.geolocation.getCurrentPosition(position => {
            const { latitude, longitude } = position.coords;
            if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                button.disabled = false;
                announce('Votre position est indisponible. Recherchez une ville pour continuer.');
                return;
            }
            // Coordinates are used for this navigation only, never saved locally.
            const url = new URL(window.location.href);
            url.search = new URLSearchParams({ lat: latitude.toFixed(4), lon: longitude.toFixed(4) }).toString();
            window.location.assign(url.href);
        }, error => {
            button.disabled = false;
            announce(error.code === 1 ? 'Localisation refusée. Votre météo reste affichée ; vous pouvez rechercher une ville.'
                : error.code === 3 ? 'La localisation a pris trop de temps. Vous pouvez rechercher une ville.'
                : 'Impossible de déterminer votre position. Vous pouvez rechercher une ville.');
        }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 });
    });
})();
