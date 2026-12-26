<?php 
// ──────────────────────────────────────────────────────────────
// app/Models/Distribution.php
// ──────────────────────────────────────────────────────────────
namespace App\Models;
 
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
 
class Distribution extends Model
{
    protected $fillable = [
        'membre_id', 'montant', 'date_distribution', 'note',
        'recu', 'signature', 'signe_le', 'remis_par', 'membre_npi', 'temoin_nom', 'temoin_npi', 'temoin_signature', 'temoin2_nom', 'temoin2_npi', 'temoin2_signature',
    ];

    protected $hidden = ['signature', 'temoin_signature', 'temoin2_signature'];
 
    protected $casts = [
        'date_distribution' => 'date',
        'montant'           => 'integer',
        'signe_le'          => 'datetime',
    ];
 
    public function membre(): BelongsTo
    {
        return $this->belongsTo(Membre::class);
    }

    public function remisPar(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'remis_par');
    }
}?>