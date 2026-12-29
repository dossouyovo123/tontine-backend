<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Inscription d'un membre au registre d'une année, avec le numéro qu'il y porte. */
class MembreRegistre extends Model
{
    protected $fillable = ['membre_id', 'annee', 'num_registre', 'tontine_id', 'date_inscription'];

    protected $casts = ['annee' => 'integer', 'num_registre' => 'integer', 'date_inscription' => 'date'];

    public function membre(): BelongsTo
    {
        return $this->belongsTo(Membre::class);
    }

    public static function prochainNumero(int $annee): int
    {
        return (int) static::where('annee', $annee)->max('num_registre') + 1;
    }
}
