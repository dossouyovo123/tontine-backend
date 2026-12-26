<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Distribution;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SoldesDistributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_solde_compte_les_paiements_partiels_et_retire_le_prelevement(): void
    {
        $this->travelTo('2027-01-09 10:00:00'); // semaine 2
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
        $membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Kossi', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2027-01-01', 'tontine_id' => $tontine->id,
        ]);
        $this->postJson('/api/v1/cotisations/encaisser', ['membre_id' => $membre->id, 'num_semaine' => 1, 'annee' => 2027, 'montant' => 15000])
            ->assertCreated(); // semaine 1 payée, semaine 2 partielle à 5 000 F, prélèvement de 10 000 F
        Distribution::create(['membre_id' => $membre->id, 'montant' => 20000, 'date_distribution' => '2027-01-09']);

        $this->getJson('/api/v1/distributions/soldes')->assertOk()
            ->assertJsonPath('membres.0.total_cotise_cfa', 15000)
            ->assertJsonPath('membres.0.total_preleve', 10000)
            ->assertJsonPath('membres.0.du_vers_tontine', 15000)
            ->assertJsonPath('total_du_vers_tontine', 15000);
        $this->getJson("/api/v1/membres/{$membre->id}")
            ->assertJsonPath('membre.total_preleve', 10000)
            ->assertJsonPath('membre.du_vers_tontine', 15000);
    }
}
