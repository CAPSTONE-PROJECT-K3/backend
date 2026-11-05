<?php

namespace App\Http\Controllers\Api;

use App\Services\ReportExporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class QualificationDownloadController extends ApiController
{
    public function __invoke(Request $request, int $id, FinalDecisionController $decisions, ReportExporter $exporter)
    {
        $authorized = $decisions->show($request, $id);
        if ($authorized->getStatusCode() !== 200) {
            return $authorized;
        }
        $qualification = DB::table('contractor_qualifications as q')
            ->join('decisions as d', 'd.decision_id', '=', 'q.decision_id')
            ->join('submissions as s', 's.submission_id', '=', 'd.submission_id')
            ->join('contractors as c', 'c.contractor_id', '=', 's.contractor_id')
            ->where('s.submission_id', $id)
            ->first(['q.*', 's.submission_no', 'c.company_name', 'd.decision']);
        if ($qualification === null) {
            return $this->error('Kualifikasi belum tersedia', [], 404);
        }
        try {
            $content = $exporter->convert(view('reports.qualification', compact('qualification'))->render(), 'pdf');
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->error('Unduhan belum tersedia. Periksa LibreOffice pada server.', [], 503);
        }

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="kualifikasi-'.$id.'.pdf"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
