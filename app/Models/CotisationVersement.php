<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CotisationVersement extends Model
{
    protected $fillable = ['cotisation_id', 'lot', 'montant', 'encaisse_par', 'encaisse_le', 'annule_le'];

    protected $casts = [
        'montant'     => 'integer',
        'encaisse_le' => 'datetime',
        'annule_le'   => 'datetime',
    ];

    public function cotisation(): BelongsTo
    {
        return $this->belongsTo(Cotisation::class);
    }

    public function scopeActifs($query)
    {
        return $query->whereNull('annule_le');
    }
}
