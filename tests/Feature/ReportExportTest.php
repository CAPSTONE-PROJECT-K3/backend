<?php

use App\Models\EvaluationTemplate;
use App\Models\JobType;
use App\Models\User;
use App\Services\ReportExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->auditor = User::factory()->auditor()->create();
    $job = JobType::create(['name' => 'Konstruksi', 'is_active' => true]);
    $template = EvaluationTemplate::create(['name' => 'Template', 'job_type_id' => $job->job_type_id, 'version' => 1, 'is_active' => true]);
    DB::table('contractors')->insert(['contractor_id' => 1, 'company_name' => 'PT Aman & <script>alert(1)</script>']);
    foreach ([1, 2, 3] as $id) {
        DB::table('submissions')->insert(['submission_id' => $id, 'submission_no' => 'CSMS-'.$id, 'contractor_id' => 1, 'job_type_id' => $job->job_type_id, 'status' => $id === 1 ? 'APPROVED' : 'REJECTED']);
        DB::table('evaluations')->insert(['submission_id' => $id, 'template_id' => $template->template_id, 'type' => 'AI', 'score' => 80, 'status' => $id === 3 ? 'DRAFT' : 'COMPLETED', 'evaluated_at' => '2026-11-01 12:00:00']);
    }
    DB::table('evaluations')->insert(['submission_id' => 1, 'template_id' => $template->template_id, 'type' => 'HUMAN', 'score' => 90, 'status' => 'COMPLETED', 'evaluated_at' => '2026-11-02 12:00:00']);
    DB::table('auditor_assignments')->insert(['submission_id' => 1, 'auditor_id' => $this->auditor->user_id, 'status' => 'COMPLETED', 'assigned_at' => now()]);
});

it('exports scoped completed evaluations with calculated scores and escaped text', function (string $format, string $mime) {
    $this->mock(ReportExporter::class)->shouldReceive('convert')->once()->withArgs(function ($html, $actualFormat) use ($format) {
        expect($html)->toContain('CSMS-1', '86.00', 'Lulus', '&lt;script&gt;')
            ->not->toContain('CSMS-2', 'CSMS-3', '<script>');

        return $actualFormat === $format;
    })->andReturn('test-binary');
    $this->actingAs($this->auditor)->getJson('/api/reports/evaluations/export?format='.$format)
        ->assertOk()->assertHeader('Content-Type', $mime)->assertHeader('Cache-Control', 'no-store, private')
        ->assertContent('test-binary');
})->with([
    ['pdf', 'application/pdf'],
    ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
]);

it('applies search status and inclusive evaluation date filters', function () {
    $this->mock(ReportExporter::class)->shouldReceive('convert')->once()->withArgs(function ($html) {
        expect($html)->toContain('CSMS-1')->not->toContain('CSMS-2', 'CSMS-3');

        return true;
    })->andReturn('test-binary');
    $this->actingAs($this->admin)->getJson('/api/reports/evaluations/export?format=pdf&search=csms-1&status=APPROVED&date_from=2026-11-02&date_to=2026-11-02')->assertOk();
});

it('renders an empty report for an auditor with no assignments', function () {
    $this->mock(ReportExporter::class)->shouldReceive('convert')->once()->withArgs(function ($html) {
        expect($html)->toContain('Tidak ada evaluasi selesai')->not->toContain('CSMS-1', 'CSMS-2');

        return true;
    })->andReturn('test-binary');
    $this->actingAs(User::factory()->auditor()->create())->getJson('/api/reports/evaluations/export?format=pdf')->assertOk();
});

it('requires authentication authorizes roles and validates formats and dates', function () {
    $this->getJson('/api/reports/evaluations/export?format=pdf')->assertUnauthorized();
    $this->actingAs(User::factory()->create())->getJson('/api/reports/evaluations/export?format=pdf')->assertForbidden();
    $this->actingAs($this->admin)->getJson('/api/reports/evaluations/export?format=exe')->assertUnprocessable();
    $this->getJson('/api/reports/evaluations/export?format=pdf&date_from=2026-11-03&date_to=2026-11-02')->assertUnprocessable();
});

it('reports converter failures without returning a fake document', function () {
    Process::fake(['*' => Process::result(exitCode: 1)]);
    $this->actingAs($this->admin)->getJson('/api/reports/evaluations/export?format=pdf')
        ->assertStatus(503)->assertJsonPath('success', false);
});

it('uses the correct conversion filter and removes temporary files', function (string $format, string $filter) {
    $directory = null;
    Process::fake(function ($process) use (&$directory, $format, $filter) {
        $command = $process->command;
        $directory = $command[6];
        expect($command[0])->toBe('libreoffice')
            ->and($command[4])->toBe($filter)
            ->and(File::get($directory.'/rekap.html'))->toBe('<html>Rekap</html>');
        File::put($directory.'/rekap.'.$format, 'converter-output');

        return Process::result();
    });
    expect(app(ReportExporter::class)->convert('<html>Rekap</html>', $format))->toBe('converter-output');
    expect(File::exists($directory))->toBeFalse();
})->with([['pdf', 'pdf:writer_pdf_Export'], ['docx', 'docx:Office Open XML Text']]);

it('cleans temporary files even if the converter exits successfully without a document', function () {
    $directory = null;
    Process::fake(function ($process) use (&$directory) {
        $directory = $process->command[6];

        return Process::result();
    });
    expect(fn () => app(ReportExporter::class)->convert('<html>Rekap</html>', 'pdf'))->toThrow(RuntimeException::class);
    expect(File::exists($directory))->toBeFalse();
});

it('supports an upper date bound alone and uses the available completed score', function () {
    $this->mock(ReportExporter::class)->shouldReceive('convert')->once()->withArgs(function ($html) {
        expect($html)->toContain('CSMS-2', '80.00', 'Tidak Lulus')->not->toContain('CSMS-1', 'CSMS-3');

        return true;
    })->andReturn('test-binary');
    $this->actingAs($this->admin)->getJson('/api/reports/evaluations/export?format=pdf&date_to=2026-11-01')->assertOk();
});

it('rejects oversized reports instead of silently truncating them', function () {
    $templateId = DB::table('evaluations')->value('template_id');
    $jobId = DB::table('submissions')->value('job_type_id');
    $submissions = [];
    $evaluations = [];
    foreach (range(4, 1003) as $id) {
        $submissions[] = ['submission_id' => $id, 'submission_no' => 'CSMS-'.$id, 'contractor_id' => 1, 'job_type_id' => $jobId];
        $evaluations[] = ['submission_id' => $id, 'template_id' => $templateId, 'type' => 'AI', 'status' => 'COMPLETED', 'score' => 80];
    }
    DB::table('submissions')->insert($submissions);
    DB::table('evaluations')->insert($evaluations);
    $this->mock(ReportExporter::class)->shouldNotReceive('convert');
    $this->actingAs($this->admin)->getJson('/api/reports/evaluations/export?format=pdf')->assertUnprocessable();
});

it('excludes cancelled auditor assignments from report access', function () {
    DB::table('auditor_assignments')->where('auditor_id', $this->auditor->user_id)->update(['status' => 'CANCELLED']);
    $this->mock(ReportExporter::class)->shouldReceive('convert')->once()->withArgs(function ($html) {
        expect($html)->toContain('Tidak ada evaluasi selesai')->not->toContain('CSMS-1', 'CSMS-2');

        return true;
    })->andReturn('test-binary');
    $this->actingAs($this->auditor)->getJson('/api/reports/evaluations/export?format=pdf')->assertOk();
});
