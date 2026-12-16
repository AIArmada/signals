<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Alerts\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use AIArmada\Signals\Features\Alerts\Actions\EvaluateAlertRules;
use AIArmada\Signals\Features\Alerts\Support\AlertEvaluationGate;
use AIArmada\Signals\Features\Ingestion\Api\EventPropertyLookup;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class EvaluateSignalAlertsForEvent implements OwnerScopedJob, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use OwnerContextJob;
    use Queueable;

    public function __construct(
        public string $signalEventId,
        public ?string $ownerType,
        public string | int | null $ownerId,
        public bool $ownerIsGlobal = false,
        public ?string $trackedPropertyId = null,
        public ?string $dispatchToken = null,
    ) {}

    public function ownerContext(): OwnerJobContext
    {
        return new OwnerJobContext(
            ownerType: $this->ownerType,
            ownerId: $this->ownerId,
            ownerIsGlobal: $this->ownerIsGlobal,
        );
    }

    protected function performJob(): void
    {
        $propertyId = $this->trackedPropertyId ?? app(EventPropertyLookup::class)->propertyId($this->signalEventId);

        if ($propertyId === null) {
            return;
        }

        $evaluatedGeneration = null;

        try {
            for ($pass = 0; $pass < 3; $pass++) {
                $targetGeneration = AlertEvaluationGate::current($this->ownerType, $this->ownerId, $propertyId);
                app(EvaluateAlertRules::class)->handle($propertyId);
                $evaluatedGeneration = $targetGeneration;

                if (AlertEvaluationGate::current($this->ownerType, $this->ownerId, $propertyId) <= $evaluatedGeneration) {
                    break;
                }
            }
        } catch (Throwable $exception) {
            AlertEvaluationGate::release($this->ownerType, $this->ownerId, $propertyId, $this->dispatchToken);

            throw new RuntimeException(
                sprintf(
                    'Signal alert evaluation failed for event context. [job=%s signal_event_id=%s owner_type=%s owner_id=%s owner_is_global=%s]',
                    static::class,
                    $this->signalEventId,
                    (string) ($this->ownerType ?? 'null'),
                    (string) ($this->ownerId ?? 'null'),
                    $this->ownerIsGlobal ? 'true' : 'false',
                ),
                previous: $exception,
            );
        }

        AlertEvaluationGate::release($this->ownerType, $this->ownerId, $propertyId, $this->dispatchToken);

        if (AlertEvaluationGate::current($this->ownerType, $this->ownerId, $propertyId) <= (int) $evaluatedGeneration) {
            return;
        }

        $nextToken = (string) Str::uuid();

        if (! AlertEvaluationGate::tryAcquire($this->ownerType, $this->ownerId, $propertyId, $nextToken)) {
            return;
        }

        try {
            static::dispatch(
                signalEventId: $this->signalEventId,
                ownerType: $this->ownerType,
                ownerId: $this->ownerId,
                ownerIsGlobal: $this->ownerIsGlobal,
                trackedPropertyId: $propertyId,
                dispatchToken: $nextToken,
            );
        } catch (Throwable $exception) {
            AlertEvaluationGate::release($this->ownerType, $this->ownerId, $propertyId, $nextToken);

            throw $exception;
        }
    }
}
