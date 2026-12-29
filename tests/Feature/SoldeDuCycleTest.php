<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Benefice;
use App\Models\Cotisation;
use App\Models\Distribution;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Chaque tontine annuelle se règle à part : le solde est celui d'une année, pas le cumul. */
class SoldeDuCycleTest extends TestCase
{
    use RefreshDatabase;

    private Membre $membre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-06 10:00:00');
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
        $this->membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Kossi', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2026-01-03', 'tontine_id' => $tontine->id,
        ]);

        // 2026 : tout est réglé (cotisé 520 000, prélevé 10 000, reçu 510 000).
        $this->cotiser(2026, 520000);
        Benefice::create(['membre_id' => $this->membre->id, 'annee' => 2026, 'total_cotise' => 520000, 'montant_benefice' => 10000, 'date_prelevement' => '2026-12-26']);
        Distribution::create(['membre_id' => $this->membre->id, 'montant' => 510000, 'date_distribution' => '2026-12-20']);

        // 2027 : réinscrit, 2 semaines payées, prélevé au premier paiement, rien reçu.
        $this->membre->registres()->create(['annee' => 2027, 'num_registre' => 1]);
        $this->cotiser(2027, 20000);
        Benefice::create(['membre_id' => $this->membre->id, 'annee' => 2027, 'total_cotise' => 10000, 'montant_benefice' => 10000, 'date_prelevement' => '2027-01-02']);
    }

    private function cotiser(int $annee, int $montant): void
    {
        Cotisation::create(['membre_id' => $this->membre->id, 'num_semaine' => 1, 'annee' => $annee,
            'date_samedi' => "$annee-01-02", 'montant' => $montant, 'statut' => 'paye']);
    }

    public function test_les_soldes_sont_ceux_de_l_annee_en_cours(): void
    {
        $this->getJson('/api/v1/distributions/soldes')->assertOk()
            ->assertJsonPath('annee', 2027)
            ->assertJsonPath('membres.0.solde', ['annee' => 2027, 'cotise' => 20000, 'preleve' => 10000, 'recu' => 0, 'net' => 10000])
            ->assertJsonPath('membres.0.credit_vers_membre', 10000)
            ->assertJsonPath('total_credit_vers_mbr', 10000);
    }

    public function test_on_peut_consulter_les_soldes_d_une_annee_passee(): void
    {
        $this->getJson('/api/v1/distributions/soldes?annee=2026')->assertOk()
            ->assertJsonPath('annee', 2026)
            ->assertJsonPath('membres.0.solde', ['annee' => 2026, 'cotise' => 520000, 'preleve' => 10000, 'recu' => 510000, 'net' => 0])
            ->assertJsonPath('total_credit_vers_mbr', 0)
            ->assertJsonPath('total_du_vers_tontine', 0);
    }

    public function test_la_fiche_du_membre_donne_le_solde_de_l_annee(): void
    {
        $this->getJson("/api/v1/membres/{$this->membre->id}")->assertOk()
            ->assertJsonPath('membre.solde.annee', 2027)
            ->assertJsonPath('membre.solde.net', 10000)
            ->assertJsonPath('membre.credit_vers_membre', 10000)
            ->assertJsonPath('membre.du_vers_tontine', 0);
    }

    public function test_les_cumuls_du_membre_ne_reprennent_pas_l_annee_passee(): void
    {
        $this->getJson("/api/v1/membres/{$this->membre->id}")->assertOk()
            ->assertJsonPath('membre.total_cotise_cfa', 20000)
            ->assertJsonPath('membre.total_preleve', 10000)
            ->assertJsonPath('membre.total_distributions_recues', 0);

        $this->getJson('/api/v1/membres?annee=2027')->assertOk()->assertJsonPath('data.0.total_cotise_cfa', 20000);

        $this->getJson('/api/v1/distributions/soldes?annee=2026')->assertOk()
            ->assertJsonPath('membres.0.total_cotise_cfa', 520000)
            ->assertJsonPath('membres.0.total_distributions_recues', 510000);
    }
}
