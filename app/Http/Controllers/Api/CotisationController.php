<?php

// ──────────────────────────────────────────────────────────────
// app/Http/Controllers/Api/CotisationController.php
// ──────────────────────────────────────────────────────────────
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Cotisation, CotisationVersement, Membre};
use App\Services\{Audit, TontineCalcService, CotisationService, Prelevement, SanctionsRetard, Versement};
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;

class CotisationController extends Controller
{
    public function __construct(
        private TontineCalcService $calc,
        private CotisationService  $cotisationService,
        private Versement          $versement,
    ) {}

    // ──────────────────────────────────────────────────────────
    // GET /cotisations?annee=2026
    // Liste globale — TOUTES les cotisations (payées ET impayées)
    // Génère les semaines manquantes avant de lire
    // ──────────────────────────────────────────────────────────
    public function index(Request $request): JsonResponse
    {
        $this->cotisationService->genererSemainesManquantes();

        $annee = (int) ($request->annee ?? now()->year);

        $cotisations = Cotisation::with('membre')
            ->where('annee', $annee)
            ->orderBy('membre_id')
            ->orderBy('num_semaine')
            ->get();

        return response()->json([
            'annee'       => $annee,
            'cotisations' => $cotisations,
            'total'       => $cotisations->count(),
        ]);
    }

    // ──────────────────────────────────────────────────────────
    // GET /cotisations/semaine/{semaine?}?annee=2026
    // Statut de TOUS les membres actifs pour une semaine donnée
    // ──────────────────────────────────────────────────────────
    public function semaine(Request $request, int $semaine = null): JsonResponse
    {
        $this->cotisationService->genererSemainesManquantes();

        $semaine = $semaine ?? $this->calc->semaineCourante();
        $annee   = (int) ($request->annee ?? now()->year);

        $membres = Membre::with('tontine')
            ->where('is_active', true)
            ->where('a_abandonne', false)
            ->inscritsEn($annee)
            ->get();

        // Indexer les cotisations par membre_id pour un accès O(1)
        $cotisations = Cotisation::with('encaissePar:id,nom')
            ->where('num_semaine', $semaine)
            ->where('annee', $annee)
            ->get()
            ->keyBy('membre_id');

        // Semaines déjà payées d'avance après la semaine affichée, par membre.
        $avances = Cotisation::where('annee', $annee)
            ->where('num_semaine', '>', $semaine)
            ->where('statut', 'paye')
            ->get(['membre_id', 'num_semaine'])
            ->groupBy('membre_id')
            ->map(fn ($c) => $c->pluck('num_semaine')->all());

        // Semaines d'avant celle affichée : ce qui n'est pas soldé, depuis l'inscription, est en retard.
        $avant = Cotisation::where('annee', $annee)
            ->where('num_semaine', '<', $semaine)
            ->whereIn('statut', ['paye', 'partiel'])
            ->get(['membre_id', 'num_semaine', 'statut', 'montant'])
            ->groupBy('membre_id')
            ->map(fn ($c) => $c->keyBy('num_semaine'));

        $mois = $this->versement->semainesDuMois($annee, $semaine);
        $duMois = Cotisation::where('annee', $annee)->whereIn('num_semaine', $mois)
            ->whereIn('membre_id', $membres->where('frequence', 'mensuel')->pluck('id'))
            ->get()->groupBy('membre_id');

        $liste = $membres->map(function ($m) use ($cotisations, $avances, $avant, $semaine, $annee, $mois, $duMois) {
            $cot = $cotisations->get($m->id);
            if (! $cot?->montant && $semaine < $this->versement->premiereSemaineDue($m, $annee)) {
                // Semaine d'avant l'inscription : rien à encaisser.
                return ['membre_id' => $m->id, 'nom' => $m->nom, 'telephone' => $m->telephone, 'statut' => 'non_du',
                    'paye' => false, 'montant_paye' => 0, 'reste' => 0, 'cotisation_id' => null, 'avance_jusqu_a' => null,
                    'retards' => [], 'retards_restes' => []];
            }
            $avance = null;
            for ($s = $semaine + 1; in_array($s, $avances->get($m->id, []), true); $s++) {
                $avance = $s;
            }

            $retards = collect($this->versement->ordre($m, $annee, $semaine))
                ->filter(fn ($s) => $s < $semaine)->sort()
                ->mapWithKeys(fn ($s) => [$s => $this->resteSemaine($avant->get($m->id)?->get($s), $m->montant_cotisation)])
                ->filter();

            return [
                'membre_id'     => $m->id,
                'nom'           => $m->nom,
                'telephone'     => $m->telephone,
                'cotisation_id' => $cot?->id,                     // nécessaire pour l'annulation Flutter
                'statut'        => $cot?->statut ?? 'impaye',
                'paye'          => $cot?->statut === 'paye',
                'montant_paye'  => $cot && $cot->statut !== 'impaye' ? $cot->montant : 0,
                'reste'         => $cot?->statut === 'paye' ? 0 : $m->montant_cotisation - ($cot?->statut === 'partiel' ? $cot->montant : 0),
                // Permet aux autres admins de voir le paiement avant de tenter un doublon.
                'encaisse_par'  => $cot?->statut === 'paye' ? $cot->encaissePar?->nom : null,
                'encaisse_a'    => $cot?->statut === 'paye' && $cot->encaisse_le
                    ? $cot->encaisse_le->timezone(config('tontine.timezone'))->format('H:i')
                    : null,
                'avance_jusqu_a' => $avance,
                'retards'        => $retards->keys()->all(),
                'retards_restes' => $retards->values()->all(), // reste dû de chaque semaine, dans le même ordre
                'frequence'      => $m->frequence ?? 'hebdo',
                'reste_du_mois'  => $m->frequence === 'mensuel'
                    ? collect($mois)->filter(fn ($s) => $s >= $this->versement->premiereSemaineDue($m, $annee))
                        ->sum(fn ($s) => $this->resteSemaine($duMois->get($m->id)?->firstWhere('num_semaine', $s), $m->montant_cotisation))
                    : null,
            ];
        });

        return response()->json([
            'semaine'          => $semaine,
            'annee'            => $annee,
            'semaine_courante' => $this->calc->semaineCourante(),
            'membres'          => $liste,
        ]);
    }

