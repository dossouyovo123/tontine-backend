<?php

namespace Tests\Feature;

use App\Models\Benefice;
use App\Models\Cotisation;
use App\Models\Membre;
use App\Models\Tontine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreleverMembresTest extends TestCase
{
    use RefreshDatabase;

    private int $registre = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-07 09:00:00');
    }

    private function membre(?int $montantTontine = 5000, array $attrs = []): Membre
    {
        $tontineId = null;
        if ($montantTontine !== null) {
            $tontineId = Tontine::firstOrCreate(
                ['montant' => $montantTontine],
                ['nom' => "Tontine $montantTontine F", 'categorie' => 'petits'],
            )->id;
        }

        return Membre::create(array_merge([
            'num_registre'     => ++$this->registre,
            'nom'              => "Membre {$this->registre}",
            'telephone'        => '97000000',
            'profession'       => 'Commerçant',
            'date_inscription' => '2027-01-02',
            'tontine_id'       => $tontineId,
        ], $attrs));
    }

    private function cotiser(Membre $membre, int $nbSemaines, int $annee = 2027, string $statut = 'paye'): void
    {
        for ($s = 1; $s <= $nbSemaines; $s++) {
            Cotisation::create([
                'membre_id'   => $membre->id,
                'num_semaine' => $s,
                'annee'       => $annee,
                'date_samedi' => "$annee-01-02",
                'montant'     => $membre->montant_cotisation,
                'statut'      => $statut,
            ]);
        }
    }

    public function test_rattrape_un_membre_paye_mais_pas_preleve(): void
    {
        $membre = $this->membre(5000);
        $this->cotiser($membre, 4);

        $this->artisan('tontine:prelever')->assertSuccessful();

        $benefice = Benefice::sole();
        $this->assertSame($membre->id, $benefice->membre_id);
        $this->assertSame(2027, $benefice->annee);
        $this->assertSame(5000, $benefice->montant_benefice);
        $this->assertSame(20000, $benefice->total_cotise);
        $this->assertSame('2027-02-07', $benefice->date_prelevement->toDateString());
    }

    public function test_ne_preleve_pas_sans_semaine_payee(): void
    {
        $membre = $this->membre();
        $this->cotiser($membre, 0);

        $this->artisan('tontine:prelever')->assertSuccessful();

        $this->assertSame(0, Benefice::count());
    }

    public function test_les_semaines_impayees_ne_comptent_pas(): void
    {
        $membre = $this->membre();
        $this->cotiser($membre, 6, statut: 'impaye');

        $this->artisan('tontine:prelever')->assertSuccessful();

        $this->assertSame(0, Benefice::count());
    }

    public function test_ne_preleve_qu_une_seule_fois_par_cycle(): void
    {
        $membre = $this->membre();
        $this->cotiser($membre, 8);

        $this->artisan('tontine:prelever')->assertSuccessful();
        $this->artisan('tontine:prelever')->assertSuccessful();

        $this->assertSame(1, Benefice::count());
    }

    public function test_ignore_membres_abandonnes_inactifs_ou_sans_tontine(): void
    {
        $this->cotiser($this->membre(attrs: ['a_abandonne' => true]), 4);
        $this->cotiser($this->membre(attrs: ['is_active' => false]), 4);
        $this->cotiser($this->membre(montantTontine: null), 4);

        $this->artisan('tontine:prelever')->assertSuccessful();

        $this->assertSame(0, Benefice::count());
    }

    public function test_les_cotisations_d_un_autre_cycle_ne_comptent_pas(): void
    {
        $membre = $this->membre();
        $this->cotiser($membre, 10, annee: 2026);

        $this->artisan('tontine:prelever')->assertSuccessful();

        $this->assertSame(0, Benefice::count());
    }

    public function test_ne_fait_rien_sur_le_cycle_2026_regle_de_fin_de_cycle(): void
    {
        $this->travelTo('2026-12-27 09:00:00');
        $membre = $this->membre();
        $this->cotiser($membre, 52, annee: 2026);

        $this->artisan('tontine:prelever')->assertSuccessful();

        $this->assertSame(0, Benefice::count());
    }

    public function test_rattrape_des_la_premiere_semaine_payee(): void
    {
        $membre = $this->membre(5000);
        $this->cotiser($membre, 1);

        $this->artisan('tontine:prelever')->assertSuccessful();

        $this->assertSame(5000, Benefice::sole()->montant_benefice);
    }

    public function test_dry_run_ne_cree_rien(): void
    {
        $this->cotiser($this->membre(), 4);

        $this->artisan('tontine:prelever', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, Benefice::count());
    }
}
