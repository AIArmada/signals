<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions\Recorders;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class LinkSignalRecorder
{
    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function __construct(private readonly SignalRecorderSupport $support) {}

    /**
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|null
     */
    public function recordClicked(Model $link, Model $click): ?array
    {
        if ($link->getConnection() !== DB::connection() || $click->getConnection() !== DB::connection()) {
            throw new InvalidArgumentException('Transactional link signals require the same database connection as the source click.');
        }

        $linkAttributes = $link->getAttributes();
        $clickAttributes = $click->getAttributes();
        $linkId = (string) $link->getKey();
        $clickId = (string) $click->getKey();

        if (! $link->exists || ! $click->exists || $linkId === '' || $clickId === ''
            || $link->isDirty(['owner_type', 'owner_id'])
            || $click->isDirty(['link_id', 'owner_type', 'owner_id', 'occurred_at'])
            || ($clickAttributes['link_id'] ?? null) !== $linkId) {
            throw new InvalidArgumentException('Trusted link click must reference its persisted source link.');
        }

        foreach (['owner_type', 'owner_id'] as $attribute) {
            if (! array_key_exists($attribute, $linkAttributes)
                || ! array_key_exists($attribute, $clickAttributes)
                || $linkAttributes[$attribute] !== $clickAttributes[$attribute]) {
                throw new InvalidArgumentException('Trusted link click does not match the source link owner tuple.');
            }
        }

        $occurredAt = $this->support->requiredModelTimestamp($click, ['occurred_at']);
        $trackedProperty = $this->support->resolveTrackedPropertyForModel($link, 'links');

        if ($trackedProperty === null) {
            return null;
        }

        $slug = $this->support->stringValue($link->getAttribute('slug'));
        $path = $slug !== null && $slug !== ''
            ? '/' . mb_trim((string) config('links.routing.prefix', 'go'), '/') . '/' . $slug
            : null;

        return $this->support->ingest($trackedProperty, [
            'event_name' => (string) config('signals.integrations.links.clicked_event_name', 'link.clicked'),
            'event_category' => (string) config('signals.integrations.links.event_category', 'engagement'),
            'occurred_at' => $occurredAt,
            'idempotency_key' => 'link-click:' . $clickId,
            'source_event_id' => $clickId,
            'path' => $path,
            'url' => $path !== null ? url($path) : null,
            'referrer' => $this->support->stringValue($click->getAttribute('referrer')),
            'utm_source' => $this->support->stringValue($click->getAttribute('utm_source')),
            'utm_medium' => $this->support->stringValue($click->getAttribute('utm_medium')),
            'utm_campaign' => $this->support->stringValue($click->getAttribute('utm_campaign')),
            'utm_content' => $this->support->stringValue($click->getAttribute('utm_content')),
            'utm_term' => $this->support->stringValue($click->getAttribute('utm_term')),
            'revenue_minor' => 0,
            'currency' => $trackedProperty->currency,
            'properties' => array_filter([
                'link_id' => $linkId,
                'link_slug' => $slug,
                'link_name' => $this->support->stringValue($link->getAttribute('name')),
                'destination_host' => $this->destinationHost($link),
                'is_bot' => (bool) $click->getAttribute('is_bot'),
                'device_type' => $this->support->stringValue($click->getAttribute('device_type')),
                'browser' => $this->support->stringValue($click->getAttribute('browser')),
                'os' => $this->support->stringValue($click->getAttribute('os')),
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
        ]);
    }

    private function destinationHost(Model $link): ?string
    {
        $destination = $this->support->stringValue($link->getAttribute('destination_url'));

        if ($destination === null) {
            return null;
        }

        $host = parse_url($destination, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }
}
