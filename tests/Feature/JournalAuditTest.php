<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Sanction;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class JournalAuditTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-06 10:00:00');
    }

    private function admin(string $role = 'secondaire', ?string $nom = null): Admin
    {
        $n = ++$this->seq;
        $admin = Admin::create([
            'nom'       => $nom ?? "Admin $n",
            'telephone' => '97000000',
            'email'     => "admin$n@example.test",
            'password'  => 'secret123',
        ]);
        $admin->forceFill(['role' => $role])->save();

        return $admin;
    }

    private function membre(string $nom = 'Jose'): Membre
    {
        $tontine = Tontine::firstOrCreate(['montant' => 1700], ['nom' => 'Tontine 1 700 F', 'categorie' => 'petits']);

        return Membre::create([
            'num_registre'     => ++$this->seq,
            'nom'              => $nom,
            'telephone'        => '97000000',
            'profession'       => 'Commerçant',
            'date_inscription' => '2027-01-30',
            'tontine_id'       => $tontine->id,
        ]);
    }

    private function encaisser(Membre $membre, ?int $montant = null)
    {
        return $this->postJson('/api/v1/cotisations/encaisser', array_filter([
            'membre_id' => $membre->id, 'num_semaine' => 5, 'annee' => 2027, 'montant' => $montant,
        ]))->assertCreated();
    }

    public function test_un_encaissement_est_journalise_avec_l_admin_et_le_montant(): void
    {
        $koffi = $this->admin('secondaire', 'Koffi');
        $membre = $this->membre();
        Sanctum::actingAs($koffi);
        $this->encaisser($membre, 1000);

        $log = AuditLog::where('action', 'encaissement')->sole();
        $this->assertSame($koffi->id, $log->admin_id);
        $this->assertSame(1000, $log->montant);
        $this->assertSame('Jose · semaine 5 · partiel 1 000 / 1 700 F', $log->libelle);
    }

    public function test_une_annulation_est_journalisee_avec_son_motif(): void
    {
        $membre = $this->membre();
        Sanctum::actingAs($this->admin('principal'));
        $this->encaisser($membre);
        $cotisation = Cotisation::where('membre_id', $membre->id)->sole();

        $this->putJson("/api/v1/cotisations/{$cotisation->id}/annuler", ['motif' => 'Erreur de membre'])->assertOk();

        $log = AuditLog::where('action', 'annulation')->sole();
        $this->assertSame(1700, $log->montant);
        $this->assertSame('Erreur de membre', $log->details['motif']);
    }

    public function test_une_modification_de_membre_garde_l_avant_et_l_apres(): void
    {
        $membre = $this->membre();
        Sanctum::actingAs($this->admin('principal'));

        $this->putJson("/api/v1/membres/{$membre->id}", ['telephone' => '96111111'])->assertOk();

        $log = AuditLog::where('action', 'membre.modifie')->sole();
        $this->assertSame(['97000000', '96111111'], $log->details['changements']['telephone']);
        $this->assertSame('Jose', $log->libelle);
    }

    public function test_une_action_automatique_est_attribuee_au_systeme(): void
    {
        $membre = $this->membre();

        Sanction::create([
            'membre_id' => $membre->id, 'motif' => 'retard_cotisation', 'montant' => 500,
            'date_sanction' => '2027-02-06', 'statut' => 'en_attente', 'auto_genere' => true,
        ]);

        $log = AuditLog::where('action', 'sanction.creee')->sole();
        $this->assertNull($log->admin_id);
        $this->assertSame(500, $log->montant);
    }

    public function test_un_mot_de_passe_n_est_jamais_enregistre(): void
    {
        Sanctum::actingAs($this->admin('principal'));

        $this->postJson('/api/v1/admins', [
            'nom' => 'Afi', 'email' => 'afi@example.test', 'telephone' => '97000000', 'password' => 'provisoire1',
        ])->assertCreated();

        $this->assertTrue(AuditLog::where('action', 'admin.cree')->exists());
        $this->assertStringNotContainsString('provisoire1', AuditLog::all()->toJson());
    }

    public function test_une_ligne_du_journal_ne_peut_etre_ni_modifiee_ni_supprimee(): void
    {
        Sanctum::actingAs($this->admin('principal'));
        $this->membre();
        $log = AuditLog::firstOrFail();

        $this->expectException(LogicException::class);
        $log->update(['libelle' => 'falsifié']);
    }

    public function test_seul_le_principal_consulte_le_journal(): void
    {
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/audit')->assertForbidden();
    }

    public function test_le_principal_filtre_le_journal_par_admin(): void
    {
        $koffi = $this->admin('secondaire', 'Koffi');
        $afi   = $this->admin('secondaire', 'Afi');
        $m1 = $this->membre('Jose');
        $m2 = $this->membre('Paul');
        Sanctum::actingAs($koffi);
        $this->encaisser($m1);
        Sanctum::actingAs($afi);
        $this->encaisser($m2);

        Sanctum::actingAs($this->admin('principal'));
        $lignes = $this->getJson("/api/v1/audit?admin_id={$koffi->id}&type=encaissement")->assertOk()->json('data');

        $this->assertCount(1, $lignes);
        $this->assertSame('Koffi', $lignes[0]['admin']);
        $this->assertStringStartsWith('Jose', $lignes[0]['libelle']);
    }

    public function test_une_connexion_est_journalisee(): void
    {
        $this->admin('principal', 'Blaise');

        $this->postJson('/api/v1/login', ['email' => 'admin1@example.test', 'password' => 'secret123'])->assertOk();

        $this->assertTrue(AuditLog::where('action', 'connexion')->exists());
    }
}
