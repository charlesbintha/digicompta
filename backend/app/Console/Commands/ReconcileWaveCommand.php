<?php

namespace App\Console\Commands;

use App\Support\WavePayments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileWaveCommand extends Command
{
    protected $signature = 'digi:wave-reconcile {--limit=50 : Nombre maximal de paiements à vérifier} {--dry-run : Lister les références sans appeler Wave ni modifier les données}';

    protected $description = 'Vérifier les paiements Wave déjà engagés et récupérer les confirmations manquantes, sans créer de paiement';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if (! $limit) {
            $this->error('La limite doit être comprise entre 1 et 500.');

            return self::FAILURE;
        }
        if (! $this->option('dry-run') && ! WavePayments::enabled()) {
            $this->error('Wave est désactivé ou incomplet. Aucun appel effectué.');

            return self::FAILURE;
        }
        $orders = DB::table('subscription_orders')->where('status', 'pending')->whereNotNull('wave_reference')->orderBy('updated_at')->limit($limit)->get();
        $failed = false;
        foreach ($orders as $order) {
            if ($this->option('dry-run')) {
                $this->line('Commande #'.$order->id.' à vérifier.');

                continue;
            }
            try {
                if ($order->wave_session_id) {
                    $session = WavePayments::request('GET', '/'.rawurlencode($order->wave_session_id));
                } else {
                    $search = WavePayments::request('GET', '/search?client_reference='.rawurlencode($order->wave_reference));
                    if (count($search['result'] ?? []) !== 1) {
                        throw new \RuntimeException('Résultat ambigu');
                    }
                    $session = $search['result'][0];
                }
                $updated = WavePayments::apply($order->id, $session);
                DB::table('subscription_orders')->where('id', $order->id)->update(['updated_at' => now()]);
                $this->line('Commande #'.$order->id.' : '.$updated->status);
            } catch (\Throwable) {
                $failed = true;
                $this->warn('Commande #'.$order->id.' : vérification non concluante. Aucun nouveau paiement créé.');
            }
        }
        $this->info($orders->count().' commande(s) examinée(s). Aucun email ou notification envoyé.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
