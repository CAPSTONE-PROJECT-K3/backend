<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ReportExporter
{
    public function convert(string $html, string $format): string
    {
        $filter = match ($format) {
            'pdf' => 'pdf:writer_pdf_Export',
            'docx' => 'docx:Office Open XML Text',
            default => throw new InvalidArgumentException('Format laporan tidak didukung'),
        };
        $directory = sys_get_temp_dir().'/csms-report-'.Str::uuid();
        File::makeDirectory($directory, 0700);
        try {
            File::put($directory.'/rekap.html', $html);
            $result = Process::timeout(60)->run([
                'libreoffice',
                '-env:UserInstallation=file://'.$directory.'/profile',
                '--headless', '--convert-to', $filter,
                '--outdir', $directory, $directory.'/rekap.html',
            ]);
            $output = $directory.'/rekap.'.$format;
            if (! $result->successful() || ! File::exists($output) || File::size($output) === 0) {
                throw new RuntimeException('LibreOffice gagal menghasilkan laporan.');
            }

            return File::get($output);
        } catch (Throwable $exception) {
            throw new RuntimeException('Konversi laporan gagal.', previous: $exception);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
