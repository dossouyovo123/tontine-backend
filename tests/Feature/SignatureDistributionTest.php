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

class SignatureDistributionTest extends TestCase
{
    use RefreshDatabase;

    // Plus petit PNG valide (1x1 transparent).
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    // En-tête JPEG suffisant pour la validation (photo de carte CIP).
    public const JPEG = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQAAAQABAAD/2Q==';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2027-03-06 10:00:00');
        $this->admin = Admin::create([
            'nom' => 'Principal', 'telephone' => '97000000',
            'email' => 'principal@example.test', 'password' => 'secret123',
        ]);
        $this->admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($this->admin);
    }

    private function membre(): Membre
    {
        $tontine = Tontine::firstOrCreate(['montant' => 1700], ['nom' => 'Tontine 1 700 F', 'categorie' => 'petits']);

        return Membre::create([
            'num_registre' => 1, 'nom' => 'Kossi Mensah', 'telephone' => '97000000',
            'profession' => 'Commerçant', 'date_inscription' => '2027-01-02', 'tontine_id' => $tontine->id,
        ]);
    }

    private function distribuer(Membre $membre, array $extra = [])
    {
        return $this->postJson('/api/v1/distributions', array_merge([
            'membre_id' => $membre->id, 'montant' => 50000, 'date_distribution' => '2027-03-06',
            'signature' => self::PNG, 'membre_npi' => '1234567890',
            'temoin_nom' => 'Afi Dossou', 'temoin_npi' => '0987654321', 'temoin_signature' => self::PNG,
            'temoin2_nom' => 'Koffi Dossou', 'temoin2_npi' => '1122334455', 'temoin2_signature' => self::PNG,
            'cip_membre' => self::JPEG, 'cip_temoin' => self::JPEG, 'cip_temoin2' => self::JPEG,
        ], $extra));
    }

    public function test_une_distribution_exige_la_signature_du_membre(): void
    {
        $membre = $this->membre();

        $this->distribuer($membre, ['signature' => null])->assertStatus(422)->assertJsonValidationErrors('signature');
        $this->distribuer($membre, ['signature' => 'pas une image'])->assertStatus(422)->assertJsonValidationErrors('signature');

        $this->assertSame(0, Distribution::count());
    }

    public function test_la_distribution_garde_la_phrase_la_note_et_la_signature(): void
    {
        $membre = $this->membre();

        $id = $this->distribuer($membre, ['note' => 'Remis en espèces'])->assertCreated()
            ->assertJsonPath('signee', true)
            ->assertJsonPath('signee_le', '06/03/2027 11:00')
            ->assertJsonPath('remis_par', 'Principal')
            ->assertJsonPath('note', 'Remis en espèces')
            ->assertJsonPath('recu', "Je soussigné Kossi Mensah, reconnait avoir ramassé en tranche. "
                ."Je m'engage à respecter les articles 14 et 15 du règlement de l'association. "
                ."J'accepte, ainsi que mes témoins, que la photo de nos cartes CIP soit conservée comme preuve de la remise "
                ."jusqu'à un an après la fin de la tontine. "
                .'Le présent document lui est délivré pour servir et valoir ce que de droit.')
            ->json('id');

        $this->getJson("/api/v1/distributions/$id")->assertOk()->assertJsonPath('signature', self::PNG);
    }

    public function test_la_liste_ne_transporte_pas_l_image_de_signature(): void
    {
        $this->distribuer($this->membre())->assertCreated();

        $ligne = $this->getJson('/api/v1/distributions')->assertOk()->json('data.0');

        $this->assertTrue($ligne['signee']);
        $this->assertArrayNotHasKey('signature', $ligne);
    }

    public function test_une_distribution_signee_ne_peut_plus_etre_modifiee(): void
    {
        $id = $this->distribuer($this->membre())->json('id');

        $this->putJson("/api/v1/distributions/$id", ['montant' => 60000])->assertStatus(422);

        $this->assertSame(50000, Distribution::find($id)->montant);
    }

    public function test_une_ancienne_distribution_apparait_non_signee(): void
    {
        $membre = $this->membre();
        Distribution::create(['membre_id' => $membre->id, 'montant' => 20000, 'date_distribution' => '2026-06-06']);

        $this->getJson('/api/v1/distributions')->assertOk()->assertJsonPath('data.0.signee', false);
        $this->getJson("/api/v1/membres/{$membre->id}")->assertOk()
            ->assertJsonPath('membre.distributions.0.signee', false);
    }

    public function test_une_distribution_exige_le_npi_du_membre_et_un_temoin_qui_signe(): void
    {
        $membre = $this->membre();

        foreach (['membre_npi', 'temoin_nom', 'temoin_npi', 'temoin_signature'] as $champ) {
            $this->distribuer($membre, [$champ => null])->assertStatus(422)->assertJsonValidationErrors($champ);
        }
        $this->distribuer($membre, ['membre_npi' => '12345'])->assertStatus(422)->assertJsonValidationErrors('membre_npi');
        $this->distribuer($membre, ['temoin_npi' => '1234567890'])->assertStatus(422)
            ->assertJsonPath('errors.temoin_npi.0', 'Le témoin doit être une autre personne que le membre.');
        $this->distribuer($membre, ['temoin_signature' => 'pas une image'])->assertStatus(422)->assertJsonValidationErrors('temoin_signature');

        $this->assertSame(0, Distribution::count());
    }

    public function test_un_seul_temoin_suffit(): void
    {
        $membre = $this->membre();

        $id = $this->distribuer($membre, [
            'temoin2_nom' => null, 'temoin2_npi' => null, 'temoin2_signature' => null, 'cip_temoin2' => null,
        ])->assertCreated()->assertJsonPath('temoin2', null)->json('id');

        $this->assertNull(Distribution::find($id)->cip_temoin2);
        Storage::disk('local')->assertMissing("cip/$id/temoin2.jpg");
    }

    public function test_un_second_temoin_commence_doit_etre_complet_et_distinct(): void
    {
        $membre = $this->membre();
        $sansTemoin2 = ['temoin2_nom' => null, 'temoin2_npi' => null, 'temoin2_signature' => null, 'cip_temoin2' => null];

        $this->distribuer($membre, ['temoin2_nom' => 'Koffi Dossou'] + $sansTemoin2)->assertStatus(422)
            ->assertJsonValidationErrors(['temoin2_npi', 'temoin2_signature', 'cip_temoin2']);
        $this->distribuer($membre, ['temoin2_npi' => '0987654321'])->assertStatus(422)
            ->assertJsonPath('errors.temoin2_npi.0', 'Les deux témoins doivent être des personnes différentes.');
        $this->distribuer($membre, ['temoin2_npi' => '1234567890'])->assertStatus(422)
            ->assertJsonValidationErrors('temoin2_npi');

        $this->assertSame(0, Distribution::count());
    }

    public function test_le_recu_garde_le_npi_et_le_temoin(): void
    {
        $membre = $this->membre();

        $id = $this->distribuer($membre)->assertCreated()
            ->assertJsonPath('membre_npi', '1234567890')
            ->assertJsonPath('temoin.nom', 'Afi Dossou')
            ->assertJsonPath('temoin.npi', '0987654321')
            ->assertJsonPath('temoin2.nom', 'Koffi Dossou')
            ->assertJsonPath('temoin2.npi', '1122334455')
            ->assertJsonMissingPath('temoin_signature')
            ->assertJsonMissingPath('temoin2_signature')
            ->json('id');

        $this->getJson("/api/v1/distributions/$id")->assertOk()
            ->assertJsonPath('temoin_signature', self::PNG)
            ->assertJsonPath('temoin2_signature', self::PNG);
        $this->assertStringNotContainsString('iVBOR', json_encode(\App\Models\AuditLog::pluck('details')));
    }
}
