<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions\Recorders;

use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventMap;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class DomainLifecycleSignalRecorder
{
    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function __construct(private SignalRecorderSupport $support) {}

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function record(object $event): ?array
    {
        $definition = SignalEventMap::lifecycle()[$event::class] ?? null;

        if ($definition === null || ! config('signals.integrations.' . $definition['integration'] . '.enabled', false)
            || ! $this->support->isEventRecordingEnabled($definition['name'])) {
            return null;
        }

        $subject = $event->{$definition['subject']} ?? null;
        $timestamp = $definition['timestamp'];
        $kind = $definition['kind'];
        $propertyId = null;

        if ($kind === 'model' || $kind === 'referral') {
            if (! $subject instanceof Model) {
                return null;
            }

            $ownerSource = $kind === 'referral' ? $subject->getRelationValue('program') : $subject;

            if (! $ownerSource instanceof Model) {
                return null;
            }

            $attributes = $ownerSource->getAttributes();

            if (! array_key_exists('owner_type', $attributes) || ! array_key_exists('owner_id', $attributes)) {
                return null;
            }

            $ownerType = $attributes['owner_type'];
            $ownerId = $attributes['owner_id'];
            $id = $this->support->stringValue($subject->getKey());
            $at = $this->support->requiredModelTimestamp($subject, [$timestamp]);
        } elseif ($kind === 'payment') {
            $billable = $event->billable ?? null;

            if (! $billable instanceof Model || ! is_object($subject)) {
                return null;
            }

            $ownerType = $this->support->modelAttribute($billable, 'owner_type');
            $ownerId = $this->support->modelAttribute($billable, 'owner_id');

            if (! array_key_exists('owner_type', $billable->getAttributes()) || ! array_key_exists('owner_id', $billable->getAttributes())) {
                return null;
            }

            $id = json_encode([$this->support->requiredPublicScalar($event, 'gateway'), $this->support->requiredStringMethod($subject, 'id')], JSON_THROW_ON_ERROR);
            $at = $this->support->timestampValue($event->{$timestamp} ?? null);
        } else {
            if (! property_exists($event, 'ownerType') || ! property_exists($event, 'ownerId')) {
                return null;
            }

            $ownerType = $event->ownerType;
            $ownerId = $event->ownerId;
            $id = $kind === 'pass' && is_object($subject) ? $this->support->optionalPublicScalar($subject, 'id') : $this->support->stringValue($subject);
            $at = $this->support->timestampValue($event->{$timestamp} ?? null);
            $propertyId = $definition['integration'] === 'growth' ? $this->support->requiredPublicScalar($event, 'propertyId') : null;
        }

        if ($id === null || $id === '' || $at === null
            || ($ownerType !== null && ! is_string($ownerType))
            || ($ownerId !== null && ! is_string($ownerId) && ! is_int($ownerId))
            || (($ownerType === null) !== ($ownerId === null))) {
            throw new InvalidArgumentException('Lifecycle event lacks a stable source reference, timestamp or owner tuple.');
        }

        $property = $propertyId === null
            ? $this->support->resolveTrackedPropertyForOwnerReference($ownerType, $ownerId, source: $definition['integration'])
            : TrackedProperty::query()->withoutOwnerScope()->whereKey($propertyId)->where('is_active', true)
                ->where('owner_type', $ownerType)->where('owner_id', $ownerId)->first();

        if ($property === null) {
            return null;
        }

        return $this->support->ingest($property, [
            'event_name' => $definition['name'],
            'event_category' => 'commerce',
            'occurred_at' => $at,
            'source_event_id' => hash('sha256', $id),
            'idempotency_key' => $definition['name'] . ':' . hash('sha256', $id),
            'currency' => $property->currency,
            'revenue_minor' => 0,
        ]);
    }
}
