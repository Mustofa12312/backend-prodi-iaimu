<?php

namespace Tests\Feature;

use App\Models\AccreditationScheme;
use App\Models\AuditLog;
use App\Models\Field;
use App\Models\Program;
use App\Models\ProgramCategory;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\IumsTestCase;

class AccessControlTest extends IumsTestCase
{
    public function test_guest_is_rejected_and_login_logout_work_with_audit(): void
    {
        $this->getJson('/api/v1/programs')->assertUnauthorized();
        $headers = ['Referer' => 'http://localhost:5174'];
        $this->withHeaders($headers)->postJson('/api/v1/auth/login', ['email' => 'admin@test.test', 'password' => 'salah'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => 'ADMIN@test.test', 'password' => 'rahasia-uji-123'])->assertOk()->assertJsonPath('data.primary_role', 'super_admin');
        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertEqualsCanonicalizing(['login_failed', 'login', 'logout'], AuditLog::whereIn('action', ['login', 'logout', 'login_failed'])->pluck('action')->all());
    }

    public function test_login_is_rate_limited(): void
    {
        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/forgot-password', ['email' => 'x@test.test'])->assertOk();
        }
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'x@test.test'])->assertTooManyRequests();
    }

    public function test_inactive_user_loses_access(): void
    {
        $this->kaprodiA->update(['is_active' => false]);
        $this->as($this->kaprodiA)->getJson('/api/v1/programs')->assertUnauthorized();
    }

    /** AC 1, 2, 23 */
    public function test_admin_creates_faculty_program_and_user_without_code_changes(): void
    {
        $this->as($this->admin);
        $faculty = $this->postJson('/api/v1/faculties', ['code' => 'NEW', 'name' => 'Fakultas Baru'])->assertCreated()->json('data.id');
        $prodi = $this->postJson('/api/v1/study-programs', ['faculty_id' => $faculty, 'code' => 'NP', 'name' => 'Prodi Baru', 'degree' => 'S1'])->assertCreated()->json('data.id');
        $payload = ['name' => 'Kaprodi Baru', 'email' => 'baru@test.test', 'password' => 'rahasia-uji-123', 'roles' => ['kaprodi'], 'assignments' => []];
        $this->postJson('/api/v1/users', $payload)->assertUnprocessable();
        $this->postJson('/api/v1/users', [...$payload, 'assignments' => [['faculty_id' => $faculty, 'study_program_id' => $prodi]]])->assertCreated()->assertJsonMissingPath('data.password');
        $user = User::where('email', 'baru@test.test')->firstOrFail();
        $this->as($user)->postJson('/api/v1/programs', $this->programData(['study_program_id' => $prodi, 'responsible_id' => $user->id]))->assertCreated()->assertJsonPath('data.faculty_id', $faculty);
        $this->deleteJson("/api/v1/faculties/$faculty")->assertForbidden();
        $this->as($this->admin)->deleteJson("/api/v1/faculties/$faculty")->assertUnprocessable();
    }

    public function test_non_admin_cannot_manage_users_roles_or_settings(): void
    {
        foreach ([$this->rektor, $this->dekanA, $this->kaprodiA, $this->pic] as $user) {
            $this->as($user)->getJson('/api/v1/users')->assertForbidden();
            $this->postJson('/api/v1/faculties', ['code' => 'X', 'name' => 'X'])->assertForbidden();
            $this->putJson('/api/v1/roles/'.Role::findByName('rektor', 'web')->id, ['permissions' => []])->assertForbidden();
            $this->getJson('/api/v1/settings')->assertForbidden();
        }
    }

    public function test_last_admin_and_admin_role_are_protected(): void
    {
        $this->as($this->admin)->putJson("/api/v1/users/{$this->admin->id}", ['name' => 'A', 'email' => 'admin@test.test', 'roles' => ['rektor']])->assertUnprocessable();
        $this->putJson('/api/v1/roles/'.Role::findByName('super_admin', 'web')->id, ['permissions' => []])->assertUnprocessable();
    }

    /** AC 3, 4, 5, 9, 22 */
    public function test_each_role_only_sees_its_scope(): void
    {
        $a = $this->draftProgram();
        $finance = $this->draftProgram(['name' => 'Perbaikan ruang', 'program_category_id' => ProgramCategory::where('name', 'Sarana & Prasarana')->value('id')]);
        $b = $this->as($this->kaprodiB)->postJson('/api/v1/programs', $this->programData(['study_program_id' => $this->prodiB->id, 'pic_ids' => [], 'responsible_id' => $this->kaprodiB->id]))->assertCreated()->json('data.id');
        $expected = [[$this->rektor, [$a, $finance, $b]], [$this->admin, [$a, $finance, $b]], [$this->wrAkademik, [$a, $b]], [$this->wrKeuangan, [$finance]],
            [$this->dekanA, [$a, $finance]], [$this->dekanB, [$b]], [$this->kaprodiA, [$a, $finance]], [$this->kaprodiB, [$b]], [$this->pic, [$a, $finance]]];
        foreach ($expected as [$user, $ids]) {
            $seen = $this->as($user)->getJson('/api/v1/programs')->assertOk()->json('data.*.id');
            $this->assertEqualsCanonicalizing($ids, $seen);
            $this->getJson('/api/v1/dashboard?year=2026&semester=odd')->assertOk()->assertJsonPath('data.stats.programs', count($ids));
        }
    }

    /** AC 22: IDOR */
    public function test_cross_unit_access_is_blocked_on_every_verb(): void
    {
        $id = $this->draftProgram();
        $this->as($this->kaprodiB);
        $this->getJson("/api/v1/programs/$id")->assertNotFound();
        $this->putJson("/api/v1/programs/$id", $this->programData())->assertNotFound();
        $this->deleteJson("/api/v1/programs/$id")->assertNotFound();
        $this->getJson("/api/v1/programs/$id/history")->assertNotFound();
        $this->postJson("/api/v1/programs/$id/duplicate", [])->assertNotFound();
        $this->getJson("/api/v1/comments?type=program&id=$id")->assertNotFound();
        $this->postJson('/api/v1/comments', ['type' => 'program', 'id' => $id, 'body' => 'x'])->assertNotFound();
        $this->postJson('/api/v1/programs', $this->programData())->assertForbidden();
        $this->getJson("/api/v1/performance/scorecards/{$this->prodiA->id}?year=2026")->assertNotFound();
        $this->getJson('/api/v1/budgets/'.Program::find($id)->budget->id)->assertNotFound();
        $this->postJson('/api/v1/reports', ['type' => 'study_program', 'study_program_id' => $this->prodiA->id, 'year' => 2026, 'semester' => 'odd'])->assertForbidden();
        $own = $this->postJson('/api/v1/programs', $this->programData(['study_program_id' => $this->prodiB->id]))->assertCreated()->json('data.id');
        $this->putJson("/api/v1/programs/$own", $this->programData(['study_program_id' => $this->prodiA->id]))->assertForbidden();
        $this->assertSame([], $this->getJson('/api/v1/search?q=kurikulum')->json('data.1') ?? []);
    }

    public function test_dean_monitors_but_cannot_edit_study_program_data(): void
    {
        $id = $this->draftProgram();
        $this->as($this->dekanA)->getJson("/api/v1/programs/$id")->assertOk()->assertJsonPath('abilities.manage', false);
        $this->putJson("/api/v1/programs/$id", $this->programData())->assertForbidden();
        $this->as($this->rektor)->putJson("/api/v1/programs/$id", $this->programData())->assertForbidden();
    }

    public function test_expired_or_empty_assignment_grants_nothing(): void
    {
        $this->draftProgram();
        $this->dekanA->assignments()->update(['ends_at' => today()->subDay()]);
        $this->as($this->dekanA)->getJson('/api/v1/programs')->assertJsonCount(0, 'data');
        $this->as($this->makeUser('dekan'))->getJson('/api/v1/programs')->assertJsonCount(0, 'data');
    }

    public function test_documents_enforce_visibility_and_file_type(): void
    {
        $upload = fn (array $extra = []) => $this->post('/api/v1/documents', ['title' => 'SK', 'visibility' => 'unit', 'study_program_id' => $this->prodiA->id, 'file' => UploadedFile::fake()->createWithContent('sk.txt', 'isi sk'), ...$extra], ['Accept' => 'application/json']);
        $this->as($this->kaprodiA);
        $id = $upload()->assertCreated()->json('data.id');
        $upload(['file' => UploadedFile::fake()->createWithContent('x.php', '<?php echo 1;')])->assertUnprocessable();
        $upload(['visibility' => 'institution'])->assertForbidden();
        $this->get("/api/v1/documents/$id/download")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->as($this->kaprodiB)->getJson("/api/v1/documents/$id/download")->assertNotFound();
        $this->as($this->pic)->getJson("/api/v1/documents/$id")->assertNotFound();
        $this->as($this->dekanA)->getJson("/api/v1/documents/$id")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'downloaded', 'auditable_type' => 'document', 'auditable_id' => $id]);
    }

    /** AC 21 */
    public function test_audit_log_records_before_after_and_is_append_only(): void
    {
        $id = $this->draftProgram();
        $this->putJson("/api/v1/programs/$id", $this->programData(['name' => 'Nama baru']))->assertOk();
        $log = AuditLog::where('auditable_type', 'program')->where('auditable_id', $id)->where('action', 'updated')->whereJsonContains('new_values->name', 'Nama baru')->firstOrFail();
        $this->assertSame('Peninjauan kurikulum', $log->old_values['name']);
        $this->assertSame($this->kaprodiA->id, $log->user_id);
        $this->as($this->kaprodiB)->getJson('/api/v1/audit-logs?type=program')->assertJsonCount(0, 'data');
        $this->as($this->dekanA)->getJson("/api/v1/audit-logs?type=program&id=$id")->assertJsonPath('data.0.auditable_id', $id);
        $this->expectExceptionMessage('append-only');
        DB::table('audit_logs')->where('id', $log->id)->update(['action' => 'x']);
    }

    /** Setiap endpoint daftar harus merespons untuk setiap peran tanpa galat server. */
    public function test_master_data_endpoints_operate_on_their_own_table(): void
    {
        $field = Field::firstOrFail();
        $cases = [
            'organizational-units' => ['organizational_units', ['code' => 'LPM', 'name' => 'Penjaminan Mutu Uji']],
            'positions' => ['organizational_positions', ['name' => 'Kepala Uji', 'level' => 'unit']],
            'fields' => ['fields', ['code' => 'UJI', 'name' => 'Bidang Uji']],
            'academic-periods' => ['academic_periods', ['name' => 'Ganjil Uji', 'year' => 2090, 'semester' => 'odd', 'starts_at' => '2090-09-01', 'ends_at' => '2091-01-31']],
            'program-categories' => ['program_categories', ['name' => 'Kategori Uji', 'field_id' => $field->id]],
            'document-categories' => ['document_categories', ['name' => 'Dokumen Uji']],
        ];
        $this->actingAs($this->admin);
        foreach ($cases as $resource => [$table, $data]) {
            $total = DB::table($table)->whereNull('deleted_at')->count();
            $id = $this->postJson("/api/v1/$resource", $data)->assertCreated()->json('data.id');
            $this->assertDatabaseHas($table, ['id' => $id, 'name' => $data['name']]);
            $this->getJson("/api/v1/$resource?per_page=100")->assertOk()->assertJsonPath('meta.total', $total + 1)->assertJsonFragment(['name' => $data['name']]);
            $this->putJson("/api/v1/$resource/$id", [...$data, 'name' => 'Berubah'])->assertOk()->assertJsonPath('data.name', 'Berubah');
            $this->deleteJson("/api/v1/$resource/$id")->assertSuccessful();
            $this->assertSoftDeleted($table, ['id' => $id]);
        }
        $this->assertNotSoftDeleted($field);
    }

    public function test_cached_dashboard_returns_the_same_data_as_the_first_response(): void
    {
        config(['cache.default' => 'database']);
        $category = ProgramCategory::firstOrFail();
        Program::create(['code' => 'PK-CACHE', 'name' => 'Program cache', 'program_category_id' => $category->id, 'field_id' => $category->field_id,
            'faculty_id' => $this->facultyA->id, 'study_program_id' => $this->prodiA->id, 'year' => 2026, 'semester' => 'odd', 'start_date' => '2026-09-01',
            'end_date' => '2026-12-01', 'status' => 'draft', 'created_by' => $this->kaprodiA->id]);
        $url = '/api/v1/dashboard?year=2026&semester=odd';
        $first = $this->actingAs($this->kaprodiA)->getJson($url)->assertOk()->assertJsonPath('data.program_statuses.draft', 1)->json();
        $this->assertSame($first, $this->getJson($url)->assertOk()->json());
    }

    public function test_period_without_activity_has_no_score(): void
    {
        $scheme = AccreditationScheme::create(['name' => 'Uji', 'agency' => 'Uji', 'version' => '1', 'field_id' => Field::firstOrFail()->id, 'is_active' => true]);
        $scheme->criteria()->create(['code' => 'C1', 'name' => 'Kriteria'])->elements()->create(['code' => 'C1.1', 'name' => 'Elemen']);
        $this->actingAs($this->kaprodiA)->postJson('/api/v1/accreditation/initialize', ['study_program_id' => $this->prodiA->id, 'accreditation_scheme_id' => $scheme->id])->assertSuccessful();
        $this->getJson("/api/v1/performance/scorecards/{$this->prodiA->id}?year=2030&semester=odd")->assertOk()->assertJsonPath('data.score', null)->assertJsonPath('data.components.document', 0);
    }

    public function test_all_list_endpoints_respond_for_every_role(): void
    {
        $this->approvedProgram();
        $endpoints = ['lookups', 'people', 'faculties', 'study-programs', 'organizational-units', 'positions', 'fields', 'academic-periods', 'program-categories', 'document-categories', 'users', 'roles', 'programs', 'programs?search=kur&sort=-end_date&status=late,in_progress', 'my-tasks', 'budgets', 'strategic-plans',
            'performance/dashboard?year=2026', 'performance/dashboard?year=2026&level=faculty', 'performance/indicators', 'performance/indicator-targets', 'performance/evaluations', 'events', 'follow-ups', 'accreditation/criteria', 'accreditation/schemes', 'accreditation/documents', 'quality-audits', 'audit-plans', 'reports',
            'approvals', 'approvals?box=all', 'approvals?box=submitted', 'approval-delegations', 'workflows', 'instructions', 'decisions', 'decisions/overview', 'documents', 'documents/folders', 'comments/recent', 'notifications', 'notifications/preferences', 'audit-logs', 'settings', 'institutions', 'search?q=kurikulum', 'dashboard?year=2026'];
        foreach ([$this->admin, $this->rektor, $this->wrAkademik, $this->dekanA, $this->kaprodiA, $this->pic, $this->makeUser('auditor')] as $user) {
            $this->as($user);
            foreach ($endpoints as $endpoint) {
                $status = $this->getJson("/api/v1/$endpoint");
                $this->assertContains($status->status(), [200, 403], "$endpoint: ".$status->getContent());
            }
        }
    }
}
