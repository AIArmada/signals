export type SignalEvent = { event_name: string; [key: string]: unknown };
export type QueuedSignal = { event: SignalEvent; expiresAt: number; attempts: number };
export type QueueMutation =
    | { type: 'add'; item: QueuedSignal }
    | { type: 'update'; items: QueuedSignal[] }
    | { type: 'remove'; keys: string[] }
    | { type: 'clear' };
export type Transport = { enqueue(data: SignalEvent): boolean; flush(urgent?: boolean): Promise<void>; clear(): void };
export function createSignalsTransport(options: {
    writeKey: string;
    consentRevision?: string | null;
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
    onQueueMutation?: (mutation: QueueMutation) => void;
}): Transport;
