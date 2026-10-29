<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('submissions')) {
            Schema::create('submissions', function (Blueprint $table) {
                $table->increments('submission_id');
                $table->string('submission_no')->unique();
                $table->unsignedInteger('contractor_id');
                $table->unsignedInteger('job_type_id');
                $table->string('project_name')->nullable();
                $table->string('project_location')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->string('current_stage')->nullable();
                $table->enum('status', ['DRAFT', 'SUBMITTED', 'DOCUMENT_REVIEW', 'REVISION', 'EVALUATION', 'FINAL_REVIEW', 'APPROVED', 'REJECTED'])->default('DRAFT');
                $table->timestamps();
                $table->foreign('contractor_id')->references('contractor_id')->on('contractors');
                $table->foreign('job_type_id')->references('job_type_id')->on('job_types');
            });
        }

        if (! Schema::hasTable('submission_status_history')) {
            Schema::create('submission_status_history', function (Blueprint $table) {
                $table->increments('history_id');
                $table->unsignedInteger('submission_id');
                $table->unsignedInteger('changed_by');
                $table->string('stage')->nullable();
                $table->string('status');
                $table->text('note')->nullable();
                $table->timestamp('changed_at');
                $table->foreign('submission_id')->references('submission_id')->on('submissions');
                $table->foreign('changed_by')->references('user_id')->on('users');
            });
        }

        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->increments('notification_id');
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('submission_id')->nullable();
                $table->string('category')->nullable();
                $table->enum('channel', ['IN_APP', 'EMAIL']);
                $table->string('title');
                $table->text('message');
                $table->boolean('is_read')->default(false);
                $table->enum('delivery_status', ['PENDING', 'SENT', 'FAILED'])->default('PENDING');
                $table->timestamp('sent_at')->nullable();
                $table->text('failure_reason')->nullable();
                $table->timestamp('created_at');
                $table->foreign('user_id')->references('user_id')->on('users');
                $table->foreign('submission_id')->references('submission_id')->on('submissions');
            });
        }

        if (! Schema::hasTable('audit_logs')) {
            Schema::create('audit_logs', function (Blueprint $table) {
                $table->increments('log_id');
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('submission_id')->nullable();
                $table->string('action');
                $table->string('entity_type')->nullable();
                $table->integer('entity_id')->nullable();
                $table->text('description')->nullable();
                $table->timestamp('created_at');
                $table->foreign('user_id')->references('user_id')->on('users');
                $table->foreign('submission_id')->references('submission_id')->on('submissions');
            });
        }
    }

    public function down(): void
    {
        throw new LogicException('Baseline Capstone tidak dapat di-rollback karena dapat menghapus tabel yang sudah ada.');
    }
};
