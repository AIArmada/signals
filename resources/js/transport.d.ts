export type SignalEvent = { event_name: string; [key: string]: unknown };
export type QueuedSignal = { event: SignalEvent; expiresAt: number; attempts: number };
export type Transport = { enqueue(data: SignalEvent): boolean; flush(): Promise<void>; clear(): void };
export function createSignalsTransport(options: {
    writeKey: string;
    consentRevision: string;
    endpoint: string;
    fetch: typeof fetch;
    now: () => number;
    schedule: (callback: () => void, delay: number) => ReturnType<typeof setTimeout>;
    cancel: (timer: ReturnType<typeof setTimeout>) => void;
    identifier: () => string | null;
    consentToken?: () => string | null;
    online?: () => boolean;
    onConsentDenied?: () => void;
    initialQueue?: QueuedSignal[];
    onQueueChanged?: (queue: QueuedSignal[]) => void;
}): Transport;
