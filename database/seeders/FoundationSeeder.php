<?php

namespace Database\Seeders;

use App\Models\DocumentCategory;
use App\Models\Field;
use App\Models\Institution;
use App\Models\OrganizationalPosition;
use App\Models\ProgramCategory;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Workflow;
use App\Support\Roles;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Data minimum agar sistem dapat dipakai. Aman dijalankan ulang; konfigurasi yang sudah diubah admin tidak ditimpa. */
class FoundationSeeder extends Seeder
{
    private const VIEW = ['dashboard.view', 'organization.view', 'programs.view', 'budgets.view', 'evaluations.view', 'indicators.view', 'strategic.view', 'events.view',
        'follow_ups.view', 'accreditation.view', 'quality_audits.view', 'reports.view', 'approvals.view', 'instructions.view', 'documents.view', 'audit.view', 'comments.create', 'documents.upload'];

    private const LEAD = ['evaluations.manage', 'indicators.validate', 'events.manage', 'follow_ups.manage', 'follow_ups.verify', 'accreditation.verify', 'reports.manage',
        'approvals.act', 'instructions.create', 'documents.publish'];

    public static function matrix(): array
    {
        $rektor = [...self::VIEW, ...self::LEAD, 'scope.global', 'decisions.view', 'decisions.manage', 'strategic.manage', 'quality_audits.plan'];
        $unit = ['programs.manage', 'programs.progress', 'budgets.manage', 'budgets.realize', 'indicators.target', 'indicators.realize'];

        return [
            Roles::REKTOR => $rektor,
            Roles::WAKIL_REKTOR => [...self::VIEW, ...self::LEAD, ...$unit, 'instructions.forward', 'decisions.view', 'decisions.manage', 'quality_audits.plan'],
            Roles::DEKAN => [...self::VIEW, ...self::LEAD, ...$unit, 'instructions.forward', 'quality_audits.plan'],
            Roles::KAPRODI => [...self::VIEW, ...$unit, 'evaluations.manage', 'events.manage', 'follow_ups.manage', 'follow_ups.verify', 'accreditation.manage', 'accreditation.upload', 'reports.manage', 'instructions.forward'],
            Roles::OPERATOR => ['scope.assigned_only', 'dashboard.view', 'programs.view', 'programs.progress', 'budgets.view', 'budgets.realize', 'events.view', 'indicators.view', 'indicators.realize',
                'follow_ups.view', 'accreditation.view', 'accreditation.upload', 'instructions.view', 'documents.view', 'documents.upload', 'comments.create', 'audit.view'],
            Roles::AUDITOR => ['dashboard.view', 'quality_audits.view', 'quality_audits.conduct', 'follow_ups.view', 'follow_ups.verify', 'documents.view', 'documents.upload', 'comments.create'],
        ];
    }

    public static function permissions(): array
    {
        return collect(self::matrix())->flatten()->merge(['scope.manage_all', 'organization.manage', 'users.manage', 'roles.manage', 'settings.manage', 'workflows.manage', 'indicators.manage', 'accreditation.template'])->unique()->values()->all();
    }

    public function run(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        foreach (self::permissions() as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $registrar->forgetCachedPermissions();
        // Kepemilikan penuh, kecuali izin yang justru mempersempit cakupan.
        Role::findOrCreate(Roles::SUPER_ADMIN, 'web')->syncPermissions(array_diff(self::permissions(), ['scope.assigned_only']));
        foreach (self::matrix() as $name => $permissions) {
            $role = Role::findOrCreate($name, 'web');
            if ($role->wasRecentlyCreated) {
                $role->syncPermissions($permissions);
            }
        }

        $shortName = mb_substr((string) (config('iums.institution_short_name') ?: config('iums.institution_name')), 0, 50);
        $institution = Institution::query()->orderBy('id')->first() ?? Institution::create(['code' => 'IAIMU', 'name' => config('iums.institution_name'), 'short_name' => $shortName]);

        foreach (['AKD' => 'Akademik', 'KEU' => 'Administrasi & Keuangan', 'KMH' => 'Kemahasiswaan & Kerja Sama'] as $code => $name) {
            Field::firstOrCreate(['code' => $code], ['name' => $name]);
        }
        $field = Field::pluck('id', 'code');
        if (ProgramCategory::doesntExist()) {
            foreach (['Akademik & Kurikulum' => 'AKD', 'Penelitian & Publikasi' => 'AKD', 'Penjaminan Mutu' => 'AKD', 'Sarana & Prasarana' => 'KEU', 'Pengembangan SDM' => 'KEU', 'Kemahasiswaan' => 'KMH', 'Kerja Sama & Alumni' => 'KMH'] as $name => $code) {
                ProgramCategory::create(['name' => $name, 'field_id' => $field[$code]]);
            }
        }
        foreach (['Kebijakan & SK', 'Laporan', 'Bukti Kegiatan', 'Bukti Transaksi', 'Akreditasi', 'Notulen'] as $name) {
            DocumentCategory::firstOrCreate(['name' => $name]);
        }
        foreach (['Rektor' => 'institution', 'Wakil Rektor' => 'institution', 'Dekan' => 'faculty', 'Ketua Program Studi' => 'study_program', 'Staf' => 'unit'] as $name => $level) {
            OrganizationalPosition::firstOrCreate(['name' => $name], ['level' => $level]);
        }
        if (Workflow::doesntExist()) {
            $flows = [
                ['Program kerja', 'program', null, 50000000, [Roles::DEKAN]],
                ['Program kerja anggaran besar', 'program', 50000000.01, null, [Roles::DEKAN, Roles::REKTOR]],
                ['Perubahan anggaran', 'budget', null, null, [Roles::DEKAN]],
                ['Laporan kinerja', 'report', null, null, [Roles::DEKAN]],
                ['Dokumen', 'document', null, null, [Roles::DEKAN]],
                ['Kegiatan', 'event', null, null, [Roles::DEKAN]],
                ['Perubahan target', 'target_change', null, null, [Roles::DEKAN]],
            ];
            foreach ($flows as [$name, $type, $min, $max, $steps]) {
                $workflow = Workflow::create(['name' => $name, 'subject_type' => $type, 'min_amount' => $min, 'max_amount' => $max]);
                foreach ($steps as $i => $role) {
                    $workflow->steps()->create(['position' => $i + 1, 'name' => 'Persetujuan '.ucfirst($role), 'role_name' => $role]);
                }
            }
        }
        SystemSetting::firstOrCreate(['key' => 'performance_weights'], ['value' => SystemSetting::DEFAULT_WEIGHTS]);

        if (config('iums.admin_email') && config('iums.admin_password') && User::role(Roles::SUPER_ADMIN)->doesntExist()) {
            User::create(['name' => 'Super Admin', 'email' => mb_strtolower(config('iums.admin_email')), 'password' => config('iums.admin_password'), 'institution_id' => $institution->id])->assignRole(Roles::SUPER_ADMIN);
        }
    }
}
