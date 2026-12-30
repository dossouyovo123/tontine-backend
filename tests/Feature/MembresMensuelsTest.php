<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Tontine;
use App\Services\Versement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Mois d'un salarié en 2027 : janvier = semaines 2 à 6 (9 janvier au 6 février), février = semaines 7 à 10 ; la semaine 1 est seule. */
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

    private function encaisser(Membre $membre, int $semaine, ?int $montant = null)
    {
        return $this->postJson('/api/v1/cotisations/encaisser', array_filter([
            'membre_id' => $membre->id, 'num_semaine' => $semaine, 'annee' => 2027, 'montant' => $montant,
        ]))->assertCreated();
    }

    private function sanctionner(int $semaine): void
    {
        $this->travelTo(now()->setDate(2027, 1, 3)->addWeeks($semaine - 1)->setTime(8, 0));
        $this->artisan('tontine:sanctionner-retard', ['--semaine' => $semaine])->assertSuccessful();
    }

    public function test_les_mois_de_2027_valides_par_le_responsable(): void
    {
        $versement = app(Versement::class);
        $mois = collect(range(1, 52))->map(fn ($s) => $versement->semainesDuMois(2027, $s))->unique()->values();

        $this->assertSame([1, 5, 4, 4, 4, 5, 4, 5, 4, 4, 5, 4, 3], $mois->map(fn ($m) => count($m))->all());
        $this->assertSame(range(1, 52), $mois->flatten()->all());
    }

    public function test_le_mois_se_paie_selon_le_nombre_de_samedis(): void
    {
        $membre = $this->membre();

        $this->travelTo('2027-01-30 10:00:00');
        $this->encaisser($membre, 5)->assertJsonPath('verse', 50000);
        $this->assertSame([2, 3, 4, 5, 6], $this->payees($membre));

        $this->travelTo('2027-02-27 10:00:00');
        $this->encaisser($membre, 9)->assertJsonPath('verse', 40000);
        $this->assertSame([2, 3, 4, 5, 6, 7, 8, 9, 10], $this->payees($membre));
    }

    public function test_le_premier_samedi_de_l_annee_se_paie_seul(): void
    {
        $membre = $this->membre();

        $this->encaisser($membre, 1)->assertJsonPath('verse', 10000);

        $this->assertSame([1], $this->payees($membre));
    }

    public function test_le_mois_en_cours_passe_avant_les_mois_en_retard(): void
    {
        $membre = $this->membre(); // rien payé en janvier
        $this->travelTo('2027-02-27 10:00:00');
        $this->encaisser($membre, 9);
        $this->assertSame([7, 8, 9, 10], $this->payees($membre));

        $this->travelTo('2027-03-27 10:00:00');
        $this->encaisser($membre, 13, 80000);

        // Mars (11 à 14), puis janvier en remontant : les 2 et 9 janvier restent dus.
        $this->assertSame(range(3, 14), $this->payees($membre));
    }

    public function test_le_mois_entier_passe_avant_les_retards_meme_paye_au_milieu_du_mois(): void
    {
        $membre = $this->membre();
        $this->travelTo('2027-02-20 10:00:00');

        $reponse = $this->encaisser($membre, 8, 50000);

        $this->assertSame([8, 7, 9, 10, 6], array_column($reponse->json('repartition'), 'num_semaine'));
    }

    public function test_un_ancien_samedi_reste_du_sans_nouvelle_sanction(): void
    {
        $membre = $this->membre();
        $this->sanctionner(6);
        $this->travelTo('2027-02-27 10:00:00');
        $this->encaisser($membre, 9);

        $this->sanctionner(10);

        $this->assertSame(1, $membre->sanctions()->count());
    }

    public function test_la_liste_d_encaissement_donne_le_reste_du_mois(): void
    {
        $this->membre();

        $this->getJson('/api/v1/cotisations/semaine/2?annee=2027')
            ->assertJsonPath('membres.0.frequence', 'mensuel')
            ->assertJsonPath('membres.0.reste_du_mois', 50000);
    }

    public function test_une_seule_sanction_apres_le_premier_samedi_du_mois_suivant(): void
    {
        $mensuel = $this->membre();
        $payeur = $this->membre();

        for ($s = 1; $s <= 5; $s++) {
            $this->sanctionner($s);
        }
        $this->assertSame(0, $mensuel->sanctions()->count(), 'il a jusqu\'au 6 février');

        $this->travelTo('2027-02-06 10:00:00');
        $this->encaisser($payeur, 6);
        $this->sanctionner(6);

        $this->assertSame(1, $mensuel->sanctions()->count());
        $this->assertSame(0, $payeur->sanctions()->count(), 'le 2 janvier encore dû ne sanctionne pas');
    }

    public function test_un_mensuel_n_est_pas_en_retard_dans_le_mois(): void
    {
        $this->membre();
        $this->membre('hebdo');

        $this->getJson('/api/v1/dashboard')->assertJsonPath('cotisations_semaine.retard', 1);
    }
}
