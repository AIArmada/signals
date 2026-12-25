import { readFile, stat } from 'node:fs/promises';
import http from 'node:http';
import { connect as netConnect, isIP } from 'node:net';
import { pathToFileURL } from 'node:url';

export const SNAPSHOT_LIMITS = Object.freeze({
    maxWidth: 16384,
    maxHeight: 65535,
    maxPixelArea: 100000000,
    maxElements: 200,
    maxBytes: 8388608,
    timeoutMs: 120000,
});

const PNG_SIGNATURE = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
const VERSION_PATTERN = /^[A-Za-z0-9._-]{1,64}$/;
const KEY_PATTERN = /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/;
const ALLOWED_STATIC_RESOURCE_TYPES = new Set(['stylesheet', 'script', 'image', 'font']);
const FETCH_RESOURCE_TYPES = new Set(['xhr', 'fetch']);
const DATA_RESOURCE_TYPES = new Set(['image', 'font', 'stylesheet']);
const BLOCKED_PATH_PATTERN = /(^|\/)(api\/signals|signals|collect|analytics|gtag|gtm\.js|fbevents\.js|hotjar|mixpanel|segment|clarity|tracker\.js)(\/|$|\.)/i;

export function parseSnapshotRequest(input) {
    if (!input || typeof input !== 'object' || Array.isArray(input)) {
        throw new Error('snapshot_invalid_request');
    }

    const url = typeof input.url === 'string' ? new URL(input.url) : null;
    const origin = typeof input.origin === 'string' ? new URL(input.origin) : null;

    if (!url || !origin || !['https:', 'http:'].includes(url.protocol) || url.origin !== origin.origin || origin.pathname !== '/' || url.username !== '' || url.password !== '' || origin.username !== '' || origin.password !== '') {
        throw new Error('snapshot_invalid_origin');
    }

    if (typeof input.path !== 'string' || input.path === '' || !input.path.startsWith('/') || url.pathname !== input.path || url.search !== '' || url.hash !== '') {
        throw new Error('snapshot_invalid_path');
    }

    if (typeof input.page_version !== 'string' || !VERSION_PATTERN.test(input.page_version)) {
        throw new Error('snapshot_invalid_version');
    }

    const viewport = input.viewport;

    if (!viewport || !Number.isInteger(viewport.width) || !Number.isInteger(viewport.height) || viewport.width < 1 || viewport.width > 8192 || viewport.height < 1 || viewport.height > 8192) {
        throw new Error('snapshot_invalid_viewport');
    }

    if (!Array.isArray(input.resolved_addresses) || input.resolved_addresses.length < 1 || input.resolved_addresses.some(address => typeof address !== 'string' || isIP(address) === 0)) {
        throw new Error('snapshot_invalid_addresses');
    }

    if (typeof input.output_path !== 'string' || !input.output_path.startsWith('/') || input.output_path.length > 1024) {
        throw new Error('snapshot_invalid_output');
    }

    if (!Number.isInteger(input.max_bytes) || input.max_bytes < 1024 || input.max_bytes > SNAPSHOT_LIMITS.maxBytes) {
        throw new Error('snapshot_invalid_bytes');
    }

    if (!Number.isInteger(input.timeout_ms) || input.timeout_ms < 1000 || input.timeout_ms > SNAPSHOT_LIMITS.timeoutMs) {
        throw new Error('snapshot_invalid_timeout');
    }

    return {
        url: url.href,
        origin: origin.origin,
        host: url.hostname,
        path: input.path,
        pageVersion: input.page_version,
        viewport: { width: viewport.width, height: viewport.height },
        resolvedAddresses: input.resolved_addresses,
        outputPath: input.output_path,
        maxBytes: input.max_bytes,
        timeoutMs: input.timeout_ms,
    };
}

export function buildHostResolverRules(host, addresses) {
    if (typeof host !== 'string' || host === '' || !Array.isArray(addresses) || addresses.length === 0) {
        throw new Error('snapshot_invalid_resolver_rules');
    }

    if (addresses.some(address => typeof address !== 'string' || isIP(address) === 0)) {
        throw new Error('snapshot_invalid_resolver_rules');
    }

    const address = addresses[0];

    return `MAP ${host} ${address.includes(':') ? `[${address}]` : address}, MAP * ~NOTFOUND`;
}

export function isBlockedSnapshotPath(path) {
    return typeof path !== 'string' || BLOCKED_PATH_PATTERN.test(path);
}

