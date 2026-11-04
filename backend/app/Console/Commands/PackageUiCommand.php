<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class PackageUiCommand extends Command
{
    protected $signature = 'digi:package-ui {directory : Nouveau dossier du paquet à transférer par SFTP}';

    protected $description = 'Préparer les fichiers frontend compilés avec leurs empreintes SHA-256';

    public function handle(): int
    {
        $directory = $this->argument('directory');
        if (file_exists($directory)) {
            $this->error('Choisissez un dossier qui n’existe pas encore.');

            return self::FAILURE;
        }
        $source = public_path('build');
        $manifest = json_decode(file_get_contents($source.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $files = ['manifest.json'];
        foreach ($manifest as $entry) {
            $files = [...$files, $entry['file'], ...($entry['css'] ?? []), ...($entry['assets'] ?? [])];
        }
        foreach (array_unique($files) as $name) {
            if ($name !== 'manifest.json' && ! preg_match('~^assets/[A-Za-z0-9_-]+\.(js|css|woff2?|png|svg|jpe?g|webp)$~D', $name)) {
                $this->error('Fichier de build non autorisé.');

                return self::FAILURE;
            }
            if (! is_file($source.'/'.$name) || is_link($source.'/'.$name)) {
                $this->error('Build incomplet.');

                return self::FAILURE;
            }
        }
        mkdir($directory, 0700, true);
        mkdir($directory.'/assets', 0700);
        $hashes = [];
        foreach (array_unique($files) as $name) {
            copy($source.'/'.$name, $directory.'/'.$name);
            $hashes[$name] = hash_file('sha256', $directory.'/'.$name);
        }
        file_put_contents($directory.'/release.json', json_encode(['format' => 1, 'sha256' => $hashes], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->info('Paquet prêt : '.$directory);
        $this->line('Empreinte de référence : '.hash_file('sha256', $directory.'/release.json'));
        $this->line('Transférez ce dossier par SFTP puis exécutez digi:deploy-ui avec cette empreinte. Aucun fichier privé inclus.');

        return self::SUCCESS;
    }
}