    // ──────────────────────────────────────────────────────────
    // POST /cotisations/encaisser
    // Encaisse une semaine pour un membre.
    //
    // LOGIQUE :
    // - La ligne existe déjà (générée en 'impaye') → updateOrCreate la passe à 'paye'
    // - La ligne n'existe pas encore → updateOrCreate la crée en 'paye'
    // - Contrainte unique (membre_id, num_semaine, annee) → jamais de doublon
    // ──────────────────────────────────────────────────────────
public function encaisser(Request $request): JsonResponse
{
    $data = $request->validate([
        'membre_id'   => 'required|exists:membres,id',
        'num_semaine' => 'required|integer|between:1,52',
        'annee'       => 'sometimes|integer|min:2020|max:2100',
        'montant'     => 'sometimes|integer|min:1',
    ]);

    $annee   = (int) ($data['annee'] ?? now()->year);
    $semaine = (int) $data['num_semaine'];
    $membre  = Membre::with('tontine')->findOrFail($data['membre_id']);
    if (! $membre->estInscritEn($annee)) {
        return response()->json(['message' => "Ce membre n'est pas inscrit pour $annee : réinscrivez-le d'abord."], 422);
    }
    $mise    = $membre->montant_cotisation;
    $admin   = $request->user();
    $ordre   = $this->versement->ordre($membre, $annee, $semaine);

    // Verrou sur les lignes du membre : deux admins qui encaissent le même membre au même instant ne font pas de doublon.
    $morceaux = DB::transaction(function () use ($data, $membre, $annee, $semaine, $mise, $admin, $ordre) {
        $lignes = Cotisation::with('encaissePar')
            ->where('membre_id', $membre->id)
            ->where('annee', $annee)
            ->lockForUpdate()
            ->get()
            ->keyBy('num_semaine');

        if ($lignes->get($semaine)?->statut === 'paye') {
            abort(response()->json(['message' => $this->messageDejaEncaisse($lignes->get($semaine))], 409));
        }

        $restes = collect($ordre)
            ->mapWithKeys(fn ($s) => [$s => $this->resteSemaine($lignes->get($s), $mise)])
            ->filter();
        if ($restes->isEmpty()) {
            abort(response()->json([
                'message' => "{$membre->nom} est à jour jusqu'à la semaine ".Versement::DERNIERE_SEMAINE." : il n'y a plus rien à encaisser.",
            ], 409));
        }
        $montant = $data['montant'] ?? $this->montantParDefaut($membre, $annee, $semaine, $restes);
        $maximum = $restes->sum();

        if ($montant > $maximum) {
            abort(response()->json($annee < Versement::PREMIER_CYCLE_LIBRE ? [
                'message' => 'Le reste à payer pour cette semaine est de '.Audit::montantFr($maximum).' F.',
                'reste'   => $maximum,
            ] : [
                'message' => 'Le maximum possible est de '.Audit::montantFr($maximum).' F (jusqu\'à la semaine 52).',
                'maximum' => $maximum,
            ], 422));
        }

        $lot      = (string) Str::uuid();
        $morceaux = [];
        foreach ($restes as $s => $reste) {
            if ($montant <= 0) {
                break;
            }
            $verse = min($reste, $montant);
            $montant -= $verse;

            $cotisation = $lignes->get($s) ?? new Cotisation([
                'membre_id' => $membre->id, 'num_semaine' => $s, 'annee' => $annee,
            ]);
            $total = ($cotisation->statut === 'partiel' ? $cotisation->montant : 0) + $verse;
            $cotisation->fill([
                'date_samedi'  => $this->calc->dateSamedi($s, $annee)->toDateString(),
                'montant'      => $total,
                'statut'       => $total >= $mise ? 'paye' : 'partiel',
                'encaisse_par' => $admin->id,
                'encaisse_le'  => now(),
            ])->save();
            $cotisation->versements()->create([
                'lot' => $lot, 'montant' => $verse, 'encaisse_par' => $admin->id, 'encaisse_le' => now(),
            ]);

            $morceaux[] = ['cotisation' => $cotisation, 'verse' => $verse];
        }

        return $morceaux;
    });

    $membre->refresh();
    $total = array_sum(array_column($morceaux, 'verse'));
    $semaines = array_map(fn ($m) => $m['cotisation']->num_semaine, $morceaux);
    Audit::log('encaissement',
        count($morceaux) === 1
            ? "{$membre->nom} · semaine {$semaines[0]}".($morceaux[0]['cotisation']->statut === 'partiel'
                ? ' · partiel '.Audit::montantFr($morceaux[0]['cotisation']->montant).' / '.Audit::montantFr($mise).' F'
                : '')
            : "{$membre->nom} · ".Audit::semaines($semaines),
        $morceaux[0]['cotisation'], $total);

    $prelevement = Prelevement::apresPaiement($membre, $annee);
    app(SanctionsRetard::class)->apresPaiement($membre);
    $principal = collect($morceaux)->first(fn ($m) => $m['cotisation']->num_semaine === $semaine) ?? $morceaux[0];

    return response()->json(array_merge($this->formatSemaine($principal['cotisation'], $mise), [
        'verse'       => $total,
        'repartition' => array_map(fn ($m) => $this->formatSemaine($m['cotisation'], $mise) + ['verse' => $m['verse']], $morceaux),
        'membre'      => [
            'id'                 => $membre->id,
            'nom'                => $membre->nom,
            'semaines_cotisees'  => $membre->semaines_cotisees,
            'total_cotise_cfa'   => $membre->total_cotise_cfa,
            'est_eligible_moto'  => $membre->est_eligible_moto,
            'montant_cotisation' => $mise,
        ],
        'prelevement' => $prelevement ? ['montant' => $prelevement->montant_benefice] : null,
    ]), 201);
}

/** Un salarié paie par défaut tout ce qui reste de son mois (4 ou 5 samedis), les autres une semaine. */
private function montantParDefaut(Membre $membre, int $annee, int $semaine, $restes): ?int
{
    if ($membre->frequence === 'mensuel') {
        $duMois = $restes->only($this->versement->semainesDuMois($annee, $semaine))->sum();
        if ($duMois > 0) {
            return $duMois;
        }
    }

    // Journalier : un seul jour par défaut ; l'admin saisit un autre montant s'il veut plus.
    if ($membre->frequence === 'journalier' && $restes->isNotEmpty()) {
        return min($membre->montant_journalier, $restes->first());
    }

    return $restes->first();
}

private function resteSemaine(?Cotisation $cotisation, int $mise): int
{
    return match ($cotisation?->statut) {
        'paye'    => 0,
        'partiel' => max(0, $mise - $cotisation->montant),
        default   => $mise,
    };
}

private function formatSemaine(Cotisation $cotisation, int $mise): array
{
    return [
        'id'          => $cotisation->id,
        'num_semaine' => $cotisation->num_semaine,
        'annee'       => $cotisation->annee,
        'date_samedi' => $cotisation->date_samedi?->format('d/m/Y'),
        'montant'     => $cotisation->montant,
        'reste'       => max(0, $mise - $cotisation->montant),
        'statut'      => $cotisation->statut,
        'paye'        => $cotisation->statut === 'paye',
    ];
}
    // ──────────────────────────────────────────────────────────
    // PUT /cotisations/{cotisation}/annuler
    // Annule un encaissement → statut 'impaye', montant 0
    // La ligne reste en DB (jamais supprimée)
    // ──────────────────────────────────────────────────────────
    public function annuler(Request $request, Cotisation $cotisation): JsonResponse
    {
        $admin = $request->user();

        if ($admin->estPrincipal()) {
            $request->validate(['motif' => 'required|string|min:3|max:255']);
        } elseif (! $this->peutAnnulerSonEncaissement($admin->id, $cotisation)) {
            return response()->json([
                'message' => "Vous ne pouvez annuler que vos propres encaissements, le jour même.",
            ], 403);
        }

        // On annule le dernier versement de la semaine, avec toutes les semaines qu'il a couvertes.
        $dernier = $cotisation->versements()->actifs()->latest('encaisse_le')->latest('id')->first();
        $mise    = $cotisation->membre->montant_cotisation;

        if ($dernier) {
            $plusRecent = CotisationVersement::actifs()
                ->whereHas('cotisation', fn ($q) => $q->where('membre_id', $cotisation->membre_id))
                ->latest('encaisse_le')->latest('id')
                ->first();
            if ($dernier->lot ? $plusRecent->lot !== $dernier->lot : $plusRecent->id !== $dernier->id) {
                return response()->json([
                    'message' => 'Annulez d\'abord le versement le plus récent (semaine '.$plusRecent->cotisation->num_semaine.').',
                ], 409);
            }
        }

        $morceaux = $dernier?->lot
            ? CotisationVersement::actifs()->with('cotisation')->where('lot', $dernier->lot)->get()
            : collect($dernier ? [$dernier->setRelation('cotisation', $cotisation)] : []);

        $touchees = DB::transaction(function () use ($morceaux, $cotisation, $mise, $admin, $request) {
            $touchees = collect([$cotisation->id => $cotisation]);
            foreach ($morceaux as $morceau) {
                $morceau->update(['annule_le' => now()]);
                $touchees->put($morceau->cotisation_id, $morceau->cotisation_id === $cotisation->id
                    ? $cotisation : $morceau->cotisation);
            }
            foreach ($touchees as $ligne) {
                $restant = (int) $ligne->versements()->actifs()->sum('montant');
                $ligne->update([
                    'montant'          => $restant,
                    'statut'           => $restant === 0 ? 'impaye' : ($restant >= $mise ? 'paye' : 'partiel'),
                    'annule_par'       => $admin->id,
                    'annule_le'        => now(),
                    'motif_annulation' => $request->input('motif'),
                ]);
            }

            return $touchees->values();
        });

        $membre = $cotisation->membre->fresh();
        Prelevement::apresAnnulation($membre, $cotisation->annee);

        $semaines = $touchees->pluck('num_semaine');
        Audit::log('annulation',
            "{$membre->nom} · ".Audit::semaines($semaines->all()),
            $cotisation, (int) $morceaux->sum('montant'), array_filter(['motif' => $request->input('motif')]));

        return response()->json(array_merge($this->formatSemaine($cotisation, $mise), [
            'message'     => $cotisation->statut === 'impaye' ? 'Cotisation remise en impayé' : 'Dernier versement annulé',
            'repartition' => $touchees->map(fn ($c) => $this->formatSemaine($c, $mise))->all(),
            'membre'      => [
                'id'                => $membre->id,
                'semaines_cotisees' => $membre->semaines_cotisees,
                'total_cotise_cfa'  => $membre->total_cotise_cfa,
            ],
        ]));
    }

