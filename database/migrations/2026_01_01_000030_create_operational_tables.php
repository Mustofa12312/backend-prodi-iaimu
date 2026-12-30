<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategic_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('institution_id')->constrained()->restrictOnDelete();
            $t->string('name');
            $t->text('vision');
            $t->json('missions');
            $t->unsignedSmallInteger('year_start');
            $t->unsignedSmallInteger('year_end');
            $t->boolean('is_active')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });

        // goal = tujuan strategis, objective = sasaran strategis (anak dari tujuan)
        Schema::create('strategic_goals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('strategic_plan_id')->constrained()->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('strategic_goals')->cascadeOnDelete();
            $t->string('type', 20)->default('goal');
            $t->string('code', 30);
            $t->text('description');
            $t->text('evaluation_note')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('program_categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('parent_id')->nullable()->constrained('program_categories')->restrictOnDelete();
            $t->foreignId('field_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('programs', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->string('code', 40)->unique();
            $t->string('name');
            $t->text('description')->nullable();
            $t->foreignId('program_category_id')->nullable()->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('year');
            $t->string('semester', 10);
            $t->foreignId('responsible_id')->nullable()->constrained('users');
            $t->text('success_indicator')->nullable();
            $t->date('start_date');
            $t->date('end_date')->index();
            $t->date('completed_at')->nullable();
            $t->string('status', 20)->default('draft')->index();
            $t->decimal('progress', 5, 2)->default(0);
            $t->boolean('is_strategic')->default(false);
            $t->boolean('is_template')->default(false);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
            $t->index(['year', 'semester', 'status']);
        });

        Schema::create('program_pics', function (Blueprint $t) {
            $t->foreignId('program_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['program_id', 'user_id']);
        });

        Schema::create('program_strategic_goal', function (Blueprint $t) {
            $t->foreignId('program_id')->constrained()->cascadeOnDelete();
            $t->foreignId('strategic_goal_id')->constrained()->cascadeOnDelete();
            $t->primary(['program_id', 'strategic_goal_id']);
        });

        Schema::create('program_targets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('program_id')->constrained()->cascadeOnDelete();
            $t->string('description');
            $t->decimal('target_value', 16, 2)->nullable();
            $t->decimal('realized_value', 16, 2)->nullable();
            $t->string('unit', 40)->nullable();
            $t->timestamps();
        });

        Schema::create('program_tasks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('program_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->foreignId('assignee_id')->constrained('users');
            $t->date('due_date')->index();
            $t->unsignedSmallInteger('weight')->default(1);
            $t->decimal('progress', 5, 2)->default(0);
            $t->string('status', 20)->default('todo');
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('program_progress_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('program_id')->constrained()->cascadeOnDelete();
            $t->foreignId('program_task_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->decimal('progress_before', 5, 2);
            $t->decimal('progress_after', 5, 2);
            $t->text('note')->nullable();
            $t->text('obstacle')->nullable();
            $t->timestamps();
        });

        Schema::create('budgets', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->foreignId('program_id')->unique()->constrained()->cascadeOnDelete();
            $t->decimal('proposed_amount', 18, 2)->default(0);
            $t->decimal('approved_amount', 18, 2)->nullable();
            $t->decimal('requested_amount', 18, 2)->nullable(); // usulan perubahan yang sedang diajukan
            $t->string('request_reason')->nullable();
            $t->string('status', 20)->default('draft');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('budget_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $t->string('description');
            $t->decimal('amount', 18, 2);
            $t->timestamps();
        });

        Schema::create('budget_realizations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('budget_id')->constrained()->cascadeOnDelete();
            $t->foreignId('budget_allocation_id')->nullable()->constrained()->nullOnDelete();
            $t->string('description');
            $t->decimal('amount', 18, 2);
            $t->date('spent_at');
            $t->foreignId('document_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('recorded_by')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('performance_indicators', function (Blueprint $t) {
            $t->id();
            $t->foreignId('institution_id')->constrained()->restrictOnDelete();
            $t->foreignId('field_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('strategic_goal_id')->nullable()->constrained()->nullOnDelete();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->text('definition')->nullable();
            $t->string('type', 20); // iku | ikt | strategic | operational | quality
            $t->string('unit', 40)->default('%');
            $t->string('direction', 10)->default('higher'); // higher | lower
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('indicator_targets', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->foreignId('performance_indicator_id')->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('year');
            $t->string('semester', 10);
            $t->decimal('target_value', 16, 2);
            $t->decimal('requested_value', 16, 2)->nullable();
            $t->string('request_reason')->nullable();
            $t->string('status', 20)->default('approved');
            $t->foreignId('responsible_id')->nullable()->constrained('users');
            $t->timestamps();
            $t->softDeletes();
            $t->index(['year', 'semester']);
        });

        Schema::create('indicator_realizations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('indicator_target_id')->constrained()->cascadeOnDelete();
            $t->decimal('value', 16, 2);
            $t->date('measured_at');
            $t->text('note')->nullable();
            $t->foreignId('document_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 20)->default('pending'); // pending | validated | rejected
            $t->foreignId('recorded_by')->constrained('users');
            $t->foreignId('validated_by')->nullable()->constrained('users');
            $t->timestamp('validated_at')->nullable();
            $t->string('validation_note')->nullable();
            $t->timestamps();
        });

        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->unitScope();
            $t->foreignId('program_id')->nullable()->constrained()->nullOnDelete();
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('organizer')->nullable();
            $t->string('location')->nullable();
            $t->dateTime('starts_at')->index();
            $t->dateTime('ends_at')->index();
            $t->string('status', 20)->default('scheduled'); // scheduled | ongoing | completed | cancelled
            $t->string('approval_status', 20)->default('draft');
            $t->unsignedSmallInteger('reminder_minutes')->default(1440);
            $t->timestamp('reminded_at')->nullable();
            $t->foreignId('responsible_id')->nullable()->constrained('users');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('event_participants', function (Blueprint $t) {
            $t->foreignId('event_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('response', 20)->default('invited');
            $t->primary(['event_id', 'user_id']);
        });
    }

    public function down(): void
    {
        foreach (['event_participants', 'events', 'indicator_realizations', 'indicator_targets', 'performance_indicators', 'budget_realizations', 'budget_allocations', 'budgets', 'program_progress_logs', 'program_tasks', 'program_targets', 'program_strategic_goal', 'program_pics', 'programs', 'program_categories', 'strategic_goals', 'strategic_plans'] as $x) {
            Schema::dropIfExists($x);
        }
    }
};
