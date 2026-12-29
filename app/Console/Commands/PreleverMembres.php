<?php

namespace App\Console\Commands;

use App\Models\Membre;
use App\Services\Prelevement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PreleverMembres extends Command
{
    protected $signature = 'tontine:prelever
                            {--dry-run : Affiche les prélèvements sans les créer}';

    protected $description = 'Rattrape le prélèvement des membres payés mais pas encore prélevés.';

    public function handle(): int
    {
        $annee = (int) now()->year;
        $isDry = (bool) $this->option('dry-run');

        $this->info("=== Prélèvement automatique — cycle $annee ===");

        if ($annee < Prelevement::PREMIER_CYCLE_AUTO) {
            $this->info('Cycle géré par le prélèvement manuel de fin de cycle.');
            return self::SUCCESS;
        }

        $membres = Membre::with('tontine')
            ->where('is_active', true)
            ->where('a_abandonne', false)
            ->whereNotNull('tontine_id')
            ->inscritsEn($annee)
            ->whereDoesntHave('benefices', fn ($q) => $q->where('annee', $annee))
            ->withCount(['cotisations as semaines_payees' => fn ($q) => $q
                ->where('annee', $annee)->where('statut', 'paye')])
            ->withSum(['cotisations as total_paye' => fn ($q) => $q
                ->where('annee', $annee)->where('statut', 'paye')], 'montant')
            ->get()
            ->filter(fn ($m) => $m->semaines_payees >= 1);

        $date  = now()->toDateString();
        $crees = 0;

        foreach ($membres as $membre) {
            $montant = $membre->tontine->montant;

            if (!$isDry) {
                // insertOrIgnore : la contrainte unique (membre, année) protège d'un double passage concurrent.
                $crees += DB::table('benefices')->insertOrIgnore([
                    'membre_id'        => $membre->id,
                    'annee'            => $annee,
                    'total_cotise'     => (int) $membre->total_paye,
                    'montant_benefice' => $montant,
                    'date_prelevement' => $date,
                    'notes'            => 'Prélèvement automatique (rattrapage)',
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }

            $this->line(" → Membre #{$membre->id} — prélèvement $montant F");
        }

        $this->newLine();
        $this->info($isDry
            ? "[DRY-RUN] {$membres->count()} prélèvement(s) à effectuer."
            : "Prélèvements créés : $crees");

        return self::SUCCESS;
    }
}
