<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sanction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SanctionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sanctions = Sanction::with([
                // ⚠️ withTrashed() : si le membre est supprimé (soft delete),
                // son nom reste visible dans l'historique des sanctions.
                'membre' => fn($q) => $q->withTrashed(),
            ])
            ->when($request->statut,    fn($q, $s)  => $q->where('statut', $s))
            ->when($request->membre_id, fn($q, $id) => $q->where('membre_id', $id))
            ->orderByDesc('date_sanction')
            ->paginate(200);

        // Formate les dates pour Flutter
        $sanctions->getCollection()->transform(fn($s) => $this->formatSanction($s));

        return response()->json($sanctions);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'membre_id'     => 'required|exists:membres,id',
            // Les retards sont sanctionnés automatiquement ; seul le livret perdu se saisit à la main (décision du chef, 2026-12-29).
            'motif'         => 'required|in:livret_perdu',
            'date_sanction' => 'sometimes|date',
            'notes'         => 'nullable|string',
        ]);

        $data['montant']       = Sanction::montantPourMotif($data['motif']);
        $data['date_sanction'] = $data['date_sanction'] ?? now()->toDateString();

        $sanction = Sanction::create($data);
        $sanction->load(['membre' => fn($q) => $q->withTrashed()]);

        return response()->json($this->formatSanction($sanction), 201);
    }

    public function show(Sanction $sanction): JsonResponse
    {
        $sanction->load(['membre' => fn($q) => $q->withTrashed()]);
        return response()->json($this->formatSanction($sanction));
    }

    public function destroy(Sanction $sanction): JsonResponse
    {
        $sanction->delete();
        return response()->json(['message' => 'Sanction supprimée.']);
    }

    public function marquerPaye(Sanction $sanction): JsonResponse
    {
        if ($sanction->statut === 'paye') {
            return response()->json(['message' => 'Déjà marquée payée.'], 422);
        }
        if ($sanction->annulee_le) {
            return response()->json(['message' => 'Sanction annulée à l\'abandon du membre : elle ne se paie plus.'], 422);
        }

        $sanction->update([
            'statut'        => 'paye',
            'date_paiement' => now()->toDateString(),
        ]);

        $sanction->load(['membre' => fn($q) => $q->withTrashed()]);
        return response()->json($this->formatSanction($sanction));
    }

    // ── Helper ─────────────────────────────────────────────────────

private function formatSanction(Sanction $s): array
{
    return [
        'id'            => $s->id,
        'motif'         => $s->motif,
        'montant'       => $s->montant,
        'statut'        => $s->statut,
        'notes'         => $s->notes,
        'auto_genere'   => (bool) $s->auto_genere,   // ← NOUVEAU
        'etat'          => $s->etat,
        'date_sanction' => $s->date_sanction
            ? \Carbon\Carbon::parse($s->date_sanction)->format('d/m/Y')
            : '',
        'membre' => $s->membre ? [
            'id'  => $s->membre->id,
            'nom' => $s->membre->nom,
        ] : ['id' => null, 'nom' => '—'],
    ];
}
// ── Nouvelle méthode : annuler une sanction auto ──────────────────
// PUT /sanctions/{sanction}/annuler
// Remet statut à 'impaye' (ne supprime pas la ligne)
public function annuler(Sanction $sanction): JsonResponse
{
    if ($sanction->statut === 'en_attente') {
        return response()->json(['message' => 'Déjà en attente.'], 422);
    }

    $sanction->update([
        'statut'        => 'en_attente',
        'date_paiement' => null,
    ]);

    $sanction->load(['membre' => fn($q) => $q->withTrashed()]);
    return response()->json($this->formatSanction($sanction));
}
}