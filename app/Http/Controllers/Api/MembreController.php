<?php

// ──────────────────────────────────────────────────────────────
// app/Http/Controllers/Api/MembreController.php
// ──────────────────────────────────────────────────────────────
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Membre;
use App\Models\MembreRegistre;
use App\Models\Tontine;
use App\Services\{TontineCalcService, CotisationService, ReglementAbandon, SanctionsRetard, Versement};
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class MembreController extends Controller
{
    public function __construct(
        private TontineCalcService $calc,
        private CotisationService  $cotisationService
    ) {}

    // ──────────────────────────────────────────────────────────
    // GET /membres
    // ──────────────────────────────────────────────────────────
    public function index(Request $request): JsonResponse
    {
        $query = Membre::withCount(['cotisations', 'sanctions', 'distributions']);

        // ?annee=2026 : le registre de cette année, avec les numéros qu'on y portait.
        $annee = $request->filled('annee') ? (int) $request->annee : null;
        if ($annee) {
            $query->inscritsEn($annee)->with(['registres' => fn ($r) => $r->where('annee', $annee)]);
        } else {
            // Par défaut : les membres de l'année en cours (et ceux déjà réinscrits pour la suivante).
            $query->where('annee_registre', '>=', now()->year);
        }

        if ($request->filter === 'actifs')     $query->actifs();
        if ($request->filter === 'abandonnes') $query->abandonnes();

        if ($request->search) {
            $q = $request->search;
            $query->where(fn($q2) => $q2
                ->where('nom', 'like', "%$q%")
                ->orWhere('num_registre', $q)
            );
        }

        $perPage   = min((int) ($request->per_page ?? 200), 500); // max 500
        $paginated = $query->orderBy('num_registre')->paginate($perPage);
        $paginated->getCollection()->transform(fn($m) => $this->formatMembre($m, $annee));
        if ($annee) {
            $paginated->setCollection($paginated->getCollection()->sortBy('num_registre')->values());
        }

        return response()->json($paginated->toArray() + ['annee_registre' => $this->calc->anneeRegistre()]);
    }

    // ──────────────────────────────────────────────────────────
    // POST /membres
    //
    // CORRECTION :
    // 1. On force is_active=true et a_abandonne=false dans $data
    //    pour que la DB ait bien ces valeurs dès le create()
    //    (ne pas dépendre du default de la migration)
    // 2. On appelle genererPourMembre() APRÈS save pour que
    //    le membre existe bien en DB
    // 3. genererPourMembre() ne filtre plus sur is_active →
    //    le nouveau membre est toujours traité
    // ──────────────────────────────────────────────────────────
 public function store(Request $request): JsonResponse
{
    $data = $request->validate([
        'nom'        => 'required|string|max:255',
        'telephone'  => 'required|string',
        'adresse'    => 'nullable|string',
        'profession' => 'required|string',
        'tontine_id' => 'required_without:montant_libre|exists:tontines,id',
        'montant_libre' => 'sometimes|integer|min:100|max:10000000',
        'frequence'  => 'sometimes|in:hebdo,mensuel',
    ]);

    // ── Vérification doublon par nom (insensible à la casse) ──
    // Le membre trouvé est renvoyé pour que l'app propose de le réinscrire.
    $existant = Membre::whereRaw('LOWER(nom) = ?', [mb_strtolower($data['nom'])])->first();

    if ($existant) {
        $annee = $this->calc->anneeRegistre();
        $message = match (true) {
            (bool) $existant->a_abandonne => "{$existant->nom} a abandonné : il ne peut pas être réinscrit.",
            $existant->annee_registre >= $annee => "{$existant->nom} est déjà inscrit au registre $annee (N° {$existant->num_registre}).",
            default => "{$existant->nom} est déjà membre : réinscrivez-le pour $annee.",
        };
        return response()->json([
            'message'         => $message,
            'errors'          => ['nom' => [$message]],
            'membre_existant' => $this->formatMembre($existant->load('tontine')),
        ], 422);
    }
    $data = $this->avecTontine($data);

    $data['annee_registre']   = $this->calc->anneeRegistre();
    $data['num_registre']     = MembreRegistre::prochainNumero($data['annee_registre']);
    $data['date_inscription'] = now()->toDateString();
    $data['is_active']        = true;
    $data['a_abandonne']      = false;
    $data['cree_par']         = $request->user()->id;

    $membre = Membre::create($data);
    $membre->load('tontine');

    $this->cotisationService->genererPourMembre($membre->id);

    return response()->json($this->formatMembre($membre->fresh()->load('tontine')), 201);
}

    // ──────────────────────────────────────────────────────────
    // GET /membres/{membre}
    // ──────────────────────────────────────────────────────────
 public function show(Membre $membre): JsonResponse
    {
        $this->cotisationService->genererPourMembre($membre->id);

        $membre->load([
            'tontine',   // ← NOUVEAU
            'cotisations'   => fn($q) => $q->where('annee', $membre->anneeCycle())->orderBy('num_semaine', 'desc'),
            'sanctions'     => fn($q) => $q->orderBy('date_sanction', 'desc'),
            'distributions' => fn($q) => $q->orderBy('date_distribution', 'desc'),
            'complements',
        ]);

        $cotisations = $membre->cotisations->map(fn($c) => [
            'id'          => $c->id,
            'num_semaine' => (int) $c->num_semaine,
            'date_samedi' => $c->date_samedi
                ? Carbon::parse($c->date_samedi)->format('d/m/Y')
                : null,
            'montant'     => (int) $c->montant,
            'annee'       => (int) $c->annee,
            'statut'      => $c->statut,
            'paye'        => $c->statut === 'paye',
        ]);

        $sanctions = $membre->sanctions->map(fn($s) => [
            'id'            => $s->id,
            'motif'         => $s->motif,
            'montant'       => (int) $s->montant,
            'statut'        => $s->statut,
            'etat'          => $s->etat,
            'notes'         => $s->notes,
            'date_sanction' => Carbon::parse($s->date_sanction)->format('d/m/Y'),
        ]);

        $distributions = $membre->distributions->map(fn($d) => [
            'id'                => $d->id,
            'montant'           => (int) $d->montant,
            'note'              => $d->note,
            'signee'            => $d->signe_le !== null,
            'date_distribution' => Carbon::parse($d->date_distribution)->format('d/m/Y'),
        ]);

        return response()->json([
            'membre' => array_merge($this->formatMembre($membre), [
                'cotisations'   => $cotisations,
                'sanctions'     => $sanctions,
                'distributions' => $distributions,
            ]),
            'semaines_payees'  => $membre->semaines_cotisees,
            'total_cotise'     => $membre->total_cotise_cfa,
            'eligible_moto'    => $membre->est_eligible_moto,
            'perd_argent'      => $membre->perd_argent_si_abandon,
            'semaine_courante' => $this->calc->semaineCourante(),
            'prelevement'      => $this->prelevementDuCycle($membre),
            'reglement_abandon' => app(ReglementAbandon::class)->calculer($membre),
        ]);
    }

    private function prelevementDuCycle(Membre $membre): ?array
    {
        $b = $membre->benefices()->where('annee', $membre->anneeCycle())->first();

        return $b ? [
            'montant' => (int) $b->montant_benefice,
            'date'    => $b->date_prelevement?->format('d/m/Y'),
        ] : null;
    }

    // ──────────────────────────────────────────────────────────
    // PUT /membres/{membre}
    // ──────────────────────────────────────────────────────────
  // ── PUT /membres/{membre} — MODIFIÉ ──────────────────────────
public function update(Request $request, Membre $membre): JsonResponse
{
    $data = $request->validate([
        'nom'        => 'sometimes|string|max:255',
        'telephone'  => 'sometimes|string',
        'adresse'    => 'nullable|string',
        'profession' => 'sometimes|string',
        'is_active'  => 'sometimes|boolean',
        'tontine_id' => 'sometimes|exists:tontines,id', // ← AJOUT
        'montant_libre' => 'sometimes|integer|min:100|max:10000000',
        'frequence'  => 'sometimes|in:hebdo,mensuel',
    ]);

    $membre->update($this->avecTontine($data));

    // Recharge la tontine si elle a changé
    $membre->fresh()->load('tontine');

    return response()->json($this->formatMembre($membre->fresh()->load('tontine')));
}

    // ──────────────────────────────────────────────────────────
    // DELETE /membres/{membre}
    // SoftDelete — le nom reste dans l'historique
    // ──────────────────────────────────────────────────────────
    public function destroy(Membre $membre): JsonResponse
    {
        $membre->delete();
        return response()->json(['message' => 'Membre supprimé.']);
    }

    // ──────────────────────────────────────────────────────────
    // POST /membres/{membre}/abandonner
    // ──────────────────────────────────────────────────────────
    public function abandonner(Membre $membre): JsonResponse
    {
        if ($membre->a_abandonne) {
            return response()->json(['message' => 'Déjà marqué abandonné.'], 422);
        }

        $membre->update(['a_abandonne' => true, 'is_active' => false, 'abandonne_le' => now()]);
        app(SanctionsRetard::class)->apresAbandon($membre);
        $membre->refresh();

        return response()->json([
            'membre'              => $this->formatMembre($membre),
            'perd_argent'         => $membre->perd_argent_si_abandon,
            'reglement'           => app(ReglementAbandon::class)->calculer($membre),
            'total_cotise'        => $membre->total_cotise_cfa,
            'seuil_abandonnement' => TontineCalcService::SEUIL_ABANDON,
            'message'             => $membre->perd_argent_si_abandon
                ? 'Membre marqué abandonné. Perd son argent (< 50 000 CFA cotisés).'
                : 'Membre marqué abandonné. Peut récupérer son dû.',
        ]);
    }

    // ──────────────────────────────────────────────────────────
    // POST /membres/{membre}/reactiver
    // ──────────────────────────────────────────────────────────
    public function reactiver(Membre $membre): JsonResponse
    {
        $membre->update(['a_abandonne' => false, 'is_active' => true, 'abandonne_le' => null]);

        // Génère les semaines manquantes maintenant qu'il est réactivé
        // (sans filtre is_active — le membre vient d'être mis à jour)
        $this->cotisationService->genererPourMembre($membre->id);

        return response()->json($this->formatMembre($membre->fresh()));
    }

    // ──────────────────────────────────────────────────────────
    // GET /membres/{membre}/historique
    // ──────────────────────────────────────────────────────────
    public function historique(Membre $membre): JsonResponse
    {
        $this->cotisationService->genererPourMembre($membre->id);

        $semaineCourante = $this->calc->semaineCourante();
        $annee           = (int) now()->year;

        $cotisationsDB = $membre->cotisations()
            ->where('annee', $annee)
            ->whereBetween('num_semaine', [1, $semaineCourante])
            ->get()
            ->keyBy('num_semaine');

        $debut = app(Versement::class)->premiereSemaineDue($membre, $annee);
        $historique = collect($debut <= $semaineCourante ? range($debut, $semaineCourante) : [])
            ->map(function ($sem) use ($cotisationsDB, $annee) {
                $cot  = $cotisationsDB->get($sem);
                $paye = $cot?->statut === 'paye';

                return [
                    'semaine'       => $sem,
                    'date_samedi'   => $this->calc->dateSamedi($sem, $annee)->format('d/m/Y'),
                    'paye'          => $paye,
                    'montant'       => $paye ? (int) ($cot?->montant ?? TontineCalcService::MONTANT_HEBDO) : (int) ($cot?->montant ?? 0),
                    'statut'        => in_array($cot?->statut, ['paye', 'partiel'], true) ? $cot->statut : 'impaye',
                    'cotisation_id' => $cot?->id,
                ];
            })
            ->sortByDesc('semaine')
            ->values();

        $nbPayees = $historique->where('paye', true)->count();

        return response()->json([
            'membre'           => $membre->only(['id', 'nom', 'telephone', 'num_registre']),
            'semaine_debut'    => $this->calc->premierSamediJanvier()->format('d/m/Y'),
            'semaine_courante' => $semaineCourante,
            'semaines_payees'  => $nbPayees,
            'total_paye'       => $nbPayees * TontineCalcService::MONTANT_HEBDO,
            'historique'       => $historique,
        ]);
    }

    // ──────────────────────────────────────────────────────────
    // GET /membres/{membre}/pdf
    // ──────────────────────────────────────────────────────────
    public function exportPdf(Membre $membre): \Illuminate\Http\Response
    {
        $membre->load(['cotisations', 'sanctions', 'distributions']);

        $pdf = app('dompdf.wrapper')->loadView('pdf.membre', [
            'membre'          => $membre,
            'semaines_payees' => $membre->semaines_cotisees,
            'total_cotise'    => $membre->total_cotise_cfa,
            'date_generation' => now()->format('d/m/Y à H:i'),
        ]);

       $filename = "membre-{$membre->num_registre}-{$membre->nom}-" . now()->format('dmY') . ".pdf";
       return $pdf->download($filename);
    }

    /** POST /membres/{membre}/reinscrire : un ancien membre entre au registre de la nouvelle année, sa fiche et son historique gardés. */
    public function reinscrire(Request $request, Membre $membre): JsonResponse
    {
        $data = $request->validate([
            'tontine_id'    => 'sometimes|exists:tontines,id',
            'montant_libre' => 'sometimes|integer|min:100|max:10000000',
            'frequence'     => 'sometimes|in:hebdo,mensuel',
        ]);
        $annee = $this->calc->anneeRegistre();

        if ($membre->a_abandonne) {
            return response()->json(['message' => 'Ce membre a abandonné : il ne peut pas être réinscrit.'], 422);
        }
        if ($membre->annee_registre >= $annee) {
            return response()->json(['message' => "Ce membre est déjà inscrit pour $annee."], 422);
        }

        DB::transaction(function () use ($membre, $data, $annee) {
            $membre->fill($this->avecTontine($data) + [
                'annee_registre'   => $annee,
                'num_registre'     => MembreRegistre::prochainNumero($annee),
                'date_inscription' => now()->toDateString(),
                'is_active'        => true,
            ])->save();
            $membre->registres()->create([
                'annee' => $annee, 'num_registre' => $membre->num_registre,
                'tontine_id' => $membre->tontine_id, 'date_inscription' => $membre->date_inscription,
            ]);
        });

        return response()->json($this->formatMembre($membre->fresh()->load('tontine')));
    }

    /** Montant saisi à la main : on reprend la tontine de ce montant, ou on en crée une hors de la liste. */
    private function avecTontine(array $data): array
    {
        if (isset($data['montant_libre'])) {
            $montant = (int) $data['montant_libre'];
            $tontine = Tontine::where('montant', $montant)->orderByDesc('is_active')->first()
                ?? Tontine::create([
                    'montant' => $montant, 'nom' => 'Montant libre ' . number_format($montant, 0, ',', ' ') . ' F',
                    'categorie' => 'petits', 'is_active' => false,
                ]);
            $data['tontine_id'] = $tontine->id;
        }
        unset($data['montant_libre']);

        return $data;
    }

    // ──────────────────────────────────────────────────────────
    // Helper : format uniforme pour Flutter (dates en dd/MM/yyyy)
    // ──────────────────────────────────────────────────────────
  private function formatMembre(Membre $m, ?int $annee = null): array
{
    return [
        'id'                          => $m->id,
        'num_registre'                => $annee ? ($m->registres->first()?->num_registre ?? $m->num_registre) : $m->num_registre,
        'annee_registre'              => (int) $m->annee_registre,
        'peut_reinscrire'             => ! $m->a_abandonne && $m->annee_registre < $this->calc->anneeRegistre(),
        'nom'                         => $m->nom,
        'telephone'                   => $m->telephone ?? '',
        'adresse'                     => $m->adresse   ?? '',
        'profession'                  => $m->profession ?? '',
        'is_active'                   => (bool) $m->is_active,
        'a_abandonne'                 => (bool) $m->a_abandonne,
        'date_inscription'            => $m->date_inscription
            ? Carbon::parse($m->date_inscription)->format('d/m/Y')
            : '',
        'semaines_cotisees'           => $m->semaines_cotisees,
        'total_cotise_cfa'            => $m->total_cotise_cfa,
        // ── AJOUT CRITIQUE — sans ça Flutter calcule duVersTontine = 0 ──
        'total_distributions_recues'  => $m->total_distributions_recues,
        // ── Calculs pré-faits (redondants mais utiles au frontend) ────────
        'total_preleve'               => $m->total_preleve,
        // Solde de la tontine de l'année en cours (chaque cycle se règle à part).
        'solde'                       => $solde = $m->soldeDuCycle(),
        'du_vers_tontine'             => max(0, -$solde['net']),
        'credit_vers_membre'          => max(0, $solde['net']),
        'solde_net'                   => $solde['net'],
        // ─────────────────────────────────────────────────────────────────
        'est_eligible_moto'           => $m->est_eligible_moto,
        'perd_argent_si_abandon'      => $m->perd_argent_si_abandon,
        'montant_cotisation'          => $m->montant_cotisation,
        'frequence'                   => $m->frequence ?? 'hebdo',
        'tontine_id'                  => $m->tontine_id,
        'tontine' => $m->tontine ? [
            'id'        => $m->tontine->id,
            'nom'       => $m->tontine->nom,
            'categorie' => $m->tontine->categorie,
            'montant'   => $m->tontine->montant,
        ] : null,
    ];
}
}