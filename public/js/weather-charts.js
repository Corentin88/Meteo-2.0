(() => {
    'use strict';
    const host = document.querySelector('[data-weather-chart]');
    const table = document.querySelector('[data-hourly-data]');
    if (!host || !table) return;
    const rows = [...table.querySelectorAll('tbody tr')].map(row => ({
        label: row.dataset.label,
        temperature: row.dataset.temperature === '' ? null : Number(row.dataset.temperature),
        rain: row.dataset.rain === '' ? null : Number(row.dataset.rain)
    }));
    const temperatures = rows.map(row => row.temperature).filter(Number.isFinite);
    const rain = rows.map(row => row.rain).filter(Number.isFinite);
    if (!temperatures.length && !rain.length) return;
    const ns = 'http://www.w3.org/2000/svg';
    const node = (tag, attrs, text) => {
        const element = document.createElementNS(ns, tag);
        Object.entries(attrs || {}).forEach(([key, value]) => element.setAttribute(key, value));
        if (text !== undefined) element.textContent = text;
        return element;
    };
    const svg = node('svg', {viewBox: '0 0 600 240', role: 'img', 'aria-labelledby': 'hourly-chart-title hourly-chart-description'});
    svg.append(node('title', {id: 'hourly-chart-title'}, 'Températures et précipitations horaires'),
        node('desc', {id: 'hourly-chart-description'}, 'Courbe des températures en degrés Celsius et barres des précipitations en millimètres. Les mesures absentes ne sont pas tracées. Le tableau fournit toutes les valeurs.'));
    const low = temperatures.length ? Math.floor(Math.min(...temperatures)) - 1 : 0;
    const high = temperatures.length ? Math.ceil(Math.max(...temperatures)) + 1 : 1;
    const maxRain = Math.max(1, ...rain);
    const x = index => 48 + index * 504 / Math.max(1, rows.length - 1);
    const y = value => 196 - (value - low) * 148 / (high - low);
    for (let index = 0; index < 4; index++) {
        const value = low + (high - low) * index / 3;
        const pos = y(value);
        svg.append(node('line', {x1: 42, y1: pos, x2: 558, y2: pos, class: 'chart-grid'}),
            node('text', {x: 3, y: pos + 4, class: 'chart-label'}, value.toFixed(1) + '°'),
            node('text', {x: 560, y: pos + 4, class: 'chart-label'}, (maxRain * index / 3).toFixed(1)));
    }
    let segment = [];
    const flush = () => {
        if (segment.length > 1) svg.append(node('polyline', {points: segment.join(' '), class: 'chart-temperature'}));
        segment = [];
    };
    rows.forEach((row, index) => {
        if (Number.isFinite(row.rain)) svg.append(node('rect', {x: x(index) - 5, y: 196 - row.rain / maxRain * 148, width: 10, height: row.rain / maxRain * 148, class: 'chart-rain'}));
        if (Number.isFinite(row.temperature)) {
            segment.push(x(index) + ',' + y(row.temperature));
            const dot = node('circle', {cx: x(index), cy: y(row.temperature), r: 3, class: 'chart-dot'});
            dot.append(node('title', {}, row.label + ' : ' + row.temperature + ' °C'));
            svg.append(dot);
        } else flush();
        if (index === 0 || index === rows.length - 1 || index % Math.max(1, Math.ceil(rows.length / 5)) === 0) svg.append(node('text', {x: x(index), y: 221, 'text-anchor': 'middle', class: 'chart-label'}, row.label));
    });
    flush();
    host.tabIndex = 0;
    host.setAttribute('role', 'region');
    host.append(svg);
})();
