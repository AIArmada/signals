<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface TrustedSignalAcceptance
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}
     */
    public function acceptTrusted(string $trackedPropertyId, array $payload): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function tryAcceptTrusted(string $trackedPropertyId, array $payload): ?array;
}
