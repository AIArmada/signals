import * as Crypto from 'expo-crypto';
import * as SecureStore from 'expo-secure-store';
import * as SQLite from 'expo-sqlite';
import * as Application from 'expo-application';
import * as Network from 'expo-network';
import { AppState, Platform } from 'react-native';
import { fetch as expoFetch } from 'expo/fetch';
import { attachMobileLifecycle, createMobileSignals, type MobileSignalsOptions, type SecureQueueStorage } from './mobile.js';
import type { QueuedSignal } from './transport.js';

const keyOptions = { keychainAccessible: SecureStore.WHEN_UNLOCKED_THIS_DEVICE_ONLY };
const keyLoads = new Map<string, Promise<string>>();
const encoder = typeof TextEncoder === 'function' ? new TextEncoder() : null;
const MAX_ITEM_BYTES = 24000;
const MAX_ITEMS = 200;

function byteLength(value: string): number {
    if (encoder) return encoder.encode(value).length;
    return encodeURIComponent(value).replace(/%[A-Fa-f0-9]{2}/g, 'x').length;
}

function itemId(item: QueuedSignal): string {
    const id = item && item.event ? item.event.idempotency_key : undefined;
    if (typeof id !== 'string' || id.length === 0 || id.length > 255) throw new Error('Signals queue item requires a valid identifier.');
    return id;
}

async function loadKey(name: string): Promise<string> {
    const previous = keyLoads.get(name);
    if (previous) return previous;
    const operation = (async () => {
        if (!await SecureStore.isAvailableAsync()) throw new Error('Signals requires native secure storage.');
        const existing = await SecureStore.getItemAsync(name, keyOptions);
        if (existing !== null) {
            if (!/^[0-9a-f]{64}$/.test(existing)) throw new Error('Invalid Signals encryption key.');
            return existing;
        }
        const bytes = await Crypto.getRandomBytesAsync(32);
        const secret = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        await SecureStore.setItemAsync(name, secret, keyOptions);
        return secret;
    })();
    keyLoads.set(name, operation);
    try { return await operation; } finally {
        if (keyLoads.get(name) === operation) keyLoads.delete(name);
    }
}

export interface ExpoQueueStorage extends SecureQueueStorage {
    close(): Promise<void>;
}

