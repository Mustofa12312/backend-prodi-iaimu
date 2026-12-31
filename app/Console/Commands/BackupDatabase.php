<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

class BackupDatabase extends Command
{
    protected $signature = 'iums:backup {--keep=14 : Jumlah cadangan yang disimpan}';

    protected $description = 'Cadangkan database (PostgreSQL atau MySQL/MariaDB)';

    public function handle(): int
    {
        if (! function_exists('proc_open')) {
            $this->warn('proc_open dinonaktifkan di PHP hosting; gunakan fitur Backup cPanel.');

            return self::SUCCESS;
        }

        $driver = config('database.default');
        $db = config("database.connections.$driver");
        $dir = storage_path('app/private/backups');
        File::ensureDirectoryExists($dir, 0700);
        $stamp = now()->format('Ymd-His');

        if ($driver === 'pgsql') {
            $target = "$dir/iums-$stamp.dump";
            $result = Process::env(['PGPASSWORD' => (string) ($db['password'] ?? '')])->timeout(1800)
                ->run(['pg_dump', '-Fc', '-h', $db['host'], '-p', (string) $db['port'], '-U', $db['username'], '-f', $target, $db['database']]);
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $target = "$dir/iums-$stamp.sql";
            $result = Process::env(['MYSQL_PWD' => (string) ($db['password'] ?? '')])->timeout(1800)
                ->run(['mysqldump', '--single-transaction', '-h', $db['host'], '-P', (string) $db['port'], '-u', $db['username'], $db['database'], '--result-file='.$target]);
        } else {
            $this->warn("Backup otomatis tidak mendukung driver: $driver");

            return self::SUCCESS;
        }

        if ($result->failed()) {
            File::delete($target);
            report(new \RuntimeException('Backup gagal: '.$result->errorOutput()));
            $this->error('Backup gagal.');

            return self::FAILURE;
        }
        File::chmod($target, 0600);
        collect(File::glob("$dir/iums-*.*"))->sortDesc()->skip(max(1, (int) $this->option('keep')))->each(fn ($f) => File::delete($f));
        $this->info('Tersimpan: '.$target);

        return self::SUCCESS;
    }
}
