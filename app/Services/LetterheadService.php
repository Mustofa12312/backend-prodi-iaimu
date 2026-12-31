<?php

namespace App\Services;

use App\Models\Institution;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class LetterheadService
{
    public const KEY = 'letterhead';

    public const DEFAULTS = [
        'parent_organization' => '',
        'institution_title' => '',
        'address_line' => '',
        'contact_line' => '',
        'footer_note' => 'Dokumen resmi diterbitkan melalui sistem IUMS.',
        'logo_path' => null,
        'logo_position' => 'left',
        'border_style' => 'double',
        'accent_color' => '#12305c',
        'uppercase_title' => true,
        'show_unit_subhead' => true,
        'role_subtitles' => [
            Roles::SUPER_ADMIN => '',
            Roles::REKTOR => 'REKTORAT',
            Roles::WAKIL_REKTOR => 'KANTOR WAKIL REKTOR',
            Roles::DEKAN => 'DEKANAT',
            Roles::KAPRODI => 'PROGRAM STUDI',
            Roles::OPERATOR => 'UNIT PELAKSANA',
            Roles::AUDITOR => 'LEMBAGA PENJAMINAN MUTU',
        ],
    ];

    public function raw(): array
    {
        $saved = \App\Models\SystemSetting::read(self::KEY, []);
        $roleSubtitles = [
            ...self::DEFAULTS['role_subtitles'],
            ...(is_array($saved['role_subtitles'] ?? null) ? $saved['role_subtitles'] : []),
        ];

        return [
            ...self::DEFAULTS,
            ...(is_array($saved) ? $saved : []),
            'role_subtitles' => $roleSubtitles,
        ];
    }

    public function resolve(?Institution $institution = null, ?string $role = null, ?string $unitName = null, ?User $user = null): array
    {
        $institution ??= Institution::query()->orderBy('id')->first();
        $config = $this->raw();

        $title = trim((string) ($config['institution_title'] ?: ($institution?->name ?? config('iums.institution_name'))));
        if ($config['uppercase_title'] && $title !== '') {
            $title = mb_strtoupper($title);
        }

        $address = trim((string) ($config['address_line'] ?: ($institution?->address ?? '')));
        $contact = trim((string) ($config['contact_line'] ?: collect([
            $institution?->phone ? 'Telp. '.$institution->phone : null,
            $institution?->email ? 'Email: '.$institution->email : null,
            $institution?->website,
        ])->filter()->join(' · ')));

        if ($user) {
            $user->loadMissing([
                'roles:id,name',
                'assignments.faculty:id,name',
                'assignments.studyProgram:id,name',
                'assignments.organizationalUnit:id,name',
                'assignments.field:id,name',
            ]);
            $role ??= $user->roles->sortByDesc(fn ($r) => $r->name === Roles::SUPER_ADMIN ? 99 : Roles::rankOf($r->name))->first()?->name;
            $unitName ??= $user->assignments
                ->map(fn ($a) => $a->studyProgram?->name ?? $a->faculty?->name ?? $a->organizationalUnit?->name ?? ($a->field ? 'Bidang '.$a->field->name : null))
                ->filter()
                ->unique()
                ->join(', ') ?: null;
        }

        $roleSubtitle = $role ? trim((string) ($config['role_subtitles'][$role] ?? '')) : '';
        $unit = ($config['show_unit_subhead'] && $unitName && $unitName !== 'Institusi') ? trim($unitName) : '';
        $subhead = $this->formatSubhead($roleSubtitle, $unit);
        if ($config['uppercase_title'] && $subhead !== '') {
            $subhead = mb_strtoupper($subhead);
        }

        return [
            ...$config,
            'resolved_title' => $title,
            'resolved_subhead' => $subhead,
            'resolved_address' => $address,
            'resolved_contact' => $contact,
            'logo_data_uri' => $this->logoDataUri($config['logo_path'] ?? null),
            'role' => $role,
            'unit' => $unit,
        ];
    }

    public function storeLogo(UploadedFile $file): string
    {
        $config = $this->raw();
        if (! empty($config['logo_path'])) {
            Storage::disk('local')->delete($config['logo_path']);
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
        $path = 'letterhead/logo-'.now()->format('YmdHis').'.'.$ext;
        Storage::disk('local')->put($path, $file->get());
        $config['logo_path'] = $path;
        \App\Models\SystemSetting::updateOrCreate(['key' => self::KEY], ['value' => $config]);

        return $path;
    }

    public function removeLogo(): void
    {
        $config = $this->raw();
        if (! empty($config['logo_path'])) {
            Storage::disk('local')->delete($config['logo_path']);
        }
        $config['logo_path'] = null;
        \App\Models\SystemSetting::updateOrCreate(['key' => self::KEY], ['value' => $config]);
    }

    public function logoDataUri(?string $path): ?string
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $bytes = Storage::disk('local')->get($path);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'image/png',
        };

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    private function formatSubhead(string $roleSubtitle, string $unit): string
    {
        if ($roleSubtitle === '' && $unit === '') {
            return '';
        }
        if ($roleSubtitle === '') {
            return $unit;
        }
        if ($unit === '') {
            return $roleSubtitle;
        }
        if (str_contains(mb_strtolower($unit), mb_strtolower($roleSubtitle))) {
            return $unit;
        }

        return $roleSubtitle.' — '.$unit;
    }
}