export async function createExpoQueueStorage(writeKey: string): Promise<ExpoQueueStorage> {
    if (!/^[A-Za-z0-9._:-]{1,255}$/.test(writeKey)) throw new Error('Invalid Signals property key.');
    const digest = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, writeKey);
    const name = 'signals-' + digest + '.db';
    const expectedKey = 'signals:mobile:' + writeKey;
    const database = await SQLite.openDatabaseAsync(name, { useNewConnection: true });
    try {
        const cipher = await database.getFirstAsync<{ cipher_version: string }>('PRAGMA cipher_version');
        if (!cipher?.cipher_version) throw new Error('Signals requires a SQLCipher-enabled native build.');
        const secret = await loadKey('signals.queue.' + digest);
        await database.execAsync("PRAGMA key = \"x'" + secret + "'\";");
        await database.execAsync('PRAGMA busy_timeout = 5000; PRAGMA secure_delete = ON; PRAGMA journal_mode = DELETE;');
        await database.execAsync('DROP TABLE IF EXISTS signals_queue;');
        await database.execAsync('CREATE TABLE IF NOT EXISTS signals_queue_items (id TEXT PRIMARY KEY NOT NULL, revision TEXT NOT NULL, anonymous_id TEXT NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, expires_at INTEGER NOT NULL, created_at INTEGER NOT NULL);');
        await database.execAsync('CREATE INDEX IF NOT EXISTS signals_queue_items_order_idx ON signals_queue_items (created_at, id);');
    } catch (error) {
        await database.closeAsync();
        throw error;
    }

    let closing: Promise<void> | null = null;
    function check(key: string) {
        if (key !== expectedKey || closing !== null) throw new Error('Signals queue is closed or belongs to another property.');
    }

    return {
        async loadItems(key, revision, anonymousId) {
            check(key);
            const now = Date.now();
            await database.runAsync('DELETE FROM signals_queue_items WHERE revision != ? OR anonymous_id != ? OR expires_at <= ?', revision, anonymousId, now);
            const rows = await database.getAllAsync<{ id: string; payload: string; expires_at: number; attempts: number }>(
                'SELECT id, payload, expires_at, attempts FROM signals_queue_items WHERE revision = ? AND anonymous_id = ? AND expires_at > ? ORDER BY created_at ASC, id ASC',
                revision, anonymousId, now
            );
            const items: QueuedSignal[] = [];
            for (const row of rows) {
                try {
                    const event = JSON.parse(row.payload);
                    if (event && typeof event === 'object' && typeof event.event_name === 'string' && event.idempotency_key === row.id) {
                        items.push({ event, expiresAt: row.expires_at, attempts: row.attempts });
                    }
                } catch {}
            }
            return items;
        },
        async putItem(key, revision, anonymousId, item) {
            check(key);
            const id = itemId(item);
            if (!Number.isFinite(item.expiresAt) || !Number.isInteger(item.attempts) || item.attempts < 0) throw new Error('Signals queue item is invalid.');
            const payload = JSON.stringify(item.event);
            if (byteLength(payload) > MAX_ITEM_BYTES) throw new Error('Signals queue item exceeds its storage limit.');
            await database.execAsync('BEGIN IMMEDIATE');
            try {
                const count = await database.getFirstAsync<{ count: number }>('SELECT COUNT(*) AS count FROM signals_queue_items WHERE id <> ?', id);
                if ((count?.count ?? 0) >= MAX_ITEMS) throw new Error('Signals queue exceeds its storage limit.');
                await database.runAsync(
                    'INSERT INTO signals_queue_items (id, revision, anonymous_id, payload, attempts, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT(id) DO UPDATE SET revision = excluded.revision, anonymous_id = excluded.anonymous_id, payload = excluded.payload, attempts = excluded.attempts, expires_at = excluded.expires_at',
                    id, revision, anonymousId, payload, item.attempts, item.expiresAt, Date.now()
                );
                await database.execAsync('COMMIT');
            } catch (error) {
                try { await database.execAsync('ROLLBACK'); } catch {}
                throw error;
            }
        },
        async updateItems(key, items) {
            check(key);
            const updates: Array<{ id: string; attempts: number }> = [];
            for (const item of items) {
                if (!Number.isInteger(item.attempts) || item.attempts < 0) continue;
                const id = item.event && typeof item.event.idempotency_key === 'string' ? item.event.idempotency_key : '';
                if (id.length === 0 || id.length > 255) continue;
                updates.push({ id, attempts: item.attempts });
            }
            if (updates.length === 0) return;
            await database.execAsync('BEGIN IMMEDIATE');
            try {
                for (const update of updates) {
                    await database.runAsync('UPDATE signals_queue_items SET attempts = ? WHERE id = ?', update.attempts, update.id);
                }
                await database.execAsync('COMMIT');
            } catch (error) {
                try { await database.execAsync('ROLLBACK'); } catch {}
                throw error;
            }
        },
        async deleteItems(key, ids) {
            check(key);
            const unique = [...new Set(ids.filter(id => typeof id === 'string' && id.length > 0 && id.length <= 255))];
            if (unique.length === 0) return;
            const placeholders = unique.map(() => '?').join(', ');
            await database.runAsync('DELETE FROM signals_queue_items WHERE id IN (' + placeholders + ')', ...unique);
        },
        async clear(key) {
            check(key);
            await database.runAsync('DELETE FROM signals_queue_items');
            await database.execAsync('VACUUM');
        },
        close() {
            return closing ??= database.closeAsync().catch(error => {
                closing = null;
                throw error;
            });
        },
    };
}

export type ExpoSignalsOptions = Omit<MobileSignalsOptions, 'platform' | 'appVersion' | 'appBuild' | 'storage' | 'identifier' | 'fetch' | 'online' | 'initialForegrounded'> & {
    fetch?: typeof fetch;
    onError: (error: unknown) => void;
    observeNetwork?: boolean;
};

type ExpoLease = { client: Awaited<ReturnType<typeof initializeExpoSignals>>; retire: () => Promise<void> };
const expoLeases = new Map<string, Promise<ExpoLease>>();
const expoDiscards = new Map<string, { operation: Promise<void>; failed: boolean; discard: () => Promise<void> }>();

export async function createExpoSignals(options: ExpoSignalsOptions): Promise<ExpoLease['client']> {
    const key = options.writeKey;
    const discard = expoDiscards.get(key);
    if (discard) {
        await discard.operation;
        return createExpoSignals(options);
    }
    const previous = expoLeases.get(key);
    const lease: Promise<ExpoLease> = Promise.resolve(previous).catch(() => null).then(async old => {
        try {
            await old?.retire();
        } catch (error) {
            if (previous && expoLeases.get(key) === lease) expoLeases.set(key, previous);
            throw error;
        }
        const client = await initializeExpoSignals(options, () => {
            if (expoLeases.get(key) === lease) expoLeases.delete(key);
        });
        return { client, retire: client.suspend };
    });
    expoLeases.set(key, lease);
    try {
        return (await lease).client;
    } catch (error) {
        if (expoLeases.get(key) === lease) expoLeases.delete(key);
        throw error;
    }
}

