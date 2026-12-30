<?php

namespace App\Providers;

use App\Models\User;
use App\Support\UnitAccess;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(UnitAccess::class);
    }

    public function boot(): void
    {
        // Alias stabil di database: nama kelas boleh berubah tanpa merusak data historis.
        Relation::enforceMorphMap(collect(glob(app_path('Models/*.php')))
            ->map(fn ($file) => basename($file, '.php'))->reject(fn ($name) => $name === 'BaseModel')
            ->mapWithKeys(fn ($name) => [Str::snake($name) => "App\\Models\\$name"])->all());

        Blueprint::macro('unitScope', function () {
            /** @var Blueprint $this */
            $this->foreignId('institution_id')->constrained()->restrictOnDelete();
            foreach (['faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id'] as $column) {
                $this->foreignId($column)->nullable()->index()->constrained()->restrictOnDelete();
            }
        });

        Model::preventLazyLoading($this->app->environment('testing'));
        Password::defaults(fn () => Password::min(10)->letters()->numbers());
        ResetPassword::createUrlUsing(fn (User $user, string $token) => rtrim(config('app.frontend_url'), '/')
            .'/reset-password?token='.$token.'&email='.urlencode($user->email));

        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(300)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by(mb_strtolower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute(30)->by($r->ip()),
        ]);
        RateLimiter::for('uploads', fn (Request $r) => Limit::perMinute(30)->by($r->user()?->id ?: $r->ip()));
    }
}