export function isAllowedSnapshotRequest(requestUrl, expected, resourceType, method = 'GET') {
    let parsed;

    try {
        parsed = new URL(requestUrl);
    } catch {
        return false;
    }

    if (!['GET', 'HEAD'].includes(String(method || 'GET').toUpperCase())) {
        return false;
    }

    if (parsed.protocol === 'data:') {
        return DATA_RESOURCE_TYPES.has(resourceType);
    }

    if (parsed.origin !== expected.origin) {
        return false;
    }

    if (resourceType === 'document') {
        return parsed.href === expected.href;
    }

    if (ALLOWED_STATIC_RESOURCE_TYPES.has(resourceType)) {
        return !isBlockedSnapshotPath(parsed.pathname);
    }

    return FETCH_RESOURCE_TYPES.has(resourceType) && !isBlockedSnapshotPath(parsed.pathname);
}

export function buildPlaywrightProxy(port) {
    if (!Number.isInteger(port) || port < 1 || port > 65535) {
        throw new Error('snapshot_invalid_proxy');
    }

    return { server: `http://127.0.0.1:${port}`, bypass: '<-loopback>' };
}

export function isRedirectStatus(status) {
    return Number.isInteger(status) && status >= 300 && status < 400;
}

export async function handleSnapshotRoute(route, expected) {
    const request = route.request();
    const redirectedFrom = typeof request.redirectedFrom === 'function' ? request.redirectedFrom() : null;

    if (redirectedFrom || !isAllowedSnapshotRequest(request.url(), expected, request.resourceType(), request.method())) {
        await route.abort('blockedbyclient');
        return;
    }

    if (String(request.url()).startsWith('data:')) {
        await route.continue();
        return;
    }

    let response;

    try {
        response = await route.fetch({ maxRedirects: 0 });
    } catch {
        await route.abort('blockedbyclient');
        return;
    }

    if (!response || isRedirectStatus(response.status())) {
        await route.abort('blockedbyclient');
        return;
    }

    await route.fulfill({ response });
}

export function parsePngDimensions(buffer) {
    if (!Buffer.isBuffer(buffer) || buffer.length < 33 || !buffer.subarray(0, 8).equals(PNG_SIGNATURE)) {
        throw new Error('snapshot_invalid_png');
    }

    if (buffer.readUInt32BE(8) !== 13 || buffer.subarray(12, 16).toString('ascii') !== 'IHDR') {
        throw new Error('snapshot_invalid_png');
    }

    const width = buffer.readUInt32BE(16);
    const height = buffer.readUInt32BE(20);

    if (width < 1 || width > SNAPSHOT_LIMITS.maxWidth || height < 1 || height > SNAPSHOT_LIMITS.maxHeight || width * height > SNAPSHOT_LIMITS.maxPixelArea) {
        throw new Error('snapshot_png_bounds');
    }

    return { width, height };
}

export function clampElementBounds(raw, imageWidth, imageHeight) {
    const result = {};

    for (const [key, rect] of Object.entries(raw || {})) {
        if (Object.keys(result).length >= SNAPSHOT_LIMITS.maxElements || !KEY_PATTERN.test(key) || !rect || typeof rect !== 'object') {
            continue;
        }

        const x = Math.max(0, Math.min(imageWidth, Math.trunc(rect.x)));
        const y = Math.max(0, Math.min(imageHeight, Math.trunc(rect.y)));
        const width = Math.min(imageWidth - x, Math.max(0, Math.trunc(rect.width)));
        const height = Math.min(imageHeight - y, Math.max(0, Math.trunc(rect.height)));

        if (width < 1 || height < 1) {
            continue;
        }

        result[key] = { x, y, width, height };
    }

    return result;
}

function removeTransientDialogs() {
    const transient = 'dialog,[role="dialog"],[role="alertdialog"],[aria-modal="true"],[data-signal-transient]';

    for (const node of document.querySelectorAll(transient)) {
        node.remove();
    }
}