    // ──────────────────────────────────────────────────────────
    // GET /membres/{membre}/cotisations
    // Toutes les cotisations d'un membre (payées ET impayées)
    //
    // FLUX :
    // 1. genererSemainesManquantes() assure que chaque semaine
    //    de 1 à semaine courante existe en DB avec statut 'impaye'
    // 2. On lit toutes les lignes depuis la DB — plus besoin de reconstruction côté Flutter
    // ──────────────────────────────────────────────────────────
    public function parMembre(Membre $membre): JsonResponse
    {
        // Génère les semaines manquantes AVANT de lire
        $this->cotisationService->genererSemainesManquantes(now()->year, $membre->id);

        $annee = (int) now()->year;

        $cotisations = $membre->cotisations()
            ->select(['id', 'membre_id', 'num_semaine', 'annee', 'montant', 'statut', 'date_samedi'])
            ->where('annee', $annee)
            ->where(fn ($q) => $q->where('statut', '!=', 'impaye')
                ->orWhere('num_semaine', '>=', $this->versement->premiereSemaineDue($membre, $annee)))
            ->orderByDesc('num_semaine')
            ->get()
            ->map(fn($c) => [
                'id'          => $c->id,
                'num_semaine' => (int) $c->num_semaine,
                'annee'       => (int) $c->annee,
                'montant'     => (int) $c->montant,
                'statut'      => $c->statut,
                'paye'        => $c->statut === 'paye',
                'date_samedi' => $c->date_samedi
                    ? \Carbon\Carbon::parse($c->date_samedi)->format('d/m/Y')
                    : null,
            ]);

        $payees = $cotisations->where('paye', true);

        return response()->json([
            'membre'      => $membre->only(['id', 'nom', 'num_registre']),
            'cotisations' => $cotisations->values(), // toutes semaines (payées + impayées)
            'total_paye'  => $payees->sum('montant'),
            'nb_semaines' => $payees->count(),
        ]);
    }

    private function peutAnnulerSonEncaissement(int $adminId, Cotisation $cotisation): bool
    {
        $tz = config('tontine.timezone');

        $dernier = $cotisation->versements()->actifs()->latest('encaisse_le')->latest('id')->first();

        // Seul le dernier versement est annulé : il doit être le sien, et du jour même.
        return in_array($cotisation->statut, ['paye', 'partiel'], true)
            && $dernier?->encaisse_par === $adminId
            && $dernier->encaisse_le->timezone($tz)->isSameDay(now($tz));
    }

    private function messageDejaEncaisse(Cotisation $cotisation): string
    {
        $quand = ($cotisation->encaisse_le ?? $cotisation->updated_at)->timezone(config('tontine.timezone'));
        $par   = $cotisation->encaissePar ? " par {$cotisation->encaissePar->nom}" : '';

        return "Déjà encaissé{$par} le {$quand->format('d/m/Y')} à {$quand->format('H:i')}.";
    }
}