export async function discardExpoSignals(writeKey: string): Promise<void> {
    const existing = expoDiscards.get(writeKey);
    if (existing && !existing.failed) return existing.operation;

    const previous = expoLeases.get(writeKey);
    let storage: ExpoQueueStorage | null = null;
    let revoked = false;
    let cleared = false;
    let closed = false;
    let databaseDeleted = false;
    let keyDeleted = false;
    let digest: string | null = null;
    let name: string | null = null;
    const discard = existing?.discard ?? (async () => {
        let prior = await previous?.catch(() => null);
        const current = expoLeases.get(writeKey);
        if (!prior && current && current !== previous) prior = await current.catch(() => null);
        if (!revoked) {
            if (prior) await prior.client.revoke();
            revoked = true;
        }
        const currentDigest = digest ?? (digest = await Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, writeKey));
        const currentName = name ?? (name = 'signals-' + currentDigest + '.db');
        const currentStorage = storage ?? (storage = await createExpoQueueStorage(writeKey));
        if (!cleared) {
            await currentStorage.clear('signals:mobile:' + writeKey);
            cleared = true;
        }
        if (!closed) {
            await currentStorage.close();
            closed = true;
        }
        if (!databaseDeleted) {
            await SQLite.deleteDatabaseAsync(currentName);
            databaseDeleted = true;
        }
        if (!keyDeleted) {
            await SecureStore.deleteItemAsync('signals.queue.' + currentDigest, keyOptions);
            keyDeleted = true;
        }
    });
    const state = {
        failed: false,
        discard,
        operation: Promise.resolve().then(discard).then(() => {
            if (expoDiscards.get(writeKey) === state) expoDiscards.delete(writeKey);
        }, error => {
            state.failed = true;
            throw error;
        }),
    };
    expoDiscards.set(writeKey, state);
    return state.operation;
}

async function initializeExpoSignals(options: ExpoSignalsOptions, release: () => void) {
    const platform = Platform.OS === 'ios' && Platform.isPad ? 'ipados' : Platform.OS;
    const appVersion = Application.nativeApplicationVersion;
    const appBuild = Application.nativeBuildVersion;
    if ((platform !== 'ios' && platform !== 'ipados' && platform !== 'android') || !appVersion || !appBuild) throw new Error('Signals requires native application metadata.');
    const storage = await createExpoQueueStorage(options.writeKey);
    const connected = (state: Network.NetworkState) => state.isConnected === true && state.isInternetReachable !== false;
    try {
        const initialNetwork = await Network.getNetworkStateAsync();
        let online = connected(initialNetwork);
        const networkKind = (state: Network.NetworkState): 'wifi' | 'cellular' | 'ethernet' | 'other' | 'unknown' => {
            switch (String(state.type).toLowerCase()) {
                case 'wifi': return 'wifi';
                case 'cellular': return 'cellular';
                case 'ethernet': return 'ethernet';
                case 'none': case 'unknown': case 'undefined': return 'unknown';
                default: return 'other';
            }
        };
        let previousKind = networkKind(initialNetwork);
        const client = await createMobileSignals({
            ...options, platform, appVersion, appBuild, storage,
            identifier: () => Crypto.randomUUID(),
            fetch: options.fetch ?? expoFetch,
            online: () => online,
            initialForegrounded: AppState.currentState !== 'background' && AppState.currentState !== 'inactive',
        });
        const detach = attachMobileLifecycle(client, AppState, options.onError);
        const subscription = Network.addNetworkStateListener(state => {
            const kind = networkKind(state);
            if (options.observeNetwork && kind !== previousKind) void client.network(kind).catch(options.onError);
            previousKind = kind;
            const wasOnline = online;
            online = connected(state);
            if (online && !wasOnline) void client.flush().catch(options.onError);
        });
        let disposed = false;
        function dispose() {
            if (disposed) return;
            disposed = true;
            detach();
            subscription.remove();
        }
        return Object.freeze({
            ...client,
            async suspend() {
                dispose();
                try { await client.suspend(); } finally { await storage.close(); release(); }
            },
            async revoke() {
                dispose();
                await client.revoke();
                await storage.close();
                release();
            },
        });
    } catch (error) {
        await storage.close();
        throw error;
    }
}
