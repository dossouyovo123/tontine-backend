<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    // GET /audit?admin_id=&type=&du=AAAA-MM-JJ&au=AAAA-MM-JJ&page= : journal, du plus récent au plus ancien.
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'admin_id' => 'sometimes|integer',
            'type'     => 'sometimes|string|max:20',
            'du'       => 'sometimes|date_format:Y-m-d',
            'au'       => 'sometimes|date_format:Y-m-d',
        ]);
        $tz = config('tontine.timezone');

        $page = AuditLog::with('admin:id,nom')
            ->when($request->admin_id, fn ($q, $id) => $q->where('admin_id', $id))
            ->when($request->type, fn ($q, $t) => $q->where(fn ($w) => $w->where('action', $t)->orWhere('action', 'like', "$t.%")))
            ->when($request->du, fn ($q, $d) => $q->where('created_at', '>=', Carbon::parse($d, $tz)->startOfDay()->utc()))
            ->when($request->au, fn ($q, $d) => $q->where('created_at', '<=', Carbon::parse($d, $tz)->endOfDay()->utc()))
            ->orderByDesc('id')
            ->simplePaginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn (AuditLog $l) => [
                'id'         => $l->id,
                'action'     => $l->action,
                'admin'      => $l->admin?->nom ?? 'Système',
                'admin_id'   => $l->admin_id,
                'libelle'    => $l->libelle,
                'montant'    => $l->montant,
                'details'    => $l->details,
                'date'       => $l->created_at->timezone($tz)->format('Y-m-d'),
                'heure'      => $l->created_at->timezone($tz)->format('H:i'),
            ]),
            'page_suivante' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ]);
    }
}
