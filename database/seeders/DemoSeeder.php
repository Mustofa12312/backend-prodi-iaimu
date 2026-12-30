<?php

namespace Database\Seeders;

use App\Models\AcademicPeriod;
use App\Models\AccreditationDocument;
use App\Models\AccreditationScheme;
use App\Models\Audit;
use App\Models\AuditPlan;
use App\Models\Evaluation;
use App\Models\Event;
use App\Models\Faculty;
use App\Models\Field;
use App\Models\Institution;
use App\Models\Instruction;
use App\Models\OrganizationalUnit;
use App\Models\PerformanceIndicator;
use App\Models\Program;
use App\Models\ProgramCategory;
use App\Models\StrategicPlan;
use App\Models\StudyProgram;
use App\Models\User;
use App\Services\FollowUpService;
use App\Services\ProgressService;
use App\Services\WorkflowEngine;
use App\Support\Roles;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/** Data fiktif untuk pengembangan dan demonstrasi. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction() || ! config('iums.demo_password')) {
            throw new RuntimeException('DemoSeeder hanya untuk lingkungan non-produksi dengan IUMS_DEMO_PASSWORD terisi.');
        }
        $this->call(FoundationSeeder::class);
        if (Faculty::exists()) {
            $this->command?->warn('Data fakultas sudah ada; DemoSeeder dilewati.');

            return;
        }
        mt_srand(7);
        $institution = Institution::query()->firstOrFail();
        $field = Field::pluck('id', 'code');
        $now = today();
        [$year, $semester] = $now->month >= 8 ? [$now->year, 'odd'] : ($now->month === 1 ? [$now->year - 1, 'odd'] : [$now->year - 1, 'even']);
        foreach ([$year - 1, $year] as $y) {
            AcademicPeriod::create(['year' => $y, 'semester' => 'odd', 'name' => "Ganjil $y/".($y + 1), 'starts_at' => "$y-08-01", 'ends_at' => ($y + 1).'-01-31', 'report_due_at' => ($y + 1).'-01-31', 'is_active' => $y === $year && $semester === 'odd']);
            AcademicPeriod::create(['year' => $y, 'semester' => 'even', 'name' => "Genap $y/".($y + 1), 'starts_at' => ($y + 1).'-02-01', 'ends_at' => ($y + 1).'-07-31', 'report_due_at' => ($y + 1).'-07-31', 'is_active' => $y === $year && $semester === 'even']);
        }
        $lpm = OrganizationalUnit::create(['institution_id' => $institution->id, 'code' => 'LPM', 'name' => 'Lembaga Penjaminan Mutu']);

        $rektor = $this->user('Rektor Demo', 'rektor', Roles::REKTOR);
        $this->user('Wakil Rektor I Demo', 'wr1', Roles::WAKIL_REKTOR, ['field_id' => $field['AKD']]);
        $this->user('Wakil Rektor II Demo', 'wr2', Roles::WAKIL_REKTOR, ['field_id' => $field['KEU']]);
        $this->user('Wakil Rektor III Demo', 'wr3', Roles::WAKIL_REKTOR, ['field_id' => $field['KMH']]);
        $auditor = $this->user('Auditor Demo', 'auditor', Roles::AUDITOR, ['organizational_unit_id' => $lpm->id]);

        $plan = StrategicPlan::create(['institution_id' => $institution->id, 'name' => 'Rencana Strategis '.($year - 1).'–'.($year + 3), 'vision' => 'Menjadi perguruan tinggi unggul dalam pengembangan ilmu, akhlak, dan pengabdian kepada masyarakat.',
            'missions' => ['Menyelenggarakan pendidikan yang bermutu dan relevan.', 'Mengembangkan penelitian yang berdampak.', 'Memperluas kerja sama dan pengabdian masyarakat.'], 'year_start' => $year - 1, 'year_end' => $year + 3, 'is_active' => true]);
        $goal = $plan->goals()->create(['type' => 'goal', 'code' => 'T1', 'description' => 'Meningkatkan mutu pembelajaran dan lulusan']);
        $goal2 = $plan->goals()->create(['type' => 'goal', 'code' => 'T2', 'description' => 'Memperkuat penelitian dan publikasi']);
        $objectives = collect([[$goal, 'S1.1', 'Meningkatnya kelulusan tepat waktu'], [$goal, 'S1.2', 'Meningkatnya kompetensi mahasiswa'], [$goal2, 'S2.1', 'Meningkatnya publikasi ilmiah dosen']])
            ->map(fn ($o) => $plan->goals()->create(['type' => 'objective', 'parent_id' => $o[0]->id, 'code' => $o[1], 'description' => $o[2]]));

        $indicators = collect([
            ['IKU-1', 'Lulusan tepat waktu', 'iku', '%', 'higher', 0, 70], ['IKU-2', 'Publikasi dosen per tahun', 'iku', 'artikel', 'higher', 2, 12],
            ['IKT-1', 'Rata-rata masa tunggu lulusan', 'ikt', 'bulan', 'lower', 1, 6], ['IKT-2', 'Kepuasan mahasiswa', 'quality', '%', 'higher', 1, 80],
        ])->map(fn ($i) => [PerformanceIndicator::create(['institution_id' => $institution->id, 'field_id' => $field['AKD'], 'strategic_goal_id' => $objectives[$i[5]]->id, 'code' => $i[0], 'name' => $i[1], 'type' => $i[2], 'unit' => $i[3], 'direction' => $i[4]]), $i[6]]);

        $scheme = AccreditationScheme::create(['name' => 'Instrumen Akreditasi Prodi (contoh)', 'agency' => 'Contoh internal', 'version' => (string) $year, 'field_id' => $field['AKD']]);
        foreach (['C1' => ['Visi, Misi, Tujuan, dan Strategi', ['Dokumen VMTS', 'Bukti sosialisasi VMTS']], 'C2' => ['Tata Pamong dan Kerja Sama', ['SK struktur organisasi', 'Dokumen kerja sama']], 'C3' => ['Mahasiswa', ['Data mahasiswa', 'Layanan kemahasiswaan']], 'C4' => ['Sumber Daya Manusia', ['Data dosen tetap', 'Rencana pengembangan dosen']]] as $code => [$name, $elements]) {
            $criterion = $scheme->criteria()->create(['code' => $code, 'name' => $name]);
            foreach ($elements as $i => $element) {
                $criterion->elements()->create(['code' => $code.'.'.($i + 1), 'name' => $element]);
            }
        }

        $categories = ProgramCategory::all()->keyBy('name');
        $names = ['Peninjauan kurikulum berbasis capaian' => 'Akademik & Kurikulum', 'Pendampingan publikasi dosen' => 'Penelitian & Publikasi', 'Pelatihan pembelajaran digital' => 'Pengembangan SDM', 'Bimbingan kompetisi mahasiswa' => 'Kemahasiswaan', 'Tracer study alumni' => 'Kerja Sama & Alumni'];
        $index = 0;
        foreach (['FT' => ['Fakultas Tarbiyah', ['PAI' => 'Pendidikan Agama Islam', 'PGMI' => 'Pendidikan Guru Madrasah Ibtidaiyah']], 'FS' => ['Fakultas Syariah', ['HKI' => 'Hukum Keluarga Islam', 'ESY' => 'Ekonomi Syariah']], 'FD' => ['Fakultas Dakwah', ['KPI' => 'Komunikasi dan Penyiaran Islam', 'BKI' => 'Bimbingan dan Konseling Islam']]] as $facultyCode => [$facultyName, $programs]) {
            $faculty = Faculty::create(['institution_id' => $institution->id, 'code' => $facultyCode, 'name' => $facultyName]);
            $slug = strtolower($facultyCode);
            $dekan = $this->user("Dekan $facultyName", "dekan.$slug", Roles::DEKAN, ['faculty_id' => $faculty->id]);
            foreach ($programs as $code => $name) {
                $study = StudyProgram::create(['faculty_id' => $faculty->id, 'code' => $code, 'name' => $name, 'accreditation_grade' => $index % 2 ? 'Baik' : 'Baik Sekali', 'accreditation_expires_at' => $now->copy()->addMonths(8 + $index * 5)]);
                $unit = ['faculty_id' => $faculty->id, 'study_program_id' => $study->id];
                $head = $this->user("Kaprodi $code", 'kaprodi.'.strtolower($code), Roles::KAPRODI, $unit);
                $staff = $this->user("Staf $code", 'staf.'.strtolower($code), Roles::OPERATOR, $unit);
                $this->programs($study, $head, $staff, $dekan, $names, $categories, $objectives, $year, $semester, $index);
                foreach ($indicators as $n => [$indicator, $target]) {
                    $row = $indicator->targets()->create([...$unit, 'field_id' => $indicator->field_id, 'year' => $year, 'semester' => $semester, 'target_value' => $target, 'responsible_id' => $head->id]);
                    $ratio = 0.62 + (($index * 3 + $n * 2) % 9) * 0.06;
                    $row->realizations()->create(['value' => round($indicator->direction === 'lower' ? $target / $ratio : $target * $ratio, 1), 'measured_at' => $now->copy()->subDays(12), 'recorded_by' => $head->id,
                        ...($n === 3 ? [] : ['status' => 'validated', 'validated_by' => $dekan->id, 'validated_at' => now()])]);
                }
                foreach ($scheme->criteria->flatMap->elements as $n => $element) {
                    AccreditationDocument::create([...$unit, 'field_id' => $field['AKD'], 'accreditation_element_id' => $element->id, 'pic_id' => $n % 2 ? $staff->id : null, 'status' => $n % 2 ? 'in_process' : 'missing', 'due_date' => $now->copy()->addDays(20 + $n * 4)]);
                }
                $start = $now->copy()->addDays(3 + $index * 2)->setTime(9, 0);
                $event = Event::create([...$unit, 'title' => "Rapat koordinasi prodi $code", 'location' => 'Ruang Rapat '.$facultyCode, 'organizer' => $name, 'starts_at' => $start, 'ends_at' => $start->copy()->addHours(2), 'responsible_id' => $head->id, 'created_by' => $head->id]);
                $event->participants()->sync([$staff->id, $dekan->id]);
                $evaluation = Evaluation::create([...$unit, 'title' => "Evaluasi tengah semester $code", 'type' => 'semester', 'year' => $year, 'semester' => $semester, 'score' => 66 + $index * 4, 'analysis' => 'Pelaksanaan program berjalan, dokumentasi perlu dilengkapi.', 'notes' => 'Lengkapi bukti pelaksanaan setiap program.', 'status' => 'final', 'evaluator_id' => $dekan->id]);
                $evaluation->findings()->create(['description' => 'Sebagian bukti pelaksanaan belum terdokumentasi.', 'severity' => 'medium']);
                app(FollowUpService::class)->fromSource($evaluation, $evaluation, 'evaluation', $dekan, ['description' => "Lengkapi dokumentasi program kerja $code", 'priority' => 'high', 'pic_id' => $staff->id, 'due_date' => $now->copy()->addDays($index * 6 - 5)]);
                $index++;
            }
        }
        $dekans = User::role(Roles::DEKAN)->pluck('id');
        $instruction = Instruction::create(['number' => "INS/$year/DEMO", 'title' => 'Percepatan kelengkapan dokumen akreditasi', 'body' => 'Mohon setiap fakultas memastikan dokumen akreditasi prodi lengkap dan terverifikasi sebelum akhir semester.', 'priority' => 'high', 'due_date' => $now->copy()->addDays(21), 'issued_by' => $rektor->id]);
        $dekans->each(fn ($id) => $instruction->recipients()->create(['user_id' => $id]));
        $auditPlan = AuditPlan::create(['institution_id' => $institution->id, 'name' => "Audit Mutu Internal $year", 'year' => $year, 'standards' => ['Standar proses pembelajaran', 'Standar penilaian'], 'starts_at' => $now->copy()->addDays(10), 'ends_at' => $now->copy()->addDays(60)]);
        Audit::create(['audit_plan_id' => $auditPlan->id, 'study_program_id' => StudyProgram::where('code', 'PAI')->value('id'), 'field_id' => $field['AKD'], 'title' => 'AMI Prodi PAI', 'scheduled_at' => $now->copy()->addDays(14), 'lead_auditor_id' => $auditor->id]);
        Artisan::call('iums:daily');
    }

    private function programs(StudyProgram $study, User $head, User $staff, User $dekan, array $names, $categories, $objectives, int $year, string $semester, int $index): void
    {
        $n = 0;
        foreach ($names as $name => $category) {
            $offset = [-70, -50, -30, -20, 6][$n];
            $program = Program::create(['study_program_id' => $study->id, 'field_id' => $categories[$category]->field_id, 'program_category_id' => $categories[$category]->id, 'code' => "PK-{$study->code}-$year-".($n + 1), 'name' => $name, 'description' => 'Program kerja contoh untuk demonstrasi alur sistem.',
                'year' => $year, 'semester' => $semester, 'responsible_id' => $head->id, 'success_indicator' => 'Seluruh target program tercapai dan terdokumentasi.', 'start_date' => today()->addDays($offset), 'end_date' => today()->addDays($offset + [60, 95, 75, 110, 80][$n]), 'is_strategic' => $n < 2, 'created_by' => $head->id]);
            $program->pics()->sync([$staff->id]);
            $program->goals()->sync([$objectives[$n % 3]->id]);
            $program->targets()->create(['description' => 'Kegiatan terlaksana', 'target_value' => 3 + $n, 'unit' => 'kegiatan']);
            $budget = $program->budget()->create([...$program->only(['institution_id', 'faculty_id', 'study_program_id', 'field_id']), 'proposed_amount' => (8 + $n * 4 + $index) * 1000000]);
            if ($n === 4 && $index % 2) {
                continue; // tetap draft
            }
            $instance = app(WorkflowEngine::class)->submit($program->fresh('budget'), $head);
            if ($n === 4) {
                continue; // menunggu persetujuan
            }
            app(WorkflowEngine::class)->act($instance, $dekan, 'approved', 'Disetujui, laksanakan sesuai jadwal.');
            $tasks = collect(['Persiapan dan koordinasi', 'Pelaksanaan kegiatan', 'Pelaporan dan dokumentasi'])->map(fn ($title, $i) => $program->tasks()->create(['title' => $title, 'assignee_id' => $staff->id, 'due_date' => $program->start_date->copy()->addDays(20 * ($i + 1)), 'weight' => [1, 2, 1][$i]]));
            $values = [[100, 100, ($index % 3) ? 100 : 40], [100, 60 + $index * 5, 0], [100, 30, 0], [$index * 15, 0, 0]][$n];
            foreach ($tasks as $i => $task) {
                if ($values[$i] > 0) {
                    app(ProgressService::class)->record($program->fresh(), $staff, $values[$i], 'Pembaruan pelaksanaan kegiatan.', null, $task);
                }
            }
            if ($n === 0) {
                $program->fresh()->completed_at && $program->fresh()->update(['completed_at' => $program->end_date->copy()->subDays(2)]);
            }
            $budget->realizations()->create(['description' => 'Belanja kegiatan', 'amount' => round($budget->proposed_amount * [0.9, 0.55, 0.3, 0.1][$n]), 'spent_at' => today()->subDays(5), 'recorded_by' => $staff->id]);
            $n++;
        }
    }

    private function user(string $name, string $login, string $role, array $assignment = []): User
    {
        $user = User::create(['name' => $name, 'email' => "$login@iums.test", 'password' => config('iums.demo_password'), 'institution_id' => Institution::query()->value('id')]);
        $user->assignRole($role);
        if ($assignment) {
            $user->assignments()->create($assignment);
        }

        return $user;
    }
}
