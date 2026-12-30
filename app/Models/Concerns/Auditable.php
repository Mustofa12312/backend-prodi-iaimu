<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use App\Support\StatsCache;

trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn ($m) => $m->audit('created', [], $m->auditValues($m->getAttributes())));
        static::updated(function ($m) {
            $new = $m->auditValues(array_diff_key($m->getChanges(), ['updated_at' => 1]));
            if ($new === []) {
                return;
            }
            $old = $m->auditValues(array_intersect_key($m->getRawOriginal(), $new));
            $m->audit(array_key_exists('status', $new) ? 'status_changed' : 'updated', $old, $new);
        });
        static::deleted(fn ($m) => $m->audit('deleted', $m->auditValues($m->getRawOriginal()), []));
    }

    public function audit(string $action, array $old = [], array $new = []): void
    {
        AuditLog::record($action, $this, $old, $new);
        StatsCache::flush();
    }

    public function auditLabel(): string
    {
        return (string) ($this->title ?? $this->name ?? $this->number ?? $this->code ?? class_basename($this).' #'.$this->getKey());
    }

    private function auditValues(array $values): array
    {
        return array_diff_key($values, array_flip(['password', 'remember_token', 'snapshot', 'created_at', 'updated_at']));
    }
}
