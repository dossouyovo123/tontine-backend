<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

class Audit
{
    /** Champs jamais recopiés dans le journal. */
    private const MASQUES = ['password', 'remember_token', 'otp', 'otp_code', 'otp_expires_at', 'created_at', 'updated_at', 'signature', 'temoin_signature', 'membre_npi', 'temoin_npi', 'temoin2_signature', 'temoin2_npi', 'cip_membre', 'cip_temoin', 'cip_temoin2'];

    public static function log(string $action, string $libelle, ?Model $sujet = null, ?int $montant = null, array $details = [], ?Admin $auteur = null): void
    {
        // Sans requête authentifiée (tâche planifiée, commande), l'action est attribuée au système.
        $admin = $auteur ?? (app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()?->user());

        AuditLog::create([
            'admin_id'   => $admin instanceof Admin ? $admin->id : null,
            'action'     => $action,
            'sujet_type' => $sujet ? class_basename($sujet) : null,
            'sujet_id'   => $sujet?->getKey(),
            'libelle'    => mb_substr($libelle, 0, 255),
            'montant'    => $montant,
            'details'    => $details ?: null,
        ]);
    }

    /** Changements d'un modèle mis à jour : champ => [avant, après], sans les champs sensibles. */
    public static function changements(Model $model): array
    {
        $diff = [];
        foreach ($model->getChanges() as $champ => $apres) {
            if (in_array($champ, self::MASQUES, true)) {
                continue;
            }
            $diff[$champ] = [$model->getOriginal($champ), $apres];
        }

        return $diff;
    }

    /** [1, 4, 5, 6] => « semaines 1, 4 à 6 » : un versement peut couvrir des semaines qui ne se suivent pas. */
    public static function semaines(array $semaines): string
    {
        sort($semaines);
        $plages = [];
        foreach ($semaines as $s) {
            $derniere = array_key_last($plages);
            if ($derniere !== null && $plages[$derniere][1] === $s - 1) {
                $plages[$derniere][1] = $s;
            } else {
                $plages[] = [$s, $s];
            }
        }

        return (count($semaines) > 1 ? 'semaines ' : 'semaine ')
            .implode(', ', array_map(fn ($p) => $p[0] === $p[1] ? $p[0] : "$p[0] à $p[1]", $plages));
    }

    public static function montantFr(int $montant): string
    {
        return number_format($montant, 0, ',', ' ');
    }
}
