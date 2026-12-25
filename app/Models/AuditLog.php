<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['admin_id', 'action', 'sujet_type', 'sujet_id', 'libelle', 'montant', 'details'];

    protected $casts = [
        'details'    => 'array',
        'montant'    => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Un journal qu'on peut réécrire ne prouve rien.
        static::updating(fn () => throw new LogicException('Le journal d\'audit est en lecture seule.'));
        static::deleting(fn () => throw new LogicException('Le journal d\'audit est en lecture seule.'));
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