function collectElementBounds(maxElements) {
    const excluded = 'form,input,textarea,select,option,[contenteditable],[data-signal-private],[data-signal-block],iframe,canvas,video,audio,dialog';
    const keyPattern = /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/;
    const documentElement = document.documentElement;
    const body = document.body;
    const docWidth = Math.max(documentElement.scrollWidth, body ? body.scrollWidth : 0, window.innerWidth);
    const docHeight = Math.max(documentElement.scrollHeight, body ? body.scrollHeight : 0, window.innerHeight);
    const result = {};
    const seen = new Set();

    for (const element of document.querySelectorAll('[data-signal-heatmap-id]')) {
        if (Object.keys(result).length >= maxElements) {
            break;
        }

        const key = element.getAttribute('data-signal-heatmap-id');

        if (!key || !keyPattern.test(key) || seen.has(key) || element.closest(excluded)) {
            continue;
        }

        const style = window.getComputedStyle(element);

        if (style.display === 'none' || style.visibility === 'hidden' || Number(style.opacity) === 0) {
            continue;
        }

        const rect = element.getBoundingClientRect();
        const x1 = Math.max(0, Math.round(rect.left + window.scrollX));
        const y1 = Math.max(0, Math.round(rect.top + window.scrollY));
        const x2 = Math.min(docWidth, Math.round(rect.right + window.scrollX));
        const y2 = Math.min(docHeight, Math.round(rect.bottom + window.scrollY));

        if (x2 - x1 < 1 || y2 - y1 < 1) {
            continue;
        }

        seen.add(key);
        result[key] = { x: x1, y: y1, width: x2 - x1, height: y2 - y1 };
    }

    return result;
}

function maskDocument() {
    const transient = 'dialog,[role="dialog"],[role="alertdialog"],[aria-modal="true"],[data-signal-transient]';
    const masked = 'form,input:not([type="hidden"]),textarea,select,option,[contenteditable],[data-signal-private],[data-signal-block],iframe,canvas,video,audio,img,picture,svg,object,embed';

    for (const node of document.querySelectorAll(transient)) {
        node.remove();
    }

    const scrollX = window.scrollX;
    const scrollY = window.scrollY;

    for (const element of document.querySelectorAll(masked)) {
        if (!element.isConnected) {
            continue;
        }

        if (element.parentElement && element.parentElement.closest(masked)) {
            continue;
        }

        if (element.matches('input,textarea,select')) {
            try {
                element.value = '';
            } catch {}

            if (element.hasAttribute('placeholder')) {
                element.setAttribute('placeholder', '');
            }
        }

        if (element.tagName === 'TEXTAREA') {
            element.textContent = '';
        }

        element.style.setProperty('background-image', 'none', 'important');
        element.style.setProperty('background-color', '#e5e7eb', 'important');
        element.style.setProperty('color', 'transparent', 'important');
        element.style.setProperty('-webkit-text-fill-color', 'transparent', 'important');
        element.style.setProperty('border-color', '#e5e7eb', 'important');
        element.style.setProperty('box-shadow', 'none', 'important');
        element.style.setProperty('text-shadow', 'none', 'important');
        element.style.setProperty('outline', 'none', 'important');
        element.style.setProperty('caret-color', 'transparent', 'important');
        element.style.setProperty('visibility', 'hidden', 'important');

        for (const child of element.querySelectorAll('*')) {
            child.style.setProperty('visibility', 'hidden', 'important');
        }

        const rect = element.getBoundingClientRect();

        if (rect.width < 1 || rect.height < 1) {
            continue;
        }

        const cover = document.createElement('div');
        cover.setAttribute('aria-hidden', 'true');
        cover.dataset.signalsSnapshotMask = '1';
        cover.style.setProperty('position', 'absolute');
        cover.style.setProperty('left', Math.round(rect.left + scrollX) + 'px');
        cover.style.setProperty('top', Math.round(rect.top + scrollY) + 'px');
        cover.style.setProperty('width', Math.round(rect.width) + 'px');
        cover.style.setProperty('height', Math.round(rect.height) + 'px');
        cover.style.setProperty('background', '#e5e7eb');
        cover.style.setProperty('z-index', '2147483647');
        cover.style.setProperty('pointer-events', 'none');
        document.documentElement.appendChild(cover);
    }
}

function splitHostPort(value) {
    if (value.startsWith('[')) {
        const end = value.indexOf(']');

        if (end === -1 || value.charAt(end + 1) !== ':') {
            return [value, ''];
        }

        return [value.slice(1, end), value.slice(end + 2)];
    }

    const index = value.lastIndexOf(':');

    return index === -1 ? [value, ''] : [value.slice(0, index), value.slice(index + 1)];
}

