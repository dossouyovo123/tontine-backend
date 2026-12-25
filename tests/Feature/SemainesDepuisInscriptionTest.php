<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SemainesDepuisInscriptionTest extends TestCase
{
    use RefreshDatabase;

    private Membre $membre;

    protected function setUp(): void
    {
        // 2027-02-06 est le samedi de la semaine 6 ; inscrit le 25/01, le membre doit à partir de la semaine 5 (30/01).
        parent::setUp();
        $this->travelTo('2027-02-06 10:00:00');
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);

        $tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
        $this->membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Jacques', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2027-01-25', 'tontine_id' => $tontine->id,
        ]);
    }

    public function test_la_fiche_ne_montre_que_les_semaines_depuis_l_inscription(): void
    {
        // Lignes impayées créées avant la correction, à ignorer.
        Cotisation::create(['membre_id' => $this->membre->id, 'num_semaine' => 2, 'annee' => 2027, 'statut' => 'impaye', 'montant' => 0, 'date_samedi' => '2027-01-09']);

        $semaines = collect($this->getJson("/api/v1/membres/{$this->membre->id}/cotisations")->assertOk()->json('cotisations'))
            ->pluck('num_semaine')->sort()->values()->all();

        $this->assertSame([5, 6], $semaines);
    }

    public function test_un_paiement_fait_avant_l_inscription_reste_visible(): void
    {
        Cotisation::create(['membre_id' => $this->membre->id, 'num_semaine' => 3, 'annee' => 2027, 'statut' => 'paye', 'montant' => 10000, 'date_samedi' => '2027-01-16']);

        $semaines = collect($this->getJson("/api/v1/membres/{$this->membre->id}/cotisations")->json('cotisations'))
            ->pluck('num_semaine')->sort()->values()->all();

        $this->assertSame([3, 5, 6], $semaines);
    }

    public function test_l_historique_commence_a_la_semaine_d_inscription(): void
    {
        $semaines = collect($this->getJson("/api/v1/membres/{$this->membre->id}/historique")->assertOk()->json('historique'))
            ->pluck('semaine')->sort()->values()->all();

        $this->assertSame([5, 6], $semaines);
    }

    public function test_une_semaine_d_avant_l_inscription_n_est_pas_a_encaisser(): void
    {
        $this->getJson('/api/v1/cotisations/semaine/4?annee=2027')->assertOk()
            ->assertJsonPath('membres.0.statut', 'non_du');
        $this->getJson('/api/v1/cotisations/semaine/6?annee=2027')->assertOk()
            ->assertJsonPath('membres.0.statut', 'impaye');
    }

    public function test_le_tableau_de_bord_ne_compte_pas_en_retard_un_membre_pas_encore_du(): void
    {
        $tontine = Tontine::first();
        Membre::create([
            'num_registre' => 2, 'nom' => 'Kkok', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2027-02-10', 'tontine_id' => $tontine->id, // doit à partir de la semaine 7
        ]);

        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('cotisations_semaine.retard', 1);
    }
}
