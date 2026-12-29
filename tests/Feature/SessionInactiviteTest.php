<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** On reste connecté tant qu'on utilise l'app ; une heure sans rien faire déconnecte. */
class SessionInactiviteTest extends TestCase
{
    use RefreshDatabase;

    public function test_une_heure_sans_activite_deconnecte(): void
    {
        $this->travelTo('2027-01-04 08:00:00');
        Admin::create(['nom' => 'Blaise', 'telephone' => '97', 'email' => 'b@example.test', 'password' => 'secret123']);
        $token = $this->postJson('/api/v1/login', ['email' => 'b@example.test', 'password' => 'secret123'])->assertOk()->json('token');
        $appel = fn () => $this->withToken($token)->getJson('/api/v1/me');

        // Chaque appel repousse l'échéance : 3 h d'utilisation continue, sans déconnexion.
        foreach (range(1, 4) as $_) {
            $this->travel(50)->minutes();
            $appel()->assertOk();
            $this->app['auth']->forgetGuards();
        }

        $this->travel(61)->minutes();
        $appel()->assertUnauthorized();
    }
}
