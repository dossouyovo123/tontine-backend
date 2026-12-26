<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Distribution;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AbandonReglementTest extends TestCase
{
    use RefreshDatabase;

    private Membre $membre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-06 10:00:00'); // semaine 10
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
        $this->membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Kossi', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2027-01-01', 'tontine_id' => $tontine->id,
        ]);
    }

    private function verser(int $montant): void
    {
        $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $this->membre->id, 'num_semaine' => 1, 'annee' => 2027, 'montant' => $montant,
        ])->assertCreated();
    }

    private function reglement(): ?array
    {
        $this->postJson("/api/v1/membres/{$this->membre->id}/abandonner")->assertOk();

        return $this->getJson("/api/v1/membres/{$this->membre->id}")->assertOk()->json('reglement_abandon');
    }

    public function test_a_partir_de_50000_un_tiers_va_a_la_caisse_et_deux_tiers_au_membre_un_mois_apres_la_fin(): void
    {
        $this->verser(50000); // le prélèvement de 10 000 F est fait au premier paiement

        $this->assertSame([
            'cotise' => 50000, 'prelevement' => 10000, 'distributions' => 0, 'reste' => 40000,
            'part_caisse' => 13334, 'part_membre' => 26666, 'perd_tout' => false, 'a_rendre_le' => '25/01/2028',
        ], $this->reglement());
    }

    public function test_les_distributions_recues_sont_retirees_avant_le_partage(): void
    {
        $this->verser(50000);
        Distribution::create(['membre_id' => $this->membre->id, 'montant' => 16000, 'date_distribution' => '2027-02-20']);

        $r = $this->reglement();

        $this->assertSame(24000, $r['reste']);
        $this->assertSame(8000, $r['part_caisse']);
        $this->assertSame(16000, $r['part_membre']);
    }

    public function test_en_dessous_de_50000_il_perd_tout(): void
    {
        $this->verser(40000);

        $r = $this->reglement();

        $this->assertTrue($r['perd_tout']);
        $this->assertSame(0, $r['part_membre']);
        $this->assertSame(30000, $r['part_caisse']);
    }

    public function test_un_abandon_d_avant_le_2_janvier_2027_garde_l_ancienne_regle(): void
    {
        $this->membre->forceFill(['a_abandonne' => true, 'is_active' => false])->save();

        $this->getJson("/api/v1/membres/{$this->membre->id}")->assertOk()->assertJsonPath('reglement_abandon', null);
    }
}
