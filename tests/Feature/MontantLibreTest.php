<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** En plus des tontines de la liste, le chef peut saisir le montant à la main. */
class MontantLibreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-04 10:00:00');
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        Tontine::create(['montant' => 1000, 'nom' => 'Tontine 1 000 F', 'categorie' => 'petits']);
    }

    private function inscrire(array $montant)
    {
        return $this->postJson('/api/v1/membres', ['nom' => 'Afi '.Membre::count(), 'telephone' => '97', 'profession' => 'X'] + $montant);
    }

    public function test_un_montant_saisi_a_la_main_devient_la_mise_du_membre(): void
    {
        $this->inscrire(['montant_libre' => 2750])->assertCreated()->assertJsonPath('montant_cotisation', 2750);
        $this->inscrire(['montant_libre' => 2750])->assertCreated()->assertJsonPath('montant_cotisation', 2750);

        // Le montant libre ne vient pas encombrer la liste des tontines.
        $this->assertSame(1, Tontine::where('montant', 2750)->count());
        $montants = collect($this->getJson('/api/v1/tontines')->json('categories'))->flatMap(fn ($c) => collect($c['tontines'] ?? $c)->pluck('montant'));
        $this->assertNotContains(2750, $montants->all());
    }

    public function test_un_montant_deja_dans_la_liste_reprend_la_tontine_existante(): void
    {
        $id = $this->inscrire(['montant_libre' => 1000])->assertCreated()->json('id');

        $this->assertSame('Tontine 1 000 F', Membre::find($id)->tontine->nom);
    }

    public function test_il_faut_une_tontine_ou_un_montant(): void
    {
        $this->inscrire([])->assertStatus(422)->assertJsonValidationErrors('tontine_id');
        $this->inscrire(['montant_libre' => 0])->assertStatus(422)->assertJsonValidationErrors('montant_libre');
    }
}
