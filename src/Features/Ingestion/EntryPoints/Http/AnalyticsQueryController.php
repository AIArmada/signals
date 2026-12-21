<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Http;

use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class AnalyticsQueryController
{
    public function __invoke(Request $request, AnalyticsRead $analytics): JsonResponse
    {
        abort_unless(config('signals.http.analytics_enabled', false), 404);
        Gate::authorize(SignalPermission::ReportView);
        abort_if(mb_strlen($request->getContent(), '8bit') > 32768, 413);

        $data = $request->validate([
            'from' => ['required', 'string', 'date_format:Y-m-d'],
            'until' => ['required', 'string', 'date_format:Y-m-d'],
            'property_id' => ['nullable', 'uuid'],
            'segment_id' => ['nullable', 'uuid'],
            'settings' => ['required', 'array:event_names,metric,field,dimensions,conditions,percentile,limit'],
        ]);

        try {
            $query = AnalyticsQuery::fromSettings($data['from'], $data['until'], $data['property_id'] ?? null, $data['segment_id'] ?? null, $data['settings']);
            $result = $analytics->query($query);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['settings' => $exception->getMessage()]);
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
