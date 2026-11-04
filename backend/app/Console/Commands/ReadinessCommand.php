<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReadinessCommand extends Command
{
    protected $signature = 'digi:check-readiness';

    protected $description = 'Contrôler sans afficher de secrets les prérequis production et la configuration Wave';

    public function handle(): int
    {
        $checks = [
            'Debug désactivé' => ! config('app.debug'),
            'URL publique HTTPS' => str_starts_with(config('app.url'), 'https://'),
            'Cookies de session sécurisés' => (bool) config('session.secure'),
            'Sessions chiffrées' => (bool) config('session.encrypt'),
            'Répertoires Laravel accessibles en écriture' => is_writable(storage_path('framework')) && is_writable(base_path('bootstrap/cache')),
        ];
        try {
            DB::select('select 1');
            $checks['Connexion base de données'] = true;
            $checks['Migrations appliquées'] = ! count(array_diff(array_keys(app('migrator')->getMigrationFiles(database_path('migrations'))), app('migration.repository')->getRan()));
        } catch (\Throwable) {
            $checks['Connexion et migrations'] = false;
        }
        foreach ($checks as $label => $ok) {
            $this->line(($ok ? 'OK — ' : 'À CORRIGER — ').$label);
        }
        $wave = config('services.wave');
        $this->line('Wave : '.($wave['enabled'] ? 'activation demandée' : 'désactivé'));
        $this->line('Clé Wave : '.(! empty($wave['key']) ? 'présente' : 'manquante'));
        $this->line('Secret webhook : '.(! empty($wave['webhook_secret']) ? 'présent' : 'manquant'));
        $this->line('Webhook à enregistrer : '.rtrim(config('app.url'), '/').'/api/v1/webhooks/wave');
        $this->line('Aucun paiement ni message n’est envoyé par ce contrôle. Un paiement réel contrôlé reste nécessaire avant commercialisation.');

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }
}
