<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/align_capstone_evaluation.sql')));

            // Supabase exposes public tables through its API; backend tables stay private to database roles.
            foreach (['roles', 'contractor_categories', 'contractors', 'users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'job_types', 'evaluation_criteria', 'evaluation_templates', 'evaluation_template_criteria', 'safety_personnel', 'personnel_certifications', 'submissions', 'submission_status_history', 'notifications', 'audit_logs', 'auditor_assignments', 'evaluations', 'evaluation_details', 'findings', 'migrations'] as $table) {
                DB::statement('ALTER TABLE '.DB::getQueryGrammar()->wrapTable($table).' ENABLE ROW LEVEL SECURITY');
            }

            return;
        }

        if (! Schema::hasIndex('evaluation_templates', ['job_type_id', 'version'], 'unique')) {
            Schema::table('evaluation_templates', function (Blueprint $table) {
                $table->unique(['job_type_id', 'version']);
            });
        }
    }

    public function down(): void
    {
        throw new LogicException('Perubahan integrasi Capstone memerlukan migrasi maju agar data evaluasi tidak terhapus.');
    }
};
