<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CotisationVersement;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CaisseController extends Controller
{
    // GET /caisse?date=YYYY-MM-DD : encaissements du jour par admin (le secondaire ne voit que les siens).
    public function index(Request $request): JsonResponse
    {
        $request->validate(['date' => 'sometimes|date_format:Y-m-d']);

        $tz    = config('tontine.timezone');
        $jour  = Carbon::parse($request->input('date', now($tz)->toDateString()), $tz);
        $admin = $request->user();

        // Chaque versement compte pour l'admin qui l'a reçu, même si un autre a complété la semaine.
        $lignes = CotisationVersement::query()
            ->join('admins', 'admins.id', '=', 'cotisation_versements.encaisse_par')
            ->whereNull('cotisation_versements.annule_le')
            ->whereBetween('cotisation_versements.encaisse_le', [$jour->copy()->startOfDay()->utc(), $jour->copy()->endOfDay()->utc()])
            ->when(! $admin->estPrincipal(), fn ($q) => $q->where('cotisation_versements.encaisse_par', $admin->id))
            ->groupBy('admins.id', 'admins.nom')
            ->orderBy('admins.nom')
            ->selectRaw('admins.id as admin_id, admins.nom as nom, count(*) as nb_encaissements, sum(cotisation_versements.montant) as total')
            ->get()
            ->map(fn ($l) => [
                'admin_id'         => (int) $l->admin_id,
                'nom'              => $l->nom,
                'nb_encaissements' => (int) $l->nb_encaissements,
                'total'            => (int) $l->total,
            ]);

        return response()->json([
            'date'   => $jour->toDateString(),
            'admins' => $lignes,
            'total'  => $lignes->sum('total'),
        ]);
    }
}
