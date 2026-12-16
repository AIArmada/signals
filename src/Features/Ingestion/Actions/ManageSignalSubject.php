<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Support\BrowserContextCache;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ManageSignalSubject
{
    public function __construct(
        private ManageSignalConsent $consents,
        private MarkSubjectProjectionWork $projectionWork,
        private InvalidatePropertyExports $exports,
        private BrowserContextCache $cache,
    ) {}

    /** @return array{records: list<array<string, mixed>>, next: string|null} */
    public function export(string $propertyId, string $subject, string $kind, ?string $after = null, int $limit = 100): array
    {
        if ($after !== null && ! Str::isUuid($after)) {
            throw new InvalidArgumentException('Invalid pagination cursor.');
        }

        $owner = SignalOwnershipGuard::resolveOwnerOrFail('export signal subject');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);
        $model = match ($kind) {
            'events' => SignalEvent::class,
            'inbox' => SignalInbox::class,
            'identities' => SignalIdentity::class,
            'sessions' => SignalSession::class,
            default => throw new InvalidArgumentException('Unknown subject record type.'),
        };
        $limit = max(1, min(1000, $limit));

        return $property->getConnection()->transaction(function () use ($property, $subject, $model, $after, $limit): array {
            $consent = SignalConsent::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('subject_hash', $this->consents->subjectHash($property->id, $subject))->sharedLock()->firstOrFail();
            $query = $model::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('consent_id', $consent->id)->orderBy('id');
            if ($after !== null) {
                $query->where('id', '>', $after);
            }

            $rows = $query->limit($limit + 1)->get();
            $page = $rows->take($limit);

            return [
                'records' => array_values($page->map(fn ($row): array => $row->toArray())->all()),
                'next' => $rows->count() > $limit ? (string) $page->last()?->getKey() : null,
            ];
        });
    }

    public function anonymize(string $propertyId, string $subject): void
    {
        $this->erase($propertyId, $subject, 'anonymized');
    }

    public function delete(string $propertyId, string $subject): void
    {
        $this->erase($propertyId, $subject, 'deleted');
    }

    private function erase(string $propertyId, string $subject, string $status): void
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('erase signal subject');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);

        $property->getConnection()->transaction(function () use ($property, $subject, $status): void {
            $lockedProperty = TrackedProperty::query()->forOwner()->whereKey($property->id)->sharedLock()->firstOrFail();
            $this->cache->forgetConsent((string) $lockedProperty->id);
            $hash = $this->consents->subjectHash($lockedProperty->id, $subject);
            CrossTenantQuery::lockConsentSubject($lockedProperty, $hash);
            $consent = SignalConsent::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)
                ->where('subject_hash', $hash)->lockForUpdate()->firstOrFail();

            $consent->update([
                'status' => $status, 'token_hash' => null, 'purposes' => [],
                'decided_at' => CarbonImmutable::now(), 'expires_at' => null,
            ]);

            $this->projectionWork->handle($lockedProperty, $consent->id);

            SignalInbox::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)->where('consent_id', $consent->id)->delete();
            SignalIdentity::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)->where('consent_id', $consent->id)->delete();
            SignalSession::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)->where('consent_id', $consent->id)->delete();
            SignalEvent::query()->forOwner()->where('tracked_property_id', $lockedProperty->id)->where('consent_id', $consent->id)->delete();
            $this->exports->invalidate($lockedProperty->id);
        });
    }
}
