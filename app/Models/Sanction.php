<?php 
// ──────────────────────────────────────────────────────────────
// app/Models/Sanction.php
// ──────────────────────────────────────────────────────────────
namespace App\Models;
 
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
 
class Sanction extends Model
{
    // Montants fixes par motif (règle métier)
    const MONTANTS = [
        'retard_reunion'        => 300,
        'retard_cotisation'     => 300,
        'non_respect_statuts'   => 300,
        'absence_non_justifiee' => 500,
        'livret_perdu'          => 2000,
        'autre'                 => 300,
    ];
 
    protected $fillable = [
        'membre_id', 'motif', 'montant',
        'date_sanction', 'statut', 'date_paiement', 'notes', 'auto_genere', 'mise_de_cote_le', 'annulee_le',
    ];
 
    protected $casts = [
        'auto_genere'   => 'boolean',
        'date_sanction'  => 'date',
        'date_paiement'  => 'date',
        'mise_de_cote_le' => 'datetime',
        'annulee_le'      => 'datetime',
    ];

    /** Sanctions qui comptent dans les totaux : une sanction payée compte toujours. */
    public function scopeComptees($query)
    {
        return $query->where(fn ($q) => $q->where('statut', 'paye')
            ->orWhere(fn ($q) => $q->whereNull('mise_de_cote_le')->whereNull('annulee_le')));
    }

    public function getEtatAttribute(): ?string
    {
        if ($this->statut === 'paye') {
            return null;
        }

        return $this->annulee_le ? 'annulee' : ($this->mise_de_cote_le ? 'mise_de_cote' : null);
    }
 
    public function membre(): BelongsTo
    {
        return $this->belongsTo(Membre::class);
    }
 
    /** Déduit le montant fixe du motif */
    public static function montantPourMotif(string $motif): int
    {
        return self::MONTANTS[$motif] ?? 300;
    }
}
?>