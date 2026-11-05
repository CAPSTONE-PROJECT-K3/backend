<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('submission_documents')) {
            return;
        }

        Schema::create('submission_documents', function (Blueprint $table) {
            $table->increments('document_id');
            $table->unsignedInteger('submission_id');
            $table->unsignedInteger('uploaded_by');
            $table->string('document_type', 100);
            $table->string('original_name');
            $table->string('disk');
            $table->string('path')->unique();
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->timestamps();
            $table->foreign('submission_id')->references('submission_id')->on('submissions');
            $table->foreign('uploaded_by')->references('user_id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_documents');
    }
};
