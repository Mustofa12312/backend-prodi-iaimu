<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institutions', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->string('short_name', 50)->nullable();
            $t->string('address')->nullable();
            $t->string('email')->nullable();
            $t->string('phone', 40)->nullable();
            $t->string('website')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('faculties', function (Blueprint $t) {
            $t->id();
            $t->foreignId('institution_id')->constrained()->restrictOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->text('description')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['institution_id', 'code']);
        });

        Schema::create('study_programs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('faculty_id')->constrained()->restrictOnDelete();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->string('degree', 10)->default('S1');
            $t->string('accreditation_grade', 40)->nullable();
            $t->date('accreditation_expires_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('organizational_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('institution_id')->constrained()->restrictOnDelete();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->text('description')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('organizational_positions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('level', 30)->default('institution');
            $t->timestamps();
            $t->softDeletes();
        });

        // Bidang tanggung jawab Wakil Rektor (akademik, keuangan, kemahasiswaan, dst).
        Schema::create('fields', function (Blueprint $t) {
            $t->id();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->text('description')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('academic_periods', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->string('semester', 10);
            $t->string('name');
            $t->date('starts_at');
            $t->date('ends_at');
            $t->date('report_opens_at')->nullable();
            $t->date('report_due_at')->nullable();
            $t->boolean('is_active')->default(false);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['year', 'semester']);
        });

        Schema::table('users', function (Blueprint $t) {
            $t->foreignId('institution_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('employee_number', 40)->nullable()->unique();
            $t->string('phone', 30)->nullable();
            $t->boolean('is_active')->default(true)->index();
            $t->timestamp('last_login_at')->nullable();
            $t->softDeletes();
        });

        /*
         * Satu penugasan = irisan (AND) dari kolom unit yang terisi; beberapa penugasan = gabungan (OR).
         * Semua kolom unit kosong berarti cakupan institusi.
         */
        Schema::create('user_unit_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('organizational_position_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('faculty_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('study_program_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('organizational_unit_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('field_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('starts_at')->nullable();
            $t->date('ends_at')->nullable();
            $t->timestamps();
        });

        Schema::create('system_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->json('value')->nullable();
            $t->string('description')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['system_settings', 'user_unit_assignments'] as $x) {
            Schema::dropIfExists($x);
        }
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('institution_id');
            $t->dropColumn(['employee_number', 'phone', 'is_active', 'last_login_at', 'deleted_at']);
        });
        foreach (['academic_periods', 'fields', 'organizational_positions', 'organizational_units', 'study_programs', 'faculties', 'institutions'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
