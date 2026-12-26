<?php 
// ──────────────────────────────────────────────────────────────
// app/Models/Distribution.php
// ──────────────────────────────────────────────────────────────
namespace App\Models;
 
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
 
class Distribution extends Model
{
    protected $fillable = [
        'membre_id', 'montant', 'date_distribution', 'note',
        'recu', 'signature', 'signe_le', 'remis_par', 'membre_npi', 'temoin_nom', 'temoin_npi', 'temoin_signature', 'temoin2_nom', 'temoin2_npi', 'temoin2_signature',
        'cip_membre', 'cip_temoin', 'cip_temoin2',
    ];

    /** Chemins (disque privé « local ») des photos de cartes CIP. */
    public const CARTES_CIP = ['cip_membre', 'cip_temoin', 'cip_temoin2'];

    protected static function booted(): void
    {
        static::deleted(fn (Distribution $d) => $d->effacerCartesCip());
    }

    public function effacerCartesCip(): void
    {
        Storage::disk('local')->delete(array_filter(array_map(fn ($c) => $this->$c, self::CARTES_CIP)));
        foreach (self::CARTES_CIP as $champ) {
            $this->$champ = null;
        }
    }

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