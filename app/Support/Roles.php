<?php

namespace App\Support;

use App\Models\User;

final class Roles
{
    public const SUPER_ADMIN = 'super_admin';

    public const REKTOR = 'rektor';

    public const WAKIL_REKTOR = 'wakil_rektor';

    public const DEKAN = 'dekan';

    public const KAPRODI = 'kaprodi';

    public const OPERATOR = 'operator';

    public const AUDITOR = 'auditor';

    /** Jenjang struktural, dipakai untuk instruksi dan pelompatan langkah persetujuan. */
    private const RANK = [
        self::OPERATOR => 1, self::AUDITOR => 1, self::KAPRODI => 2,
        self::DEKAN => 3, self::WAKIL_REKTOR => 4, self::REKTOR => 5,
    ];

    public static function rankOf(string $role): int
    {
        return self::RANK[$role] ?? 0;
    }

    public static function rank(User $user): int
    {
        return (int) $user->roles->max(fn ($role) => self::rankOf($role->name));
    }
}
