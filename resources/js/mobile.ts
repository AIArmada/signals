import { createSignalsTransport, type QueuedSignal } from './transport.js';

export interface SecureQueueStorage {
    getItem(key: string): Promise<string | null>;
    setItem(key: string, value: string): Promise<void>;
    removeItem(key: string): Promise<void>;
}

export interface MobileSignalsOptions {
    endpoint: string;
    writeKey: string;
    consentRevision: string;
    consentToken: string;
    anonymousId: string;
    sessionId: string;
    sessionStartedAt: string;
    platform: 'ios' | 'ipados' | 'android';
    appVersion: string;
    appBuild: string;
    storage: SecureQueueStorage;
    identifier: () => string | null;
    fetch: typeof fetch;
    customPropertyKeys?: readonly string[];
    online?: () => boolean;
    now?: () => number;
    inactivityMilliseconds?: number;
    onStorageError?: (error: unknown) => void;
    initialForegrounded?: boolean;
}

const marker = /^[A-Za-z0-9._-]{1,64}$/;
const identifier = /^[A-Za-z0-9._:-]{1,255}$/;
const forbiddenProperty = /(?:password|secret|token|credential|email|phone|address|latitude|longitude|authorization|cookie|user.?id|account.?id|device.?id|advertis|search.?term|query|url)/i;
type Primitive = string | number | boolean;

type MobileQueueLease = { client: Awaited<ReturnType<typeof initializeMobileSignals>>['client']; retire: () => Promise<void> };
const mobileQueueLeases = new Map<string, Promise<MobileQueueLease>>();

export async function createMobileSignals(options: MobileSignalsOptions) {
    const endpoint = new URL(options.endpoint);
    if (endpoint.protocol !== 'https:' || endpoint.username || endpoint.password || endpoint.search || endpoint.hash ||
        !/^[a-f0-9]{64}$/.test(options.consentRevision) || !/^[a-f0-9]{64}$/.test(options.consentToken) ||
        !identifier.test(options.writeKey) || !identifier.test(options.anonymousId) || !identifier.test(options.sessionId) ||
        !Number.isFinite(Date.parse(options.sessionStartedAt)) || !marker.test(options.appVersion) || !marker.test(options.appBuild) ||
        !['ios', 'ipados', 'android'].includes(options.platform)) {
        throw new Error('Mobile telemetry requires HTTPS, valid host identifiers and an active consent grant.');
    }

    const key = 'signals:mobile:' + options.writeKey;
    const previous = mobileQueueLeases.get(key);
    const lease: Promise<MobileQueueLease> = (async () => {
        const old = await previous?.catch(() => null);
        await old?.retire();
        return initializeMobileSignals(options, endpoint, key, () => {
            if (mobileQueueLeases.get(key) === lease) mobileQueueLeases.delete(key);
        });
    })();
    mobileQueueLeases.set(key, lease);

    try {
        return (await lease).client;
    } catch (error) {
        if (mobileQueueLeases.get(key) === lease) mobileQueueLeases.delete(key);
        throw error;
    }
}

