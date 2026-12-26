<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\EntryPoints\Http;

use AIArmada\Signals\Authorization\SignalPermission;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRead;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportExportController
{
    public function index(Request $request, ReportExportRead $exports): JsonResponse
    {
        return response()->json(['exports' => $exports->recent($this->authorize($request))])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, ReportExportRequest $exports): JsonResponse
    {
        $requester = $this->authorize($request);
        abort_if(mb_strlen($request->getContent(), '8bit') > 32768, 413);
        $data = $request->validate([
            'from' => ['required', 'string', 'date_format:Y-m-d'],
            'until' => ['required', 'string', 'date_format:Y-m-d'],
            'property_id' => ['required', 'uuid'],
            'segment_id' => ['nullable', 'uuid'],
            'format' => ['required', 'in:csv,json'],
            'report_id' => ['required_without:settings', 'prohibits:settings', 'uuid'],
            'settings' => ['required_without:report_id', 'array:event_names,metric,field,dimensions,conditions,percentile,limit'],
        ]);

        try {
            $id = isset($data['report_id'])
                ? $exports->saved($data['report_id'], $data['from'], $data['until'], $data['property_id'], $data['segment_id'] ?? null, $data['format'], $requester)
                : $exports->run(AnalyticsQuery::fromSettings($data['from'], $data['until'], $data['property_id'], $data['segment_id'] ?? null, $data['settings']), $data['format'], $requester);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([(isset($data['report_id']) ? 'report_id' : 'settings') => $exception->getMessage()]);
        }

        return response()->json(['id' => $id, 'status' => 'pending'], 202)->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $request, string $export, ReportExportRead $exports): JsonResponse
    {
        return response()->json($exports->status($export, $this->authorize($request)))->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $export, ReportExportRead $exports): StreamedResponse
    {
        $result = $exports->download($export, $this->authorize($request));

        return response()->stream($result['stream'], 200, [
            'Content-Type' => $result['format'] === 'csv' ? 'text/csv; charset=UTF-8' : 'application/json',
            'Content-Disposition' => 'attachment; filename="signals-export.' . $result['format'] . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorize(Request $request): Model
    {
        Gate::authorize(SignalPermission::ReportView);
        Gate::authorize(SignalPermission::ReportExport);
        $user = $request->user();
        abort_unless($user instanceof Model, 403);

        return $user;
    }
}
