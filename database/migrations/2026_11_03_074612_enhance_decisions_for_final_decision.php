<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            Schema::hasColumn('decisions', 'admin_id')
            && ! Schema::hasColumn('decisions', 'decided_by')
        ) {
            Schema::table('decisions', function (Blueprint $table): void {
                $table->renameColumn('admin_id', 'decided_by');
            });
        }

        if (! Schema::hasColumn('decisions', 'ai_score')) {
            Schema::table('decisions', function (Blueprint $table): void {
                $table->decimal('ai_score', 5, 2)->nullable();
            });
        }

        if (! Schema::hasColumn('decisions', 'manual_score')) {
            Schema::table('decisions', function (Blueprint $table): void {
                $table->decimal('manual_score', 5, 2)->nullable();
            });
        }

        if (! Schema::hasIndex('decisions', ['decided_by'])) {
            Schema::table('decisions', function (Blueprint $table): void {
                $table->index('decided_by');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(
                "ALTER TABLE public.decisions
                 ALTER COLUMN decided_at TYPE timestamptz
                 USING decided_at AT TIME ZONE 'UTC'"
            );
            DB::statement(
                "ALTER TABLE public.contractor_qualifications
                 ALTER COLUMN valid_from TYPE timestamptz
                 USING valid_from AT TIME ZONE 'UTC'"
            );
            DB::statement(
                "ALTER TABLE public.contractor_qualifications
                 ALTER COLUMN valid_until TYPE timestamptz
                 USING valid_until AT TIME ZONE 'UTC'"
            );
            DB::statement(
                "ALTER TABLE public.contractor_qualifications
                 ALTER COLUMN created_at TYPE timestamptz
                 USING created_at AT TIME ZONE 'UTC'"
            );
        }
    }

    public function down(): void
    {
        throw new LogicException(
            'Keputusan akhir adalah migrasi forward-only agar data CSMS tidak terhapus.'
        );
    }
};
