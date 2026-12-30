<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VersementLibreTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        // 2027-02-06 est le samedi de la semaine 6.
        parent::setUp();
        $this->travelTo('2027-02-06 10:00:00');
        $admin = Admin::create([
            'nom' => 'Principal', 'telephone' => '97000000',
            'email' => 'principal@example.test', 'password' => 'secret123',
        ]);
        $admin->forceFill(['role' => 'principal'])->save();
        Sanctum::actingAs($admin);
    }

    private function membre(string $inscription = '2027-02-06', int $mise = 10000): Membre
    {
        $tontine = Tontine::firstOrCreate(['montant' => $mise], ['nom' => "Tontine $mise F", 'categorie' => 'grands']);

        return Membre::create([
            'num_registre' => ++$this->seq, 'nom' => "Membre {$this->seq}", 'telephone' => '97000000',
            'profession' => 'Commerçant', 'date_inscription' => $inscription, 'tontine_id' => $tontine->id,
        ]);
    }

    private function encaisser(Membre $membre, ?int $montant, int $semaine = 6)
    {
        return $this->postJson('/api/v1/cotisations/encaisser', array_filter([
            'membre_id' => $membre->id, 'num_semaine' => $semaine, 'annee' => 2027, 'montant' => $montant,
        ]));
    }

    private function semaine(Membre $membre, int $s): ?Cotisation
    {
        return Cotisation::where('membre_id', $membre->id)->where('annee', 2027)->where('num_semaine', $s)->first();
    }

    public function test_un_versement_superieur_a_la_mise_paie_d_avance(): void
    {
        $membre = $this->membre();

        $this->encaisser($membre, 15000)->assertCreated()
            ->assertJsonPath('statut', 'paye')
            ->assertJsonPath('repartition.0.num_semaine', 6)
            ->assertJsonPath('repartition.0.statut', 'paye')
            ->assertJsonPath('repartition.1.num_semaine', 7)
            ->assertJsonPath('repartition.1.statut', 'partiel')
            ->assertJsonPath('repartition.1.montant', 5000)
            ->assertJsonPath('membre.total_cotise_cfa', 15000);

        $this->assertSame('paye', $this->semaine($membre, 6)->statut);
        $this->assertSame(5000, $this->semaine($membre, 7)->montant);
    }

    public function test_plusieurs_semaines_d_avance_comptent_comme_payees(): void
    {
        $membre = $this->membre();

        $this->encaisser($membre, 30000)->assertCreated();

        foreach ([6, 7, 8] as $s) {
            $this->assertSame('paye', $this->semaine($membre, $s)->statut);
        }
        $this->assertNull($this->semaine($membre, 9));
    }

    public function test_la_semaine_choisie_est_payee_puis_on_remonte_vers_les_plus_anciennes(): void
    {
        $this->travelTo('2027-01-30 10:00:00');
        $membre = $this->membre('2027-01-01'); // rien payé depuis le 2 janvier

        $reponse = $this->encaisser($membre, 30000, 5)->assertCreated()->assertJsonPath('num_semaine', 5);

        $this->assertSame([5, 4, 3], array_column($reponse->json('repartition'), 'num_semaine'));
        $this->assertNull($this->semaine($membre, 2));
        $this->assertNull($this->semaine($membre, 1));
    }

    public function test_le_surplus_incomplet_va_sur_le_retard_le_plus_recent(): void
    {
        $this->travelTo('2027-01-30 10:00:00');
        $membre = $this->membre('2027-01-01');

        $this->encaisser($membre, 15000, 5)->assertCreated();

        $this->assertSame('paye', $this->semaine($membre, 5)->statut);
        $this->assertSame('partiel', $this->semaine($membre, 4)->statut);
        $this->assertSame(5000, $this->semaine($membre, 4)->montant);
        $this->assertNull($this->semaine($membre, 3));
    }

    public function test_l_avance_ne_commence_que_quand_tous_les_retards_sont_payes(): void
    {
        $this->travelTo('2027-01-30 10:00:00');
        $membre = $this->membre('2027-01-01');

        $reponse = $this->encaisser($membre, 60000, 5)->assertCreated();

        $this->assertSame([5, 4, 3, 2, 1, 6], array_column($reponse->json('repartition'), 'num_semaine'));
    }

    public function test_un_retard_peut_etre_choisi_quand_la_semaine_courante_est_payee(): void
    {
        $membre = $this->membre('2027-01-23'); // doit depuis la semaine 4
        $this->encaisser($membre, 10000)->assertCreated();

        $reponse = $this->encaisser($membre, 30000, 5)->assertCreated();

        $this->assertSame([5, 4, 7], array_column($reponse->json('repartition'), 'num_semaine'));
    }

    public function test_le_journal_ne_cite_que_les_semaines_payees(): void
    {
        $membre = $this->membre('2027-01-01');
        $this->encaisser($membre, 20000, 3)->assertCreated();
        $id = $this->encaisser($membre, 50000, 6)->assertCreated()->json('id'); // 6, 5, 4, 1 puis 7

        $this->assertDatabaseHas('audit_logs', ['action' => 'encaissement', 'libelle' => "{$membre->nom} · semaines 2 à 3"]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'encaissement', 'libelle' => "{$membre->nom} · semaines 1, 4 à 7"]);

        $this->putJson("/api/v1/cotisations/$id/annuler", ['motif' => 'Erreur'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'annulation', 'libelle' => "{$membre->nom} · semaines 1, 4 à 7"]);
    }

    public function test_les_semaines_avant_l_inscription_ne_sont_pas_des_retards(): void
    {
        $membre = $this->membre('2027-02-06');

        $this->encaisser($membre, null)->assertCreated()->assertJsonPath('num_semaine', 6);

        $this->assertNull($this->semaine($membre, 1));
    }

    public function test_on_ne_peut_pas_payer_au_dela_de_la_semaine_52(): void
    {
        $membre = $this->membre();

        $this->encaisser($membre, 47 * 10000 + 1)->assertStatus(422)
            ->assertJsonPath('maximum', 470000);

        $this->assertSame(0, Cotisation::where('statut', '!=', 'impaye')->count());
    }

    public function test_annuler_un_versement_annule_toutes_ses_semaines(): void
    {
        $membre = $this->membre();
        $id = $this->encaisser($membre, 15000)->json('id');

        $this->putJson("/api/v1/cotisations/$id/annuler", ['motif' => 'Mauvais montant'])->assertOk()
            ->assertJsonPath('statut', 'impaye')
            ->assertJsonPath('membre.total_cotise_cfa', 0);

        $this->assertSame('impaye', $this->semaine($membre, 6)->statut);
        $this->assertSame('impaye', $this->semaine($membre, 7)->statut);
    }

    public function test_on_annule_d_abord_le_versement_le_plus_recent(): void
    {
        $membre = $this->membre();
        $premier = $this->encaisser($membre, 10000)->json('id');
        $this->encaisser($membre, 10000, 7)->assertCreated();

        $this->putJson("/api/v1/cotisations/$premier/annuler", ['motif' => 'Doublon'])->assertStatus(409);

        $this->assertSame('paye', $this->semaine($membre, 6)->statut);
    }

    public function test_la_caisse_compte_le_versement_entier(): void
    {
        $membre = $this->membre();
        $this->encaisser($membre, 25000)->assertCreated();

        $this->assertSame(25000, $this->getJson('/api/v1/caisse?date=2027-02-06')->json('total'));
    }

    public function test_la_liste_de_la_semaine_indique_l_avance(): void
    {
        $membre = $this->membre();
        $this->encaisser($membre, 30000)->assertCreated();

        $ligne = collect($this->getJson('/api/v1/cotisations/semaine/6?annee=2027')->assertOk()->json('membres'))
            ->firstWhere('membre_id', $membre->id);

        $this->assertSame(8, $ligne['avance_jusqu_a']);
    }

    public function test_la_liste_de_la_semaine_donne_les_semaines_en_retard(): void
    {
        $enRetard = $this->membre('2027-01-23'); // doit depuis la semaine 4
        $this->encaisser($enRetard, 5000, 4)->assertCreated(); // semaine 4 partielle
        $aJour = $this->membre('2027-02-06');

        $lignes = collect($this->getJson('/api/v1/cotisations/semaine/6?annee=2027')->assertOk()->json('membres'))
            ->keyBy('membre_id');

        $this->assertSame([4, 5], $lignes[$enRetard->id]['retards']);
        $this->assertSame([5000, 10000], $lignes[$enRetard->id]['retards_restes']);
        $this->assertSame([], $lignes[$aJour->id]['retards']);
    }

    public function test_la_semaine_choisie_passe_d_abord_des_2026(): void
    {
        $this->travelTo('2026-12-26 10:00:00');
        $membre = $this->membre('2026-12-12'); // inscrit en semaine 50

        $this->postJson('/api/v1/cotisations/encaisser', [
            'membre_id' => $membre->id, 'num_semaine' => 52, 'annee' => 2026, 'montant' => 10000,
        ])->assertCreated()->assertJsonPath('repartition.0.num_semaine', 52);
    }

    public function test_un_versement_peut_couvrir_25_semaines_d_un_coup(): void
    {
        $membre = $this->membre();

        $this->encaisser($membre, 25 * 10000)->assertCreated()
            ->assertJsonCount(25, 'repartition')
            ->assertJsonPath('repartition.24.num_semaine', 30)
            ->assertJsonPath('repartition.24.statut', 'paye');

        $ligne = collect($this->getJson('/api/v1/cotisations/semaine/6?annee=2027')->json('membres'))
            ->firstWhere('membre_id', $membre->id);
        $this->assertSame(30, $ligne['avance_jusqu_a']);
    }

    public function test_une_semaine_avant_l_inscription_n_est_jamais_payee_meme_si_elle_est_choisie(): void
    {
        $membre = $this->membre('2027-02-11'); // inscrit après le samedi de la semaine 6 : doit à partir de la semaine 7

        $this->encaisser($membre, 500000, 6)->assertStatus(422)->assertJsonPath('maximum', 46 * 10000);

        $this->encaisser($membre, 10000, 6)->assertCreated()->assertJsonPath('repartition.0.num_semaine', 7);
        $this->assertNull($this->semaine($membre, 6));
    }

    public function test_en_derniere_semaine_le_message_donne_le_maximum(): void
    {
        $membre = $this->membre('2027-12-25'); // inscrit pour la semaine 52

        $this->encaisser($membre, 20000, 52)->assertStatus(422)
            ->assertJsonPath('maximum', 10000)
            ->assertJsonPath('message', 'Le maximum possible est de 10 000 F (jusqu\'à la semaine 52).');
    }

    public function test_un_membre_a_jour_jusqu_a_la_semaine_52_recoit_un_message_clair(): void
    {
        $membre = $this->membre('2027-12-25'); // inscrit pour la semaine 52
        $this->encaisser($membre, 10000, 52)->assertCreated();

        $this->encaisser($membre, null, 51)->assertStatus(409)
            ->assertJsonPath('message', 'Membre 1 est à jour jusqu\'à la semaine 52 : il n\'y a plus rien à encaisser.');
    }
}
