<?php

namespace App\Console\Commands;

use App\Models\Distribution;
use App\Services\TontineCalcService;
use App\Services\Versement;
use Illuminate\Console\Command;

/** Les photos de cartes CIP sont gardées jusqu'à un an après la fin du cycle de la distribution (consentement du reçu). */
class PurgerCartesCip extends Command
{
    protected $signature = 'tontine:purger-cartes-cip';

    protected $description = 'Delete CIP card photos one year after the end of their cycle';

    public function handle(TontineCalcService $calc): int
    {
        $purgees = 0;
        Distribution::whereNotNull('cip_membre')->orWhereNotNull('cip_temoin')->orWhereNotNull('cip_temoin2')
            ->each(function (Distribution $d) use ($calc, &$purgees) {
                $annee = $d->date_distribution->year;
                if (now()->lt($calc->dateSamedi(Versement::DERNIERE_SEMAINE, $annee)->addYear()->startOfDay())) {
                    return;
                }
                $d->effacerCartesCip();
                $d->save();
                $purgees++;
            });

        $this->info("$purgees distribution(s) purged.");

        return self::SUCCESS;
    }
}
