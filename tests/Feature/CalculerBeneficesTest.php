<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CalculerBeneficesTest extends TestCase
{
    use RefreshDatabase;

    public function test_calcul_manuel_refuse_a_partir_du_cycle_automatique(): void
    {
        $this->travelTo('2027-12-26 10:00:00');
        $principal = Admin::create([
            'nom' => 'Admin', 'telephone' => '97000000',
            'email' => 'admin@example.test', 'password' => 'secret',
        ]);
        $principal->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($principal);

        $this->postJson('/api/v1/benefices/calculer', ['annee' => 2027])
            ->assertStatus(422);
    }
}
