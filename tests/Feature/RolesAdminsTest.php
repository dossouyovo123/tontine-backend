<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RolesAdminsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-06 10:00:00');
    }

    private function admin(string $role = 'secondaire', array $attrs = []): Admin
    {
        $n = ++$this->seq;
        $admin = Admin::create(array_merge([
            'nom'       => "Admin $n",
            'telephone' => '97000000',
            'email'     => "admin$n@example.test",
            'password'  => 'secret123',
        ], $attrs));
        $admin->forceFill(['role' => $role] + array_intersect_key($attrs, array_flip(['is_active', 'must_change_password'])))->save();

        return $admin;
    }

    private function membre(): Membre
    {
        $tontine = Tontine::firstOrCreate(['montant' => 5000], ['nom' => 'Tontine 5 000 F', 'categorie' => 'petits']);

        return Membre::create([
            'num_registre'     => ++$this->seq,
            'nom'              => "Membre {$this->seq}",
            'telephone'        => '97000000',
            'profession'       => 'Commerçant',
            'date_inscription' => '2027-01-30',
            'tontine_id'       => $tontine->id,
        ]);
    }

    private function encaisser(Membre $membre, int $semaine = 5)
    {
        return $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $membre->id, 'num_semaine' => $semaine, 'annee' => 2027,
        ]);
    }

    // ── Accès par rôle ─────────────────────────────────────────

    public function test_secondaire_n_agit_que_sur_les_encaissements(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();

        $this->postJson('/api/v1/distributions', [])->assertForbidden();
        $this->postJson('/api/v1/sanctions', [])->assertForbidden();
        $this->postJson('/api/v1/depenses', [])->assertForbidden();
        $this->postJson('/api/v1/benefices/calculer', [])->assertForbidden();
        $this->getJson('/api/v1/complements')->assertForbidden();
        $this->putJson("/api/v1/membres/{$membre->id}", ['nom' => 'X'])->assertForbidden();
        $this->deleteJson("/api/v1/membres/{$membre->id}")->assertForbidden();
        $this->postJson("/api/v1/membres/{$membre->id}/abandonner")->assertForbidden();
        $this->getJson('/api/v1/admins')->assertForbidden();
        $this->getJson('/api/v1/audit')->assertForbidden();
    }

    public function test_secondaire_voit_le_tableau_de_bord_et_tous_les_historiques(): void
    {
        Sanctum::actingAs($this->admin());

        foreach (['dashboard', 'stats/cotisations', 'stats/sanctions', 'stats/membres', 'distributions',
            'distributions/soldes', 'benefices', 'benefices/stats', 'depenses'] as $route) {
            $this->getJson("/api/v1/$route")->assertOk();
        }
    }

    public function test_secondaire_consulte_les_membres_et_leurs_sanctions(): void
    {
        Sanctum::actingAs($this->admin());
        $membre = $this->membre();

        $this->getJson('/api/v1/membres')->assertOk();
        $this->getJson("/api/v1/membres/{$membre->id}")->assertOk();
        $this->getJson("/api/v1/membres/{$membre->id}/historique")->assertOk();
        $this->getJson('/api/v1/sanctions')->assertOk();
        $this->getJson('/api/v1/tontines')->assertOk();
    }

    public function test_principal_accede_au_tableau_de_bord(): void
    {
        Sanctum::actingAs($this->admin('principal'));

        $this->getJson('/api/v1/dashboard')->assertOk();
    }

    // ── Membres ────────────────────────────────────────────────

    public function test_secondaire_cree_un_membre_et_son_nom_est_trace(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $tontine = Tontine::create(['montant' => 5000, 'nom' => 'Tontine 5 000 F', 'categorie' => 'petits']);

        $this->postJson('/api/v1/membres', [
            'nom' => 'Nouveau', 'telephone' => '97111111',
            'profession' => 'Couturière', 'tontine_id' => $tontine->id,
        ])->assertCreated();

        $this->assertSame($admin->id, Membre::where('nom', 'Nouveau')->value('cree_par'));
    }

    // ── Encaissement ───────────────────────────────────────────

    public function test_encaissement_trace_l_admin(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $membre = $this->membre();

        $this->encaisser($membre)->assertCreated();

        $cotisation = Cotisation::sole();
        $this->assertSame($admin->id, $cotisation->encaisse_par);
        $this->assertNotNull($cotisation->encaisse_le);
    }

    public function test_encaisser_une_semaine_deja_payee_est_refuse(): void
    {
        $membre = $this->membre();
        Sanctum::actingAs($this->admin(attrs: ['nom' => 'Koffi']));
        $this->encaisser($membre)->assertCreated();

        Sanctum::actingAs($this->admin());
        $this->encaisser($membre)
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'Déjà encaissé par Koffi le 06/02/2027 à 11:00.']);
    }

    // ── Annulation ─────────────────────────────────────────────

    public function test_secondaire_annule_son_encaissement_le_jour_meme(): void
    {
        Sanctum::actingAs($this->admin());
        $this->encaisser($this->membre());
        $cotisation = Cotisation::sole();

        $this->putJson("/api/v1/cotisations/{$cotisation->id}/annuler")->assertOk();

        $this->assertSame('impaye', $cotisation->fresh()->statut);
    }

    public function test_secondaire_ne_peut_pas_annuler_l_encaissement_d_un_autre(): void
    {
        $membre = $this->membre();
        Sanctum::actingAs($this->admin());
        $this->encaisser($membre);

        Sanctum::actingAs($this->admin());
        $this->putJson('/api/v1/cotisations/' . Cotisation::sole()->id . '/annuler')->assertForbidden();
    }

    public function test_secondaire_ne_peut_pas_annuler_le_lendemain(): void
    {
        Sanctum::actingAs($this->admin());
        $this->encaisser($this->membre());

        $this->travelTo('2027-02-07 10:00:00');
        $this->putJson('/api/v1/cotisations/' . Cotisation::sole()->id . '/annuler')->assertForbidden();
    }

    public function test_principal_annule_avec_un_motif_obligatoire(): void
    {
        Sanctum::actingAs($this->admin());
        $this->encaisser($this->membre());
        $cotisation = Cotisation::sole();

        $principal = $this->admin('principal');
        Sanctum::actingAs($principal);
        $this->travelTo('2027-03-01 10:00:00');

        $this->putJson("/api/v1/cotisations/{$cotisation->id}/annuler")->assertUnprocessable();
        $this->putJson("/api/v1/cotisations/{$cotisation->id}/annuler", ['motif' => 'Erreur de membre'])->assertOk();

        $cotisation->refresh();
        $this->assertSame('impaye', $cotisation->statut);
        $this->assertSame($principal->id, $cotisation->annule_par);
        $this->assertSame('Erreur de membre', $cotisation->motif_annulation);
    }

    // ── Caisse du jour ─────────────────────────────────────────

    public function test_caisse_du_jour_par_admin(): void
    {
        $koffi = $this->admin(attrs: ['nom' => 'Koffi']);
        $awa   = $this->admin(attrs: ['nom' => 'Awa']);

        Sanctum::actingAs($koffi);
        $this->encaisser($this->membre());
        $this->encaisser($this->membre());
        Sanctum::actingAs($awa);
        $this->encaisser($this->membre());

        Sanctum::actingAs($this->admin('principal'));
        $caisse = $this->getJson('/api/v1/caisse?date=2027-02-06')->assertOk()->json('admins');
        $this->assertEqualsCanonicalizing([
            ['admin_id' => $koffi->id, 'nom' => 'Koffi', 'nb_encaissements' => 2, 'total' => 10000],
            ['admin_id' => $awa->id,   'nom' => 'Awa',   'nb_encaissements' => 1, 'total' => 5000],
        ], $caisse);

        Sanctum::actingAs($awa);
        $this->assertSame(
            [['admin_id' => $awa->id, 'nom' => 'Awa', 'nb_encaissements' => 1, 'total' => 5000]],
            $this->getJson('/api/v1/caisse?date=2027-02-06')->assertOk()->json('admins'),
        );
    }

    // ── Gestion des comptes ────────────────────────────────────

    public function test_principal_cree_un_secondaire_qui_doit_changer_son_mot_de_passe(): void
    {
        Sanctum::actingAs($this->admin('principal'));

        $this->postJson('/api/v1/admins', [
            'nom' => 'Awa', 'telephone' => '96000000',
            'email' => 'awa@example.test', 'password' => 'provisoire1',
        ])->assertCreated();

        $awa = Admin::where('email', 'awa@example.test')->sole();
        $this->assertSame('secondaire', $awa->role);
        $this->assertTrue($awa->must_change_password);

        $this->postJson('/api/v1/login', ['email' => 'awa@example.test', 'password' => 'provisoire1'])
            ->assertOk()
            ->assertJsonPath('admin.role', 'secondaire')
            ->assertJsonPath('admin.must_change_password', true);
    }

    public function test_mot_de_passe_provisoire_bloque_tout_sauf_le_changement(): void
    {
        $awa = $this->admin(attrs: ['must_change_password' => true]);
        Sanctum::actingAs($awa);

        $this->getJson('/api/v1/membres')->assertForbidden();
        $this->getJson('/api/v1/me')->assertOk();

        $this->putJson('/api/v1/me', [
            'password' => 'nouveau123', 'password_confirmation' => 'nouveau123',
        ])->assertOk();

        $this->assertFalse($awa->fresh()->must_change_password);
        $this->getJson('/api/v1/membres')->assertOk();
    }

    public function test_compte_desactive_ne_peut_plus_se_connecter(): void
    {
        $awa = $this->admin(attrs: ['email' => 'awa@example.test']);
        $awa->createToken('t');

        Sanctum::actingAs($this->admin('principal'));
        $this->postJson("/api/v1/admins/{$awa->id}/desactiver")->assertOk();

        $this->assertSame(0, $awa->tokens()->count());
        $this->postJson('/api/v1/login', ['email' => 'awa@example.test', 'password' => 'secret123'])
            ->assertForbidden();

        $this->postJson("/api/v1/admins/{$awa->id}/reactiver")->assertOk();
        $this->assertTrue($awa->fresh()->is_active);
    }

    public function test_le_principal_ne_peut_pas_etre_desactive(): void
    {
        $principal = $this->admin('principal');
        Sanctum::actingAs($principal);

        $this->postJson("/api/v1/admins/{$principal->id}/desactiver")->assertUnprocessable();
    }

    public function test_la_liste_de_la_semaine_indique_qui_a_encaisse(): void
    {
        $koffi = $this->admin('secondaire', ['nom' => 'Koffi']);
        $membre = $this->membre();
        Sanctum::actingAs($koffi);
        $this->encaisser($membre)->assertSuccessful();

        Sanctum::actingAs($this->admin('secondaire'));
        $ligne = collect($this->getJson('/api/v1/cotisations/semaine/5?annee=2027')
            ->assertOk()->json('membres'))->firstWhere('membre_id', $membre->id);

        $this->assertTrue($ligne['paye']);
        $this->assertSame('Koffi', $ligne['encaisse_par']);
        $this->assertSame('11:00', $ligne['encaisse_a']); // 10:00 UTC = 11:00 à Porto-Novo
    }
}