async function initializeMobileSignals(options: MobileSignalsOptions, endpoint: URL, key: string, release: () => void) {
    const now = options.now ?? Date.now;
    const inactivity = Math.max(60000, Math.min(3600000, options.inactivityMilliseconds ?? 1800000));
    const stored = await options.storage.getItem(key);
    const customKeys = new Set((options.customPropertyKeys ?? []).filter(name => marker.test(name) && !forbiddenProperty.test(name)));
    let initialQueue: QueuedSignal[] = [];
    if (stored !== null) {
        try {
            const record = JSON.parse(stored);
            if (record.revision === options.consentRevision && record.anonymousId === options.anonymousId && Array.isArray(record.queue)) {
                initialQueue = record.queue.filter((item: QueuedSignal) => item?.event?.anonymous_id === options.anonymousId);
            }
        } catch { }
    }

    let active = true;
    let retired = false;
    let revoking: Promise<void> | null = null;
    let foregrounded = options.initialForegrounded ?? true;
    let lastActivity = now();
    let sessionId = options.sessionId;
    let sessionStartedAt = options.sessionStartedAt;
    let persistence = Promise.resolve();
    let failure: unknown = null;
    const save = (queue: QueuedSignal[]) => {
        if (retired) return;
        const keep = queue.length > 0 && active;
        persistence = persistence.catch(() => {}).then(async () => {
            try {
                if (keep) {
                    await options.storage.setItem(key, JSON.stringify({ revision: options.consentRevision, anonymousId: options.anonymousId, queue }));
                } else {
                    await options.storage.removeItem(key);
                }
                failure = null;
            } catch (error) {
                failure = error;
                options.onStorageError?.(error);
            }
        });
    };
    const transport = createSignalsTransport({
        endpoint: endpoint.href, writeKey: options.writeKey, consentRevision: options.consentRevision,
        consentToken: () => active ? options.consentToken : null,
        fetch: (input, init) => {
            const headers = new Headers(init?.headers);
            headers.set('Origin', endpoint.origin);
            return options.fetch(input, { ...init, credentials: 'omit', headers });
        },
        identifier: options.identifier, now,
        online: options.online,
        schedule: setTimeout, cancel: clearTimeout,
        initialQueue, onQueueChanged: save, onConsentDenied: () => { active = false; save([]); },
    });

    async function persist() {
        await persistence;
        if (failure !== null) throw failure;
    }

    function renewSession() {
        const time = now();
        if (time - lastActivity >= inactivity) {
            const next = options.identifier();
            if (!next || !identifier.test(next)) throw new Error('A new opaque session identifier is required.');
            sessionId = next;
            sessionStartedAt = new Date(time).toISOString();
        }
        lastActivity = time;
    }

    async function record(name: string, properties: Record<string, Primitive> = {}, category = 'engagement', touch = true) {
        if (!active) return false;
        if (touch) renewSession();
        const queued = transport.enqueue({
            event_name: name, event_category: category, occurred_at: new Date(now()).toISOString(),
            anonymous_id: options.anonymousId, session_identifier: sessionId,
            session_started_at: sessionStartedAt, os: options.platform, device_type: options.platform === 'ipados' ? 'tablet' : 'mobile',
            properties: { ...properties, client_origin: 'mobile', client_platform: options.platform, client_family: 'mobile', client_transport: 'api', app_version: options.appVersion, app_build: options.appBuild },
        });
        await persist();
        return queued;
    }

    async function track(name: string, properties: Record<string, unknown> = {}) {
        if (!/^custom\.[a-zA-Z0-9._-]{1,128}$/.test(name) || name.startsWith('custom.mobile.') || name.startsWith('custom.engagement.') || name.startsWith('custom.performance.')) return false;
        const safe: Record<string, Primitive> = {};
        for (const [key, value] of Object.entries(properties)) {
            if (!customKeys.has(key)) continue;
            if (typeof value === 'boolean' || (typeof value === 'number' && Number.isFinite(value)) || (typeof value === 'string' && marker.test(value))) safe[key] = value;
            if (Object.keys(safe).length >= 16) break;
        }
        return record(name, safe);
    }

    async function marked(name: string, field: string, value: string, category = 'engagement') {
        if (!marker.test(value)) return false;
        return record(name, { [field]: value }, category);
    }

    async function foreground() {
        if (!active || foregrounded) return false;
        foregrounded = true;
        return record('custom.mobile.foreground');
    }

    async function background() {
        if (!active || !foregrounded) return false;
        foregrounded = false;
        const result = await record('custom.mobile.background', {}, 'engagement', false);
        lastActivity = now();
        await transport.flush();
        await persist();
        return result;
    }

    async function retire() {
        retired = true;
        active = false;
        transport.clear();
        await persist();
    }

    async function suspend() {
        if (revoking !== null) return revoking;
        try { await retire(); } finally { release(); }
    }

    async function revoke() {
        if (retired) return;
        if (revoking !== null) return revoking;
        active = false;
        transport.clear();
        revoking = persist().then(() => {
            retired = true;
            release();
        }).finally(() => { revoking = null; });
        return revoking;
    }

    try {
        await persist();
    } catch (error) {
        active = false;
        transport.clear();
        throw error;
    }

    const client = Object.freeze({
        track,
        install: () => record('custom.mobile.install'),
        launch: () => record('custom.mobile.launch'),
        screen: (screen: string) => marked('custom.mobile.screen', 'screen', screen, 'screen_view'),
        deepLink: (route: string) => marked('custom.mobile.deep_link', 'interaction_key', route),
        pushOpened: (kind: string) => marked('custom.mobile.push_opened', 'interaction_key', kind),
        error: (kind: string) => marked('custom.mobile.error', 'error_kind', kind, 'error'),
        network: (kind: 'wifi' | 'cellular' | 'ethernet' | 'other' | 'unknown') => ['wifi', 'cellular', 'ethernet', 'other', 'unknown'].includes(kind) ? record('custom.mobile.network', { network_type: kind }) : Promise.resolve(false),
        foreground,
        background,
        flush: async () => { await transport.flush(); await persist(); },
        revoke,
        suspend,
    });

    return { client, retire };
}

export type MobileSignals = Awaited<ReturnType<typeof createMobileSignals>>;

export interface MobileLifecycle {
    currentState: string | null | undefined;
    addEventListener(event: 'change', listener: (state: string) => void): { remove(): void };
}

export function attachMobileLifecycle(client: MobileSignals, appState: MobileLifecycle, onError: (error: unknown) => void): () => void {
    let disposed = false;
    let previous = appState.currentState;
    let chain = Promise.resolve();
    const subscription = appState.addEventListener('change', state => {
        if (disposed || state === previous || (state !== 'active' && state !== 'background')) return;
        previous = state;
        chain = chain.then(async () => {
            if (disposed) return;
            if (state === 'active') { await client.foreground(); await client.flush(); }
            else await client.background();
        }).catch(onError);
    });
    return () => { disposed = true; subscription.remove(); };
}

export function createMobileContextRetirement(client: Pick<MobileSignals, 'revoke'>, withdraw: () => Promise<void>): () => Promise<void> {
    let localCleared = false;
    let serverWithdrawn = false;
    let running: Promise<void> | null = null;

    return () => {
        if (running !== null) return running;
        let local: Promise<void>;
        try {
            local = localCleared ? Promise.resolve() : client.revoke().then(() => { localCleared = true; });
        } catch (error) {
            local = Promise.reject(error);
        }
        const server = serverWithdrawn ? Promise.resolve() : Promise.resolve().then(withdraw).then(() => { serverWithdrawn = true; });
        running = Promise.allSettled([local, server]).then(results => {
            const errors = results.flatMap(result => result.status === 'rejected' ? [result.reason] : []);
            if (errors.length > 0) throw new AggregateError(errors, 'Signals context retirement is incomplete.');
        }).finally(() => { running = null; });
        return running;
    };
}
