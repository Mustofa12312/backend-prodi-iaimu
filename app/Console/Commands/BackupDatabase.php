<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

class BackupDatabase extends Command
{
    protected $signature = 'iums:backup {--keep=14 : Jumlah cadangan yang disimpan}';

    protected $description = 'Cadangkan database PostgreSQL (format custom pg_dump)';

    public function handle(): int
    {
        $db = config('database.connections.pgsql');
        $dir = storage_path('app/private/backups');
        File::ensureDirectoryExists($dir, 0700);
        $target = $dir.'/iums-'.now()->format('Ymd-His').'.dump';
        $result = Process::env(['PGPASSWORD' => $db['password']])->timeout(1800)
            ->run(['pg_dump', '-Fc', '-h', $db['host'], '-p', (string) $db['port'], '-U', $db['username'], '-f', $target, $db['database']]);
        if ($result->failed()) {
            File::delete($target);
            report(new \RuntimeException('Backup gagal: '.$result->errorOutput()));
            $this->error('Backup gagal.');

            return self::FAILURE;
        }
        File::chmod($target, 0600);
        collect(File::glob($dir.'/iums-*.dump'))->sortDesc()->skip(max(1, (int) $this->option('keep')))->each(fn ($f) => File::delete($f));
        $this->info('Tersimpan: '.$target);

        return self::SUCCESS;
    }
}
