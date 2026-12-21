<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Contracts\ReportReadyTransport;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Support\ReportNotificationDestination;
use AIArmada\Signals\Features\Reporting\Support\ReportRequester;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Throwable;

final readonly class ProcessReportNotifications
{
    public function __construct(private ReportReadyTransport $transport, private TelemetryRead $telemetry) {}

    /** @return array{notification_sent: int, notification_retry: int, notification_failed: int} */
    public function run(int $limit = 10): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report notification requires an owner context.');
        $counts = ['notification_sent' => 0, 'notification_retry' => 0, 'notification_failed' => 0];
        $connection = (new SignalReportExport)->getConnection();

        for ($i = 0; $i < max(1, min(20, $limit)); $i++) {
            $record = $connection->transaction(function (): ?SignalReportExport {
                $now = CarbonImmutable::now();
                $columns = ['id', 'owner_type', 'owner_id', 'owner_scope', 'requester_type', 'requester_id', 'tracked_property_id', 'notification_channel', 'notification_destination', 'notification_status', 'notification_attempts', 'claim_token', 'invalidated_at', 'expires_at'];
                $row = SignalReportExport::query()->forOwner()->where('status', 'ready')->where('expires_at', '>', $now)->whereNull('invalidated_at')
                    ->where('notification_status', 'pending')->where('notification_available_at', '<=', $now)
                    ->orderBy('notification_available_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')
                    ->first($columns);

                if ($row === null) {
                    $row = SignalReportExport::query()->forOwner()->where('status', 'ready')->where('expires_at', '>', $now)->whereNull('invalidated_at')
                        ->where('notification_status', 'processing')->where('notification_lease_until', '<=', $now)
                        ->orderBy('notification_lease_until')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')
                        ->first($columns);
                }

                if ($row === null) {
                    return null;
                }

                if ($row->notification_attempts >= 3) {
                    $row->fill(['notification_status' => 'failed', 'notification_lease_until' => null])->save();

                    return $row;
                }

                $row->fill(['notification_status' => 'processing', 'notification_attempts' => $row->notification_attempts + 1, 'notification_lease_until' => $now->addMinutes(5)])->save();

                return $row;
            });

            if ($record === null) {
                break;
            }

            if ($record->notification_status === 'failed') {
                $counts['notification_failed']++;

                continue;
            }

            $claimToken = $record->claim_token;

            $status = 'sent';

            try {
                $requester = ReportRequester::resolve($record->requester_type, $record->requester_id);

                if (! $requester instanceof Model || $requester->getMorphClass() !== $record->requester_type
                    || ! Gate::forUser($requester)->allows(SignalPermission::ReportView)
                    || ! Gate::forUser($requester)->allows(SignalPermission::ReportExport)
                    || ! Gate::forUser($requester)->allows(SignalPermission::ReportSchedule)
                    || $record->notification_channel === null || $record->notification_destination === null) {
                    throw new InvalidArgumentException('Report notification authorization unavailable.');
                }

                $this->telemetry->requirePropertyCurrency($record->tracked_property_id);
                $destination = ReportNotificationDestination::resolve($requester, $record->notification_channel, $record->notification_destination);

                if (! SignalReportExport::query()->forOwner()->whereKey($record->id)->where('status', 'ready')->where('notification_status', 'processing')
                    ->where('claim_token', $claimToken)->whereNull('invalidated_at')
                    ->where('notification_attempts', $record->notification_attempts)->where('notification_lease_until', '>', CarbonImmutable::now())
                    ->where('expires_at', '>', CarbonImmutable::now())->exists()) {
                    throw new InvalidArgumentException('Report is unavailable.');
                }

                $this->transport->sendReportReady($record->notification_channel, $destination, $record->id);
            } catch (InvalidArgumentException | ModelNotFoundException) {
                $status = 'failed';
            } catch (Throwable) {
                $status = $record->notification_attempts >= 3 ? 'failed' : 'pending';
            }

            $connection->transaction(function () use ($record, $status, $claimToken): void {
                SignalReportExport::query()->forOwner()->whereKey($record->id)
                    ->where('claim_token', $claimToken)->whereNull('invalidated_at')
                    ->where('notification_status', 'processing')->where('notification_attempts', $record->notification_attempts)
                    ->update([
                        'notification_status' => $status,
                        'notification_lease_until' => null,
                        'notification_available_at' => CarbonImmutable::now()->addMinutes($record->notification_attempts * 5),
                    ]);
            });

            $counts[match ($status) {
                'sent' => 'notification_sent',
                'pending' => 'notification_retry',
                default => 'notification_failed',
            }]++;
        }

        return $counts;
    }
}
