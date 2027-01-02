<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Sanction;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Chaque année a son registre : tout le monde s'y inscrit (ou s'y réinscrit), numéros repartant de 1. */
class RegistreAnnuelTest extends TestCase
{
    use RefreshDatabase;

    private Tontine $tontine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 10:00:00'); // après la semaine 52 (26/12/2026)
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $this->tontine = Tontine::create(['montant' => 1000, 'nom' => 'Tontine 1 000 F', 'categorie' => 'petits']);
    }

    private function ancien(int $num, string $nom): Membre
    {
        return Membre::create([
            'num_registre' => $num, 'nom' => $nom, 'telephone' => '97', 'profession' => 'X',
            'date_inscription' => '2026-03-07', 'tontine_id' => $this->tontine->id,
        ]);
    }

    public function test_apres_la_semaine_52_on_inscrit_dans_le_registre_de_l_annee_suivante(): void
    {
        $this->ancien(1, 'Afi');
        $this->ancien(2, 'Kodjo');

        $this->postJson('/api/v1/membres', [
            'nom' => 'Nouveau', 'telephone' => '97', 'profession' => 'X', 'tontine_id' => $this->tontine->id,
        ])->assertCreated()->assertJsonPath('num_registre', 1)->assertJsonPath('annee_registre', 2027);
    }

    public function test_un_ancien_membre_se_reinscrit_une_fois_avec_un_nouveau_numero(): void
    {
        $this->ancien(1, 'Afi');
        $kodjo = $this->ancien(2, 'Kodjo');
        $this->getJson("/api/v1/membres/{$kodjo->id}")->assertJsonPath('membre.peut_reinscrire', true);

        $this->postJson("/api/v1/membres/{$kodjo->id}/reinscrire", ['montant_libre' => 2500])
            ->assertOk()
            ->assertJsonPath('num_registre', 1)
            ->assertJsonPath('annee_registre', 2027)
            ->assertJsonPath('montant_cotisation', 2500)
            ->assertJsonPath('peut_reinscrire', false);

        $this->postJson("/api/v1/membres/{$kodjo->id}/reinscrire", [])->assertStatus(422);

        // Le registre 2026 garde son ancien numéro.
        $registre2026 = collect($this->getJson('/api/v1/membres?annee=2026')->assertOk()->json('data'));
        $this->assertSame([1, 2], $registre2026->pluck('num_registre')->all());
        $this->assertSame(2, $registre2026->firstWhere('nom', 'Kodjo')['num_registre']);
        $registre2027 = collect($this->getJson('/api/v1/membres?annee=2027')->json('data'));
        $this->assertSame(['Kodjo'], $registre2027->pluck('nom')->all());
    }

    public function test_l_accueil_ne_compte_que_le_registre_de_l_annee(): void
    {
        $this->ancien(1, 'Afi');
        $this->postJson('/api/v1/membres', [
            'nom' => 'Nouveau', 'telephone' => '97', 'profession' => 'X', 'tontine_id' => $this->tontine->id,
        ])->assertCreated();

        $this->getJson('/api/v1/dashboard')->assertJsonPath('membres.total', 1)->assertJsonPath('membres.actifs', 1);
    }

    public function test_le_nom_d_un_ancien_membre_renvoie_vers_la_reinscription(): void
    {
        $afi = $this->ancien(1, 'Afi');

        $this->postJson('/api/v1/membres', [
            'nom' => 'afi', 'telephone' => '97', 'profession' => 'X', 'montant_libre' => 1234,
        ])->assertStatus(422)
            ->assertJsonPath('errors.nom.0', 'Afi est déjà membre : réinscrivez-le pour 2027.')
            ->assertJsonPath('membre_existant.id', $afi->id)
            ->assertJsonPath('membre_existant.peut_reinscrire', true);

        $this->assertDatabaseMissing('tontines', ['montant' => 1234]);
    }

    public function test_un_doublon_non_reinscriptible_dit_pourquoi(): void
    {
        $this->postJson('/api/v1/membres', [
            'nom' => 'Kodjo', 'telephone' => '97', 'profession' => 'X', 'tontine_id' => $this->tontine->id,
        ])->assertCreated();
        $this->postJson('/api/v1/membres', [
            'nom' => 'kodjo', 'telephone' => '97', 'profession' => 'X', 'tontine_id' => $this->tontine->id,
        ])->assertStatus(422)->assertJsonPath('errors.nom.0', 'Kodjo est déjà inscrit au registre 2027 (N° 1).');

        $afi = $this->ancien(1, 'Afi');
        $afi->update(['a_abandonne' => true]);
        $this->postJson('/api/v1/membres', [
            'nom' => 'Afi', 'telephone' => '97', 'profession' => 'X', 'tontine_id' => $this->tontine->id,
        ])->assertStatus(422)->assertJsonPath('errors.nom.0', 'Afi a abandonné : il ne peut pas être réinscrit.');
    }

    public function test_en_2027_un_membre_non_reinscrit_ne_compte_plus(): void
    {
        $this->ancien(1, 'Afi');
        $kodjo = $this->ancien(2, 'Kodjo');
        $this->postJson("/api/v1/membres/{$kodjo->id}/reinscrire", [])->assertOk();

        $this->travelTo('2027-01-03 08:00:00'); // dimanche de la semaine 1
        Artisan::call('tontine:sanctionner-retard');

        $this->assertSame([$kodjo->id], Sanction::pluck('membre_id')->all());
        $this->assertSame(['Kodjo'], collect($this->getJson('/api/v1/membres?filter=actifs')->json('data'))->pluck('nom')->all());
        $this->assertSame(1, $this->getJson('/api/v1/dashboard')->json('membres.actifs'));
        $grille = collect($this->getJson('/api/v1/cotisations/semaine/1?annee=2027')->assertOk()->json('membres'));
        $this->assertSame(['Kodjo'], $grille->pluck('nom')->all());

        $afi = Membre::where('nom', 'Afi')->first();
        $this->postJson('/api/v1/cotisations/encaisser', ['membre_id' => $afi->id, 'num_semaine' => 1, 'annee' => 2027])
            ->assertStatus(422)->assertJsonPath('message', "Ce membre n'est pas inscrit pour 2027 : réinscrivez-le d'abord.");
    }

    public function test_un_membre_inscrit_fin_decembre_ne_doit_rien_pour_2026(): void
    {
        $id = $this->postJson('/api/v1/membres', [
            'nom' => 'Nouveau', 'telephone' => '97', 'profession' => 'X', 'tontine_id' => $this->tontine->id,
        ])->assertCreated()->json('id');

        $fiche = $this->getJson("/api/v1/membres/$id")->assertOk()
            ->assertJsonPath('membre.annee_registre', 2027)
            ->assertJsonPath('membre.solde.annee', 2027);

        // Rien de dû en 2026 : aucune semaine générée, même pas la 52, ni dans la fiche.
        $this->assertSame(0, Cotisation::where('membre_id', $id)->where('annee', 2026)->count());
        $this->assertEmpty(collect($fiche->json('membre.cotisations'))->where('annee', 2026)->all());
    }
}
