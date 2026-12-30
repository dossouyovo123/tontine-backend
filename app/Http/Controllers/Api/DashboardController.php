<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Membre, Cotisation, Sanction, Distribution, Complement,Benefice, Depense};
use App\Services\{TontineCalcService, Versement};
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __construct(private TontineCalcService $calc, private Versement $versement) {}

    public function index(): JsonResponse
    {
        $semaine    = $this->calc->semaineCourante();
        $annee      = now()->year;
        $dateSamedi = $this->calc->dateSamedi($semaine, $annee)->format('d/m/Y');

        // ── CORRECTION CRITIQUE ──────────────────────────────────
        // On récupère UNE SEULE FOIS le compte des actifs pour éviter
        // toute désynchronisation entre les deux utilisations.
        $totalActifs = (int) Membre::actifs()->count();

        // Nombre de membres qui ont DÉJÀ payé cette semaine
         $nbPayes = (int) Cotisation::where('cotisations.num_semaine', $semaine)
                                   ->where('cotisations.annee', $annee)
                                   ->where('cotisations.statut', 'paye')
                                   ->join('membres', 'membres.id', '=', 'cotisations.membre_id')
                                   ->whereNull('membres.deleted_at')
                                   ->count();

        // Membres actifs qui N'ONT PAS encore payé → jamais négatif
        $payesIds = Cotisation::where('num_semaine', $semaine)->where('annee', $annee)
            ->where('statut', 'paye')->pluck('membre_id')->all();
        // Un salarié a jusqu'au 1er samedi du mois suivant : il n'est pas en retard dans la semaine.
        $nbRetard = Membre::actifs()->where('frequence', '!=', 'mensuel')->whereNotIn('id', $payesIds)->get()
            ->filter(fn ($m) => $semaine >= $this->versement->premiereSemaineDue($m, $annee))
            ->count();

        // Montant collecté cette semaine
$collecte = (int) Cotisation::where('cotisations.num_semaine', $semaine)
                             ->where('cotisations.annee', $annee)
                             ->where('cotisations.statut', 'paye')
                             ->join('membres', 'membres.id', '=', 'cotisations.membre_id')
                             ->whereNull('membres.deleted_at') // ← exclut les soft-deleted
                             ->sum('cotisations.montant');
                             
        // ── Sanctions décomposées ─────────────────────────────────
        // Le bilan de l'accueil est celui de la tontine de l'année : chaque cycle se règle à part.
        $sanctTotal     = (int) Sanction::comptees()->whereYear('date_sanction', $annee)->sum('montant');
        $sanctEncaisse  = (int) Sanction::where('statut', 'paye')->whereYear('date_sanction', $annee)->sum('montant');
        $sanctEnAttente = $sanctTotal - $sanctEncaisse;
        $totalBenefices = (int) Benefice::where('annee', $annee)->sum('montant_benefice');
        $totalDepenses  = (int) Depense::whereYear('date_depense', $annee)->sum('montant');
        return response()->json([
            'semaine_courante' => $semaine,
            'date_samedi'      => $dateSamedi,
            'evolution'        => $this->evolution($semaine, $annee),

            'membres' => [
                // Le registre de l'année : un membre déjà inscrit pour l'an prochain n'y compte pas encore.
                'total'     => (int) Membre::inscritsEn($annee)->count(),
                'actifs'    => $totalActifs,
                'inactifs'  => (int) Membre::inscritsEn($annee)->where('is_active', false)
                                           ->where('a_abandonne', false)->count(),
                'abandonnes'=> (int) Membre::inscritsEn($annee)->abandonnes()->count(),
            ],

            // ── CLÉS EXPLICITES AVEC TYPES INT ────────────────────
            // Flutter fait safeInt(cot['payes']), cot['retard'], cot['collecte']
            // On s'assure que chaque valeur est bien un entier (pas un string)
            'cotisations_semaine' => [
                'payes'    => $nbPayes,    // int
                'retard'   => $nbRetard,   // int, max(0, actifs - payés)
                'collecte' => $collecte,   // int
            ],

        'totaux' => [
    // ← CORRIGÉ : exclut les membres supprimés
    'cotisations' => (int) Cotisation::join('membres', 'membres.id', '=', 'cotisations.membre_id')
                                      ->whereNull('membres.deleted_at')
                                      ->where('cotisations.annee', $annee)
                                      ->whereIn('cotisations.statut', ['paye', 'partiel'])
                                      ->sum('cotisations.montant'),

    // Distributions — pas de soft-delete sur les distributions
    'distributions' => (int) Distribution::whereYear('date_distribution', $annee)->sum('montant'),

    'sanctions'            => $sanctTotal,
    'sanctions_encaisse'   => $sanctEncaisse,
    'sanctions_en_attente' => $sanctEnAttente,
],

            'complements' => [
                'en_attente'    => (int) Complement::where('statut', 'en_attente')->count(),
                'approuves'     => (int) Complement::where('statut', 'approuve')->count(),
                'moto_attribuee'=> (int) Complement::where('statut', 'moto_attribuee')->count(),
           
                ],
                'benefices' => [
                 'total'      => $totalBenefices,
               'nb_membres' => (int) Benefice::where('annee', $annee)->count(),
                 ],
            'depenses' => [
            'total'      => $totalDepenses,
           'nb_depenses'=> (int) Depense::whereYear('date_depense', $annee)->count(),
                ],
        
                ]);
    }

    public function statsCotisations(): JsonResponse
    {
        $semaine    = $this->calc->semaineCourante();
        $parSemaine = Cotisation::where('annee', now()->year)
            ->where('statut', 'paye')
            ->selectRaw('num_semaine, COUNT(*) as nb_membres, SUM(montant) as total')
            ->groupBy('num_semaine')
            ->orderBy('num_semaine')
            ->get()
            ->map(fn($r) => [
                'num_semaine' => (int) $r->num_semaine,
                'nb_membres'  => (int) $r->nb_membres,
                'total'       => (int) $r->total,
                'date_samedi' => $this->calc->dateSamedi($r->num_semaine)->format('d/m/Y'),
            ]);

        return response()->json([
            'semaine_courante' => $semaine,
            'par_semaine'      => $parSemaine,
            'total_annee'      => (int) Cotisation::where('annee', now()->year)->sum('montant'),
        ]);
    }

    public function statsSanctions(): JsonResponse
    {
        $annee     = now()->year;
        $total     = (int) Sanction::comptees()->whereYear('date_sanction', $annee)->sum('montant');
        $encaisse  = (int) Sanction::where('statut', 'paye')->whereYear('date_sanction', $annee)->sum('montant');
        return response()->json([
            'total'      => $total,
            'encaisse'   => $encaisse,
            'en_attente' => $total - $encaisse,
            'par_motif'  => Sanction::comptees()->whereYear('date_sanction', $annee)->selectRaw('motif, COUNT(*) as nb, SUM(montant) as total')
                ->groupBy('motif')->get(),
        ]);
    }

    public function statsMembres(): JsonResponse
    {
        return response()->json([
            'total'          => (int) Membre::count(),
            'actifs'         => (int) Membre::actifs()->count(),
            'eligibles_moto' => (int) Membre::actifs()->get()
                ->filter(fn($m) => $m->semaines_cotisees >= TontineCalcService::SEUIL_ELIGIBILITE)
                ->count(),
        ]);
    }

    /** Argent reçu sur les 8 dernières semaines (semaines partielles comprises), de la plus ancienne à la courante. */
    private function evolution(int $semaine, int $annee): array
    {
        $debut = max(1, $semaine - 7);
        $parSemaine = Cotisation::where('annee', $annee)
            ->whereBetween('num_semaine', [$debut, $semaine])
            ->whereIn('statut', ['paye', 'partiel'])
            ->groupBy('num_semaine')
            ->selectRaw('num_semaine, sum(montant) as total')
            ->pluck('total', 'num_semaine');

        return collect(range($debut, $semaine))
            ->map(fn ($s) => ['semaine' => $s, 'montant' => (int) ($parSemaine[$s] ?? 0)])
            ->all();
    }
}
