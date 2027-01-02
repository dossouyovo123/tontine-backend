<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Journalier : paie du lundi au samedi (6 jours) ; la semaine complète vaut 6 x la mise d'un jour. */
class MembresJournaliersTest extends TestCase
{
    use RefreshDatabase;

    private Tontine $tontine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-02 10:00:00'); // samedi de la semaine 1
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $this->tontine = Tontine::create(['montant' => 1700, 'nom' => 'Journalier 1 700 F', 'categorie' => 'petits']);
    }

    private function membre(int $jour = 1700): Membre
    {
        $tontine = Tontine::firstOrCreate(['montant' => $jour], ['nom' => "Jour $jour", 'categorie' => 'petits']);

        return Membre::create([
            'num_registre' => Membre::count() + 1, 'nom' => 'Vendeuse '.Membre::count(), 'telephone' => '97',
            'profession' => 'Commerçante', 'date_inscription' => '2027-01-01', 'tontine_id' => $tontine->id,
            'frequence' => 'journalier',
        ]);
    }

    private function encaisser(Membre $membre, ?int $montant, int $semaine = 1)
    {
        return $this->postJson('/api/v1/cotisations/encaisser', array_filter([
            'membre_id' => $membre->id, 'num_semaine' => $semaine, 'annee' => 2027, 'montant' => $montant,
        ]));
    }

    private function semaine(Membre $membre, int $s): ?Cotisation
    {
        return Cotisation::where('membre_id', $membre->id)->where('annee', 2027)->where('num_semaine', $s)->first();
    }

    public function test_la_semaine_d_un_journalier_vaut_six_jours(): void
    {
        $membre = $this->membre(1700);

        $this->assertSame(10200, $membre->montant_cotisation);
        $this->assertSame(1700, $membre->montant_journalier);
    }

    public function test_sans_montant_on_encaisse_un_jour(): void
    {
        $membre = $this->membre();

        $this->encaisser($membre, null)->assertCreated()->assertJsonPath('verse', 1700);
        $this->assertSame('partiel', $this->semaine($membre, 1)->statut);
    }

    public function test_six_jours_completent_la_semaine(): void
    {
        $membre = $this->membre();

        $this->encaisser($membre, 1700)->assertCreated();
        $this->assertSame('partiel', $this->semaine($membre, 1)->statut);
        $this->assertSame(1700, $this->semaine($membre, 1)->montant);

        $this->encaisser($membre, 5 * 1700)->assertCreated();
        $this->assertSame('paye', $this->semaine($membre, 1)->statut);
        $this->assertSame(10200, $this->semaine($membre, 1)->montant);
    }

    public function test_un_montant_libre_est_accepte(): void
    {
        $membre = $this->membre();

        $this->encaisser($membre, 5000)->assertCreated()->assertJsonPath('verse', 5000);
        $this->assertSame(5000, $this->semaine($membre, 1)->montant);
    }

    public function test_l_argent_paie_la_semaine_en_cours_puis_remonte(): void
    {
        $this->travelTo('2027-01-16 10:00:00'); // semaine 3
        $membre = $this->membre();

        // 2 semaines complètes : la 3 (en cours) d'abord, puis on remonte sur la 2.
        $reponse = $this->encaisser($membre, 2 * 10200, 3)->assertCreated();

        $this->assertSame([3, 2], array_column($reponse->json('repartition'), 'num_semaine'));
    }

    public function test_la_semaine_incomplete_est_sanctionnee_au_dernier_jour(): void
    {
        $incomplet = $this->membre();
        $complet = $this->membre();
        $this->encaisser($incomplet, 1700)->assertCreated();   // 1 jour sur 6
        $this->encaisser($complet, 10200)->assertCreated();    // semaine complète

        $this->travelTo('2027-01-03 08:00:00'); // dimanche 8 h
        $this->artisan('tontine:sanctionner-retard', ['--semaine' => 1])->assertSuccessful();

        $this->assertSame(1, $incomplet->sanctions()->count());
        $this->assertSame(0, $complet->sanctions()->count());
    }

    public function test_inscription_par_jour_avec_montant_libre(): void
    {
        $id = $this->postJson('/api/v1/membres', [
            'nom' => 'Ada', 'telephone' => '97', 'profession' => 'Commerçante',
            'montant_libre' => 2000, 'frequence' => 'journalier',
        ])->assertCreated()->assertJsonPath('frequence', 'journalier')
            ->assertJsonPath('montant_journalier', 2000)
            ->assertJsonPath('montant_cotisation', 12000)->json('id');

        $this->assertSame('journalier', Membre::find($id)->frequence);
    }
}
