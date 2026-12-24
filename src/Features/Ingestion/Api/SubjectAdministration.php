<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

interface SubjectAdministration
{
    /** @return array{records: list<array<string, mixed>>, next: string|null} */
    public function export(string $propertyId, string $subject, string $kind, ?string $after = null, int $limit = 100): array;

    /** @return array<string, array{records: list<array<string, mixed>>, next: string|null}> */
    public function exportSubject(string $subject, string $kind, ?string $after = null, int $limit = 100): array;

    public function anonymize(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): void;

    public function anonymizeSubject(string $subject, ?ConsentDecisionContext $context = null): int;

    public function delete(string $propertyId, string $subject, ?ConsentDecisionContext $context = null): void;

    public function deleteSubject(string $subject, ?ConsentDecisionContext $context = null): int;
}
