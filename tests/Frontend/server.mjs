// Local fixture server only. Symfony renders the pages with network transports disabled.
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { resolve, extname } from 'node:path';
import { execFileSync } from 'node:child_process';

const fixtureFile = process.env.METEO_FRONTEND_FIXTURES;
const pages = JSON.parse(fixtureFile
    ? await readFile(fixtureFile, 'utf8')
    : execFileSync('docker', ['exec', '-e', 'APP_ENV=test', '-e', 'METEO_REAL_WEATHER_ENABLED=0',
        'meteo-v2-meteo-v2-1', 'php', 'tests/Frontend/render.php'], { encoding: 'utf8', maxBuffer: 4 * 1024 * 1024 }));
const root = resolve('public');
const requests = [];
let revision = '';
const types = { '.js': 'text/javascript', '.css': 'text/css', '.png': 'image/png', '.webmanifest': 'application/manifest+json', '.svg': 'image/svg+xml' };
createServer(async (request, response) => {
    const url = new URL(request.url, 'http://localhost:8096');
    response.setHeader('Cache-Control', 'no-store');
    if (url.pathname === '/__requests') { response.setHeader('Content-Type', 'application/json'); return response.end(JSON.stringify(requests)); }
    if (url.pathname === '/__revision') { revision = url.searchParams.get('v') || ''; return response.end('ok'); }
    requests.push({ method: request.method, path: url.pathname + url.search });
    if (url.pathname === '/' || url.pathname === '/offline') {
        const name = url.pathname === '/offline' ? 'offline' : url.searchParams.has('lat') ? 'gps' : (url.searchParams.get('ville') || 'Nancy');
        const page = pages[name] || pages.Nancy.replaceAll('Nancy', name.replace(/[<>&"']/g, ''));
        response.statusCode = name === 'Erreur' ? 503 : 200;
        response.setHeader('Content-Type', 'text/html; charset=utf-8');
        return response.end(page);
    }
    const file = resolve(root, '.' + decodeURIComponent(url.pathname));
    if (!file.startsWith(root + '\\') && !file.startsWith(root + '/')) { response.statusCode = 403; return response.end(); }
    try {
        let content = await readFile(file);
        if (url.pathname === '/sw.js' && revision) content = Buffer.from(content.toString().replace("const VERSION = 'pwa-1';", "const VERSION = '" + revision + "';"));
        response.setHeader('Content-Type', types[extname(file)] || 'application/octet-stream');
        response.end(content);
    } catch { response.statusCode = 404; response.end('Not found'); }
}).listen(8096, '127.0.0.1');
