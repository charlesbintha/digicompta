<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class DeployUiCommand extends Command
{
    protected $signature = 'digi:deploy-ui {directory : Paquet déjà transféré sur le serveur} {--public-dir= : Racine publique personnalisée, pour Hostinger notamment} {--sha256= : Empreinte de release.json obtenue à la construction}';

    protected $description = 'Déployer uniquement les assets vérifiés et basculer atomiquement le manifeste, sans toucher aux comptes ou à la base';

    public function handle(): int
    {
        $lock = null;
        $temporary = [];
        $originalPublic = public_path();
        try {
            if ($this->option('public-dir')) {
                $public = realpath($this->option('public-dir'));
                if (! $public || ! is_file($public.'/index.php') || ! is_file($public.'/build/manifest.json')) {
                    throw new \RuntimeException('Racine publique existante non reconnue.');
                }
                app()->usePublicPath($public);
            }
            $source = realpath($this->argument('directory'));
            $expected = (string) $this->option('sha256');
            if (! $source || ! preg_match('/^[0-9a-f]{64}$/D', $expected) || ! is_file($source.'/release.json') || ! hash_equals($expected, hash_file('sha256', $source.'/release.json'))) {
                throw new \RuntimeException('Empreinte de release.json incorrecte. Aucun changement effectué.');
            }
            $release = json_decode(file_get_contents($source.'/release.json'), true, 512, JSON_THROW_ON_ERROR);
            if (($release['format'] ?? null) !== 1 || empty($release['sha256']['manifest.json'])) {
                throw new \RuntimeException('Paquet incomplet.');
            }
            foreach ($release['sha256'] as $name => $hash) {
                if ($name !== 'manifest.json' && ! preg_match('~^assets/[A-Za-z0-9_-]+\.(js|css|woff2?|png|svg|jpe?g|webp)$~D', $name)) {
                    throw new \RuntimeException('Le paquet doit contenir uniquement des fichiers frontend.');
                }
                if (is_link($source.'/'.$name) || ! is_file($source.'/'.$name) || ! hash_equals($hash, hash_file('sha256', $source.'/'.$name))) {
                    throw new \RuntimeException('Fichier absent ou corrompu : '.$name);
                }
                $target = public_path('build/'.$name);
                if ($name !== 'manifest.json' && is_file($target) && ! hash_equals($hash, hash_file('sha256', $target))) {
                    throw new \RuntimeException('Un asset existant porte le même nom avec un contenu différent.');
                }
            }
            $manifest = json_decode(file_get_contents($source.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            if (empty($manifest['resources/js/app.jsx']['isEntry'])) {
                throw new \RuntimeException('Point d’entrée manquant.');
            }
            foreach ($manifest as $entry) {
                foreach ([$entry['file'], ...($entry['css'] ?? []), ...($entry['assets'] ?? [])] as $name) {
                    if (! isset($release['sha256'][$name])) {
                        throw new \RuntimeException('Asset référencé absent du paquet.');
                    }
                }
            }
            $lock = fopen(storage_path('framework/ui-deploy.lock'), 'c');
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('Un déploiement est déjà en cours.');
            }
            $current = public_path('build/manifest.json');
            if (is_file($current) && hash_equals($release['sha256']['manifest.json'], hash_file('sha256', $current))) {
                $this->info('Cette version est déjà active.');

                return self::SUCCESS;
            }
            if (! is_dir(public_path('build/assets'))) {
                mkdir(public_path('build/assets'), 0755, true);
            }
            foreach ($release['sha256'] as $name => $hash) {
                if ($name === 'manifest.json') {
                    continue;
                }
                $target = public_path('build/'.$name);
                $next = $target.'.next-'.bin2hex(random_bytes(4));
                $temporary[] = $next;
                if (! copy($source.'/'.$name, $next) || ! hash_equals($hash, hash_file('sha256', $next))) {
                    throw new \RuntimeException('Échec du transfert local.');
                }
                chmod($next, 0644);
                if (! rename($next, $target)) {
                    throw new \RuntimeException('Impossible d’installer un asset.');
                }
            }
            if (is_file($current)) {
                $backup = storage_path('app/private/ui-manifests');
                if (! is_dir($backup)) {
                    mkdir($backup, 0700, true);
                }
                $path = $backup.'/'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json';
                if (! copy($current, $path)) {
                    throw new \RuntimeException('Sauvegarde du manifeste impossible.');
                }
                $this->line('Ancien manifeste conservé : '.$path);
            }
            $next = $current.'.next';
            $temporary[] = $next;
            if (! copy($source.'/manifest.json', $next) || ! hash_equals($release['sha256']['manifest.json'], hash_file('sha256', $next))) {
                throw new \RuntimeException('Manifeste invalide.');
            }
            chmod($next, 0644);
            if (! rename($next, $current)) {
                throw new \RuntimeException('Bascule du manifeste impossible.');
            }
            $this->info('Interface publiée. Anciens assets conservés ; aucune donnée métier modifiée.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            app()->usePublicPath($originalPublic);
            foreach ($temporary as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }
}
