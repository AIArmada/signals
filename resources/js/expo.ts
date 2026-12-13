import * as Crypto from 'expo-crypto';
import * as SecureStore from 'expo-secure-store';
import * as SQLite from 'expo-sqlite';
import * as Application from 'expo-application';
import * as Network from 'expo-network';
import { AppState, Platform } from 'react-native';
import { fetch as expoFetch } from 'expo/fetch';
import { attachMobileLifecycle, createMobileSignals, type MobileSignalsOptions, type SecureQueueStorage } from './mobile.js';

const keyOptions = { keychainAccessible: SecureStore.WHEN_UNLOCKED_THIS_DEVICE_ONLY };
const keyLoads = new Map<string, Promise<string>>();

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
        await database.execAsync('PRAGMA busy_timeout = 5000; PRAGMA secure_delete = ON; PRAGMA journal_mode = DELETE; CREATE TABLE IF NOT EXISTS signals_queue (id INTEGER PRIMARY KEY CHECK (id = 1), value TEXT NOT NULL);');
    } catch (error) {
        await database.closeAsync();
        throw error;
    }

    let closing: Promise<void> | null = null;
    function check(key: string) {
        if (key !== expectedKey || closing !== null) throw new Error('Signals queue is closed or belongs to another property.');
    }

    return {
        async getItem(key) {
            check(key);
            const row = await database.getFirstAsync<{ value: string }>('SELECT value FROM signals_queue WHERE id = 1');
            return row?.value ?? null;
        },
        async setItem(key, value) {
            check(key);
            if (value.length > 5000000) throw new Error('Signals queue exceeds its storage limit.');
            await database.runAsync('INSERT INTO signals_queue (id, value) VALUES (1, ?) ON CONFLICT(id) DO UPDATE SET value = excluded.value', value);
        },
        async removeItem(key) {
            check(key);
            await database.runAsync('DELETE FROM signals_queue WHERE id = 1');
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
    let removed = false;
    const discard = existing?.discard ?? (async () => {
        let prior = await previous?.catch(() => null);
        const current = expoLeases.get(writeKey);
        if (!prior && current && current !== previous) prior = await current.catch(() => null);
        if (prior) await prior.client.revoke();
        storage ??= await createExpoQueueStorage(writeKey);
        if (!removed) {
            await storage.removeItem('signals:mobile:' + writeKey);
            removed = true;
        }
        await storage.close();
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
