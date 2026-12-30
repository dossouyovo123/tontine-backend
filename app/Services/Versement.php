<?php

namespace App\Services;

use App\Models\Membre;
use Carbon\Carbon;

/**
 * Ordre dans lequel un versement libre remplit les semaines (à partir du cycle 2026) :
 * d'abord la semaine choisie (le mois entier pour un salarié), puis les retards du plus récent au plus ancien,
 * puis l'avance jusqu'à la semaine 52.
 */
class Versement
{
    const PREMIER_CYCLE_LIBRE = 2026;
    const DERNIERE_SEMAINE = 52;

    public function __construct(private TontineCalcService $calc) {}

    /** @return int[] */
    public function ordre(Membre $membre, int $annee, int $semaine): array
    {
        if ($annee < self::PREMIER_CYCLE_LIBRE) {
            return [$semaine];
        }

        $debut = $this->semaineInscription($membre, $annee);
        if ($debut > self::DERNIERE_SEMAINE) {
            return [];
        }

        $semaine = max($semaine, $debut);
        $mois = $membre->frequence === 'mensuel' ? $this->semainesDuMois($annee, $semaine) : [$semaine];
        $debutMois = max(min($mois), $debut);
        $finMois = max($mois);

        return array_values(array_unique([
            ...range($semaine, $debutMois),
            ...range($semaine, $finMois),
            ...range($debutMois, $debut),
            ...range($finMois, self::DERNIERE_SEMAINE),
        ]));
    }

    /** Semaines dont le samedi tombe dans le même mois que celui de $semaine. */
    public function semainesDuMois(int $annee, int $semaine): array
    {
        $mois = $this->calc->dateSamedi($semaine, $annee)->month;

        return array_values(array_filter(range(1, self::DERNIERE_SEMAINE),
            fn ($s) => $this->calc->dateSamedi($s, $annee)->month === $mois));
    }

    public function estDernierSamediDuMois(int $annee, int $semaine): bool
    {
        return $semaine === max($this->semainesDuMois($annee, $semaine));
    }

    /** Avant le cycle 2026, l'ancienne règle s'applique : toutes les semaines sont dues. */
    public function premiereSemaineDue(Membre $membre, int $annee): int
    {
        return $annee < self::PREMIER_CYCLE_LIBRE ? 1 : $this->semaineInscription($membre, $annee);
    }

    /** Premier samedi dû par le membre dans l'année. */
    public function semaineInscription(Membre $membre, int $annee): int
    {
        $premier = $this->calc->premierSamediJanvier($annee)->startOfDay();
        $inscription = $membre->date_inscription ? Carbon::parse($membre->date_inscription)->startOfDay() : null;

        if (! $inscription || $inscription->lte($premier)) {
            return 1;
        }

        $jours = (int) $premier->diffInDays($inscription);

        // Inscrit après le samedi de la semaine 52 : il ne doit rien cette année (53 = aucune semaine).
        return min(self::DERNIERE_SEMAINE + 1, intdiv($jours + 6, 7) + 1);
    }
}
