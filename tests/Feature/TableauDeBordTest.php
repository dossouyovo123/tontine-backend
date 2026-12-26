<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Depense;
use App\Models\Distribution;
use App\Models\Sanction;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableauDeBordTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_tableau_de_bord_donne_la_collecte_des_huit_dernieres_semaines(): void
    {
        $this->travelTo('2027-03-06 10:00:00'); // samedi de la semaine 10
        $admin = Admin::create(['nom' => 'Blaise', 'telephone' => '97', 'email' => 'b@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);

        $tontine = Tontine::create(['montant' => 1700, 'nom' => 'Tontine 1 700 F', 'categorie' => 'petits']);
        $membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Jose', 'telephone' => '97', 'profession' => 'X',
            'date_inscription' => '2027-01-02', 'tontine_id' => $tontine->id,
        ]);
        foreach ([[9, 'paye', 1700], [10, 'partiel', 1000], [2, 'paye', 1700]] as [$sem, $statut, $montant]) {
            Cotisation::create([
                'membre_id' => $membre->id, 'num_semaine' => $sem, 'annee' => 2027,
                'date_samedi' => '2027-01-02', 'statut' => $statut, 'montant' => $montant,
            ]);
        }

        $evolution = collect($this->getJson('/api/v1/dashboard')->assertOk()->json('evolution'));

        $this->assertCount(8, $evolution);
        $this->assertSame([3, 10], [$evolution->first()['semaine'], $evolution->last()['semaine']]);
        $this->assertSame(1000, $evolution->last()['montant']);
        $this->assertSame(1700, $evolution->firstWhere('semaine', 9)['montant']);
        $this->assertSame(0, $evolution->firstWhere('semaine', 3)['montant']);
    }

    public function test_le_bilan_de_l_accueil_ne_compte_que_l_annee_en_cours(): void
    {
        $this->travelTo('2027-03-06 10:00:00');
        $admin = Admin::create(['nom' => 'Blaise', 'telephone' => '97', 'email' => 'b@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);

        $tontine = Tontine::create(['montant' => 1700, 'nom' => 'Tontine 1 700 F', 'categorie' => 'petits']);
        $membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Jose', 'telephone' => '97', 'profession' => 'X',
            'date_inscription' => '2026-01-03', 'tontine_id' => $tontine->id,
        ]);
        foreach ([[2026, 'paye', 1700], [2027, 'paye', 1700], [2027, 'partiel', 1000]] as $i => [$annee, $statut, $montant]) {
            Cotisation::create([
                'membre_id' => $membre->id, 'num_semaine' => $i + 1, 'annee' => $annee,
                'date_samedi' => "$annee-01-03", 'statut' => $statut, 'montant' => $montant,
            ]);
        }
        foreach (['2026-12-20' => 5000, '2027-02-06' => 3000] as $date => $montant) {
            Distribution::create(['membre_id' => $membre->id, 'montant' => $montant, 'date_distribution' => $date]);
            Depense::create(['motif' => 'Carnets', 'montant' => $montant, 'date_depense' => $date]);
            Sanction::create(['membre_id' => $membre->id, 'motif' => 'absence_non_justifiee', 'montant' => 500, 'date_sanction' => $date, 'statut' => 'paye']);
        }

        Sanction::create(['membre_id' => $membre->id, 'motif' => 'livret_perdu', 'montant' => 2000, 'date_sanction' => '2026-11-07', 'statut' => 'en_attente']);
        Sanction::create(['membre_id' => $membre->id, 'motif' => 'retard_reunion', 'montant' => 300, 'date_sanction' => '2027-02-13', 'statut' => 'en_attente']);

        $data = $this->getJson('/api/v1/dashboard')->assertOk()->json();

        $this->assertSame(2700, $data['totaux']['cotisations']);
        $this->assertSame(3000, $data['totaux']['distributions']);
        $this->assertSame(800, $data['totaux']['sanctions']);
        $this->assertSame(500, $data['totaux']['sanctions_encaisse']);
        $this->assertSame(300, $data['totaux']['sanctions_en_attente']);
        $this->assertSame(3000, $data['depenses']['total']);
        $this->assertSame(1, $data['depenses']['nb_depenses']);
    }
}
