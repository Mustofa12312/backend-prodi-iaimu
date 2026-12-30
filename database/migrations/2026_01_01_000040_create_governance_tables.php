<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evaluations', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->foreignId('program_id')->nullable()->constrained()->nullOnDelete();
            $t->string('title');
            $t->string('type', 20)->default('semester'); // semester | annual | program
            $t->unsignedSmallInteger('year');
            $t->string('semester', 10);
            $t->decimal('score', 5, 2)->nullable();
            $t->json('score_components')->nullable();
            $t->text('analysis')->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 20)->default('draft'); // draft | final
            $t->foreignId('evaluator_id')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('evaluation_findings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('evaluation_id')->constrained()->cascadeOnDelete();
            $t->text('description');
            $t->string('severity', 20)->default('medium');
            $t->timestamps();
        });

        Schema::create('accreditation_schemes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('field_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('name');
            $t->string('agency');
            $t->string('version', 30);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('accreditation_criteria', function (Blueprint $t) {
            $t->id();
            $t->foreignId('accreditation_scheme_id')->constrained()->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('accreditation_criteria')->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('accreditation_elements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('accreditation_criterion_id')->constrained('accreditation_criteria')->cascadeOnDelete();
            $t->string('code', 30);
            $t->string('name');
            $t->text('guidance')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('accreditation_documents', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->foreignId('accreditation_element_id')->constrained()->restrictOnDelete();
            $t->foreignId('document_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('pic_id')->nullable()->constrained('users');
            $t->string('status', 20)->default('missing')->index();
            $t->date('due_date')->nullable();
            $t->date('expires_at')->nullable();
            $t->text('reviewer_note')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['study_program_id', 'accreditation_element_id'], 'accreditation_doc_unique');
        });

        Schema::create('document_verifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('accreditation_document_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('status_before', 20);
            $t->string('status_after', 20);
            $t->text('note')->nullable();
            $t->timestamps();
        });

        Schema::create('audit_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('institution_id')->constrained()->restrictOnDelete();
            $t->string('name');
            $t->unsignedSmallInteger('year');
            $t->text('scope')->nullable();
            $t->json('standards')->nullable();
            $t->date('starts_at');
            $t->date('ends_at');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('audits', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->foreignId('audit_plan_id')->constrained()->restrictOnDelete();
            $t->string('title');
            $t->date('scheduled_at');
            $t->string('stage', 20)->default('planning');
            $t->json('instruments')->nullable();
            $t->text('summary')->nullable();
            $t->foreignId('lead_auditor_id')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('audit_auditors', function (Blueprint $t) {
            $t->foreignId('audit_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['audit_id', 'user_id']);
        });

        Schema::create('audit_findings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('audit_id')->constrained()->cascadeOnDelete();
            $t->string('standard')->nullable();
            $t->string('category', 20); // major | minor | observation
            $t->text('description');
            $t->text('recommendation')->nullable();
            $t->timestamps();
        });

        Schema::create('recommendations', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->nullableMorphs('source');
            $t->text('description');
            $t->string('priority', 20)->default('medium');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });

        // Tindak lanjut tunggal untuk semua sumber (evaluasi, audit, instruksi, rapat, akreditasi, keputusan).
        Schema::create('follow_ups', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->foreignId('recommendation_id')->nullable()->constrained()->nullOnDelete();
            $t->nullableMorphs('source');
            $t->string('source_type_label', 30)->default('evaluation');
            $t->string('title');
            $t->text('description')->nullable();
            $t->foreignId('pic_id')->nullable()->constrained('users');
            $t->date('due_date')->index();
            $t->string('priority', 20)->default('medium');
            $t->string('status', 20)->default('new')->index();
            $t->text('completion_note')->nullable();
            $t->foreignId('evidence_document_id')->nullable()->constrained('documents')->nullOnDelete();
            $t->timestamp('escalated_at')->nullable();
            $t->foreignId('escalated_to')->nullable()->constrained('users');
            $t->foreignId('verified_by')->nullable()->constrained('users');
            $t->timestamp('completed_at')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('reports', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->string('type', 30);
            $t->string('number', 60)->unique();
            $t->string('title');
            $t->unsignedSmallInteger('year');
            $t->string('semester', 10);
            $t->string('status', 20)->default('draft')->index();
            $t->json('snapshot')->nullable();
            $t->timestamp('generated_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('report_sections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->constrained()->cascadeOnDelete();
            $t->string('key', 40);
            $t->string('title');
            $t->text('content')->nullable();
            $t->unsignedSmallInteger('position');
            $t->timestamps();
            $t->unique(['report_id', 'key']);
        });

        Schema::create('report_archives', function (Blueprint $t) {
            $t->id();
            $t->foreignId('report_id')->constrained()->restrictOnDelete();
            $t->string('disk', 30);
            $t->string('path');
            $t->string('checksum', 64);
            $t->timestamps();
        });

        Schema::create('workflows', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('subject_type', 40)->index();
            $t->foreignId('faculty_id')->nullable()->constrained()->restrictOnDelete();
            $t->decimal('min_amount', 18, 2)->nullable();
            $t->decimal('max_amount', 18, 2)->nullable();
            $t->unsignedSmallInteger('priority')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('workflow_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workflow_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('name');
            $t->string('role_name', 60);
            $t->timestamps();
            $t->unique(['workflow_id', 'position']);
        });

        Schema::create('workflow_instances', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->foreignId('workflow_id')->constrained()->restrictOnDelete();
            $t->morphs('subject');
            $t->string('subject_label');
            $t->decimal('amount', 18, 2)->nullable();
            $t->string('status', 20)->default('pending')->index();
            $t->unsignedSmallInteger('current_position')->default(1);
            $t->foreignId('submitted_by')->constrained('users');
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        // Langkah dibekukan per pengajuan agar perubahan konfigurasi tidak mengubah proses berjalan.
        Schema::create('approvals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workflow_instance_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->string('name');
            $t->string('role_name', 60)->index();
            $t->string('status', 20)->default('waiting'); // waiting | pending | approved | rejected | revision | skipped
            $t->foreignId('acted_by')->nullable()->constrained('users');
            $t->foreignId('on_behalf_of')->nullable()->constrained('users');
            $t->text('note')->nullable();
            $t->timestamp('acted_at')->nullable();
            $t->timestamps();
        });

        Schema::create('workflow_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('workflow_instance_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('action', 20);
            $t->text('note')->nullable();
            $t->timestamps();
        });

        Schema::create('approval_delegations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $t->date('starts_at');
            $t->date('ends_at');
            $t->string('reason')->nullable();
            $t->timestamps();
        });

        Schema::create('instructions', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->string('number', 60)->unique();
            $t->string('title');
            $t->text('body');
            $t->string('priority', 20)->default('medium');
            $t->date('due_date')->index();
            $t->string('status', 20)->default('open'); // open | in_progress | reported | closed
            $t->foreignId('document_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('issued_by')->constrained('users');
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('dispositions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('instruction_id')->constrained()->cascadeOnDelete();
            $t->foreignId('from_user_id')->constrained('users');
            $t->text('note');
            $t->timestamps();
        });

        Schema::create('instruction_recipients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('instruction_id')->constrained()->cascadeOnDelete();
            $t->foreignId('disposition_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('status', 20)->default('sent'); // sent | accepted | reported | returned | verified
            $t->text('response')->nullable();
            $t->text('result')->nullable();
            $t->foreignId('evidence_document_id')->nullable()->constrained('documents')->nullOnDelete();
            $t->text('verification_note')->nullable();
            $t->timestamp('responded_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['instruction_id', 'user_id']);
        });

        Schema::create('executive_decisions', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->string('title');
            $t->text('issue');
            $t->text('decision');
            $t->string('priority', 20)->default('medium');
            $t->foreignId('responsible_id')->nullable()->constrained('users');
            $t->date('due_date')->nullable();
            $t->string('status', 20)->default('active'); // active | completed | cancelled
            $t->foreignId('instruction_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('decided_by')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(): void
    {
        foreach (['executive_decisions', 'instruction_recipients', 'dispositions', 'instructions', 'approval_delegations', 'workflow_actions', 'approvals', 'workflow_instances', 'workflow_steps', 'workflows', 'report_archives', 'report_sections', 'reports', 'follow_ups', 'recommendations', 'audit_findings', 'audit_auditors', 'audits', 'audit_plans', 'document_verifications', 'accreditation_documents', 'accreditation_elements', 'accreditation_criteria', 'accreditation_schemes', 'evaluation_findings', 'evaluations'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
