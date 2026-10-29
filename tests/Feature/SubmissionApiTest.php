<?php

use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $company = DB::table('contractors')->insertGetId(['company_name' => 'Contractor'], 'contractor_id');
    $this->owner = User::factory()->create(['contractor_id' => $company]);
    $this->payload = ['job_type_id' => JobType::create(['name' => 'Construction', 'is_active' => true])->job_type_id, 'project_name' => 'Project', 'project_location' => 'Site'];
});

it('creates uploads submits and tracks a private submission', function () {
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    $this->postJson("/api/submissions/$id/submit")->assertUnprocessable();
    $document = $this->postJson("/api/submissions/$id/documents", ['document_type' => 'K3', 'file' => UploadedFile::fake()->create('safety.pdf', 10, 'application/pdf')])->assertCreated()->json('data.document_id');
    $path = DB::table('submission_documents')->value('path');
    Storage::disk('local')->assertExists($path);
    $this->get("/api/submissions/$id/documents/$document/download")->assertDownload('safety.pdf');
    $this->postJson("/api/submissions/$id/submit")->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
    $this->postJson("/api/submissions/$id/submit")->assertConflict();
    $this->getJson("/api/submissions/$id/status")->assertOk()->assertJsonPath('data.current_stage', 'VERIFICATION')->assertJsonCount(2, 'data.history');
    $this->actingAs(User::factory()->create())->getJson("/api/submissions/$id")->assertNotFound();
    $this->getJson("/api/submissions/$id/documents/$document/download")->assertNotFound();
    $this->getJson('/api/submissions')->assertJsonCount(0, 'data');
});

it('rejects anonymous access invalid files and unauthorized decisions', function () {
    $this->getJson('/api/submissions')->assertUnauthorized();
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    $this->postJson("/api/submissions/$id/documents", ['document_type' => 'K3', 'file' => UploadedFile::fake()->create('script.php', 10)])->assertUnprocessable();
    $this->putJson("/api/submissions/$id/status", ['status' => 'APPROVED'])->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->putJson("/api/submissions/$id/status", ['status' => 'APPROVED'])->assertConflict();
    $this->assertDatabaseCount('submission_documents', 0);
});
