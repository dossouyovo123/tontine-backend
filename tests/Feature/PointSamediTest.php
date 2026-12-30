<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Membre;
use App\Models\Sanction;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Le point d'un samedi couvre du samedi au vendredi suivant : les sanctions du dimanche en font partie. */
class PointSamediTest extends TestCase
{
    use RefreshDatabase;

    private Tontine $tontine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-06 10:00:00'); // samedi de la semaine 6
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $this->tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
    }

    private function membre(string $nom, string $inscription = '2027-02-06', array $plus = []): Membre
    {
        return Membre::create([
            'num_registre' => Membre::count() + 1, 'nom' => $nom, 'telephone' => '97', 'profession' => 'X',
            'date_inscription' => $inscription, 'tontine_id' => $this->tontine->id, ...$plus,
        ]);
    }

    private function encaisser(Membre $membre, int $montant, int $semaine = 6): array
    {
        return $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $membre->id, 'num_semaine' => $semaine, 'annee' => 2027, 'montant' => $montant,
        ])->assertCreated()->json();
    }

    private function point(int $semaine = 6, int $annee = 2027): array
    {
        return $this->getJson("/api/v1/cotisations/point/$semaine?annee=$annee")->assertOk()->json();
    }

    public function test_un_membre_qui_paie_est_cotisant_les_autres_non(): void
    {
        $this->encaisser($this->membre('Afi'), 10000);
        $this->membre('Kodjo');

        $point = $this->point();

        $this->assertSame('06/02/2027', $point['date_samedi']);
        $this->assertSame(['Afi'], array_column($point['cotisants'], 'nom'));
        $this->assertSame(10000, $point['cotisants'][0]['montant']);
        $this->assertSame([['num_semaine' => 6, 'montant' => 10000]], $point['cotisants'][0]['semaines']);
        $this->assertSame('paye', $point['cotisants'][0]['statut']);
        $this->assertSame(10000, $point['total_cotise']);
        $this->assertSame(['Kodjo'], array_column($point['non_cotisants'], 'nom'));
        $this->assertSame(10000, $point['non_cotisants'][0]['reste']);
    }

    public function test_un_paiement_parti_sur_un_retard_compte_le_samedi_ou_il_est_recu(): void
    {
        $this->encaisser($this->membre('Gilbert', '2027-01-30'), 10000, 5); // retard choisi à la main

        $point = $this->point();

        $this->assertSame([['num_semaine' => 5, 'montant' => 10000]], $point['cotisants'][0]['semaines']);
        $this->assertSame('impaye', $point['cotisants'][0]['statut'], 'la semaine 6 reste due');
        $this->assertSame([], $point['non_cotisants']);
        $this->assertSame(10000, $point['total_cotise']);

        // Au point de la semaine 5, il est à jour mais l'argent n'est arrivé que plus tard.
        $avant = $this->point(5);
        $this->assertSame(0, $avant['cotisants'][0]['montant']);
        $this->assertSame('06/02/2027', $avant['cotisants'][0]['paye_le']);
        $this->assertSame(0, $avant['total_cotise']);
    }

    public function test_une_semaine_payee_d_avance_ne_fait_ni_retardataire_ni_argent_en_double(): void
    {
        $this->encaisser($this->membre('Afi'), 20000);

        $point = $this->point(7);

        $this->assertSame(['Afi'], array_column($point['cotisants'], 'nom'));
        $this->assertSame(0, $point['cotisants'][0]['montant']);
        $this->assertSame('06/02/2027', $point['cotisants'][0]['paye_le']);
        $this->assertSame(0, $point['total_cotise']);
        $this->assertSame([], $point['non_cotisants']);
    }

    public function test_un_encaissement_annule_ne_compte_pas(): void
    {
        $id = $this->encaisser($this->membre('Afi'), 10000)['id'];
        $this->putJson("/api/v1/cotisations/$id/annuler", ['motif' => 'erreur'])->assertOk();

        $point = $this->point();

        $this->assertSame([], $point['cotisants']);
        $this->assertSame(['Afi'], array_column($point['non_cotisants'], 'nom'));
    }

    public function test_la_sanction_du_dimanche_appartient_au_samedi_de_la_veille(): void
    {
        $kodjo = $this->membre('Kodjo');
        $this->assertFalse($this->point()['sanctions_calculees']);

        $this->travelTo('2027-02-07 07:00:00');
        $this->artisan('tontine:sanctionner-retard', ['--semaine' => 6])->assertSuccessful();
        Sanction::create(['membre_id' => $kodjo->id, 'motif' => 'livret_perdu', 'montant' => 2000, 'statut' => 'paye',
            'date_sanction' => '2027-02-13']); // samedi suivant

        $point = $this->point();

        $this->assertTrue($point['sanctions_calculees']);
        $this->assertCount(1, $point['sanctionnes']);
        $this->assertSame('Kodjo', $point['sanctionnes'][0]['nom']);
        $this->assertSame('retard_cotisation', $point['sanctionnes'][0]['motif']);
        $this->assertSame(300, $point['total_sanctions']);
        $this->assertSame(2000, $this->point(7)['total_sanctions']);
    }

    public function test_une_sanction_annulee_reste_visible_mais_hors_du_total(): void
    {
        Sanction::create(['membre_id' => $this->membre('Kodjo')->id, 'motif' => 'retard_cotisation', 'montant' => 300,
            'statut' => 'en_attente', 'date_sanction' => '2027-02-07', 'annulee_le' => now()]);

        $point = $this->point();

        $this->assertSame('annulee', $point['sanctionnes'][0]['etat']);
        $this->assertSame(0, $point['total_sanctions']);
    }

    public function test_les_non_cotisants_sont_ceux_qui_doivent_la_semaine(): void
    {
        $this->membre('Inscrit apres', '2027-02-10');
        $this->membre('Inactif', plus: ['is_active' => false]);
        $this->membre('Parti avant', plus: ['is_active' => false, 'a_abandonne' => true, 'abandonne_le' => '2027-02-01 10:00:00']);
        $this->membre('Parti le lendemain', plus: ['is_active' => false, 'a_abandonne' => true, 'abandonne_le' => '2027-02-07 07:00:00']);
        $this->membre('Salarie', plus: ['frequence' => 'mensuel']);

        $absents = collect($this->point()['non_cotisants'])->keyBy('nom');

        $this->assertEqualsCanonicalizing(['Parti le lendemain', 'Salarie'], $absents->keys()->all());
        $this->assertSame('mensuel', $absents['Salarie']['frequence']);
    }

    public function test_le_numero_est_celui_du_registre_de_l_annee_demandee(): void
    {
        $afi = $this->membre('Afi', '2026-03-07');
        $afi->registres()->create(['annee' => 2027, 'num_registre' => 40]);

        $this->assertSame(40, $this->point()['non_cotisants'][0]['num_registre']);
        $this->assertSame(1, $this->point(20, 2026)['non_cotisants'][0]['num_registre']);
    }

    public function test_un_ancien_reinscrit_reste_dans_les_points_de_l_annee_passee(): void
    {
        $afi = $this->membre('Afi', '2026-03-07');
        $this->postJson("/api/v1/membres/{$afi->id}/reinscrire", ['tontine_id' => $this->tontine->id])->assertOk();

        $this->assertSame(['Afi'], array_column($this->point(20, 2026)['non_cotisants'], 'nom'));
        $this->assertSame([], $this->point(5, 2027)['non_cotisants'], 'reinscrit le 6 fevrier 2027');
    }

    public function test_une_semaine_hors_de_l_annee_est_refusee(): void
    {
        $this->getJson('/api/v1/cotisations/point/53?annee=2027')->assertStatus(422);
    }
}
