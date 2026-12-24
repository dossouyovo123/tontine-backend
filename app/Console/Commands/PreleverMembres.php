<?php

namespace App\Console\Commands;

use App\Models\Membre;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PreleverMembres extends Command
{
    // Le cycle 2026 garde la règle V1 (prélèvement manuel en fin de cycle).
    const PREMIER_CYCLE_AUTO = 2027;
    const SEMAINES_AVANT_PRELEVEMENT = 4;

    protected $signature = 'tontine:prelever
                            {--dry-run : Affiche les prélèvements sans les créer}';

    protected $description = 'Prélève une mise par membre et par cycle, dès 4 semaines payées.';

    public function handle(): int
    {
        $annee = (int) now()->year;
        $isDry = (bool) $this->option('dry-run');

        $this->info("=== Prélèvement automatique — cycle $annee ===");

        if ($annee < self::PREMIER_CYCLE_AUTO) {
            $this->info('Cycle géré par le prélèvement manuel de fin de cycle.');
            return self::SUCCESS;
        }

        $membres = Membre::with('tontine')
            ->where('is_active', true)
            ->where('a_abandonne', false)
            ->whereNotNull('tontine_id')
            ->whereDoesntHave('benefices', fn ($q) => $q->where('annee', $annee))
            ->withCount(['cotisations as semaines_payees' => fn ($q) => $q
                ->where('annee', $annee)->where('statut', 'paye')])
            ->withSum(['cotisations as total_paye' => fn ($q) => $q
                ->where('annee', $annee)->where('statut', 'paye')], 'montant')
            ->get()
            ->filter(fn ($m) => $m->semaines_payees >= self::SEMAINES_AVANT_PRELEVEMENT);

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
                    'notes'            => 'Prélèvement automatique après 4 semaines payées',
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
