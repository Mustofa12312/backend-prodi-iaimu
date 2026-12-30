<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\UnitAccess;
use Illuminate\Database\Eloquent\Model;

abstract class Controller
{
    protected function access(): UnitAccess
    {
        return app(UnitAccess::class);
    }

    protected function user(): User
    {
        return request()->user();
    }

    protected function requirePermission(string ...$permissions): void
    {
        abort_unless(collect($permissions)->contains(fn ($p) => $this->user()->checkPermissionTo($p)), 403, 'Anda tidak memiliki izin untuk tindakan ini.');
    }

    /** 404, bukan 403: keberadaan data unit lain tidak dibocorkan. */
    protected function requireVisible(Model $record): void
    {
        abort_unless($this->access()->canView($this->user(), $record), 404, 'Data tidak ditemukan.');
    }

    protected function requireManages(Model $record): void
    {
        abort_unless($this->access()->manages($this->user(), $record), 403, 'Unit ini di luar kewenangan pengelolaan Anda.');
    }

    protected function requireCovers(Model $record): void
    {
        abort_unless($this->access()->covers($this->user(), $record), 403, 'Unit ini di luar kewenangan Anda.');
    }
}
