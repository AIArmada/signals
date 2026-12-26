<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\FirstPathVisitRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\ReportStatementTimeout;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadFirstPathVisit implements FirstPathVisitRead
{
    public function firstVisitedAt(string $trackedPropertyId, string $path, ?string $eventName = null): ?CarbonImmutable
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Signals path visit reporting requires an owner context or explicit global context.');

        if (! Str::isUuid($trackedPropertyId)) {
            throw new InvalidArgumentException('Invalid tracked property identifier.');
        }

        $resolvedEventName = $eventName ?? (string) config('signals.defaults.page_view_event_name', 'page_view');

        if ($resolvedEventName === '' || mb_strlen($resolvedEventName, '8bit') > 255 || preg_match('/\p{Cc}/u', $resolvedEventName) !== 0) {
            throw new InvalidArgumentException('Invalid signal event name.');
        }

        return ReportStatementTimeout::run((new SignalEvent)->getConnection(), static function () use ($trackedPropertyId, $path, $resolvedEventName): ?CarbonImmutable {
            $property = TrackedProperty::query()->forOwner()->whereKey($trackedPropertyId)->firstOrFail();

            if (mb_trim($path) === '') {
                return null;
            }

            /** @var DateTimeInterface|string|null $occurredAt */
            $occurredAt = SignalEvent::query()
                ->forOwner()
                ->where('tracked_property_id', $property->id)
                ->where('event_name', $resolvedEventName)
                ->where('path', $path)
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->value('occurred_at');

            if ($occurredAt instanceof CarbonImmutable) {
                return $occurredAt;
            }

            if ($occurredAt instanceof DateTimeInterface) {
                return CarbonImmutable::instance($occurredAt);
            }

            if (is_string($occurredAt) && mb_trim($occurredAt) !== '') {
                return CarbonImmutable::parse($occurredAt);
            }

            return null;
        });
    }
}
