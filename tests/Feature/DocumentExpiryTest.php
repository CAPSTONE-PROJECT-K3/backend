<?php

use App\Models\DocumentType;
use App\Models\JobType;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now('UTC')->setDate(2026, 11, 2)->startOfDay());
    DB::table('contractors')->insert(['contractor_id' => 1, 'company_name' => 'Kontraktor']);
    $job = JobType::create(['name' => 'Konstruksi', 'is_active' => true]);
    DB::table('submissions')->insert(['submission_id' => 1, 'submission_no' => 'CSMS-1', 'contractor_id' => 1, 'job_type_id' => $job->job_type_id]);
    $this->owner = User::factory()->create(['contractor_id' => 1, 'is_active' => true]);
    $this->auditor = User::factory()->auditor()->create(['is_active' => true]);
    DB::table('auditor_assignments')->insert(['submission_id' => 1, 'auditor_id' => $this->auditor->user_id, 'status' => 'PENDING', 'assigned_at' => now()]);
    $this->type = DocumentType::factory()->create();
});

function expiryDocument($test, ?string $date, string $status = 'VALID'): int
{
    return DB::table('submission_documents')->insertGetId([
        'submission_id' => 1, 'document_type_id' => $test->type->document_type_id,
        'status' => $status, 'valid_until' => $date, 'reviewer_note' => 'Catatan tetap',
    ], 'submission_document_id');
}

it('expires past dates once and preserves dates today, future, null, and reviewer notes', function () {
    $expired = expiryDocument($this, '2026-11-01');
    $today = expiryDocument($this, '2026-11-02');
    $future = expiryDocument($this, '2026-11-03');
    $noDate = expiryDocument($this, null);
    expiryDocument($this, '2026-10-01', 'INVALID');
    User::factory()->create(['contractor_id' => 1, 'is_active' => false]);
    User::factory()->auditor()->create(['is_active' => true]);
    $this->artisan('documents:expire')->expectsOutput('1 dokumen ditandai kedaluwarsa.')->assertSuccessful();
    $this->artisan('documents:expire')->expectsOutput('0 dokumen ditandai kedaluwarsa.')->assertSuccessful();
    $this->assertDatabaseHas('submission_documents', ['submission_document_id' => $expired, 'status' => 'INVALID', 'reviewer_note' => 'Catatan tetap']);
    foreach ([$today, $future, $noDate] as $id) {
        $this->assertDatabaseHas('submission_documents', ['submission_document_id' => $id, 'status' => 'VALID']);
    }
    $this->assertDatabaseCount('notifications', 2);
    $this->assertDatabaseHas('notifications', ['user_id' => $this->owner->user_id, 'category' => 'Dokumen', 'delivery_status' => 'SENT']);
    $this->assertDatabaseHas('notifications', ['user_id' => $this->auditor->user_id, 'category' => 'Evaluasi']);
});

it('expires pending and revision documents and notifies again after a later renewal expires', function () {
    $id = expiryDocument($this, '2026-11-01', 'PENDING');
    expiryDocument($this, '2026-11-01', 'REVISION_REQUIRED');
    $this->artisan('documents:expire')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 4);
    DB::table('submission_documents')->where('submission_document_id', $id)->update(['status' => 'VALID', 'valid_until' => '2026-12-01']);
    $this->travelTo(now('UTC')->setDate(2026, 12, 2));
    $this->artisan('documents:expire')->assertSuccessful();
    $this->assertDatabaseCount('notifications', 6);
});

it('rolls back the status if notification insertion fails', function () {
    $id = expiryDocument($this, '2026-11-01');
    DB::statement("CREATE TRIGGER reject_notice BEFORE INSERT ON notifications BEGIN SELECT RAISE(ABORT, 'test failure'); END");
    try {
        $this->artisan('documents:expire')->run();
        $this->fail('Expected notification failure');
    } catch (QueryException) {
        $this->assertDatabaseHas('submission_documents', ['submission_document_id' => $id, 'status' => 'VALID']);
        $this->assertDatabaseCount('notifications', 0);
    }
});

it('registers daily expiry with overlap protection', function () {
    $event = collect(Schedule::events())->first(fn ($event) => str_contains($event->command ?? '', 'documents:expire'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('5 0 * * *')->and($event->withoutOverlapping)->toBeTrue();
});
