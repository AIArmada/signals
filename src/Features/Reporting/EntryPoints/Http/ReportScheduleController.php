<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\EntryPoints\Http;

use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleAdministration;
use AIArmada\Signals\Features\Reporting\Api\ReportScheduleRead;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ReportScheduleController
{
    public function index(Request $request, ReportScheduleRead $schedules): JsonResponse
    {
        return response()->json(['schedules' => $schedules->recent($this->authorize($request))])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, ReportScheduleAdministration $schedules): JsonResponse
    {
        $requester = $this->authorize($request);
        $data = $request->validate(['report_id' => ['required', 'uuid'], 'cadence' => ['required', 'in:daily,weekly'], 'format' => ['required', 'in:csv,json'],
            'notification_channel' => ['nullable', 'in:email,slack,webhook', 'required_with:notification_destination'],
            'notification_destination' => ['nullable', 'string', 'max:64', 'required_with:notification_channel'],
        ]);

        try {
            $id = $schedules->create($requester, $data['report_id'], $data['cadence'], $data['format'], $data['notification_channel'] ?? null, $data['notification_destination'] ?? null);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['report_id' => $exception->getMessage()]);
        }

        return response()->json(['id' => $id], 201)->header('Cache-Control', 'private, no-store');
    }

    public function delete(Request $request, string $schedule, ReportScheduleAdministration $schedules): Response
    {
        $schedules->delete($this->authorize($request), $schedule);

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    private function authorize(Request $request): Model
    {
        abort_unless(config('signals.http.exports_enabled', false), 404);
        Gate::authorize(SignalPermission::ReportView);
        Gate::authorize(SignalPermission::ReportExport);
        Gate::authorize(SignalPermission::ReportSchedule);
        $user = $request->user();
        abort_unless($user instanceof Model, 403);

        return $user;
    }
}
