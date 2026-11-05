<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addIndex(
            'audit_logs',
            ['created_at', 'log_id'],
            'audit_logs_created_at_log_id_index'
        );

        $this->addIndex(
            'audit_logs',
            ['user_id', 'created_at'],
            'audit_logs_user_id_created_at_index'
        );

        $this->addIndex(
            'audit_logs',
            ['submission_id', 'created_at'],
            'audit_logs_submission_id_created_at_index'
        );

        $this->addIndex(
            'audit_logs',
            ['action', 'created_at'],
            'audit_logs_action_created_at_index'
        );

        $this->addIndex(
            'audit_logs',
            ['entity_type', 'created_at'],
            'audit_logs_entity_type_created_at_index'
        );

        $this->addIndex(
            'evaluations',
            [
                'type',
                'status',
                'evaluated_at',
                'submission_id',
            ],
            'evaluations_type_status_evaluated_at_submission_id_index'
        );

        $this->addIndex(
            'submissions',
            ['contractor_id', 'submission_id'],
            'submissions_contractor_id_submission_id_index'
        );
    }

    public function down(): void
    {
        $this->dropIndex(
            'submissions',
            'submissions_contractor_id_submission_id_index'
        );

        $this->dropIndex(
            'evaluations',
            'evaluations_type_status_evaluated_at_submission_id_index'
        );

        $this->dropIndex(
            'audit_logs',
            'audit_logs_entity_type_created_at_index'
        );

        $this->dropIndex(
            'audit_logs',
            'audit_logs_action_created_at_index'
        );

        $this->dropIndex(
            'audit_logs',
            'audit_logs_submission_id_created_at_index'
        );

        $this->dropIndex(
            'audit_logs',
            'audit_logs_user_id_created_at_index'
        );

        $this->dropIndex(
            'audit_logs',
            'audit_logs_created_at_log_id_index'
        );
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function addIndex(
        string $tableName,
        array $columns,
        string $indexName
    ): void {
        if (Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        Schema::table(
            $tableName,
            function (Blueprint $table) use (
                $columns,
                $indexName
            ): void {
                $table->index($columns, $indexName);
            }
        );
    }

    private function dropIndex(
        string $tableName,
        string $indexName
    ): void {
        if (! Schema::hasIndex($tableName, $indexName)) {
            return;
        }

        Schema::table(
            $tableName,
            function (Blueprint $table) use (
                $indexName
            ): void {
                $table->dropIndex($indexName);
            }
        );
    }
};
