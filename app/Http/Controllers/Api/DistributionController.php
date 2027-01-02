<?php
// ──────────────────────────────────────────────────────────────
// app/Http/Controllers/Api/DistributionController.php
//
// Logique métier :
//   • Le membre reçoit une distribution anticipée (avance).
//   • du_vers_tontine = distributions_recues + prélèvement − total_cotise  (si > 0)
//   • credit_vers_membre = total_cotise − prélèvement − distributions_recues  (si > 0)
//   • Le dû diminue AUTOMATIQUEMENT à chaque cotisation — aucune
//     saisie manuelle de remboursement n'est nécessaire ou permise.
//   • On ne peut distribuer que si le membre est actif.
//   • Pas de plafond de montant lié au "dû" : on verse ce qu'on veut
//     (le dû résultant sera calculé automatiquement).
// ──────────────────────────────────────────────────────────────
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Distribution, Membre};
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\JsonResponse;

class DistributionController extends Controller
{
    // ── GET /distributions ─────────────────────────────────────
 public function index(Request $request): JsonResponse
{
    // Accepte per_page depuis le client, plafonné à 5000 pour éviter les abus
    $perPage = min((int) ($request->per_page ?? 20), 5000);

    // Une tontine annuelle se règle à part : ne montrer que les distributions de l'année demandée.
    $annee = $request->validate(['annee' => 'sometimes|integer|min:2020|max:2100'])['annee'] ?? null;

    $distributions = Distribution::with([
            'membre' => fn($q) => $q->withTrashed()->with('tontine'),
        ])
        ->when($request->membre_id, fn($q, $id) => $q->where('membre_id', $id))
        ->when($annee, fn($q, $annee) => $q->whereYear('date_distribution', $annee))
        ->orderByDesc('date_distribution')
        ->paginate($perPage);

    $distributions->getCollection()->transform(fn($d) => $this->formatDistribution($d));

    return response()->json($distributions);
}
    // ── GET /distributions/soldes ──────────────────────────────
    /**
     * Retourne pour chaque membre actif :
     *   - du_vers_tontine  : ce que le membre doit à la tontine (avance reçue non couverte)
     *   - credit_vers_membre : ce que la tontine doit encore au membre
     *   - solde_net        : total_cotise − prélèvement − distributions_recues (peut être négatif)
     *
     * Trié par du_vers_tontine décroissant (membres les plus endettés en premier).
     */

public function soldes(Request $request): JsonResponse
{
    // Une tontine annuelle se règle à part : soldes de l'année demandée (en cours par défaut).
    $annee = (int) ($request->validate(['annee' => 'sometimes|integer|min:2020|max:2100'])['annee'] ?? now()->year);
    // Membres du registre de cette année (un membre non réinscrit n'appartient pas à la tontine suivante).
    $membres = Membre::where('is_active', true)->where('a_abandonne', false)->inscritsEn($annee)
        ->with(['tontine', 'registres' => fn ($r) => $r->where('annee', $annee)])
        ->get()
        ->map(function ($m) use ($annee) {
            $solde         = $m->soldeDuCycle($annee);
            $totalCotise   = $solde['cotise'];
            $totalDistrib  = $solde['recu'];

            return [
                'id'                          => $m->id,
                'num_registre'                => $m->registres->first()?->num_registre ?? $m->num_registre,
                'nom'                         => $m->nom,
                'telephone'                   => $m->telephone ?? '',
                'profession'                  => $m->profession ?? '',
                'semaines_cotisees'           => $m->semaines_cotisees,
                'total_cotise_cfa'            => $totalCotise,
                'total_preleve'               => $solde['preleve'],
                'total_distributions_recues'  => $totalDistrib,
                'solde'                       => $solde,
                'du_vers_tontine'             => max(0, -$solde['net']),
                'credit_vers_membre'          => max(0, $solde['net']),
                'solde_net'                   => $solde['net'],
                'du_membre'                   => max(0, -$solde['net']),   // alias legacy
                'a_termine_tontine'           => $m->a_termine_tontine,
                'montant_cotisation'          => $m->montant_cotisation,
                'tontine' => $m->tontine ? [
                    'id'        => $m->tontine->id,
                    'nom'       => $m->tontine->nom,
                    'categorie' => $m->tontine->categorie,
                    'montant'   => $m->tontine->montant,
                ] : null,
            ];
        })
        ->sortByDesc('du_vers_tontine')
        ->values();

    return response()->json([
        'annee'                 => $annee,
        'membres'               => $membres,
        'total_du_vers_tontine' => $membres->sum('du_vers_tontine'),
        'total_credit_vers_mbr' => $membres->sum('credit_vers_membre'),
        'nb_avec_du'            => $membres->where('du_vers_tontine', '>', 0)->count(),
        'nb_termines'           => $membres->where('a_termine_tontine', true)->count(),
        'total_du'              => $membres->sum('du_vers_tontine'),   // legacy
    ]);
}
    // ── POST /distributions ────────────────────────────────────
    /**
     * Enregistre une distribution (versement d'une avance au membre).
     *
     * Pas de plafond — on peut verser n'importe quel montant à n'importe quel moment.
     * Le dû résultant sera calculé automatiquement par les accessors du modèle.
     *
     * Seule contrainte : le membre doit être actif (non abandonné).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'membre_id'         => 'required|exists:membres,id',
            'montant'           => 'required|integer|min:1',
            'date_distribution' => 'required|date',
            'note'              => 'nullable|string|max:500',
            // Signature du membre dessinée sur le téléphone (PNG en base64, ~300 Ko au plus).
            'signature'         => $this->regleSignature('La signature du membre est illisible.'),
            // Les témoins répondent de la remise en cas de décès ou de litige ; un seul suffit (décision du chef, 2026-12-29).
            'membre_npi'        => 'required|digits:10',
            'temoin_nom'        => 'required|string|max:255',
            'temoin_npi'        => 'required|digits:10|different:membre_npi',
            'temoin_signature'  => $this->regleSignature('La signature du témoin est illisible.'),
            // Second témoin facultatif, mais complet dès qu'on l'a commencé.
            'temoin2_nom'       => 'nullable|required_with:temoin2_npi,temoin2_signature,cip_temoin2|string|max:255',
            'temoin2_npi'       => 'nullable|required_with:temoin2_nom,temoin2_signature,cip_temoin2|digits:10|different:membre_npi|different:temoin_npi',
            'temoin2_signature' => $this->regleSignature('La signature du second témoin est illisible.', 'temoin2_nom,temoin2_npi,cip_temoin2'),
            // Photos des cartes CIP : le téléphone a déjà vérifié que le NPI lu correspond et que la carte n'est pas expirée.
            'cip_membre'        => $this->regleCip(),
            'cip_temoin'        => $this->regleCip(),
            'cip_temoin2'       => $this->regleCip('temoin2_nom,temoin2_npi,temoin2_signature'),
        ], [
            'signature.required'        => 'La signature du membre est obligatoire.',
            'signature.starts_with'     => 'La signature du membre est illisible.',
            'membre_npi.required'       => 'Le NPI du membre est obligatoire.',
            'membre_npi.digits'         => 'Le NPI du membre compte 10 chiffres.',
            'temoin_nom.required'       => 'Le nom du témoin est obligatoire.',
            'temoin_npi.required'       => 'Le NPI du témoin est obligatoire.',
            'temoin_npi.digits'         => 'Le NPI du témoin compte 10 chiffres.',
            'temoin_npi.different'      => 'Le témoin doit être une autre personne que le membre.',
            'temoin_signature.required' => 'La signature du témoin est obligatoire.',
            'temoin_signature.starts_with' => 'La signature du témoin est illisible.',
            'temoin2_nom.required_with'  => 'Le nom du second témoin est obligatoire.',
            'temoin2_npi.required_with'  => 'Le NPI du second témoin est obligatoire.',
            'temoin2_npi.digits'         => 'Le NPI du second témoin compte 10 chiffres.',
            'temoin2_npi.different'      => 'Les deux témoins doivent être des personnes différentes.',
            'temoin2_signature.required_with' => 'La signature du second témoin est obligatoire.',
            'temoin2_signature.starts_with' => 'La signature du second témoin est illisible.',
            'cip_membre.required'  => 'La photo de la carte CIP du membre est obligatoire.',
            'cip_temoin.required'  => 'La photo de la carte CIP du premier témoin est obligatoire.',
            'cip_temoin2.required_with' => 'La photo de la carte CIP du second témoin est obligatoire.',
        ]);

        $membre = Membre::with('tontine')->findOrFail($data['membre_id']);
        $data['recu'] = "Je soussigné {$membre->nom}, reconnait avoir ramassé en tranche. "
              . "Je m'engage à respecter les articles 14 et 15 du règlement de l'association. "
              . "J'accepte, ainsi que mes témoins, que la photo de nos cartes CIP soit conservée comme preuve de la remise "
              . "jusqu'à un an après la fin de la tontine. "
              . "Le présent document lui est délivré pour servir et valoir ce que de droit.";
        $data['signe_le']  = now();
        $data['remis_par'] = $request->user()->id;

        // Seule garde : le membre doit être actif
        if (! $membre->is_active || $membre->a_abandonne) {
            return response()->json([
                'message' => 'Impossible de distribuer à un membre inactif ou abandonné.',
            ], 422);
        }

        $photos = array_filter(array_intersect_key($data, array_flip(Distribution::CARTES_CIP)));
        $distribution = DB::transaction(function () use ($data, $photos) {
            $distribution = Distribution::create(array_diff_key($data, $photos));
            foreach ($photos as $champ => $photo) {
                $chemin = "cip/{$distribution->id}/" . substr($champ, 4) . '.jpg';
                if (! Storage::disk('local')->put($chemin, base64_decode(substr($photo, 23)))) {
                    throw new \RuntimeException("Could not store $chemin");
                }
                $distribution->$champ = $chemin;
            }
            $distribution->save();

            return $distribution;
        });
        $distribution->load(['membre' => fn($q) => $q->withTrashed()->with('tontine')]);

        return response()->json($this->formatDistribution($distribution), 201);
    }

    /** Signature dessinée sur le téléphone : PNG en base64, ~300 Ko au plus (GD absent, on vérifie l'en-tête PNG). */
    /** @param string|null $avec champs qui rendent la photo obligatoire (second témoin) ; null = toujours obligatoire. */
    private function regleCip(?string $avec = null): array
    {
        return [...($avec ? ['nullable', "required_with:$avec"] : ['required']), 'string', 'max:2000000', 'starts_with:data:image/jpeg;base64,',
            function ($attribute, $value, $fail) {
                $jpeg = base64_decode(substr($value, 23), true);
                if ($jpeg === false || ! str_starts_with($jpeg, "\xFF\xD8\xFF")) {
                    $fail('La photo de la carte CIP est illisible.');
                }
            }];
    }

