<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('documents', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->nullableMorphs('documentable');
            $t->foreignId('document_category_id')->nullable()->constrained()->nullOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('folder')->nullable()->index();
            $t->json('tags')->nullable();
            $t->string('visibility', 20)->default('unit'); // institution | unit | confidential
            $t->string('status', 20)->default('draft');
            $t->date('expires_at')->nullable()->index();
            $t->unsignedInteger('current_version')->default(1);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('document_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->string('disk', 30);
            $t->string('path');
            $t->string('original_name');
            $t->string('mime', 120);
            $t->unsignedBigInteger('size');
            $t->string('checksum', 64);
            $t->string('note')->nullable();
            $t->foreignId('uploaded_by')->constrained('users');
            $t->timestamps();
            $t->unique(['document_id', 'version']);
        });

        Schema::create('comments', function (Blueprint $t) {
            $t->id();
            $t->morphs('commentable');
            $t->foreignId('user_id')->constrained();
            $t->text('body');
            $t->json('mentions')->nullable();
            $t->foreignId('document_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->morphs('notifiable');
            $t->json('data');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });

        Schema::create('notification_preferences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('category', 40);
            $t->boolean('in_app')->default(true);
            $t->boolean('email')->default(false);
            $t->timestamps();
            $t->unique(['user_id', 'category']);
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('user_name')->nullable();
            $t->string('action', 40)->index();
            $t->nullableMorphs('auditable');
            $t->string('label')->nullable();
            // Tanpa foreign key: log tidak boleh ikut berubah ketika struktur organisasi berubah.
            $t->unsignedBigInteger('faculty_id')->nullable()->index();
            $t->unsignedBigInteger('study_program_id')->nullable()->index();
            $t->unsignedBigInteger('organizational_unit_id')->nullable()->index();
            $t->unsignedBigInteger('field_id')->nullable();
            $t->json('old_values')->nullable();
            $t->json('new_values')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->string('user_agent', 500)->nullable();
            $t->timestamp('created_at')->index();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_audit_log_mutation() RETURNS trigger AS $$
                BEGIN
                    -- Satu-satunya perubahan yang diizinkan: ON DELETE SET NULL pada user_id.
                    IF TG_OP = 'UPDATE' AND NEW.user_id IS NULL
                       AND (to_jsonb(NEW) - 'user_id') = (to_jsonb(OLD) - 'user_id') THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'audit_logs bersifat append-only';
                END;
                $$ LANGUAGE plpgsql;
                CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs
                    FOR EACH ROW EXECUTE FUNCTION prevent_audit_log_mutation();
            SQL);
        }
    }

    public function down(): void
    {
        foreach (['audit_logs', 'notification_preferences', 'notifications', 'comments', 'document_versions', 'documents', 'document_categories'] as $x) {
            Schema::dropIfExists($x);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_audit_log_mutation()');
        }
    }
};
