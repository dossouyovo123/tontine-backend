<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Benefice;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PrelevementPremierPaiementTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-02 10:00:00');
        $admin = Admin::create([
            'nom' => 'Admin', 'telephone' => '97000000',
            'email' => 'admin@example.test', 'password' => 'secret123',
        ]);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
    }

    private function membre(int $montant = 1700): Membre
    {
        $tontine = Tontine::firstOrCreate(['montant' => $montant], ['nom' => "Tontine $montant F", 'categorie' => 'petits']);

        return Membre::create([
            'num_registre' => ++$this->seq, 'nom' => "Membre {$this->seq}", 'telephone' => '97000000',
            'profession' => 'Commerçant', 'date_inscription' => '2027-01-02', 'tontine_id' => $tontine->id,
        ]);
    }

    private function encaisser(Membre $membre, int $semaine, int $annee = 2027)
    {
        return $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $membre->id, 'num_semaine' => $semaine, 'annee' => $annee,
        ]);
    }

    public function test_le_premier_paiement_preleve_une_mise_et_compte_la_semaine(): void
    {
        $membre = $this->membre(1700);

        $this->encaisser($membre, 1)->assertCreated()
            ->assertJsonPath('paye', true)
            ->assertJsonPath('statut', 'paye')
            ->assertJsonPath('prelevement.montant', 1700);

        $benefice = Benefice::sole();
        $this->assertSame($membre->id, $benefice->membre_id);
        $this->assertSame(2027, $benefice->annee);
        $this->assertSame(1700, $benefice->montant_benefice);
        $this->assertSame('2027-01-02', $benefice->date_prelevement->toDateString());
    }

    public function test_les_paiements_suivants_ne_prelevent_plus(): void
    {
        $membre = $this->membre();
        $this->encaisser($membre, 1)->assertCreated();

        $this->encaisser($membre, 2)->assertCreated()
            ->assertJsonPath('statut', 'paye')
            ->assertJsonPath('prelevement', null);

        $this->assertSame(1, Benefice::count());
    }

    public function test_le_premier_paiement_preleve_deja_en_2026(): void
    {
        $this->travelTo('2026-12-26 10:00:00');

        $membre = $this->membre(1700);
        $membre->update(['date_inscription' => '2026-01-03']);
        $membre->registres()->create(['annee' => 2026, 'num_registre' => $membre->num_registre]);
        $this->encaisser($membre, 52, 2026)->assertCreated()->assertJsonPath('prelevement.montant', 1700);

        $this->assertSame(2026, Benefice::sole()->annee);
    }

    public function test_pas_de_prelevement_automatique_avant_2026(): void
    {
        $membre = $this->membre();
        $membre->registres()->create(['annee' => 2025, 'num_registre' => $membre->num_registre]);
        $this->encaisser($membre, 50, 2025)->assertCreated()->assertJsonPath('prelevement', null);

        $this->assertSame(0, Benefice::count());
    }

    public function test_annuler_le_seul_paiement_annule_le_prelevement(): void
    {
        $membre = $this->membre();
        $id = $this->encaisser($membre, 1)->json('id');

        $this->putJson("/api/v1/cotisations/$id/annuler", ['motif' => 'Erreur de membre'])->assertOk();

        $this->assertSame(0, Benefice::count());
        $this->encaisser($membre, 1)->assertCreated()->assertJsonPath('prelevement.montant', 1700);
        $this->assertSame(1, Benefice::count());
    }

    public function test_annuler_un_paiement_garde_le_prelevement_s_il_reste_une_semaine_payee(): void
    {
        $membre = $this->membre();
        $this->encaisser($membre, 1);
        $id = $this->encaisser($membre, 2)->json('id');

        $this->putJson("/api/v1/cotisations/$id/annuler", ['motif' => 'Doublon'])->assertOk();

        $this->assertSame(1, Benefice::count());
    }

    public function test_la_fiche_membre_indique_le_prelevement(): void
    {
        $membre = $this->membre(1700);
        $this->getJson("/api/v1/membres/{$membre->id}")->assertOk()->assertJsonPath('prelevement', null);

        $this->encaisser($membre, 1);

        $this->getJson("/api/v1/membres/{$membre->id}")->assertOk()
            ->assertJsonPath('prelevement.montant', 1700)
            ->assertJsonPath('prelevement.date', '02/01/2027');
    }
}