    private function regleSignature(string $illisible, ?string $avec = null): array
    {
        return [...($avec ? ['nullable', "required_with:$avec"] : ['required']), 'string', 'max:400000', 'starts_with:data:image/png;base64,',
            function ($attribute, $value, $fail) use ($illisible) {
                $png = base64_decode(substr($value, 22), true);
                if ($png === false || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
                    $fail($illisible);
                }
            }];
    }

// ── PUT /distributions/{id} ────────────────────────────────
public function update(Request $request, Distribution $distribution): JsonResponse
{
    // Validation
    $validated = $request->validate([
        'montant'           => 'sometimes|integer|min:1',
        'date_distribution' => 'sometimes|date',
        // 🔥 note volontairement ignorée (auto générée)
    ]);

    if ($distribution->signe_le && $request->hasAny(['montant', 'date_distribution'])) {
        return response()->json([
            'message' => 'Cette distribution est signée par le membre : supprimez-la puis refaites-la.',
        ], 422);
    }

    // 🔥 On ne garde que les champs réellement envoyés
    $data = [];
    
    if ($request->has('montant')) {
        $data['montant'] = $validated['montant'];
    }

    if ($request->has('date_distribution')) {
        $data['date_distribution'] = $validated['date_distribution'];
    }

    // 🔥 update sécurisé
    $distribution->update($data);

    // Reload relation
    $distribution->load([
        'membre' => fn($q) => $q->withTrashed()->with('tontine')
    ]);

    return response()->json($this->formatDistribution($distribution));
}
    // ── GET /distributions/{id} ────────────────────────────────
    public function show(Request $request, Distribution $distribution): JsonResponse
    {
        $distribution->load(['membre' => fn($q) => $q->withTrashed()->with('tontine')]);
        $recu = $this->formatDistribution($distribution) + ['signature' => $distribution->signature, 'temoin_signature' => $distribution->temoin_signature, 'temoin2_signature' => $distribution->temoin2_signature];
        // Cartes CIP : réservées à l'admin principal.
        if ($request->user()->estPrincipal() && $distribution->cip_membre) {
            $recu['cip'] = [];
            foreach (Distribution::CARTES_CIP as $champ) {
                $fichier = $distribution->$champ ? Storage::disk('local')->get($distribution->$champ) : null;
                $recu['cip'][substr($champ, 4)] = $fichier ? 'data:image/jpeg;base64,' . base64_encode($fichier) : null;
            }
        }

        return response()->json($recu);
    }

