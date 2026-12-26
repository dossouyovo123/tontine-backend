<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Distribution;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Photos des cartes CIP du membre et des deux témoins, preuve de la remise (règlement, art. 9). */
class CartesCipDistributionTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
    private const JPEG = SignatureDistributionTest::JPEG;

    private Admin $principal;
    private Membre $membre;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2027-03-06 10:00:00');
        $this->principal = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $this->principal->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($this->principal);
        $tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
        $this->membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Kossi Mensah', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2027-01-02', 'tontine_id' => $tontine->id,
        ]);
    }

    private function distribuer(array $extra = [])
    {
        return $this->postJson('/api/v1/distributions', array_merge([
            'membre_id' => $this->membre->id, 'montant' => 50000, 'date_distribution' => '2027-03-06',
            'signature' => self::PNG, 'membre_npi' => '1234567890',
            'temoin_nom' => 'Afi Mensah', 'temoin_npi' => '0987654321', 'temoin_signature' => self::PNG,
            'temoin2_nom' => 'Koffi Mensah', 'temoin2_npi' => '1122334455', 'temoin2_signature' => self::PNG,
            'cip_membre' => self::JPEG, 'cip_temoin' => self::JPEG, 'cip_temoin2' => self::JPEG,
        ], $extra));
    }

    public function test_les_trois_cartes_cip_sont_obligatoires_et_doivent_etre_des_photos(): void
    {
        foreach (['cip_membre', 'cip_temoin', 'cip_temoin2'] as $champ) {
            $this->distribuer([$champ => null])->assertStatus(422)->assertJsonValidationErrors($champ);
            $this->distribuer([$champ => self::PNG])->assertStatus(422)->assertJsonValidationErrors($champ);
        }
        $this->assertSame(0, Distribution::count());
    }

    public function test_les_photos_sont_rangees_hors_de_la_base_et_absentes_des_listes(): void
    {
        $id = $this->distribuer()->assertCreated()->assertJsonMissingPath('cip')->json('id');

        Storage::disk('local')->assertExists(["cip/$id/membre.jpg", "cip/$id/temoin.jpg", "cip/$id/temoin2.jpg"]);
        $this->assertStringNotContainsString('/9j/', json_encode(Distribution::find($id)->getAttributes()));
        $this->getJson('/api/v1/distributions')->assertOk()->assertJsonMissingPath('data.0.cip');
    }

    public function test_seul_l_admin_principal_voit_les_photos(): void
    {
        $id = $this->distribuer()->assertCreated()->json('id');

        $this->getJson("/api/v1/distributions/$id")->assertOk()
            ->assertJsonPath('cip.membre', self::JPEG)
            ->assertJsonPath('cip.temoin', self::JPEG)
            ->assertJsonPath('cip.temoin2', self::JPEG);

        $secondaire = Admin::create(['nom' => 'Second', 'telephone' => '96', 'email' => 's@example.test', 'password' => 'secret123']);
        $secondaire->forceFill(['role' => 'secondaire'])->save();
        Sanctum::actingAs($secondaire);
        $this->getJson("/api/v1/distributions/$id")->assertOk()->assertJsonMissingPath('cip');
    }

    public function test_les_photos_sont_supprimees_un_an_apres_la_fin_du_cycle(): void
    {
        $id = $this->distribuer()->assertCreated()->json('id');

        $this->travelTo('2028-12-24 10:00:00'); // fin du cycle 2027 le 25/12/2027 : encore gardées
        $this->artisan('tontine:purger-cartes-cip')->assertSuccessful();
        Storage::disk('local')->assertExists("cip/$id/membre.jpg");

        $this->travelTo('2028-12-25 10:00:00');
        $this->artisan('tontine:purger-cartes-cip')->assertSuccessful();
        Storage::disk('local')->assertMissing(["cip/$id/membre.jpg", "cip/$id/temoin.jpg", "cip/$id/temoin2.jpg"]);
        $this->assertNull(Distribution::find($id)->cip_membre);
        $this->assertSame('1234567890', Distribution::find($id)->membre_npi, 'le reste du reçu est conservé');
    }

    public function test_supprimer_une_distribution_efface_ses_photos(): void
    {
        $id = Distribution::create(['membre_id' => $this->membre->id, 'montant' => 1000, 'date_distribution' => '2027-03-06'])->id;
        Storage::disk('local')->put("cip/$id/membre.jpg", 'x');
        Distribution::find($id)->update(['cip_membre' => "cip/$id/membre.jpg"]);

        $this->deleteJson("/api/v1/distributions/$id")->assertOk();

        Storage::disk('local')->assertMissing("cip/$id/membre.jpg");
    }
}
