<?php

namespace App\Console\Commands;

use App\Support\BackupArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use ZipArchive;

class BackupCommand extends Command
{
    protected $signature = 'digi:backup {directory : Répertoire privé absolu de destination} {--key-file= : Clé de chiffrement conservée séparément} {--init-key : Créer la clé si elle n’existe pas}';

    protected $description = 'Sauvegarder la base MySQL/PostgreSQL, .env et les fichiers privés dans une archive chiffrée';

    public function handle(): int
    {
        $temporary = null;
        $target = null;
        try {
            if (app()->environment('production') && ! app()->isDownForMaintenance()) {
                throw new \RuntimeException('Placez l’application en maintenance avant une sauvegarde complète cohérente.');
            }
            $directory = BackupArchive::privateDirectory($this->argument('directory'));
            $keyFile = $this->option('key-file');
            if (! $keyFile) {
                throw new \RuntimeException('Indiquez --key-file, à conserver séparément des sauvegardes.');
            }
            $keyDirectory = BackupArchive::privateDirectory(dirname($keyFile));
            if ($keyDirectory === $directory || str_starts_with($keyDirectory.'/', $directory.'/') || str_starts_with($keyDirectory.'/', realpath(storage_path('app')).'/')) {
                throw new \RuntimeException('La clé doit être hors du répertoire de sauvegarde et de storage/app.');
            }
            if (! file_exists($keyFile) && $this->option('init-key')) {
                $handle = fopen($keyFile, 'xb');
                chmod($keyFile, 0600);
                fwrite($handle, bin2hex(random_bytes(32)));
                fclose($handle);
            }
            $key = BackupArchive::key($keyFile);
            $temporary = $directory.'/.work-'.bin2hex(random_bytes(8));
            mkdir($temporary, 0700);
            $connection = config('database.default');
            $config = DB::connection($connection)->getConfig();
            $driver = $config['driver'];
            $dump = $temporary.'/database.sql';
            if ($driver === 'mysql') {
                $escape = fn ($v) => str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], (string) $v);
                $credentials = "[client]\nuser=\"".$escape($config['username'])."\"\npassword=\"".$escape($config['password'])."\"\n";
                file_put_contents($temporary.'/client.cnf', $credentials);
                chmod($temporary.'/client.cnf', 0600);
                $version = new Process(['mysqldump', '--version']);
                $version->run();
                if (! $version->isSuccessful()) {
                    throw new \RuntimeException('Client mysqldump introuvable.');
                }
                $replication = str_contains(strtolower($version->getOutput()), 'mariadb') ? [] : ['--set-gtid-purged=OFF'];
                $command = ['mysqldump', '--defaults-extra-file='.$temporary.'/client.cnf', ...$replication, '--host='.$config['host'], '--port='.$config['port'], '--single-transaction', '--quick', '--skip-lock-tables', '--hex-blob', '--no-tablespaces', '--result-file='.$dump, $config['database']];
                $env = [];
            } elseif ($driver === 'pgsql') {
                $command = ['pg_dump', '--no-owner', '--no-privileges', '--host='.$config['host'], '--port='.$config['port'], '--username='.$config['username'], '--file='.$dump, $config['database']];
                $env = ['PGPASSWORD' => (string) $config['password']];
            } else {
                throw new \RuntimeException('Sauvegarde disponible pour MySQL/MariaDB et PostgreSQL.');
            }
            $process = new Process($command, null, $env, null, 600);
            $process->run();
            if (! $process->isSuccessful() || ! is_file($dump) || filesize($dump) === 0) {
                throw new \RuntimeException('Export SQL échoué. Vérifiez le client natif, sa version et les accès à la base.');
            }
            $zip = new ZipArchive;
            if ($zip->open($temporary.'/backup.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new \RuntimeException('Impossible de créer l’archive.');
            }
            $zip->addFile($dump, 'database.sql');
            $hashes = ['database.sql' => hash_file('sha256', $dump)];
            if (! is_file(base_path('.env'))) {
                throw new \RuntimeException('Fichier .env absent : sauvegarde de la configuration impossible.');
            }
            $zip->addFile(base_path('.env'), 'configuration.env');
            $hashes['configuration.env'] = hash_file('sha256', base_path('.env'));
            foreach (File::allFiles(storage_path('app')) as $file) {
                if ($file->isLink() || str_starts_with($file->getRealPath(), $directory.'/')) {
                    continue;
                }
                $name = 'storage/'.$file->getRelativePathname();
                $zip->addFile($file->getRealPath(), $name);
                $hashes[$name] = hash_file('sha256', $file->getRealPath());
            }
            $zip->addFromString('metadata.json', json_encode(['format' => 1, 'driver' => $driver, 'database' => $config['database'], 'created_at' => now()->toIso8601String(), 'sha256' => $hashes], JSON_THROW_ON_ERROR));
            $zip->close();
            $target = $directory.'/digicompta-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.digibak';
            BackupArchive::encrypt($temporary.'/backup.zip', $target, $key);
            BackupArchive::decrypt($target, $temporary.'/verify.zip', $key);
            if (! hash_equals(hash_file('sha256', $temporary.'/backup.zip'), hash_file('sha256', $temporary.'/verify.zip'))) {
                throw new \RuntimeException('Échec de vérification de la sauvegarde.');
            }
            $this->info('Sauvegarde chiffrée vérifiée : '.$target);
            $this->line('Conservez une copie hors serveur et la clé séparément. Aucune rotation automatique ne supprime les sauvegardes.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            if ($target) {
                @unlink($target);
            }
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if ($temporary) {
                File::deleteDirectory($temporary);
            }
        }
    }
}