export function startEgressProxy(expected, pinnedAddress) {
    const normalizeHost = host => String(host || '').toLowerCase().replace(/^\[|\]$/g, '');
    const allowedHost = normalizeHost(expected.hostname);
    const allowedPort = expected.port || (expected.protocol === 'https:' ? '443' : '80');
    const server = http.createServer((request, response) => {
        let target;

        try {
            target = new URL(request.url);
        } catch {
            response.writeHead(400);
            response.end();
            return;
        }

        const port = target.port || (target.protocol === 'https:' ? '443' : '80');

        if (target.protocol !== expected.protocol || normalizeHost(target.hostname) !== allowedHost || port !== allowedPort) {
            response.writeHead(403);
            response.end();
            return;
        }

        const headers = {};

        for (const [name, value] of Object.entries(request.headers)) {
            if (name.toLowerCase() !== 'proxy-connection' && value !== undefined) {
                headers[name] = value;
            }
        }

        headers.host = target.host;
        const upstream = http.request({
            host: pinnedAddress,
            port: Number(allowedPort),
            method: request.method,
            path: `${target.pathname}${target.search}`,
            headers,
        }, upstreamResponse => {
            response.writeHead(upstreamResponse.statusCode || 502, upstreamResponse.headers);
            upstreamResponse.pipe(response);
        });

        upstream.on('error', () => {
            if (!response.headersSent) {
                response.writeHead(502);
            }

            response.end();
        });
        request.pipe(upstream);
    });

    server.on('connect', (request, clientSocket, head) => {
        const [host, port] = splitHostPort(String(request.url || ''));

        if (normalizeHost(host) !== allowedHost || port !== allowedPort) {
            clientSocket.end('HTTP/1.1 403 Forbidden\r\n\r\n');
            return;
        }

        const upstream = netConnect({ host: pinnedAddress, port: Number(allowedPort) }, () => {
            clientSocket.write('HTTP/1.1 200 Connection Established\r\n\r\n');

            if (head.length > 0) {
                upstream.write(head);
            }

            upstream.pipe(clientSocket);
            clientSocket.pipe(upstream);
        });

        upstream.on('error', () => clientSocket.destroy());
        clientSocket.on('error', () => upstream.destroy());
    });

    return new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', () => {
            const address = server.address();

            if (!address || typeof address === 'string') {
                reject(new Error('snapshot_proxy_unavailable'));
                return;
            }

            resolve({ server, port: address.port });
        });
    });
}

async function loadPlaywright() {
    try {
        return await import('playwright');
    } catch {
        try {
            return await import('playwright-core');
        } catch {
            throw new Error('snapshot_playwright_unavailable');
        }
    }
}

async function readStdin() {
    const chunks = [];

    for await (const chunk of process.stdin) {
        chunks.push(typeof chunk === 'string' ? Buffer.from(chunk) : chunk);
    }

    return Buffer.concat(chunks).toString('utf8');
}

