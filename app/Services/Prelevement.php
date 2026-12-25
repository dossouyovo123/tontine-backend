<?php

namespace App\Services;

use App\Models\Benefice;
use App\Models\Membre;

/**
 * Prélèvement d'une mise par membre et par cycle, dès la première semaine payée.
 * Les cycles avant 2026 gardent la règle V1 (calcul manuel de fin de cycle).
 */
class Prelevement
{
    const PREMIER_CYCLE_AUTO = 2026;

    /** Crée le prélèvement du cycle s'il manque ; renvoie celui créé, sinon null. */
    public static function apresPaiement(Membre $membre, int $annee): ?Benefice
    {
        if (! self::eligible($membre, $annee) || self::semainesPayees($membre, $annee) === 0) {
            return null;
        }

        // createOrFirst : la contrainte unique (membre, année) protège d'un double encaissement concurrent.
        $benefice = Benefice::createOrFirst(
            ['membre_id' => $membre->id, 'annee' => $annee],
            [
                'total_cotise'     => (int) $membre->cotisations()->where('annee', $annee)->where('statut', 'paye')->sum('montant'),
                'montant_benefice' => $membre->tontine->montant,
                'date_prelevement' => now()->toDateString(),
                'notes'            => 'Prélèvement automatique au premier paiement',
            ],
        );

        return $benefice->wasRecentlyCreated ? $benefice : null;
    }

    /** Le premier paiement annulé n'a jamais eu lieu : le prélèvement non plus. */
    public static function apresAnnulation(Membre $membre, int $annee): void
    {
        if ($annee < self::PREMIER_CYCLE_AUTO || self::semainesPayees($membre, $annee) > 0) {
            return;
        }

        Benefice::where('membre_id', $membre->id)->where('annee', $annee)->get()->each->delete();
    }

    public static function eligible(Membre $membre, int $annee): bool
    {
        return $annee >= self::PREMIER_CYCLE_AUTO
            && $membre->is_active
            && ! $membre->a_abandonne
            && $membre->tontine !== null;
    }

    private static function semainesPayees(Membre $membre, int $annee): int
    {
        return $membre->cotisations()->where('annee', $annee)->where('statut', 'paye')->count();
    }
}
