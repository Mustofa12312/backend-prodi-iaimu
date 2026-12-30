<?php

namespace App\Rules;

use App\Support\UnitAccess;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;

/** Cegah penautan ke objek di luar kewenangan pengguna (IDOR lewat relasi). */
class VisibleRecord implements ValidationRule
{
    /** @param class-string<Model> $model */
    public function __construct(private readonly string $model) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $record = is_numeric($value) ? $this->model::find($value) : null;
        if (! $record || ! app(UnitAccess::class)->canView(request()->user(), $record)) {
            $fail('Data yang dipilih tidak ditemukan atau di luar kewenangan Anda.');
        }
    }
}
