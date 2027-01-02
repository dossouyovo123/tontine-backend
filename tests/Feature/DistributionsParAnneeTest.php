<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Distribution;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DistributionsParAnneeTest extends TestCase
{
    use RefreshDatabase;

    public function test_l_index_ne_renvoie_que_les_distributions_de_l_annee_demandee(): void
    {
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
        $membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Kossi', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2026-01-01', 'tontine_id' => $tontine->id,
        ]);
        Distribution::create(['membre_id' => $membre->id, 'montant' => 20000, 'date_distribution' => '2026-06-15']);
        Distribution::create(['membre_id' => $membre->id, 'montant' => 30000, 'date_distribution' => '2027-03-10']);

        $this->getJson('/api/v1/distributions?annee=2027')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.montant', 30000);

        $this->getJson('/api/v1/distributions?annee=2026')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.montant', 20000);
    }

    public function test_sans_annee_l_index_renvoie_toutes_les_distributions(): void
    {
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
        $membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Kossi', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2026-01-01', 'tontine_id' => $tontine->id,
        ]);
        Distribution::create(['membre_id' => $membre->id, 'montant' => 20000, 'date_distribution' => '2026-06-15']);
        Distribution::create(['membre_id' => $membre->id, 'montant' => 30000, 'date_distribution' => '2027-03-10']);

        $this->getJson('/api/v1/distributions')->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
