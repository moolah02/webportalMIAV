<?php

namespace App\Http\Controllers;

use App\Services\CoverageReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CoverageReportController extends Controller
{
    public function __construct(private readonly CoverageReportService $service)
    {
    }

    public function preview(Request $request): JsonResponse
    {
        $input = $this->validated($request);

        try {
            $report = $this->service->run($input['kind'], $input);
        } catch (\Throwable $e) {
            Log::error('Ready-made report failed', ['kind' => $input['kind'], 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'error'   => 'The report could not be built. Please try again.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'data'    => $report['rows'],
            'columns' => $report['columns'],
            'count'   => count($report['rows']),
            'note'    => $report['note'],
        ]);
    }

    public function export(Request $request)
    {
        $input  = $this->validated($request, withFormat: true);

        try {
            $report = $this->service->run($input['kind'], $input);
        } catch (\Throwable $e) {
            Log::error('Ready-made report export failed', ['kind' => $input['kind'], 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'error'   => 'The report could not be built. Please try again.',
            ], 500);
        }

        $filename = Str::slug($report['title']) . '_' . date('Y-m-d');
        $rows     = collect($report['rows'])->map(fn ($row) => (object) $row);

        return match ($input['format']) {
            'xlsx'  => app(ReportController::class)->exportXlsx($rows, $filename, ['title' => $report['title']]),
            'pdf'   => app(ReportController::class)->exportPdf($rows, $filename, [
                'title'        => $report['title'],
                'base'         => ['table' => 'coverage_report'],
                'filter_notes' => $this->filterNotes($input, $report['note']),
            ]),
            default => $this->csv($report, $filename),
        };
    }

    private function validated(Request $request, bool $withFormat = false): array
    {
        $rules = [
            'kind'            => 'required|string|in:' . implode(',', array_keys(CoverageReportService::KINDS)),
            'client_id'       => 'nullable|integer',
            'region'          => 'nullable|string|max:100',
            'terminal_source' => 'nullable|string|in:office,field_discovery',
            'date_from'       => 'nullable|date_format:Y-m-d',
            'date_to'         => 'nullable|date_format:Y-m-d',
        ];
        if ($withFormat) {
            $rules['format'] = 'required|string|in:csv,xlsx,pdf';
        }

        return $request->validate($rules);
    }

    private function csv(array $report, string $filename): StreamedResponse
    {
        return response()->stream(function () use ($report) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, $report['columns']);
            foreach ($report['rows'] as $row) {
                fputcsv($file, array_values($row));
            }
            fclose($file);
        }, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}.csv\"",
        ]);
    }

    /** What the printed report was filtered by, in plain words. */
    private function filterNotes(array $input, ?string $note): array
    {
        $notes = [];

        if (! empty($input['client_id'])) {
            $name    = DB::table('clients')->where('id', $input['client_id'])->value('company_name');
            $notes[] = 'Client: ' . ($name ?? $input['client_id']);
        }
        if (! empty($input['region'])) {
            $notes[] = 'Region: ' . $input['region'];
        }
        if (! empty($input['terminal_source'])) {
            $notes[] = $input['terminal_source'] === 'field_discovery'
                ? 'Discovered terminals only'
                : 'Original terminal list only';
        }
        if (! empty($input['date_from']) || ! empty($input['date_to'])) {
            $notes[] = 'Visits: ' . ($input['date_from'] ?? 'start') . ' to ' . ($input['date_to'] ?? 'today');
        }
        if ($note) {
            $notes[] = $note;
        }

        return $notes;
    }
}
