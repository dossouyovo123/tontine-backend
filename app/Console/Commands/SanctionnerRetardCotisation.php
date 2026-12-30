<?php

namespace App\Console\Commands;

use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Sanction;
use App\Services\{ReglementAbandon, SanctionsRetard, TontineCalcService, Versement};
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SanctionnerRetardCotisation extends Command
{
    protected $signature   = 'tontine:sanctionner-retard
                                {--dry-run : Affiche les sanctions sans les créer}
                                {--semaine= : Numéro de semaine ciblée (défaut: semaine courante)}';

    protected $description = 'Applique automatiquement une sanction 300 CFA pour chaque membre qui n\'a pas cotisé.';

    public function __construct(private TontineCalcService $calc, private Versement $versement, private SanctionsRetard $retards)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $isDry   = $this->option('dry-run');
        $annee   = (int) now()->year;

        $semaine = $this->option('semaine')
            ? (int) $this->option('semaine')
            : $this->calc->semaineCourante();

        $this->info("=== Sanction retard cotisation — Semaine $semaine / $annee ===");
        if ($isDry) {
            $this->warn('[DRY-RUN] Aucune sanction ne sera créée.');
        }

        // 1. Membres actifs
        $membres = Membre::where('is_active', true)
            ->where('a_abandonne', false)
            ->inscritsEn($annee) // un membre non réinscrit cette année n'est pas sanctionné
            ->pluck('id');

        if ($membres->isEmpty()) {
            $this->info('Aucun membre actif trouvé.');
            return self::SUCCESS;
        }

        // 2. Membres qui ont déjà payé (Correction ici : on utilise toArray)
        $dejaPayes = Cotisation::where('num_semaine', $semaine)
            ->where('annee', $annee)
            ->where('statut', 'paye')
            ->pluck('membre_id')
            ->toArray(); 

        // 3. Membres impayés (Correction ici : in_array pour chercher dans le tableau)
        $membresImpaye = $membres->reject(fn($id) => in_array($id, $dejaPayes));

        if ($membresImpaye->isEmpty()) {
            $this->info('Tous les membres ont cotisé. Aucune sanction nécessaire.');
            return self::SUCCESS;
        }

        $this->info("{$membresImpaye->count()} membre(s) n'ont pas cotisé.");

        $dateSanction = now()->toDateString();
        $created      = 0;
        $skipped      = 0;

        foreach ($membresImpaye as $membreId) {
            $membre = Membre::find($membreId);
            if ($semaine < $this->versement->premiereSemaineDue($membre, $annee)) {
                continue;
            }
            if ($membre->frequence === 'mensuel') {
                // Une seule sanction, au dernier samedi de son mois, si le mois n'est pas soldé ; jamais pour le seul 1er samedi de l'année.
                if ($semaine === 1 || ! $this->versement->estDernierSamediDuMois($annee, $semaine) || $this->moisPaye($membre, $annee, $semaine)) {
                    continue;
                }
            }
            $sansPayer = $this->retards->semainesSansPayer($membre, $annee, $semaine);
            if ($membre->frequence !== 'mensuel' && $sansPayer > SanctionsRetard::SEUIL) {
                $this->abandonAuto($membre, $isDry);
                continue;
            }

            $exists = Sanction::where('membre_id',    $membreId)
                ->where('motif',       'retard_cotisation')
                ->where('auto_genere', true)
                ->whereYear('date_sanction', $annee)
                ->whereBetween('date_sanction', [
                    $this->calc->dateSamedi($semaine, $annee)->copy()->addDay(),
                    $this->calc->dateSamedi($semaine, $annee)->copy()->addDays(7),
                ])
                ->exists();

            if ($exists) {
                $skipped++;
                continue;
            }

            if (!$isDry) {
                DB::transaction(function () use ($membreId, $dateSanction) {
                    Sanction::create([
                        'membre_id'     => $membreId,
                        'motif'         => 'retard_cotisation',
                        'montant'       => Sanction::montantPourMotif('retard_cotisation'),
                        'statut'        => 'en_attente',
                        'notes'         => 'Sanction automatique — absence de cotisation le samedi',
                        'date_sanction' => $dateSanction,
                        'auto_genere'   => true,
                    ]);
                });
            }
            if (! $isDry && $membre->frequence !== 'mensuel' && $sansPayer >= SanctionsRetard::SEUIL) {
                $this->retards->mettreDeCote($membre);
                $this->abandonAuto($membre, $isDry);
            }
            $created++;
            $this->line(" → Membre #$membreId — sanction 300  créée");
        }

        $this->newLine();
        $this->info("Sanctions créées  : $created");
        $this->info("Doublons ignorés  : $skipped");

        return self::SUCCESS;
    }

    // Règlement 2027 : 10 semaines de suite sans cotiser valent abandon (l'admin peut le réactiver).
    private function abandonAuto(Membre $membre, bool $isDry): void
    {
        if ($isDry || now()->lt(Carbon::parse(ReglementAbandon::DEBUT))) {
            return;
        }
        $this->retards->abandonner($membre);
        $this->line(" → Membre #{$membre->id} classé abandonné (" . SanctionsRetard::SEUIL . ' semaines sans cotiser)');
    }

    private function moisPaye(Membre $membre, int $annee, int $semaine): bool
    {
        $dues = array_filter($this->versement->semainesDuMois($annee, $semaine),
            fn ($s) => $s >= $this->versement->premiereSemaineDue($membre, $annee));

        return Cotisation::where('membre_id', $membre->id)->where('annee', $annee)
            ->whereIn('num_semaine', $dues)->where('statut', 'paye')->count() === count($dues);
    }
}
