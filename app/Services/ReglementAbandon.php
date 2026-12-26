<?php

namespace App\Services;

use App\Models\Benefice;
use App\Models\Membre;
use Carbon\Carbon;

/**
 * Abandon à partir du 2 janvier 2027 (règlement, art. 11 et 12) : ce qui reste du cycle (cotisé − prélèvement
 * − distributions reçues) va pour un tiers à la caisse et deux tiers au membre, rendus un mois après la fin
 * de la tontine ; sous 50 000 F cotisés, le membre perd tout.
 */
class ReglementAbandon
{
    const DEBUT = '2027-01-02';

    public function __construct(private TontineCalcService $calc) {}

    public function calculer(Membre $membre): ?array
    {
        if (! $membre->a_abandonne || ! $membre->abandonne_le || $membre->abandonne_le->lt(Carbon::parse(self::DEBUT))) {
            return null;
        }

        $annee = $membre->abandonne_le->year;
        $cotise = (int) $membre->cotisations()->where('annee', $annee)->whereIn('statut', ['paye', 'partiel'])->sum('montant');
        $prelevement = (int) Benefice::where('membre_id', $membre->id)->where('annee', $annee)->value('montant_benefice');
        $distributions = (int) $membre->distributions()->whereYear('date_distribution', $annee)->sum('montant');
        $reste = max(0, $cotise - $prelevement - $distributions);
        $perdTout = $cotise < TontineCalcService::SEUIL_ABANDON;
        $partMembre = $perdTout ? 0 : intdiv($reste * 2, 3);

        return [
            'cotise'         => $cotise,
            'prelevement'    => $prelevement,
            'distributions'  => $distributions,
            'reste'          => $reste,
            'part_caisse'    => $reste - $partMembre,
            'part_membre'    => $partMembre,
            'perd_tout'      => $perdTout,
            'a_rendre_le'    => $this->calc->dateSamedi(Versement::DERNIERE_SEMAINE, $annee)->addMonthNoOverflow()->format('d/m/Y'),
        ];
    }
}
