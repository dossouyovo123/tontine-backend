<?php

namespace App\Observers;

use App\Models\Admin;
use App\Models\Benefice;
use App\Models\Depense;
use App\Models\Distribution;
use App\Models\Membre;
use App\Models\Sanction;
use App\Services\Audit;
use Illuminate\Database\Eloquent\Model;

/** Journalise créations, modifications et suppressions des données sensibles. */
class AuditObserver
{
    public function created(Model $model): void
    {
        Audit::log($this->prefixe($model).$this->suffixe($model, 'cree'), $this->libelle($model), $model, $this->montant($model));
    }

    public function updated(Model $model): void
    {
        $changements = Audit::changements($model);
        if ($changements === []) {
            return;
        }

        Audit::log($this->actionModification($model), $this->libelle($model), $model, $this->montant($model),
            ['changements' => $changements]);
    }

    public function deleted(Model $model): void
    {
        Audit::log($this->prefixe($model).$this->suffixe($model, 'supprime'), $this->libelle($model), $model, $this->montant($model));
    }

    private function actionModification(Model $model): string
    {
        $p = $this->prefixe($model);

        return match (true) {
            $model instanceof Membre && $model->wasChanged('a_abandonne') => $model->a_abandonne ? 'membre.abandonne' : 'membre.reactive',
            $model instanceof Membre && $model->wasChanged('is_active')   => $model->is_active ? 'membre.reactive' : 'membre.desactive',
            $model instanceof Admin && $model->wasChanged('is_active')    => $model->is_active ? 'admin.reactive' : 'admin.desactive',
            $model instanceof Admin && $model->wasChanged('password')     => 'admin.mot_de_passe',
            $model instanceof Sanction && $model->wasChanged('statut') && $model->statut === 'paye' => 'sanction.payee',
            default => $p.$this->suffixe($model, 'modifie'),
        };
    }

    private function prefixe(Model $model): string
    {
        return match (true) {
            $model instanceof Membre       => 'membre.',
            $model instanceof Sanction     => 'sanction.',
            $model instanceof Distribution => 'distribution.',
            $model instanceof Depense      => 'depense.',
            $model instanceof Admin        => 'admin.',
            $model instanceof Benefice     => 'prelevement.',
            default                        => strtolower(class_basename($model)).'.',
        };
    }

    // Accord du participe : « sanction.creee », « depense.supprimee ».
    private function suffixe(Model $model, string $verbe): string
    {
        $feminin = $model instanceof Sanction || $model instanceof Distribution || $model instanceof Depense;

        return $feminin ? $verbe.'e' : $verbe;
    }

    private function libelle(Model $model): string
    {
        $nomMembre = fn () => $model->membre?->nom ?? 'Membre #'.$model->membre_id;

        return match (true) {
            $model instanceof Membre       => $model->nom,
            $model instanceof Admin        => $model->nom,
            $model instanceof Sanction     => $nomMembre().' · '.str_replace('_', ' ', $model->motif),
            $model instanceof Distribution => $nomMembre(),
            $model instanceof Benefice     => $nomMembre().' · cycle '.$model->annee,
            $model instanceof Depense      => (string) $model->motif,
            default                        => class_basename($model).' #'.$model->getKey(),
        };
    }

    private function montant(Model $model): ?int
    {
        return match (true) {
            $model instanceof Benefice => (int) $model->montant_benefice,
            isset($model->montant)     => (int) $model->montant,
            default                    => null,
        };
    }
}
