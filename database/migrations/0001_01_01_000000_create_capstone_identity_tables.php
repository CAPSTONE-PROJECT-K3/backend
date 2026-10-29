<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table) {
                $table->increments('id_role');
                $table->string('name')->unique();
            });
        }

        foreach (['admin', 'auditor', 'contractor'] as $name) {
            DB::table('roles')->insertOrIgnore(['name' => $name]);
        }

        if (! Schema::hasTable('contractor_categories')) {
            Schema::create('contractor_categories', function (Blueprint $table) {
                $table->increments('category_id');
                $table->string('name')->unique();
            });
        }

        if (! Schema::hasTable('contractors')) {
            Schema::create('contractors', function (Blueprint $table) {
                $table->increments('contractor_id');
                $table->unsignedInteger('category_id')->nullable();
                $table->string('company_name');
                $table->string('npwp')->nullable()->unique();
                $table->string('pic_name')->nullable();
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
                $table->text('address')->nullable();
                $table->string('region')->nullable();
                $table->timestamps();
                $table->foreign('category_id')->references('category_id')->on('contractor_categories');
            });
        }
    }

    public function down(): void
    {
        throw new LogicException('Baseline Capstone tidak dapat di-rollback karena dapat menghapus tabel yang sudah ada.');
    }
};