    // ── DELETE /distributions/{id} ─────────────────────────────
    public function destroy(Distribution $distribution): JsonResponse
    {
        $distribution->delete();
        return response()->json(['message' => 'Distribution supprimée.']);
    }

    // ── GET /distributions/{id}/pdf ────────────────────────────
    public function exportPdf(Distribution $distribution): \Illuminate\Http\Response
    {
        $distribution->load(['membre' => fn($q) => $q->withTrashed()]);
        $pdf = app('dompdf.wrapper')->loadView('pdf.distribution', [
            'distribution'    => $distribution,
            'date_generation' => now()->format('d/m/Y à H:i'),
        ]);
        $ref = 'DIST-' . str_pad($distribution->membre?->num_registre ?? 0, 3, '0', STR_PAD_LEFT);
        return $pdf->download("recu_{$ref}_{$distribution->id}.pdf");
    }

    // ── Helper ─────────────────────────────────────────────────

    private function formatDistribution(Distribution $d): array
    {
        $m = $d->membre;

        return [
            'id'                => $d->id,
            'reference'         => 'DIST-#' . str_pad($m?->num_registre ?? 0, 3, '0', STR_PAD_LEFT),
            'montant'           => $d->montant,
            'note'              => $d->note,
            'recu'              => $d->recu,
            'signee'            => $d->signe_le !== null,
            'signee_le'         => $d->signe_le?->timezone(config('tontine.timezone'))->format('d/m/Y H:i'),
            'remis_par'         => $d->remisPar?->nom,
            'membre_npi'        => $d->membre_npi,
            'temoin'            => $d->temoin_nom ? ['nom' => $d->temoin_nom, 'npi' => $d->temoin_npi] : null,
            'temoin2'           => $d->temoin2_nom ? ['nom' => $d->temoin2_nom, 'npi' => $d->temoin2_npi] : null,
            'date_distribution' => $d->date_distribution
                ? Carbon::parse($d->date_distribution)->format('d/m/Y')
                : '',
            'membre' => $m ? [
                'id'                          => $m->id,
                'num_registre'                => $m->num_registre,
                'nom'                         => $m->nom,
                'telephone'                   => $m->telephone ?? '',
                'profession'                  => $m->profession ?? '',
                'semaines_cotisees'           => $m->semaines_cotisees,
                'total_cotise_cfa'            => $m->total_cotise_cfa,
                'total_distributions_recues'  => $m->total_distributions_recues,
                // Nouvelle sémantique
                'du_vers_tontine'             => $m->du_vers_tontine,
                'credit_vers_membre'          => $m->credit_vers_membre,
                'solde_net'                   => $m->solde_net,
                // Alias legacy
                'du_membre'                   => $m->du_vers_tontine,
                'a_termine_tontine'           => $m->a_termine_tontine,
                'montant_cotisation'          => $m->montant_cotisation,
                'tontine' => $m->tontine ? [
                    'id'        => $m->tontine->id,
                    'nom'       => $m->tontine->nom,
                    'categorie' => $m->tontine->categorie,
                    'montant'   => $m->tontine->montant,
                ] : null,
            ] : ['id' => null, 'nom' => '—', 'num_registre' => 0],
        ];
    }
}