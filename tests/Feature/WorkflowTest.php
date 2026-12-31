<?php

namespace Tests\Feature;

use App\Exports\WorkbookExport;
use App\Models\Budget;
use App\Models\Field;
use App\Models\FollowUp;
use App\Models\PerformanceIndicator;
use App\Models\Program;
use App\Models\Report;
use App\Models\Workflow;
use App\Services\ReportBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Tests\IumsTestCase;

class WorkflowTest extends IumsTestCase
{
    /** AC 6, 7, 8, 10 — alur 5.1 */
    public function test_program_lifecycle_from_draft_to_completion(): void
    {
        $id = $this->draftProgram();
        $this->postJson("/api/v1/programs/$id/progress", ['progress' => 10, 'note' => 'x'])->assertUnprocessable();
        $this->postJson("/api/v1/programs/$id/submit")->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson("/api/v1/programs/$id/submit")->assertUnprocessable();
        $this->as($this->dekanB)->getJson('/api/v1/approvals')->assertJsonCount(0, 'data');
        $this->decide($this->dekanA, 'revision', 'Perjelas target');
        $this->as($this->kaprodiA)->getJson("/api/v1/programs/$id")->assertJsonPath('data.status', 'revision');
        $this->postJson("/api/v1/programs/$id/submit")->assertOk();
        $this->decide($this->dekanA, 'approved');
        $this->assertSame('not_started', Program::find($id)->status);
        $this->assertSame(10000000.0, Budget::firstWhere('program_id', $id)->approved_amount);

        $this->as($this->kaprodiA)->deleteJson("/api/v1/programs/$id")->assertUnprocessable();
        $this->putJson("/api/v1/programs/$id", $this->programData(['name' => 'Diganti']))->assertUnprocessable();
        $task = fn ($title, $weight) => $this->postJson("/api/v1/programs/$id/tasks", ['title' => $title, 'assignee_id' => $this->pic->id, 'due_date' => today()->addDays(5)->toDateString(), 'weight' => $weight])->assertCreated()->json('data.id');
        [$t1, $t2] = [$task('Rapat', 1), $task('Penyusunan', 3)];

        $this->as($this->pic)->getJson('/api/v1/my-tasks')->assertJsonCount(2, 'data');
        $this->assertTrue($this->pic->notifications()->where('data->category', 'task')->exists());
        $this->postJson("/api/v1/programs/$id/progress", ['task_id' => $t1, 'progress' => 100, 'note' => 'Selesai'])->assertOk()->assertJsonPath('data.progress', 25)->assertJsonPath('data.status', 'in_progress');
        $this->as($this->dekanA)->getJson('/api/v1/dashboard?year=2026')->assertJsonPath('data.stats.average_progress', 25);
        $this->postJson("/api/v1/programs/$id/progress", ['task_id' => $t2, 'progress' => 100, 'note' => 'x'])->assertForbidden();
        $this->as($this->pic)->postJson("/api/v1/programs/$id/progress", ['task_id' => $t2, 'progress' => 100, 'note' => 'Selesai'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->as($this->dekanA)->getJson('/api/v1/dashboard?year=2026')->assertJsonPath('data.stats.average_progress', 100);
        $this->getJson("/api/v1/programs/$id/history")->assertJsonCount(2, 'data.progress')->assertJsonCount(2, 'data.approvals');
    }

    public function test_workflow_routes_by_amount_and_submitter_rank(): void
    {
        $id = $this->draftProgram(['budget_amount' => 75000000]);
        $this->postJson("/api/v1/programs/$id/submit")->assertOk();
        $this->decide($this->dekanA, 'approved');
        $this->assertSame('pending', Program::find($id)->status);
        $this->decide($this->rektor, 'approved');
        $this->assertSame('not_started', Program::find($id)->status);

        // Program fakultas buatan dekan langsung ke Rektor.
        $own = $this->as($this->dekanA)->postJson('/api/v1/programs', $this->programData(['study_program_id' => null, 'faculty_id' => $this->facultyA->id]))->assertCreated()->json('data.id');
        $this->postJson("/api/v1/programs/$own/submit")->assertOk();
        $this->getJson('/api/v1/approvals')->assertJsonCount(0, 'data');
        $this->decide($this->rektor, 'rejected', 'Tidak prioritas');
        $this->assertSame('cancelled', Program::find($own)->status);
    }

    public function test_delegation_allows_acting_on_behalf(): void
    {
        $id = $this->draftProgram();
        $this->postJson("/api/v1/programs/$id/submit")->assertOk();
        $this->as($this->dekanA)->postJson('/api/v1/approval-delegations', ['to_user_id' => $this->pic->id, 'starts_at' => today()->toDateString(), 'ends_at' => today()->toDateString()])->assertUnprocessable();
        $this->postJson('/api/v1/approval-delegations', ['to_user_id' => $this->dekanB->id, 'starts_at' => today()->toDateString(), 'ends_at' => today()->toDateString()])->assertCreated();
        $this->decide($this->dekanB, 'approved');
        $this->assertDatabaseHas('approvals', ['acted_by' => $this->dekanB->id, 'on_behalf_of' => $this->dekanA->id]);
    }

    public function test_missing_workflow_gives_clear_error_and_rolls_back(): void
    {
        Workflow::where('subject_type', 'program')->update(['is_active' => false]);
        $id = $this->draftProgram();
        $this->postJson("/api/v1/programs/$id/submit")->assertUnprocessable()->assertJsonPath('code', 'business_rule');
        $this->assertSame('draft', Program::find($id)->status);
    }

    /** AC 12 */
    public function test_budget_realization_and_change_request(): void
    {
        $budget = Budget::firstWhere('program_id', $this->approvedProgram())->id;
        $spend = ['description' => 'Konsumsi', 'amount' => 6000000, 'spent_at' => today()->toDateString()];
        $this->as($this->pic)->postJson("/api/v1/budgets/$budget/realizations", $spend)->assertCreated();
        $this->postJson("/api/v1/budgets/$budget/realizations", $spend)->assertUnprocessable();
        $this->as($this->dekanA)->getJson('/api/v1/budgets')->assertJsonPath('summary.absorption', 60)->assertJsonPath('summary.remaining', 4000000);
        $this->as($this->kaprodiA)->postJson("/api/v1/budgets/$budget/request-change", ['amount' => 15000000, 'reason' => 'Tambahan peserta'])->assertOk();
        $this->decide($this->dekanA, 'approved');
        $this->assertSame(15000000.0, Budget::find($budget)->approved_amount);
    }

    /** AC 11 */
    public function test_indicator_direction_validation_and_target_change(): void
    {
        $field = Field::where('code', 'AKD')->value('id');
        $make = fn ($code, $direction) => $this->as($this->admin)->postJson('/api/v1/performance/indicators', ['code' => $code, 'name' => $code, 'type' => 'iku', 'unit' => 'bulan', 'direction' => $direction, 'field_id' => $field])->assertCreated()->json('data.id');
        foreach ([['UP', 'higher', 10, 8, 80], ['DOWN', 'lower', 6, 8, 75]] as [$code, $direction, $target, $actual, $achievement]) {
            $indicator = $make($code, $direction);
            $id = $this->as($this->kaprodiA)->postJson('/api/v1/performance/indicator-targets', ['performance_indicator_id' => $indicator, 'study_program_id' => $this->prodiA->id, 'year' => 2026, 'semester' => 'odd', 'target_value' => $target])->assertCreated()->json('data.id');
            $realization = $this->postJson("/api/v1/performance/indicator-targets/$id/realizations", ['value' => $actual, 'measured_at' => today()->toDateString()])->assertOk()->assertJsonPath('data.achievement', null)->json('data.realizations.0.id');
            $this->postJson("/api/v1/performance/indicator-targets/$id/realizations/$realization/validate", ['status' => 'validated'])->assertForbidden();
            $this->as($this->dekanA)->postJson("/api/v1/performance/indicator-targets/$id/realizations/$realization/validate", ['status' => 'validated'])->assertOk()->assertJsonPath('data.achievement', $achievement);
        }
        $this->as($this->kaprodiA)->postJson("/api/v1/performance/indicator-targets/$id/request-change", ['target_value' => 8, 'reason' => 'Penyesuaian'])->assertOk();
        $this->decide($this->dekanA, 'approved');
        $this->getJson("/api/v1/performance/indicator-targets/$id")->assertJsonPath('data.target_value', 8)->assertJsonPath('data.achievement', 100);
        $this->assertSame(100.0, PerformanceIndicator::achievement('higher', 5, 5));
    }

    /** AC 13 */
    public function test_agenda_detects_conflicts_and_hides_foreign_titles(): void
    {
        $event = ['title' => 'Rapat rahasia', 'study_program_id' => $this->prodiA->id, 'location' => 'Aula', 'starts_at' => today()->addDay()->setTime(9, 0)->toDateTimeString(), 'ends_at' => today()->addDay()->setTime(11, 0)->toDateTimeString(), 'participant_ids' => [$this->pic->id]];
        $id = $this->as($this->kaprodiA)->postJson('/api/v1/events', $event)->assertCreated()->json('data.id');
        $clash = [...$event, 'title' => 'Seminar', 'study_program_id' => $this->prodiB->id, 'location' => 'AULA', 'participant_ids' => []];
        $this->as($this->kaprodiB)->postJson('/api/v1/events', $clash)->assertConflict()->assertJsonPath('details.conflicts.0.title', 'Agenda unit lain');
        $this->postJson('/api/v1/events', [...$clash, 'ignore_conflicts' => true])->assertCreated();
        $this->as($this->pic)->postJson("/api/v1/events/$id/respond", ['response' => 'accepted'])->assertOk();
        $this->as($this->kaprodiA)->deleteJson("/api/v1/events/$id")->assertOk();
        $this->assertSoftDeleted('events', ['id' => $id]);
    }

    /** AC 14 */
    public function test_accreditation_document_upload_and_verification(): void
    {
        $this->as($this->admin);
        $scheme = $this->postJson('/api/v1/accreditation/schemes', ['name' => 'Instrumen', 'agency' => 'X', 'version' => '1', 'field_id' => Field::where('code', 'AKD')->value('id')])->assertCreated()->json('data.id');
        $criterion = $this->postJson("/api/v1/accreditation/schemes/$scheme/criteria", ['code' => 'C1', 'name' => 'Visi'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/accreditation/criteria/$criterion/elements", ['code' => 'C1.1', 'name' => 'Dokumen VMTS'])->assertCreated();
        $init = ['study_program_id' => $this->prodiA->id, 'accreditation_scheme_id' => $scheme];
        $this->as($this->kaprodiB)->postJson('/api/v1/accreditation/initialize', $init)->assertForbidden();
        $this->as($this->kaprodiA)->postJson('/api/v1/accreditation/initialize', $init)->assertCreated()->assertJsonPath('count', 1);
        $this->postJson('/api/v1/accreditation/initialize', $init)->assertJsonPath('count', 0);
        $id = $this->getJson('/api/v1/accreditation/documents')->assertJsonPath('summary.readiness', 0)->json('data.0.id');
        $this->putJson("/api/v1/accreditation/documents/$id", ['pic_id' => $this->pic->id])->assertOk();
        $upload = fn () => $this->post('/api/v1/accreditation/documents', ['accreditation_document_id' => $id, 'file' => UploadedFile::fake()->createWithContent('vmts.txt', 'isi')], ['Accept' => 'application/json']);
        $this->as($this->pic);
        $upload()->assertCreated()->assertJsonPath('data.status', 'awaiting');
        $this->postJson("/api/v1/accreditation/documents/$id/verify", ['status' => 'valid'])->assertForbidden();
        $this->as($this->dekanA)->postJson("/api/v1/accreditation/documents/$id/verify", ['status' => 'revision', 'note' => 'Belum ditandatangani'])->assertOk();
        $this->as($this->pic);
        $upload()->assertCreated()->assertJsonPath('data.document.current_version', 2);
        $this->as($this->wrAkademik)->postJson("/api/v1/accreditation/documents/$id/verify", ['status' => 'valid'])->assertOk()->assertJsonCount(4, 'data.verifications');
        $this->getJson('/api/v1/accreditation/documents')->assertJsonPath('summary.readiness', 100);
    }

    /** AC 15, 16 — alur 5.2 */
    public function test_evaluation_produces_follow_up_until_verified(): void
    {
        $evaluation = $this->as($this->dekanA)->postJson('/api/v1/performance/evaluations', ['title' => 'Evaluasi semester', 'type' => 'semester', 'year' => 2026, 'semester' => 'odd', 'study_program_id' => $this->prodiA->id, 'findings' => [['description' => 'Dokumen kurang', 'severity' => 'high']]])->assertCreated()->json('data.id');
        $id = $this->postJson("/api/v1/performance/evaluations/$evaluation/recommendations", ['description' => 'Lengkapi dokumen', 'priority' => 'high', 'pic_id' => $this->pic->id, 'due_date' => today()->addDays(3)->toDateString()])->assertCreated()->assertJsonPath('data.status', 'assigned')->json('data.id');
        $this->as($this->kaprodiB)->getJson("/api/v1/follow-ups/$id")->assertNotFound();
        $this->as($this->pic)->postJson("/api/v1/follow-ups/$id/start")->assertOk();
        $this->postJson("/api/v1/follow-ups/$id/submit", ['completion_note' => 'Sudah lengkap'])->assertOk()->assertJsonPath('data.status', 'awaiting_verification');
        $this->postJson("/api/v1/follow-ups/$id/verify", ['approved' => true])->assertForbidden();
        $this->as($this->dekanA)->postJson("/api/v1/follow-ups/$id/verify", ['approved' => false, 'note' => 'Lampirkan bukti'])->assertOk()->assertJsonPath('data.status', 'returned');
        $this->as($this->pic)->postJson("/api/v1/follow-ups/$id/submit", ['completion_note' => 'Bukti terlampir'])->assertOk();
        $this->as($this->dekanA)->postJson("/api/v1/follow-ups/$id/verify", ['approved' => true])->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_quality_audit_cycle_cannot_close_with_open_follow_up(): void
    {
        $auditor = $this->makeUser('auditor');
        $plan = $this->as($this->rektor)->postJson('/api/v1/audit-plans', ['name' => 'AMI', 'year' => 2026, 'starts_at' => today()->toDateString(), 'ends_at' => today()->addMonth()->toDateString()])->assertCreated()->json('data.id');
        $id = $this->postJson('/api/v1/quality-audits', ['audit_plan_id' => $plan, 'title' => 'AMI Prodi A', 'study_program_id' => $this->prodiA->id, 'scheduled_at' => today()->toDateString(), 'lead_auditor_id' => $auditor->id])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/quality-audits/$id/findings", ['category' => 'major', 'description' => 'x'])->assertForbidden();
        $finding = $this->as($auditor)->postJson("/api/v1/quality-audits/$id/findings", ['category' => 'major', 'description' => 'RPS belum lengkap'])->assertOk()->json('data.findings.0.id');
        $followUp = $this->postJson("/api/v1/quality-audits/$id/findings/$finding/follow-ups", ['description' => 'Lengkapi RPS', 'priority' => 'high', 'pic_id' => $this->pic->id, 'due_date' => today()->addDays(5)->toDateString()])->assertCreated()->json('data.id');
        foreach (['execution', 'findings', 'recommendation', 'follow_up'] as $stage) {
            $this->postJson("/api/v1/quality-audits/$id/advance")->assertOk()->assertJsonPath('data.stage', $stage);
        }
        $this->postJson("/api/v1/quality-audits/$id/advance")->assertUnprocessable();
        $this->as($this->pic)->postJson("/api/v1/follow-ups/$followUp/submit", ['completion_note' => 'Lengkap'])->assertOk();
        $this->as($auditor)->postJson("/api/v1/follow-ups/$followUp/verify", ['approved' => true])->assertOk();
        foreach (['verification', 'closed'] as $stage) {
            $this->postJson("/api/v1/quality-audits/$id/advance")->assertOk()->assertJsonPath('data.stage', $stage);
        }
    }

    /** AC 17, 18 — alur 5.3 */
    public function test_report_is_generated_submitted_approved_archived_and_exported(): void
    {
        $this->approvedProgram();
        $id = $this->as($this->kaprodiA)->postJson('/api/v1/reports', ['type' => 'study_program', 'study_program_id' => $this->prodiA->id, 'year' => 2026, 'semester' => 'odd'])->assertCreated()->assertJsonCount(7, 'data.sections')->assertJsonCount(1, 'data.snapshot.tables.programs.rows')->json('data.id');
        $this->as($this->dekanA)->getJson("/api/v1/reports/$id")->assertNotFound();
        $this->as($this->kaprodiA)->postJson("/api/v1/reports/$id/submit")->assertUnprocessable();
        $this->putJson("/api/v1/reports/$id", ['title' => 'Laporan Prodi A', 'sections' => ['executive_summary' => 'Berjalan baik.']])->assertOk();
        $this->postJson("/api/v1/reports/$id/submit")->assertOk()->assertJsonPath('data.status', 'pending');
        $this->putJson("/api/v1/reports/$id", ['title' => 'Ubah'])->assertUnprocessable();
        $this->as($this->dekanA)->getJson("/api/v1/reports/$id")->assertJsonPath('abilities.approve', true);
        $this->postJson("/api/v1/reports/$id/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $archive = Report::find($id)->archive;
        Storage::disk($archive->disk)->assertExists($archive->path);
        $pdf = $this->get("/api/v1/reports/$id/export?format=pdf")->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame($archive->checksum, hash('sha256', $pdf));
        $this->assertStringStartsWith('PK', $this->get("/api/v1/reports/$id/export?format=xlsx")->assertOk()->getContent());
        $this->as($this->kaprodiB)->getJson("/api/v1/reports/$id/export?format=pdf")->assertNotFound();
    }

    public function test_every_report_type_can_be_generated_and_exported(): void
    {
        $this->approvedProgram();
        $this->as($this->rektor);
        foreach (array_keys(ReportBuilder::TYPES) as $type) {
            $unit = match ($type) {
                'study_program' => ['study_program_id' => $this->prodiA->id], 'faculty' => ['faculty_id' => $this->facultyA->id], 'field' => ['field_id' => Field::value('id')], default => [],
            };
            // Rektor memonitor; laporan milik prodi/fakultas/bidang disusun unitnya.
            $author = match ($type) {
                'study_program' => $this->kaprodiA, 'faculty' => $this->dekanA, 'field' => $this->wrAkademik, default => $this->rektor
            };
            $unit = $type === 'field' ? ['field_id' => Field::where('code', 'AKD')->value('id')] : $unit;
            $id = $this->as($author)->postJson('/api/v1/reports', ['type' => $type, 'year' => 2026, 'semester' => 'annual', ...$unit])->assertCreated()->json('data.id');
            $this->get("/api/v1/reports/$id/export?format=pdf")->assertOk();
            $this->get("/api/v1/reports/$id/export?format=xlsx")->assertOk();
        }
    }

    /** AC 19, 20 — alur 5.4 */
    public function test_instruction_with_disposition_until_closed(): void
    {
        $payload = ['title' => 'Percepat akreditasi', 'body' => 'Segera', 'priority' => 'high', 'due_date' => today()->addWeek()->toDateString()];
        $this->as($this->dekanA)->postJson('/api/v1/instructions', [...$payload, 'recipient_ids' => [$this->kaprodiB->id]])->assertUnprocessable();
        $this->postJson('/api/v1/instructions', [...$payload, 'recipient_ids' => [$this->rektor->id]])->assertUnprocessable();
        $this->as($this->kaprodiA)->postJson('/api/v1/instructions', [...$payload, 'recipient_ids' => [$this->pic->id]])->assertForbidden();
        $id = $this->as($this->rektor)->postJson('/api/v1/instructions', [...$payload, 'recipient_ids' => [$this->dekanA->id]])->assertCreated()->json('data.id');
        $this->assertSame(1, $this->dekanA->notifications()->where('data->category', 'instruction')->count());
        $this->assertSame(0, $this->dekanB->notifications()->count());
        $this->as($this->dekanB)->getJson("/api/v1/instructions/$id")->assertNotFound();
        $this->as($this->dekanA)->postJson("/api/v1/instructions/$id/respond", ['response' => 'Siap'])->assertOk();
        $this->postJson("/api/v1/instructions/$id/forward", ['note' => 'Mohon ditindaklanjuti', 'recipient_ids' => [$this->kaprodiA->id]])->assertOk()->assertJsonCount(2, 'data.recipients');
        foreach ([$this->kaprodiA, $this->dekanA] as $user) {
            $this->as($user)->postJson("/api/v1/instructions/$id/complete", ['result' => 'Selesai'])->assertOk();
        }
        $recipients = $this->as($this->rektor)->getJson("/api/v1/instructions/$id")->assertJsonPath('data.status', 'reported')->json('data.recipients.*.id');
        foreach ($recipients as $recipient) {
            $response = $this->postJson("/api/v1/instructions/$id/verify", ['recipient_id' => $recipient, 'approved' => true])->assertOk();
        }
        $response->assertJsonPath('data.status', 'closed');
    }

    public function test_decision_creates_follow_up_and_comment_mentions_respect_scope(): void
    {
        $this->as($this->rektor)->postJson('/api/v1/decisions', ['title' => 'Relokasi', 'issue' => 'Serapan rendah', 'decision' => 'Alihkan anggaran', 'priority' => 'high', 'responsible_id' => $this->dekanA->id, 'due_date' => today()->addWeek()->toDateString(), 'faculty_id' => $this->facultyA->id, 'create_follow_up' => true])->assertCreated();
        $this->assertDatabaseHas('follow_ups', ['source_type' => 'executive_decision', 'pic_id' => $this->dekanA->id]);
        $id = $this->draftProgram();
        $this->postJson('/api/v1/comments', ['type' => 'program', 'id' => $id, 'body' => 'Mohon dicek', 'mentions' => [$this->pic->id, $this->kaprodiB->id]])->assertCreated()->assertJsonPath('data.mentions', [$this->pic->id]);
        $this->assertSame(0, $this->kaprodiB->notifications()->count());
    }

    public function test_excel_import_is_atomic_and_scoped(): void
    {
        $file = function (array $rows) {
            $head = ['kode_prodi', 'nama', 'deskripsi', 'kategori', 'tahun', 'semester', 'tanggal_mulai', 'tanggal_selesai', 'anggaran', 'target'];

            return UploadedFile::fake()->createWithContent('p.xlsx', Excel::raw(new WorkbookExport(['S' => [$head, ...$rows]]), ExcelFormat::XLSX));
        };
        $row = fn ($prodi, $name) => [$prodi, $name, null, 'Kemahasiswaan', 2026, 'Ganjil', '2026-09-01', '2026-12-01', 5000000, 'Terlaksana'];
        $send = fn ($rows) => $this->post('/api/v1/programs/import', ['file' => $file($rows)], ['Accept' => 'application/json']);
        $this->as($this->kaprodiA);
        $send([$row('PA', 'Satu'), $row('SALAH', 'Dua')])->assertUnprocessable();
        $send([$row('PA', 'Satu'), $row('PB', 'Dua')])->assertForbidden();
        $this->assertSame(0, Program::count());
        $send([$row('PA', 'Satu'), $row('PA', 'Dua')])->assertCreated()->assertJsonPath('count', 2);
        $this->get('/api/v1/programs/export')->assertOk();
        $this->get('/api/v1/programs/import-template')->assertOk();
    }

    public function test_duplicate_and_daily_automation(): void
    {
        $id = $this->approvedProgram();
        $this->as($this->kaprodiA)->postJson("/api/v1/programs/$id/duplicate", ['year' => 2027, 'semester' => 'odd', 'start_date' => '2027-08-01', 'end_date' => '2027-10-01'])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.progress', 0);
        $follow = FollowUp::create(['study_program_id' => $this->prodiA->id, 'title' => 'T', 'pic_id' => $this->pic->id, 'due_date' => today()->addDays(2), 'status' => 'assigned', 'created_by' => $this->dekanA->id]);
        $this->travel(40)->days();
        $this->artisan('iums:daily')->assertSuccessful();
        $this->artisan('iums:event-reminders')->assertSuccessful();
        $this->assertSame('late', Program::find($id)->status);
        $this->assertSame('late', $follow->fresh()->status);
        $this->assertTrue($this->pic->notifications()->where('data->title', 'Tindak lanjut terlambat')->exists());
    }

    public function test_letterhead_configuration_exports_and_accreditation_updates(): void
    {
        Storage::fake('local');
        $this->as($this->kaprodiA)->putJson('/api/v1/letterhead', [
            'logo_position' => 'left', 'border_style' => 'double', 'accent_color' => '#12305c',
            'uppercase_title' => true, 'show_unit_subhead' => true, 'role_subtitles' => ['kaprodi' => 'PRODI'],
        ])->assertForbidden();

        $this->as($this->admin)->putJson('/api/v1/letterhead', [
            'parent_organization' => 'YAYASAN MIFTAHUL ULUM PAMEKASAN',
            'institution_title' => 'Institut Agama Islam Miftahul Ulum Pamekasan',
            'address_line' => 'Jl. Raya Pamekasan',
            'contact_line' => 'Telp. 0324-123456',
            'footer_note' => 'Dokumen Resmi IAIMU',
            'logo_position' => 'left',
            'border_style' => 'double',
            'accent_color' => '#12305c',
            'uppercase_title' => true,
            'show_unit_subhead' => true,
            'role_subtitles' => ['rektor' => 'REKTORAT', 'dekan' => 'DEKANAT', 'kaprodi' => 'PROGRAM STUDI'],
        ])->assertOk()->assertJsonPath('data.resolved_title', 'INSTITUT AGAMA ISLAM MIFTAHUL ULUM PAMEKASAN');

        $logo = UploadedFile::fake()->image('logo.png', 100, 100);
        $this->post('/api/v1/letterhead/logo', ['logo' => $logo], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.logo_data_uri', fn ($v) => is_string($v) && str_starts_with($v, 'data:image/png;base64,'));
        $this->deleteJson('/api/v1/letterhead/logo')->assertOk()->assertJsonPath('data.logo_data_uri', null);

        $this->as($this->dekanA)->getJson('/api/v1/letterhead')->assertOk()->assertJsonPath('data.resolved_subhead', 'DEKANAT — FAKULTAS A');

        $schemeId = $this->as($this->admin)->postJson('/api/v1/accreditation/schemes', [
            'name' => 'BAN-PT', 'agency' => 'BAN-PT', 'version' => '2026', 'field_id' => Field::value('id'),
        ])->assertCreated()->json('data.id');
        $criterionId = $this->postJson("/api/v1/accreditation/schemes/$schemeId/criteria", ['code' => 'C1', 'name' => 'Lama'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/accreditation/criteria/$criterionId", ['code' => 'C1', 'name' => 'Visi Misi Baru'])->assertOk()->assertJsonPath('data.name', 'Visi Misi Baru');
        $elementId = $this->postJson("/api/v1/accreditation/criteria/$criterionId/elements", ['code' => 'C1.1', 'name' => 'Elemen Lama'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/accreditation/elements/$elementId", ['code' => 'C1.1', 'name' => 'Elemen Baru', 'guidance' => 'Panduan'])->assertOk()->assertJsonPath('data.name', 'Elemen Baru');

        $auditor = $this->makeUser('auditor');
        $planId = $this->as($this->rektor)->postJson('/api/v1/audit-plans', [
            'name' => 'AMI 2026', 'year' => 2026, 'starts_at' => today()->toDateString(), 'ends_at' => today()->addMonth()->toDateString(),
        ])->assertCreated()->json('data.id');
        $auditId = $this->postJson('/api/v1/quality-audits', [
            'audit_plan_id' => $planId, 'title' => 'AMI Prodi A', 'study_program_id' => $this->prodiA->id,
            'scheduled_at' => today()->addDay()->toDateString(), 'lead_auditor_id' => $auditor->id,
        ])->assertCreated()->json('data.id');
        $this->get("/api/v1/quality-audits/$auditId/export")->assertOk()->assertHeader('content-type', 'application/pdf');

        $instructionId = $this->as($this->rektor)->postJson('/api/v1/instructions', [
            'title' => 'Surat Tugas', 'body' => 'Mohon laksanakan', 'priority' => 'medium',
            'due_date' => today()->addWeek()->toDateString(), 'recipient_ids' => [$this->dekanA->id],
        ])->assertCreated()->json('data.id');
        $this->get("/api/v1/instructions/$instructionId/export")->assertOk()->assertHeader('content-type', 'application/pdf');
    }
}
