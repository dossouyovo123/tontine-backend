<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Pénalités prévues par le règlement intérieur : article 13 et la note sur le livret. */
class SanctionsReglementTest extends TestCase
{
    use RefreshDatabase;

    private Membre $membre;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = Admin::create(['nom' => 'Principal', 'telephone' => '97', 'email' => 'p@example.test', 'password' => 'secret123']);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
        $tontine = Tontine::create(['montant' => 10000, 'nom' => 'Tontine 10 000 F', 'categorie' => 'grands']);
        $this->membre = Membre::create([
            'num_registre' => 1, 'nom' => 'Membre', 'telephone' => '97', 'profession' => 'Commerçant',
            'date_inscription' => '2027-01-02', 'tontine_id' => $tontine->id,
        ]);
    }

    private function sanctionner(string $motif): int
    {
        return $this->postJson('/api/v1/sanctions', ['membre_id' => $this->membre->id, 'motif' => $motif])
            ->assertCreated()->json('montant');
    }

    public function test_les_montants_suivent_le_reglement(): void
    {
        $this->assertSame(300, $this->sanctionner('retard_cotisation'));
        $this->assertSame(500, $this->sanctionner('absence_non_justifiee'));
        $this->assertSame(2000, $this->sanctionner('livret_perdu'));
    }
}
