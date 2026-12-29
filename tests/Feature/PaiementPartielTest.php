<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Benefice;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Sanction;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaiementPartielTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-06 10:00:00');
    }

    private function admin(string $role = 'secondaire', ?string $nom = null): Admin
    {
        $n = ++$this->seq;
        $admin = Admin::create([
            'nom'       => $nom ?? "Admin $n",
            'telephone' => '97000000',
            'email'     => "admin$n@example.test",
            'password'  => 'secret123',
        ]);
        $admin->forceFill(['role' => $role])->save();

        return $admin;
    }

    private function membre(int $mise = 1700): Membre
    {
        $tontine = Tontine::firstOrCreate(['montant' => $mise], ['nom' => "Tontine $mise F", 'categorie' => 'petits']);

        return Membre::create([
            'num_registre'     => ++$this->seq,
            'nom'              => "Membre {$this->seq}",
            'telephone'        => '97000000',
            'profession'       => 'Commerçant',
            'date_inscription' => '2027-01-30',
            'tontine_id'       => $tontine->id,
        ]);
    }

    private function encaisser(Membre $membre, ?int $montant = null, int $semaine = 5)
    {
        return $this->postJson('/api/v1/cotisations/encaisser', array_filter([
            'membre_id' => $membre->id, 'num_semaine' => $semaine, 'annee' => 2027, 'montant' => $montant,
        ]));
    }

    private function cotisation(Membre $membre, int $semaine = 5): Cotisation
    {
        return Cotisation::where('membre_id', $membre->id)->where('num_semaine', $semaine)->where('annee', 2027)->firstOrFail();
    }

    public function test_sans_montant_on_encaisse_la_mise_complete(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();

        $this->encaisser($membre)->assertCreated()
            ->assertJson(['statut' => 'paye', 'montant' => 1700, 'reste' => 0, 'paye' => true]);
    }

    public function test_un_montant_inferieur_a_la_mise_donne_une_semaine_partielle(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();

        $this->encaisser($membre, 1000)->assertCreated()
            ->assertJson(['statut' => 'partiel', 'montant' => 1000, 'reste' => 700, 'paye' => false]);
    }

    public function test_le_reste_complete_la_semaine(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $this->encaisser($membre, 1000);

        $this->encaisser($membre)->assertCreated()
            ->assertJson(['statut' => 'paye', 'montant' => 1700, 'reste' => 0]);
        $this->assertSame(2, $this->cotisation($membre)->versements()->count());
    }

    public function test_ce_qui_depasse_le_reste_part_sur_la_semaine_suivante(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $this->encaisser($membre, 1000);

        $this->encaisser($membre, 800)->assertCreated();

        $this->assertSame('paye', $this->cotisation($membre)->statut);
        $this->assertSame(100, $this->cotisation($membre, 6)->montant);
    }

    public function test_avant_2026_on_ne_peut_pas_payer_plus_que_le_reste(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $membre->registres()->create(['annee' => 2025, 'num_registre' => $membre->num_registre]);
        $paye = fn (int $montant) => $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $membre->id, 'num_semaine' => 50, 'annee' => 2025, 'montant' => $montant,
        ]);
        $paye(1000)->assertCreated();

        $paye(800)->assertStatus(422)
            ->assertJsonPath('message', 'Le reste à payer pour cette semaine est de 700 F.');
    }

    public function test_une_semaine_complete_reste_refusee_en_doublon(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $this->encaisser($membre);

        $this->encaisser($membre, 500)->assertStatus(409);
    }

    public function test_une_semaine_partielle_ne_compte_pas_comme_payee(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $this->encaisser($membre, 1000);

        $this->assertSame(0, $membre->fresh()->semaines_cotisees);
        $this->assertFalse($membre->fresh()->aPayeSemaine(5, 2027));
    }

    public function test_l_argent_partiel_compte_dans_le_total_cotise(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $this->encaisser($membre, 1000);

        $this->assertSame(1000, $membre->fresh()->total_cotise_cfa);
    }

    public function test_une_semaine_partielle_recoit_la_sanction_de_retard(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $this->encaisser($membre, 1000);

        $this->artisan('tontine:sanctionner-retard', ['--semaine' => 5])->assertSuccessful();

        $this->assertTrue(Sanction::where('membre_id', $membre->id)->where('motif', 'retard_cotisation')->exists());
    }

    public function test_la_caisse_credite_chaque_admin_de_son_propre_versement(): void
    {
        $koffi  = $this->admin('secondaire', 'Koffi');
        $afi    = $this->admin('secondaire', 'Afi');
        $membre = $this->membre();

        Sanctum::actingAs($koffi);
        $this->encaisser($membre, 1000);
        Sanctum::actingAs($afi);
        $this->encaisser($membre);

        Sanctum::actingAs($this->admin('principal'));
        $caisse = collect($this->getJson('/api/v1/caisse?date=2027-02-06')->assertOk()->json('admins'))->keyBy('nom');

        $this->assertSame(1000, $caisse['Koffi']['total']);
        $this->assertSame(700, $caisse['Afi']['total']);
    }

    public function test_annuler_une_semaine_partielle_la_remet_a_zero(): void
    {
        $koffi  = $this->admin();
        $membre = $this->membre();
        Sanctum::actingAs($koffi);
        $this->encaisser($membre, 1000);

        $this->putJson('/api/v1/cotisations/'.$this->cotisation($membre)->id.'/annuler')->assertOk();

        $cot = $this->cotisation($membre);
        $this->assertSame('impaye', $cot->statut);
        $this->assertSame(0, $cot->montant);
        Sanctum::actingAs($this->admin('principal'));
        $this->assertSame(0, $this->getJson('/api/v1/caisse?date=2027-02-06')->json('total'));
    }

    public function test_le_secondaire_ne_peut_pas_annuler_si_un_autre_a_complete(): void
    {
        $koffi  = $this->admin();
        $membre = $this->membre();
        Sanctum::actingAs($koffi);
        $this->encaisser($membre, 1000);
        Sanctum::actingAs($this->admin());
        $this->encaisser($membre);

        Sanctum::actingAs($koffi);
        $this->putJson('/api/v1/cotisations/'.$this->cotisation($membre)->id.'/annuler')->assertForbidden();
    }

    public function test_la_liste_de_la_semaine_montre_le_reste_a_payer(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $this->encaisser($membre, 1000);

        $ligne = collect($this->getJson('/api/v1/cotisations/semaine/5?annee=2027')->json('membres'))
            ->firstWhere('membre_id', $membre->id);

        $this->assertSame('partiel', $ligne['statut']);
        $this->assertFalse($ligne['paye']);
        $this->assertSame(1000, $ligne['montant_paye']);
        $this->assertSame(700, $ligne['reste']);
    }

    public function test_annuler_le_complement_revient_a_la_semaine_partielle(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();
        $this->encaisser($membre, 1000);
        $this->encaisser($membre);

        $this->putJson('/api/v1/cotisations/'.$this->cotisation($membre)->id.'/annuler')
            ->assertOk()
            ->assertJson(['statut' => 'partiel', 'montant' => 1000, 'reste' => 700, 'paye' => false]);

        $this->assertSame(1000, $membre->fresh()->total_cotise_cfa);
        Sanctum::actingAs($this->admin('principal'));
        $this->assertSame(1000, $this->getJson('/api/v1/caisse?date=2027-02-06')->json('total'));
    }

    public function test_le_prelevement_attend_que_la_premiere_semaine_soit_complete(): void
    {
        Sanctum::actingAs($this->admin('principal'));
        $membre = $this->membre(1700);

        $this->encaisser($membre, 1000)->assertCreated()->assertJsonPath('prelevement', null);
        $this->assertSame(0, Benefice::count());

        $this->encaisser($membre, 700)->assertCreated()->assertJsonPath('prelevement.montant', 1700);
        $this->assertSame(1, Benefice::count());
    }
}
