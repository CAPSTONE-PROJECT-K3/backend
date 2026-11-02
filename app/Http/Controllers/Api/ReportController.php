<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ExportReportRequest;
use App\Services\FinalScoreCalculator;
use App\Services\ReportExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReportController extends ApiController
{
    public function export(ExportReportRequest $request, FinalScoreCalculator $calculator, ReportExporter $exporter): Response|JsonResponse
    {
        $data = $request->validated();
        $evaluations = DB::table('evaluations')->where('status', 'COMPLETED')->groupBy('submission_id')
            ->selectRaw("submission_id, MAX(CASE WHEN type = 'AI' THEN score END) AS ai_score, MAX(CASE WHEN type = 'HUMAN' THEN score END) AS manual_score, MAX(evaluated_at) AS evaluated_at");
        $query = DB::table('submissions as s')->join('contractors as c', 'c.contractor_id', '=', 's.contractor_id')
            ->joinSub($evaluations, 'e', 'e.submission_id', '=', 's.submission_id');
        if ($request->user()->role->name === 'auditor') {
            $query->whereExists(function ($assignments) use ($request): void {
                $assignments->selectRaw('1')->from('auditor_assignments as a')
                    ->whereColumn('a.submission_id', 's.submission_id')->where('a.auditor_id', $request->user()->getAuthIdentifier())
                    ->whereIn('a.status', ['PENDING', 'IN_PROGRESS', 'COMPLETED']);
            });
        }
        if (isset($data['search'])) {
            $query->where(function ($search) use ($data): void {
                $search->whereLike('c.company_name', '%'.$data['search'].'%')
                    ->orWhereLike('s.submission_no', '%'.$data['search'].'%');
            });
        }
        if (isset($data['status'])) {
            $query->where('s.status', $data['status']);
        }
        if (isset($data['date_from'])) {
            $query->whereDate('e.evaluated_at', '>=', $data['date_from']);
        }
        if (isset($data['date_to'])) {
            $query->whereDate('e.evaluated_at', '<=', $data['date_to']);
        }
        // shortcut: synchronous export is capped at 1000 rows; use queued exports for larger reports.
        $rows = $query->orderByDesc('e.evaluated_at')->orderBy('s.submission_id')->limit(1001)
            ->get(['c.company_name', 's.submission_no', 's.status', 'e.ai_score', 'e.manual_score', 'e.evaluated_at']);
        if ($rows->count() > 1000) {
            return $this->error('Maksimal 1000 pengajuan per ekspor. Persempit filter periode atau pencarian.', [], 422);
        }
        foreach ($rows as $row) {
            $row->final_score = $calculator->calculate(
                $row->ai_score === null ? null : (float) $row->ai_score,
                $row->manual_score === null ? null : (float) $row->manual_score
            )['final_score'];
        }
        $html = view('reports.evaluation-recap', ['rows' => $rows, 'filters' => $data])->render();
        try {
            $content = $exporter->convert($html, $data['format']);
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->error('Ekspor laporan belum tersedia. Periksa instalasi LibreOffice pada server.', [], 503);
        }

        return response($content, 200, [
            'Content-Type' => $data['format'] === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="rekap-evaluasi-'.now('UTC')->format('Ymd-His').'.'.$data['format'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
