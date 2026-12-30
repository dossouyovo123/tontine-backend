<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Cotisation, CotisationVersement, Membre, Sanction};
use App\Services\{TontineCalcService, Versement};
use Carbon\Carbon;
use Illuminate\Http\{JsonResponse, Request};

class PointSamediController extends Controller
{
    public function __construct(private TontineCalcService $calc, private Versement $versement) {}

    // GET /cotisations/point/{semaine}?annee=2027 : qui a cotisé, qui a été sanctionné, qui manque.
    public function show(Request $request, int $semaine): JsonResponse
    {
        abort_unless($semaine >= 1 && $semaine <= Versement::DERNIERE_SEMAINE, 422, 'La semaine doit être entre 1 et 52.');
        $annee = (int) ($request->validate(['annee' => 'sometimes|integer|min:2020|max:2100'])['annee'] ?? now()->year);

        $tz     = config('tontine.timezone');
        $samedi = Carbon::parse($this->calc->dateSamedi($semaine, $annee)->toDateString(), $tz);
        [$debut, $fin] = $this->periode($samedi, $semaine, $annee);

        $membres = Membre::with(['tontine', 'registres' => fn ($r) => $r->where('annee', $annee)])->get()->keyBy('id');
        $lignes  = Cotisation::where('annee', $annee)->where('num_semaine', $semaine)->get()->keyBy('membre_id');
        $recus   = CotisationVersement::actifs()->with('cotisation:id,membre_id,num_semaine')
            ->whereHas('cotisation', fn ($q) => $q->where('annee', $annee))
            ->whereBetween('encaisse_le', [$debut->copy()->utc(), $fin->copy()->utc()])
            ->get()->groupBy('cotisation.membre_id');
        $payesLe = CotisationVersement::actifs()->whereIn('cotisation_id', $lignes->pluck('id'))
            ->groupBy('cotisation_id')->selectRaw('cotisation_id, max(encaisse_le) as le')->pluck('le', 'cotisation_id');

        $cotisants = $absents = [];
        foreach ($membres as $id => $m) {
            $ligne  = $lignes->get($id);
            $statut = $ligne?->statut ?? 'impaye';
            $verses = $recus->get($id);

            if ($verses || $statut === 'paye') {
                $le = $verses ? null : ($payesLe[$ligne->id] ?? null);
                $cotisants[] = $this->identite($m) + [
                    'montant'  => (int) $verses?->sum('montant'),
                    'semaines' => $verses
                        ? $verses->groupBy('cotisation.num_semaine')->sortKeys()
                            ->map(fn ($v, $s) => ['num_semaine' => (int) $s, 'montant' => (int) $v->sum('montant')])->values()
                        : [],
                    'statut'   => $statut,
                    // Semaine payée un autre jour (avance ou saisie tardive) : l'argent n'est pas dans ce total.
                    'paye_le'  => $le ? Carbon::parse($le, 'UTC')->timezone($tz)->format('d/m/Y') : null,
                ];
            } elseif ($this->devait($m, $annee, $semaine, $samedi)) {
                $absents[] = $this->identite($m) + [
                    'reste'     => $m->montant_cotisation - ($statut === 'partiel' ? $ligne->montant : 0),
                    'frequence' => $m->frequence ?? 'hebdo',
                ];
            }
        }

        $sanctions = Sanction::whereIn('membre_id', $membres->keys())
            ->whereDate('date_sanction', '>=', $debut->toDateString())
            ->whereDate('date_sanction', '<=', $fin->toDateString())
            ->get();
        $sanctionnes = $sanctions->map(fn ($s) => $this->identite($membres[$s->membre_id]) + [
            'motif'   => $s->motif,
            'montant' => (int) $s->montant,
            'statut'  => $s->statut,
            'etat'    => $s->etat,
        ]);
        $comptees = $sanctions->filter(fn ($s) => $s->etat === null);

        return response()->json([
            'semaine'             => $semaine,
            'annee'               => $annee,
            'date_samedi'         => $samedi->format('d/m/Y'),
            'cotisants'           => collect($cotisants)->sortBy('num_registre')->values(),
            'total_cotise'        => array_sum(array_column($cotisants, 'montant')),
            'sanctionnes'         => $sanctionnes->sortBy('num_registre')->values(),
            'total_sanctions'     => (int) $comptees->sum('montant'),
            'sanctions_calculees' => now()->gte($samedi->copy()->addDay()->setTime(8, 0)),
            'non_cotisants'       => collect($absents)->sortBy('num_registre')->values(),
        ]);
    }

    /** Du samedi au vendredi suivant ; la première et la dernière semaine vont jusqu'aux bords de l'année. */
    private function periode(Carbon $samedi, int $semaine, int $annee): array
    {
        return [
            $semaine === 1 ? $samedi->copy()->startOfYear() : $samedi->copy()->startOfDay(),
            $semaine === Versement::DERNIERE_SEMAINE
                ? $samedi->copy()->setDate($annee, 12, 31)->endOfDay()
                : $samedi->copy()->addDays(6)->endOfDay(),
        ];
    }

    private function devait(Membre $m, int $annee, int $semaine, Carbon $samedi): bool
    {
        $registre = $m->registres->first();
        if (! $registre) {
            return false;
        }
        $parti = $m->a_abandonne
            ? ! $m->abandonne_le || $m->abandonne_le->lte($samedi->copy()->endOfDay())
            : ! $m->is_active;

        // Une réinscription change la date d'inscription du membre : celle du registre vaut pour l'année demandée.
        $inscrit = (clone $m)->forceFill(['date_inscription' => $registre->date_inscription ?? $m->date_inscription]);

        return ! $parti && $semaine >= $this->versement->premiereSemaineDue($inscrit, $annee);
    }

    private function identite(Membre $m): array
    {
        return [
            'membre_id'    => $m->id,
            'nom'          => $m->nom,
            'num_registre' => (int) ($m->registres->first()?->num_registre ?? $m->num_registre),
        ];
    }
}
