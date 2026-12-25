<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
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
}
