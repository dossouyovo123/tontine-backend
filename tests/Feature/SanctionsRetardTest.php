<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Sanction;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SanctionsRetardTest extends TestCase
{
    use RefreshDatabase;

    private Tontine $tontine;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $this->tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
    }

    private function membre(string $inscription = '2027-01-01'): Membre
    {
        return Membre::create([
            'num_registre' => Membre::count() + 1, 'nom' => 'Membre', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => $inscription, 'tontine_id' => $this->tontine->id,
        ]);
    }

    /** Le dimanche qui suit le samedi de la semaine $s de 2027 (semaine 1 = 2 janvier). */
    private function dimancheApres(int $s): void
    {
        $this->travelTo(now()->setDate(2027, 1, 3)->addWeeks($s - 1)->setTime(8, 0));
        $this->artisan('tontine:sanctionner-retard', ['--semaine' => $s])->assertSuccessful();
    }

    private function payer(Membre $membre, int $s): void
    {
        $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $membre->id, 'num_semaine' => $s, 'annee' => 2027, 'montant' => 10000,
        ])->assertCreated();
    }

    public function test_pas_de_sanction_pour_les_semaines_avant_l_inscription(): void
    {
        $membre = $this->membre('2027-03-01'); // doit à partir de la semaine 10 (samedi 6 mars)

        $this->dimancheApres(9);
        $this->assertSame(0, $membre->sanctions()->count());

        $this->dimancheApres(10);
        $this->assertSame(1, $membre->sanctions()->count());
    }

    public function test_apres_dix_semaines_sans_payer_les_sanctions_sont_mises_de_cote(): void
    {
        $membre = $this->membre();
        for ($s = 1; $s <= 12; $s++) {
            $this->dimancheApres($s);
        }

        $this->assertSame(10, $membre->sanctions()->count(), 'plus de sanction après la 10e semaine');
        $this->assertSame(10, $membre->sanctions()->whereNotNull('mise_de_cote_le')->count());
        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('totaux.sanctions', 0)
            ->assertJsonPath('totaux.sanctions_en_attente', 0);
    }

    public function test_s_il_revient_et_paie_ses_sanctions_reviennent(): void
    {
        $membre = $this->membre();
        for ($s = 1; $s <= 11; $s++) {
            $this->dimancheApres($s);
        }

        $this->payer($membre, 12);

        $this->assertSame(0, $membre->sanctions()->whereNotNull('mise_de_cote_le')->count());
        $this->getJson('/api/v1/dashboard')->assertJsonPath('totaux.sanctions_en_attente', 3000);
    }

    public function test_marquer_abandonne_annule_les_sanctions_mises_de_cote(): void
    {
        $membre = $this->membre();
        for ($s = 1; $s <= 10; $s++) {
            $this->dimancheApres($s);
        }

        $this->postJson("/api/v1/membres/{$membre->id}/abandonner")->assertOk();

        $this->assertSame(10, $membre->sanctions()->whereNotNull('annulee_le')->count());
        $this->getJson("/api/v1/sanctions?membre_id={$membre->id}")->assertJsonPath('data.0.etat', 'annulee');
        $this->postJson('/api/v1/cotisations/encaisser', ['membre_id' => $membre->id, 'num_semaine' => 11, 'annee' => 2027]);
        $this->assertSame(10, $membre->sanctions()->whereNotNull('annulee_le')->count(), 'une annulation est définitive');
    }

    public function test_une_sanction_payee_reste_comptee(): void
    {
        $membre = $this->membre();
        $this->dimancheApres(1);
        $membre->sanctions()->first()->update(['statut' => 'paye']);
        for ($s = 2; $s <= 11; $s++) {
            $this->dimancheApres($s);
        }

        $this->getJson('/api/v1/dashboard')
            ->assertJsonPath('totaux.sanctions_encaisse', 300)
            ->assertJsonPath('totaux.sanctions_en_attente', 0);
    }

    public function test_apres_son_retour_les_semaines_manquees_sont_de_nouveau_sanctionnees(): void
    {
        $membre = $this->membre();
        for ($s = 1; $s <= 11; $s++) {
            $this->dimancheApres($s);
        }
        $this->payer($membre, 11); // le versement couvre d'abord la semaine 1, la plus ancienne

        $this->dimancheApres(12);

        $this->assertSame(11, $membre->sanctions()->count());
    }
}
