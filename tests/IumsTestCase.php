<?php

namespace Tests;

use App\Models\AcademicPeriod;
use App\Models\Faculty;
use App\Models\Field;
use App\Models\Institution;
use App\Models\ProgramCategory;
use App\Models\StudyProgram;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

abstract class IumsTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $rektor;

    protected User $wrAkademik;

    protected User $wrKeuangan;

    protected User $dekanA;

    protected User $dekanB;

    protected User $kaprodiA;

    protected User $kaprodiB;

    protected User $pic;

    protected Faculty $facultyA;

    protected Faculty $facultyB;

    protected StudyProgram $prodiA;

    protected StudyProgram $prodiB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['iums.admin_email' => 'admin@test.test', 'iums.admin_password' => 'rahasia-uji-123']);
        $this->seed(FoundationSeeder::class);
        Storage::fake('local');
        $this->admin = User::firstOrFail();
        $institution = Institution::firstOrFail();
        foreach (['A', 'B'] as $x) {
            $this->{"faculty$x"} = Faculty::create(['institution_id' => $institution->id, 'code' => "F$x", 'name' => "Fakultas $x"]);
            $this->{"prodi$x"} = StudyProgram::create(['faculty_id' => $this->{"faculty$x"}->id, 'code' => "P$x", 'name' => "Prodi $x"]);
            $this->{"dekan$x"} = $this->makeUser(Roles::DEKAN, ['faculty_id' => $this->{"faculty$x"}->id]);
            $this->{"kaprodi$x"} = $this->makeUser(Roles::KAPRODI, ['faculty_id' => $this->{"faculty$x"}->id, 'study_program_id' => $this->{"prodi$x"}->id]);
        }
        $this->rektor = $this->makeUser(Roles::REKTOR);
        $this->wrAkademik = $this->makeUser(Roles::WAKIL_REKTOR, ['field_id' => Field::where('code', 'AKD')->value('id')]);
        $this->wrKeuangan = $this->makeUser(Roles::WAKIL_REKTOR, ['field_id' => Field::where('code', 'KEU')->value('id')]);
        $this->pic = $this->makeUser(Roles::OPERATOR, ['faculty_id' => $this->facultyA->id, 'study_program_id' => $this->prodiA->id]);
        AcademicPeriod::create(['year' => 2026, 'semester' => 'odd', 'name' => 'Ganjil', 'starts_at' => today()->subDays(60), 'ends_at' => today()->addDays(90), 'is_active' => true]);
    }

    protected function makeUser(string $role, array $assignment = []): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        if ($assignment) {
            $user->assignments()->create($assignment);
        }

        return $user->fresh();
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user->fresh(), 'web');
    }

    protected function programData(array $override = []): array
    {
        return [...['name' => 'Peninjauan kurikulum', 'study_program_id' => $this->prodiA->id, 'year' => 2026, 'semester' => 'odd',
            'program_category_id' => ProgramCategory::where('name', 'Akademik & Kurikulum')->value('id'), 'responsible_id' => $this->kaprodiA->id,
            'start_date' => today()->subDays(10)->toDateString(), 'end_date' => today()->addDays(30)->toDateString(), 'budget_amount' => 10000000,
            'pic_ids' => [$this->pic->id], 'targets' => [['description' => 'Dokumen kurikulum', 'target_value' => 1, 'unit' => 'dokumen']]], ...$override];
    }

    protected function draftProgram(array $override = []): int
    {
        return $this->as($this->kaprodiA)->postJson('/api/v1/programs', $this->programData($override))->assertCreated()->json('data.id');
    }

    protected function approvedProgram(array $override = []): int
    {
        $id = $this->draftProgram($override);
        $this->postJson("/api/v1/programs/$id/submit")->assertOk();
        $this->decide($this->dekanA, 'approved');

        return $id;
    }

    protected function decide(User $user, string $action, ?string $note = null): void
    {
        $approval = $this->as($user)->getJson('/api/v1/approvals')->assertOk()->json('data.0.id');
        $this->assertNotNull($approval, 'Tidak ada pengajuan di kotak masuk.');
        $this->postJson("/api/v1/approvals/$approval/act", ['action' => $action, 'note' => $note])->assertOk();
    }
}
