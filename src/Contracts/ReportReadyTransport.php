<?php

declare(strict_types=1);

namespace AIArmada\Signals\Contracts;

interface ReportReadyTransport
{
    /** @param array<string, mixed> $destination */
    public function sendReportReady(string $channel, array $destination, string $exportId): void;
}
