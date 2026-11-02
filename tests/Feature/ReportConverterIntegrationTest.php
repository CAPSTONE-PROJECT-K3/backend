<?php

use App\Services\ReportExporter;

it('generates actual PDF and DOCX documents with LibreOffice', function () {
    if (getenv('RUN_REPORT_CONVERSION_TESTS') !== '1') {
        $this->markTestSkipped('Set RUN_REPORT_CONVERSION_TESTS=1 on a host with working LibreOffice Writer.');
    }
    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><h1>Rekap CSMS</h1><p>PT Aman &amp; Sejahtera: 86.00</p></body></html>';
    $exporter = app(ReportExporter::class);
    $pdf = $exporter->convert($html, 'pdf');
    expect($pdf)->toStartWith('%PDF-')->toContain('%%EOF');
    $docx = $exporter->convert($html, 'docx');
    $path = tempnam(sys_get_temp_dir(), 'csms-docx-test-');
    try {
        file_put_contents($path, $docx);
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        try {
            expect($zip->getFromName('[Content_Types].xml'))->toContain('wordprocessingml');
            $xml = $zip->getFromName('word/document.xml');
            expect($xml)->toContain('Rekap CSMS', '86.00');
            expect(simplexml_load_string($xml))->not->toBeFalse();
        } finally {
            $zip->close();
        }
    } finally {
        unlink($path);
    }
});
