<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Distribution;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SignatureDistributionTest extends TestCase
{
    use RefreshDatabase;

    // Plus petit PNG valide (1x1 transparent).
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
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
            'signature' => self::PNG,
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
                ."Je m'engage à respecter les articles 13 et 14 du règlement de l'association. "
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
}
