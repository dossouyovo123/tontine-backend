<?php

namespace App\Services;

use App\Models\Cotisation;
use App\Models\CotisationVersement;
use Carbon\Carbon;
use App\Models\Membre;

/**
 * Après 10 semaines de suite sans cotiser, les sanctions impayées du membre sont mises de côté (hors des totaux) :
 * elles reviennent s'il paie, et sont annulées pour de bon quand l'admin le marque abandonné.
 */
class SanctionsRetard
{
    const SEUIL = 10;

    public function __construct(private Versement $versement, private TontineCalcService $calc) {}

    public function semainesSansPayer(Membre $membre, int $annee, int $semaine): int
    {
        $dernierePayee = (int) Cotisation::where('membre_id', $membre->id)->where('annee', $annee)
            ->where('num_semaine', '<=', $semaine)->whereIn('statut', ['paye', 'partiel'])
            ->max('num_semaine');
        // Le versement libre couvre d'abord les plus vieilles semaines : la date du dernier versement compte aussi.
        $dernierVersement = CotisationVersement::actifs()
            ->whereHas('cotisation', fn ($q) => $q->where('membre_id', $membre->id))
            ->max('encaisse_le');
        if ($dernierVersement) {
            $dernierePayee = max($dernierePayee, $this->semaineDe(Carbon::parse($dernierVersement), $annee));
        }

        return max(0, $semaine - max($dernierePayee, $this->versement->premiereSemaineDue($membre, $annee) - 1));
    }

    private function semaineDe(Carbon $date, int $annee): int
    {
        $debut = $this->calc->premierSamediJanvier($annee);
        if ($date->year < $annee || $date->lt($debut)) {
            return 0;
        }

        return min(Versement::DERNIERE_SEMAINE, intdiv((int) $debut->diffInDays($date), 7) + 1);
    }

    public function mettreDeCote(Membre $membre): void
    {
        $this->impayees($membre)->whereNull('mise_de_cote_le')->update(['mise_de_cote_le' => now()]);
    }

    public function apresPaiement(Membre $membre): void
    {
        $this->impayees($membre)->whereNotNull('mise_de_cote_le')->update(['mise_de_cote_le' => null]);
    }

    public function apresAbandon(Membre $membre): void
    {
        $this->impayees($membre)->whereNotNull('mise_de_cote_le')->update(['annulee_le' => now()]);
    }

    private function impayees(Membre $membre)
    {
        return $membre->sanctions()->where('motif', 'retard_cotisation')
            ->where('statut', 'en_attente')->whereNull('annulee_le');
    }
}
