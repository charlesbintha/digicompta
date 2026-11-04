<?php

namespace App\Console\Commands;

use App\Support\BackupArchive;
use Illuminate\Console\Command;
use ZipArchive;

class RestoreBackupCommand extends Command
{
    protected $signature = 'digi:restore-backup {archive} {directory : Nouveau répertoire privé vide} {--key-file= : Clé originale de sauvegarde}';

    protected $description = 'Vérifier et restaurer les fichiers d’une sauvegarde sans écraser la base active';

    public function handle(): int
    {
        $working = null;
        try {
            $destination = BackupArchive::privateDirectory($this->argument('directory'));
            if (count(scandir($destination)) !== 2) {
                throw new \RuntimeException('Le répertoire de restauration doit être vide.');
            }
            $working = $destination.'/.restore.zip';
            BackupArchive::decrypt($this->argument('archive'), $working, BackupArchive::key((string) $this->option('key-file')));
            $zip = new ZipArchive;
            if ($zip->open($working, ZipArchive::CHECKCONS) !== true) {
                throw new \RuntimeException('Archive invalide.');
            }
            $metadata = json_decode($zip->getFromName('metadata.json'), true, 512, JSON_THROW_ON_ERROR);
            if (($metadata['format'] ?? null) !== 1 || empty($metadata['sha256']['database.sql']) || empty($metadata['sha256']['configuration.env'])) {
                throw new \RuntimeException('Métadonnées invalides.');
            }
            // Validate all entries before writing any restored data.
            foreach ($metadata['sha256'] as $name => $expected) {
                if (str_contains($name, '..') || str_contains($name, '\\') || str_starts_with($name, '/') || ! preg_match('~^(database\.sql|configuration\.env|storage/.+)$~D', $name)) {
                    throw new \RuntimeException('Chemin de restauration interdit.');
                }
                $stream = $zip->getStream($name);
                if (! $stream) {
                    throw new \RuntimeException('Fichier manquant.');
                }
                $context = hash_init('sha256');
                hash_update_stream($context, $stream);
                fclose($stream);
                if (! hash_equals($expected, hash_final($context))) {
                    throw new \RuntimeException('Intégrité du fichier incorrecte.');
                }
            }
            foreach ($metadata['sha256'] as $name => $expected) {
                $target = $destination.'/'.$name;
                if (! is_dir(dirname($target))) {
                    mkdir(dirname($target), 0700, true);
                }
                $source = $zip->getStream($name);
                $output = fopen($target, 'xb');
                chmod($target, 0600);
                stream_copy_to_stream($source, $output);
                fclose($source);
                fclose($output);
            }
            $zip->close();
            $this->info('Restauration vérifiée dans : '.$destination);
            $this->line('Base active inchangée. Importez database.sql dans une base vide '.$metadata['driver'].' et conservez configuration.env (APP_KEY originale) pour la reprise.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if ($working) {
                @unlink($working);
            }
        }
    }
}