async function main() {
    const raw = await readStdin();
    const config = parseSnapshotRequest(JSON.parse(raw));
    let resolverRules = null;

    if (!/^(?:25[0-5]|2[0-4]\d|1?\d?\d)(?:\.(?:25[0-5]|2[0-4]\d|1?\d?\d)){3}$/.test(config.host) && !config.host.includes(':')) {
        resolverRules = buildHostResolverRules(config.host, config.resolvedAddresses);
    }

    const { chromium } = await loadPlaywright();
    let browser = null;
    let proxyServer = null;

    try {
        const expected = new URL(config.url);
        const proxy = await startEgressProxy(expected, config.resolvedAddresses[0]);
        proxyServer = proxy.server;
        const args = [
            '--disable-background-networking',
            '--disable-component-update',
            '--disable-default-apps',
            '--disable-extensions',
            '--disable-sync',
            '--no-first-run',
            '--disable-features=Translate,MediaRouter,OptimizationHints,BackForwardCache',
        ];

        if (resolverRules) {
            args.push(`--host-resolver-rules=${resolverRules}`);
        }

        browser = await chromium.launch({ headless: true, chromiumSandbox: true, args });
        const context = await browser.newContext({
            proxy: buildPlaywrightProxy(proxy.port),
            viewport: config.viewport,
            deviceScaleFactor: 1,
            serviceWorkers: 'block',
            acceptDownloads: false,
            javaScriptEnabled: true,
            locale: 'en-US',
            timezoneId: 'UTC',
            colorScheme: 'light',
            reducedMotion: 'reduce',
            bypassCSP: false,
            ignoreHTTPSErrors: false,
        });
        let activePage = null;
        context.setDefaultTimeout(config.timeoutMs);
        context.setDefaultNavigationTimeout(config.timeoutMs);

        if (typeof context.routeWebSocket === 'function') {
            await context.routeWebSocket(/.*/, ws => ws.close());
        }

        await context.route('**/*', route => handleSnapshotRoute(route, expected));
        context.on('page', async page => {
            if (activePage !== null && page !== activePage) {
                await page.close().catch(() => {});
            }
        });

        const page = await context.newPage();
        activePage = page;

        await page.addInitScript(({ version, path }) => {
            try {
                Object.defineProperty(window, '__SIGNALS_SNAPSHOT__', {
                    value: Object.freeze({ presentation: 'still', pageVersion: version, path }),
                    writable: false,
                    configurable: false,
                });
            } catch {}

            try {
                document.documentElement.dataset.signalsSnapshot = '1';
            } catch {}

            try {
                window.WebSocket = function () { throw new Error('blocked'); };
                window.EventSource = function () { throw new Error('blocked'); };
                window.open = function () { return null; };
            } catch {}
        }, { version: config.pageVersion, path: config.path });

        const response = await page.goto(config.url, { waitUntil: 'domcontentloaded', timeout: config.timeoutMs });

        if (!response || response.status() !== 200) {
            throw new Error('snapshot_response_status');
        }

        if (!/^text\/html\b/i.test(String(response.headers()['content-type'] || ''))) {
            throw new Error('snapshot_response_type');
        }

        await page.waitForLoadState('load', { timeout: Math.min(5000, config.timeoutMs) }).catch(() => {});
        await page.evaluate(() => {
            if (!document.fonts || !document.fonts.ready) {
                return true;
            }

            return Promise.race([
                document.fonts.ready.then(() => true),
                new Promise(resolve => setTimeout(() => resolve(true), 3000)),
            ]);
        });
        await page.addStyleTag({
            content: '*,*::before,*::after{animation:none!important;transition:none!important;scroll-behavior:auto!important;caret-color:transparent!important}',
        });
        await page.evaluate(() => {
            window.scrollTo(0, 0);
            return new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        });

        if (new URL(page.url()).href !== config.url) {
            throw new Error('snapshot_url_mismatch');
        }

        const markerVersion = await page.evaluate(() => {
            const marker = document.querySelector('[data-signals-heatmap-version]');
            return marker ? marker.getAttribute('data-signals-heatmap-version') : null;
        });

        if (markerVersion !== config.pageVersion) {
            throw new Error('snapshot_version_mismatch');
        }

        const documentBounds = await page.evaluate(() => {
            const doc = document.documentElement;
            const body = document.body;
            return {
                width: Math.max(doc.scrollWidth, body ? body.scrollWidth : 0, window.innerWidth),
                height: Math.max(doc.scrollHeight, body ? body.scrollHeight : 0, window.innerHeight),
            };
        });

        if (documentBounds.width < 1 || documentBounds.width > SNAPSHOT_LIMITS.maxWidth || documentBounds.height < 1 || documentBounds.height > SNAPSHOT_LIMITS.maxHeight || documentBounds.width * documentBounds.height > SNAPSHOT_LIMITS.maxPixelArea) {
            throw new Error('snapshot_document_bounds');
        }

        await page.evaluate(removeTransientDialogs);
        const elements = await page.evaluate(collectElementBounds, SNAPSHOT_LIMITS.maxElements);
        await page.evaluate(maskDocument);
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        await page.screenshot({
            path: config.outputPath,
            fullPage: true,
            type: 'png',
            animations: 'disabled',
            caret: 'hide',
            scale: 'css',
            timeout: config.timeoutMs,
        });

        const info = await stat(config.outputPath);

        if (!info.isFile() || info.size < 1 || info.size > config.maxBytes) {
            throw new Error('snapshot_size');
        }

        const png = await readFile(config.outputPath);
        const dimensions = parsePngDimensions(png);
        const bounds = clampElementBounds(elements, dimensions.width, dimensions.height);
        process.stdout.write(JSON.stringify({
            output_path: config.outputPath,
            image_width: dimensions.width,
            image_height: dimensions.height,
            document_width: dimensions.width,
            document_height: dimensions.height,
            element_bounds: bounds,
        }));
    } finally {
        if (browser) {
            await browser.close().catch(() => {});
        }

        if (proxyServer) {
            if (typeof proxyServer.closeAllConnections === 'function') {
                proxyServer.closeAllConnections();
            }

            await new Promise(resolve => proxyServer.close(() => resolve()));
        }
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    main().catch(error => {
        process.stderr.write(String(error && error.message ? error.message : error));
        process.exitCode = 1;
    });
}
