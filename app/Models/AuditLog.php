<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

class AuditLog extends BaseModel
{
    public const UPDATED_AT = null;

    protected $casts = ['old_values' => 'array', 'new_values' => 'array'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log bersifat append-only.'));
        static::deleting(fn () => throw new LogicException('Audit log bersifat append-only.'));
    }

    public static function record(string $action, ?Model $subject = null, array $old = [], array $new = [], ?User $actor = null): self
    {
        $actor ??= auth()->user();
        $value = fn (string $key) => $subject && array_key_exists($key, $subject->getAttributes()) ? $subject->getAttribute($key) : null;

        return self::create([
            'user_id' => $actor?->getKey(),
            'user_name' => $actor->name ?? 'Sistem',
            'action' => $action,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'label' => $subject && method_exists($subject, 'auditLabel') ? Str::limit($subject->auditLabel(), 240) : null,
            'faculty_id' => $subject instanceof Faculty ? $subject->id : $value('faculty_id'),
            'study_program_id' => $subject instanceof StudyProgram ? $subject->id : $value('study_program_id'),
            'organizational_unit_id' => $value('organizational_unit_id'),
            'field_id' => $value('field_id'),
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'ip_address' => request()?->ip(),
            'user_agent' => Str::limit((string) request()?->userAgent(), 480),
        ]);
    }

    public function involving(Builder $q, User $user): void
    {
        $q->where('user_id', $user->id);
    }
}
