<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** En 2027 : janvier a 5 samedis (semaines 1 à 5), février en a 4 (semaines 6 à 9). */
class MembresMensuelsTest extends TestCase
{
    use RefreshDatabase;

    private Tontine $tontine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-04 10:00:00');
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $this->tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
    }

    private function membre(string $frequence = 'mensuel'): Membre
    {
        return Membre::create([
            'num_registre' => Membre::count() + 1, 'nom' => 'Salarié '.Membre::count(), 'telephone' => '97',
            'profession' => 'Comptable', 'date_inscription' => '2027-01-01', 'tontine_id' => $this->tontine->id,
            'frequence' => $frequence,
        ]);
    }

    private function payees(Membre $membre): array
    {
        return Cotisation::where('membre_id', $membre->id)->where('statut', 'paye')->orderBy('num_semaine')
            ->pluck('num_semaine')->all();
    }

    public function test_on_choisit_le_paiement_par_mois_a_l_inscription(): void
    {
        $id = $this->postJson('/api/v1/membres', [
            'nom' => 'Afi', 'telephone' => '97', 'profession' => 'Comptable',
            'tontine_id' => $this->tontine->id, 'frequence' => 'mensuel',
        ])->assertCreated()->assertJsonPath('frequence', 'mensuel')->json('id');

        $this->getJson("/api/v1/membres/$id")->assertJsonPath('membre.frequence', 'mensuel');
        $this->postJson('/api/v1/membres', [
            'nom' => 'Kodjo', 'telephone' => '97', 'profession' => 'Comptable', 'tontine_id' => $this->tontine->id,
        ])->assertJsonPath('frequence', 'hebdo');
    }

    public function test_le_mois_se_paie_selon_le_nombre_de_samedis(): void
    {
        $membre = $this->membre();

        $this->postJson('/api/v1/cotisations/encaisser', ['membre_id' => $membre->id, 'num_semaine' => 1, 'annee' => 2027])
            ->assertCreated()->assertJsonPath('verse', 50000);
        $this->assertSame([1, 2, 3, 4, 5], $this->payees($membre));

        $this->travelTo('2027-02-08 10:00:00');
        $this->postJson('/api/v1/cotisations/encaisser', ['membre_id' => $membre->id, 'num_semaine' => 6, 'annee' => 2027])
            ->assertCreated()->assertJsonPath('verse', 40000);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], $this->payees($membre));
    }

    public function test_le_mois_en_cours_passe_avant_les_mois_en_retard(): void
    {
        $membre = $this->membre(); // janvier (semaines 1 à 5) jamais payé
        $this->travelTo('2027-02-06 10:00:00');
        $this->postJson('/api/v1/cotisations/encaisser', ['membre_id' => $membre->id, 'num_semaine' => 6, 'annee' => 2027])
            ->assertCreated()->assertJsonPath('verse', 40000);
        $this->assertSame([6, 7, 8, 9], $this->payees($membre));

        $this->travelTo('2027-03-06 10:00:00');
        $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $membre->id, 'num_semaine' => 10, 'annee' => 2027, 'montant' => 80000,
        ])->assertCreated();

        // Mars (10 à 13), puis janvier en remontant : seul le 2 janvier reste dû.
        $this->assertSame([2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13], $this->payees($membre));
    }

    public function test_le_mois_entier_passe_avant_les_retards_meme_paye_au_milieu_du_mois(): void
    {
        $membre = $this->membre();
        $this->travelTo('2027-02-20 10:00:00');

        $reponse = $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $membre->id, 'num_semaine' => 8, 'annee' => 2027, 'montant' => 50000,
        ])->assertCreated();

        $this->assertSame([8, 7, 6, 9, 5], array_column($reponse->json('repartition'), 'num_semaine'));
    }

    public function test_un_ancien_samedi_reste_du_sans_nouvelle_sanction(): void
    {
        $membre = $this->membre();
        $this->travelTo('2027-01-31 08:00:00');
        $this->artisan('tontine:sanctionner-retard', ['--semaine' => 5])->assertSuccessful();
        $this->travelTo('2027-02-06 10:00:00');
        $this->postJson('/api/v1/cotisations/encaisser', ['membre_id' => $membre->id, 'num_semaine' => 6, 'annee' => 2027])->assertCreated();

        $this->travelTo('2027-02-28 08:00:00');
        $this->artisan('tontine:sanctionner-retard', ['--semaine' => 9])->assertSuccessful();

        $this->assertSame(1, $membre->sanctions()->count());
    }

    public function test_la_liste_d_encaissement_donne_le_reste_du_mois(): void
    {
        $membre = $this->membre();

        $this->getJson('/api/v1/cotisations/semaine/1?annee=2027')
            ->assertJsonPath('membres.0.frequence', 'mensuel')
            ->assertJsonPath('membres.0.reste_du_mois', 50000);
    }

    public function test_une_seule_sanction_si_le_mois_n_est_pas_paye_au_dernier_samedi(): void
    {
        $mensuel = $this->membre();
        $payeur = $this->membre();
        $this->postJson('/api/v1/cotisations/encaisser', ['membre_id' => $payeur->id, 'num_semaine' => 1, 'annee' => 2027])->assertCreated();

        for ($s = 1; $s <= 5; $s++) {
            $this->travelTo(now()->setDate(2027, 1, 3)->addWeeks($s - 1)->setTime(8, 0));
            $this->artisan('tontine:sanctionner-retard', ['--semaine' => $s])->assertSuccessful();
        }

        $this->assertSame(1, $mensuel->sanctions()->count());
        $this->assertSame(0, $payeur->sanctions()->count());
    }

    public function test_un_mensuel_n_est_pas_en_retard_dans_le_mois(): void
    {
        $this->membre();
        $this->membre('hebdo');

        $this->getJson('/api/v1/dashboard')->assertJsonPath('cotisations_semaine.retard', 1);
    }
}
