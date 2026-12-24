<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cotisation;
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

        $lignes = Cotisation::query()
            ->join('admins', 'admins.id', '=', 'cotisations.encaisse_par')
            ->where('cotisations.statut', 'paye')
            ->whereBetween('cotisations.encaisse_le', [$jour->copy()->startOfDay()->utc(), $jour->copy()->endOfDay()->utc()])
            ->when(! $admin->estPrincipal(), fn ($q) => $q->where('cotisations.encaisse_par', $admin->id))
            ->groupBy('admins.id', 'admins.nom')
            ->orderBy('admins.nom')
            ->selectRaw('admins.id as admin_id, admins.nom as nom, count(*) as nb_encaissements, sum(cotisations.montant) as total')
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
