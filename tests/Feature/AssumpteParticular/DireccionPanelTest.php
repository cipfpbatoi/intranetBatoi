<?php

declare(strict_types=1);

namespace Tests\Feature\AssumpteParticular;

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Queue;
use Intranet\Application\AssumpteParticular\AssumpteParticularDocumentService;
use Intranet\Application\AssumpteParticular\AssumpteParticularDireccionQueryService;
use Intranet\Application\AssumpteParticular\AssumpteParticularService;
use Intranet\Application\Falta\FaltaAnulacioService;
use Intranet\Entities\AssumpteParticular;
use Intranet\Entities\Profesor;
use Intranet\Livewire\AssumpteParticularDireccionPanel;
use Intranet\Livewire\AssumpteParticularHistoricPanel;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Proves de resolució ordinària i extraordinària, i de l'històric de concessions.
 */
class DireccionPanelTest extends TestCase
{
    private string $sqlitePath;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-10-08 12:00:00');

        $this->sqlitePath = tempnam(sys_get_temp_dir(), 'assumptes-direccio-') ?: ':memory:';
        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => $this->sqlitePath]);
        config(['avisos.director' => 'DIR001']);
        DB::setDefaultConnection('sqlite');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        Event::fake();
        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();

        $this->crearEsquema();
        $this->crearPlantilla();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        DB::disconnect('sqlite');
        if ($this->sqlitePath !== ':memory:' && file_exists($this->sqlitePath)) {
            @unlink($this->sqlitePath);
        }

        parent::tearDown();
    }

    public function test_nomes_direccio_i_administracio_poden_obrir_el_component(): void
    {
        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->assertOk();

        Livewire::actingAs($this->professor('ADM001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->assertOk();

        Livewire::actingAs($this->professor('PROF01'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->assertForbidden();
    }

    public function test_el_panell_de_pendents_enllaca_l_historic_sense_carregar_lo(): void
    {
        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->assertSee('Històric')
            ->assertSeeHtml(route('assumptes-particulars.direccion.historic'))
            ->assertDontSee('Històric d’autoritzacions del curs')
            ->assertDontSee('Incorporar un dia ja gaudit');
    }

    public function test_direccio_regularitza_un_dia_i_el_mostra_en_l_historic(): void
    {
        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->assertSee('Incorporar un dia ja gaudit')
            ->set('professorRegularitzacio', 'PROF01')
            ->set('dataRegularitzacio', '2026-09-11')
            ->set('tipusRegularitzacio', AssumpteParticular::TIPUS_LECTIU)
            ->call('regularitzar')
            ->assertSet('error', '')
            ->assertSet('missatge', 'El dia ja gaudit s’ha incorporat a l’històric i al saldo.')
            ->assertSee('Professor 01')
            ->assertSee('11/09/2026')
            ->assertSee('Regularització');

        $this->assertDatabaseHas('assumptes_particulars', [
            'idProfesor' => 'PROF01',
            'data_gaudi' => '2026-09-11 00:00:00',
            'tipus' => AssumpteParticular::TIPUS_LECTIU,
            'estat' => AssumpteParticular::ESTAT_AUTORITZADA,
            'origen' => AssumpteParticular::ORIGEN_REGULARITZACIO,
            'resolta_per' => 'DIR001',
            'falta_id' => null,
            'resolucio_document' => null,
        ]);
        $this->assertDatabaseCount('faltas', 0);
        $this->assertDatabaseCount('documentos', 0);
    }

    public function test_nomes_direccio_pot_obrir_l_historic(): void
    {
        Livewire::actingAs($this->professor('ADM001'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->assertForbidden();

        Livewire::actingAs($this->professor('PROF01'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->assertForbidden();

        $this->assertDatabaseCount('assumptes_particulars', 0);
    }

    public function test_historic_diferencia_sollicituds_i_regularitzacions(): void
    {
        $ordinaria = $this->crearPeticio(
            'PROF01',
            '2026-10-01',
            AssumpteParticular::ESTAT_AUTORITZADA
        );
        $ordinaria->forceFill([
            'resolta_per' => 'DIR001',
            'resolta_at' => '2026-09-25 10:00:00',
            'resolucio_document' => 'assumptes-particulars/resolucions/ordinaria.pdf',
        ])->save();
        $regularitzada = $this->crearPeticio(
            'PROF02',
            '2026-09-18',
            AssumpteParticular::ESTAT_AUTORITZADA
        );
        $regularitzada->forceFill([
            'origen' => AssumpteParticular::ORIGEN_REGULARITZACIO,
            'resolta_per' => 'DIR001',
            'resolta_at' => '2026-09-26 10:00:00',
        ])->save();

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->assertSee('Històric d’autoritzacions del curs')
            ->assertSee('Sol·licitud')
            ->assertSee('Regularització')
            ->assertSee('Direcció')
            ->assertSeeHtml(route('assumptes-particulars.document', [
                'assumpteParticular' => $ordinaria->id,
            ]));
    }

    public function test_filtra_l_historic_per_professor_data_tipus_i_origen(): void
    {
        $ordinaria = $this->crearPeticio('PROF01', '2026-10-01', AssumpteParticular::ESTAT_AUTORITZADA);
        $ordinaria->forceFill(['resolta_per' => 'DIR001'])->save();
        $regularitzada = $this->crearPeticio('PROF02', '2026-09-18', AssumpteParticular::ESTAT_AUTORITZADA);
        $regularitzada->forceFill([
            'tipus' => AssumpteParticular::TIPUS_NO_LECTIU,
            'origen' => AssumpteParticular::ORIGEN_REGULARITZACIO,
            'resolta_per' => 'DIR001',
        ])->save();

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->assertSee('Professor 01')
            ->assertSee('Professor 02')
            ->set('filtreProfessor', 'PROF02')
            ->set('filtreData', '2026-09-18')
            ->set('filtreTipus', AssumpteParticular::TIPUS_NO_LECTIU)
            ->set('filtreOrigen', AssumpteParticular::ORIGEN_REGULARITZACIO)
            ->assertSee('18/09/2026')
            ->assertDontSee('01/10/2026')
            ->call('netejarFiltres')
            ->assertSee('01/10/2026')
            ->assertSee('18/09/2026');
    }

    /** L'anul·lació elimina els artefactes, retorna saldo i conserva els filtres i l'auditoria. */
    public function test_anulla_una_concessio_des_de_l_historic(): void
    {
        $peticio = $this->crearConcessio();
        $faltaId = $peticio->falta_id;
        $document = $peticio->resolucio_document;
        $service = app(AssumpteParticularService::class);
        $this->assertSame(2.0, $service->saldo('PROF01', '2026-2027', AssumpteParticular::TIPUS_LECTIU));
        $this->crearPeticio('PROF02', '2026-10-01', AssumpteParticular::ESTAT_PENDENT);
        $query = app(AssumpteParticularDireccionQueryService::class);
        $this->assertSame(1, $query->grupsPendents('2026-10-01')[0]['autoritzades_total']);

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->set('filtreProfessor', 'PROF01')
            ->set('filtreData', '2026-10-01')
            ->assertSeeHtml('wire:click="obrirAnulacio(' . $peticio->id . ')"')
            ->call('obrirAnulacio', $peticio->id)
            ->assertSet('resumAnulacio', 'Professor 01 — 01/10/2026')
            ->set('motiuAnulacio', ' Error en la concessió ')
            ->call('confirmarAnulacio')
            ->assertHasNoErrors()
            ->assertSet('anullarId', null)
            ->assertSet('historial', [])
            ->assertSet('filtreProfessor', 'PROF01')
            ->assertSet('filtreData', '2026-10-01')
            ->assertSet('missatge', __('assumptes_particulars.anulacio.completada'));

        $this->assertDatabaseMissing('faltas', ['id' => $faltaId]);
        $this->assertDatabaseMissing('documentos', ['fichero' => $document]);
        $this->assertDatabaseHas('assumptes_particulars', [
            'id' => $peticio->id,
            'estat' => AssumpteParticular::ESTAT_CANCEL_LADA,
            'resolucio' => 'Anul·lada per Direcció (DIR001): Error en la concessió',
            'falta_id' => null,
            'resolucio_document' => null,
        ]);
        $this->assertNotNull($peticio->fresh()->cancel_lada_at);
        $this->assertSame(3.0, $service->saldo('PROF01', '2026-2027', AssumpteParticular::TIPUS_LECTIU));
        $this->assertSame(0, $query->grupsPendents('2026-10-01')[0]['autoritzades_total']);
        Storage::disk('local')->assertMissing($document);
    }

    /** El formulari requerix un motiu real i es pot tancar sense efectes. */
    public function test_anullacio_requerix_motiu_i_es_pot_cancelar(): void
    {
        $peticio = $this->crearConcessio();

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->call('obrirAnulacio', $peticio->id)
            ->set('motiuAnulacio', '   ')
            ->call('confirmarAnulacio')
            ->assertHasErrors(['motiuAnulacio' => 'required'])
            ->call('cancelarAnulacio')
            ->assertHasNoErrors()
            ->assertSet('anullarId', null)
            ->assertSet('motiuAnulacio', '');

        $this->assertSame(AssumpteParticular::ESTAT_AUTORITZADA, $peticio->fresh()->estat);
        $this->assertDatabaseHas('faltas', ['id' => $peticio->falta_id]);
        Storage::disk('local')->assertExists($peticio->resolucio_document);
    }

    /** La pantalla identifica les faltes tancades i rebutja també l'acció directa. */
    public function test_no_permet_obrir_anullacio_de_faltes_tancades(): void
    {
        foreach ([['estado' => 4], ['idDocumento' => 42]] as $canvis) {
            $peticio = $this->crearConcessio();
            DB::table('faltas')->where('id', $peticio->falta_id)->update($canvis);

            Livewire::actingAs($this->professor('DIR001'), 'profesor')
                ->test(AssumpteParticularHistoricPanel::class)
                ->assertSee(__('assumptes_particulars.anulacio.tancada'))
                ->assertDontSeeHtml('wire:click="obrirAnulacio(' . $peticio->id . ')"')
                ->call('obrirAnulacio', $peticio->id)
                ->assertForbidden();

            $this->assertSame(AssumpteParticular::ESTAT_AUTORITZADA, $peticio->fresh()->estat);
            Storage::disk('local')->assertExists($peticio->resolucio_document);
        }
    }

    /** Un tancament posterior a l'obertura del formulari també impedix confirmar. */
    public function test_revalida_el_tancament_en_confirmar_anullacio(): void
    {
        $peticio = $this->crearConcessio();
        $component = Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->call('obrirAnulacio', $peticio->id)
            ->set('motiuAnulacio', 'Error');

        DB::table('faltas')->where('id', $peticio->falta_id)->update(['estado' => 4]);
        $component->call('confirmarAnulacio')->assertForbidden();
        $this->assertSame(AssumpteParticular::ESTAT_AUTORITZADA, $peticio->fresh()->estat);
        Storage::disk('local')->assertExists($peticio->resolucio_document);
    }

    /** Les accions revaliden el rol encara que la pantalla ja estiguera oberta. */
    public function test_revalida_direccio_en_les_accions_d_anullacio(): void
    {
        $peticio = $this->crearConcessio();
        foreach (['PROF01', 'ADM001'] as $dni) {
            foreach (['obrirAnulacio', 'confirmarAnulacio'] as $accio) {
                $component = Livewire::actingAs($this->professor('DIR001'), 'profesor')
                    ->test(AssumpteParticularHistoricPanel::class)
                    ->call('obrirAnulacio', $peticio->id)
                    ->set('motiuAnulacio', 'Error');
                $this->actingAs($this->professor($dni), 'profesor');
                $arguments = $accio === 'obrirAnulacio' ? [$peticio->id] : [];
                $component->call($accio, ...$arguments)->assertForbidden();
            }
        }
        $this->assertSame(AssumpteParticular::ESTAT_AUTORITZADA, $peticio->fresh()->estat);
    }

    /** Una concessió anul·lada per altra persona no es torna a processar. */
    public function test_no_repetix_una_anullacio_ja_executada(): void
    {
        $peticio = $this->crearConcessio();
        $component = Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularHistoricPanel::class)
            ->call('obrirAnulacio', $peticio->id)
            ->set('motiuAnulacio', 'Segon intent');

        app(FaltaAnulacioService::class)->annullar($peticio->falta_id, 'Primer motiu', 'DIR001');
        $component->call('confirmarAnulacio')->assertHasErrors('motiuAnulacio');
        $this->assertSame('Anul·lada per Direcció (DIR001): Primer motiu', $peticio->fresh()->resolucio);
    }

    /** L'acció està limitada a sol·licituds autoritzades del curs amb falta associada. */
    public function test_no_anulla_regularitzacions_ni_altres_cursos_o_estats(): void
    {
        foreach ([
            ['origen' => AssumpteParticular::ORIGEN_REGULARITZACIO],
            ['curs' => '2025-2026'],
            ['estat' => AssumpteParticular::ESTAT_PENDENT],
            ['falta_id' => null],
        ] as $canvis) {
            $peticio = $this->crearConcessio();
            $peticio->forceFill($canvis)->save();
            Livewire::actingAs($this->professor('DIR001'), 'profesor')
                ->test(AssumpteParticularHistoricPanel::class)
                ->assertDontSeeHtml('wire:click="obrirAnulacio(' . $peticio->id . ')"')
                ->call('obrirAnulacio', $peticio->id)
                ->assertHasErrors('motiuAnulacio');
            Storage::disk('local')->assertExists($peticio->resolucio_document);
        }
    }

    /** El panell mostra per defecte el seté dia natural i manté el filtre manual. */
    public function test_filtra_per_defecte_el_sete_dia_natural(): void
    {
        $this->crearPeticio('PROF01', '2026-10-15', AssumpteParticular::ESTAT_PENDENT);
        $this->crearPeticio('PROF02', '2026-10-16', AssumpteParticular::ESTAT_PENDENT);

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->assertSet('filtreData', '2026-10-15')
            ->assertSee('Professor 01')
            ->assertSet('grups', fn (array $grups): bool => count($grups) === 1
                && $grups[0]['peticions'][0]['dni'] === 'PROF01')
            ->set('filtreData', '2026-10-16')
            ->assertSet('grups', fn (array $grups): bool => count($grups) === 1
                && $grups[0]['peticions'][0]['dni'] === 'PROF02');
    }

    /** El huité dia manté el botó ordinari desactivat i oferix l'acció extraordinària. */
    public function test_el_boto_d_autoritzar_es_desactiva_mes_enlla_del_sete_dia(): void
    {
        $peticio = $this->crearPeticio('PROF01', '2026-10-16', AssumpteParticular::ESTAT_PENDENT);

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->set('filtreData', '2026-10-16')
            ->assertSee('Professor 01')
            ->assertDontSeeHtml('wire:click="autoritzar(' . $peticio->id . ')"')
            ->assertSeeHtml('wire:click="seleccionarAutoritzacioExtraordinaria(' . $peticio->id . ')"')
            ->assertSee('Encara no ha començat el termini d’autorització');
    }

    /** Obrir i cancel·lar l'advertència no genera documents, faltes ni notificacions. */
    public function test_advertencia_extraordinaria_es_pot_cancel_lar_sense_efectes(): void
    {
        $peticio = $this->crearPeticio('PROF01', '2026-10-20', AssumpteParticular::ESTAT_PENDENT);
        $documents = Mockery::mock(AssumpteParticularDocumentService::class);
        $documents->shouldNotReceive('generarAutoritzada');
        app()->instance(AssumpteParticularDocumentService::class, $documents);

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->set('filtreData', '2026-10-20')
            ->assertDontSee('Autorització fora del termini ordinari')
            ->call('seleccionarAutoritzacioExtraordinaria', $peticio->id)
            ->assertSet('peticioExtraordinaria', $peticio->id)
            ->assertSee('Autorització fora del termini ordinari')
            ->assertSee('s’arxivarà la resolució firmada i es notificarà el professor')
            ->assertSee('Confirmar autorització extraordinària')
            ->assertSee('Cancel·lar')
            ->call('cancelLarAutoritzacioExtraordinaria')
            ->assertSet('peticioExtraordinaria', null)
            ->assertDontSee('Autorització fora del termini ordinari');

        $this->assertSame(AssumpteParticular::ESTAT_PENDENT, $peticio->fresh()->estat);
        $this->assertDatabaseCount('faltas', 0);
        $this->assertDatabaseCount('documentos', 0);
        Queue::assertNothingPushed();
    }

    /** Només la confirmació genera la resolució anticipada amb els efectes ordinaris. */
    public function test_confirma_l_autoritzacio_extraordinaria_abans_d_un_pont(): void
    {
        DB::table('profesores')->where('dni', 'PROF01')->update(['email' => 'prof01@example.org']);
        $peticio = $this->crearPeticio('PROF01', '2026-10-20', AssumpteParticular::ESTAT_PENDENT);
        $document = 'assumptes-particulars/resolucions/extraordinaria.pdf';
        $documents = Mockery::mock(AssumpteParticularDocumentService::class);
        $documents->shouldReceive('generarAutoritzada')->once()
            ->withArgs(fn ($actual, $directora): bool => $actual->id === $peticio->id
                && $directora->dni === 'DIR001')
            ->andReturnUsing(function () use ($document): string {
                Storage::disk('local')->put($document, 'PDF amb dues rúbriques');
                return $document;
            });
        app()->instance(AssumpteParticularDocumentService::class, $documents);

        $panel = Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->set('filtreData', '2026-10-20')
            ->call('seleccionarAutoritzacioExtraordinaria', $peticio->id);

        $this->assertDatabaseCount('faltas', 0);
        Storage::disk('local')->assertMissing($document);

        $panel->call('confirmarAutoritzacioExtraordinaria')
            ->assertSet('error', '')
            ->assertSet('peticioExtraordinaria', null)
            ->assertSet('missatge', 'La petició s’ha autoritzat i arxivat correctament.')
            ->assertSet('grups', []);

        $this->assertDatabaseHas('assumptes_particulars', [
            'id' => $peticio->id,
            'estat' => AssumpteParticular::ESTAT_AUTORITZADA,
            'resolta_per' => 'DIR001',
            'resolucio_document' => $document,
        ]);
        $this->assertDatabaseCount('faltas', 1);
        $this->assertDatabaseCount('documentos', 1);
        $this->assertDatabaseCount('assumpte_particular_mail_deliveries', 1);
        Storage::disk('local')->assertExists($document);
        Queue::assertPushed(\Intranet\Jobs\SendAssumpteParticularMail::class, 1);
    }

    /** No es pot confirmar sense haver seleccionat una petició en servidor. */
    public function test_no_confirma_extraordinaria_sense_seleccio(): void
    {
        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->call('confirmarAutoritzacioExtraordinaria')
            ->assertForbidden();
        $this->assertDatabaseCount('faltas', 0);
    }

    /** Administració no obté l'acció ni pot invocar-la directament. */
    public function test_administracio_no_pot_obrir_autoritzacio_extraordinaria(): void
    {
        $peticio = $this->crearPeticio('PROF01', '2026-10-20', AssumpteParticular::ESTAT_PENDENT);
        Livewire::actingAs($this->professor('ADM001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->set('filtreData', '2026-10-20')
            ->assertDontSee('Autorització extraordinària')
            ->call('seleccionarAutoritzacioExtraordinaria', $peticio->id)
            ->assertForbidden();
        $this->assertSame(AssumpteParticular::ESTAT_PENDENT, $peticio->fresh()->estat);
    }

    /** Una petició resolta després d'obrir l'advertència no es torna a autoritzar. */
    public function test_confirmacio_extraordinaria_revalida_estat_pendent(): void
    {
        $peticio = $this->crearPeticio('PROF01', '2026-10-20', AssumpteParticular::ESTAT_PENDENT);
        $documents = Mockery::mock(AssumpteParticularDocumentService::class);
        $documents->shouldNotReceive('generarAutoritzada');
        app()->instance(AssumpteParticularDocumentService::class, $documents);
        $panel = Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->call('seleccionarAutoritzacioExtraordinaria', $peticio->id);
        $peticio->forceFill(['estat' => AssumpteParticular::ESTAT_DENEGADA])->save();

        $panel->call('confirmarAutoritzacioExtraordinaria')->assertForbidden();
        $this->assertDatabaseCount('faltas', 0);
    }

    /** La confirmació comprova el rol actual encara que l'advertència ja estiga oberta. */
    public function test_confirmacio_extraordinaria_revalida_rol_de_direccio(): void
    {
        $peticio = $this->crearPeticio('PROF01', '2026-10-20', AssumpteParticular::ESTAT_PENDENT);
        $documents = Mockery::mock(AssumpteParticularDocumentService::class);
        $documents->shouldNotReceive('generarAutoritzada');
        app()->instance(AssumpteParticularDocumentService::class, $documents);
        $panel = Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->call('seleccionarAutoritzacioExtraordinaria', $peticio->id);
        Livewire::actingAs($this->professor('ADM001'), 'profesor');

        $panel->call('confirmarAutoritzacioExtraordinaria')->assertForbidden();
        $this->assertSame(AssumpteParticular::ESTAT_PENDENT, $peticio->fresh()->estat);
        $this->assertDatabaseCount('faltas', 0);
    }

    /** El circuit extraordinari també exigix les rúbriques abans de crear el document. */
    public function test_extraordinaria_sense_rubrica_no_crea_cap_artefacte(): void
    {
        $peticio = $this->crearPeticio('PROF01', '2026-10-20', AssumpteParticular::ESTAT_PENDENT);
        Storage::disk('public')->delete('signatures/PROF01.png');

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->set('filtreData', '2026-10-20')
            ->call('seleccionarAutoritzacioExtraordinaria', $peticio->id)
            ->call('confirmarAutoritzacioExtraordinaria')
            ->assertSet('error', fn (string $error): bool => $error !== '');

        $this->assertSame(AssumpteParticular::ESTAT_PENDENT, $peticio->fresh()->estat);
        $this->assertDatabaseCount('faltas', 0);
        $this->assertDatabaseCount('documentos', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Queue::assertNothingPushed();
    }

    /** El botó s'habilita el laborable anterior quan el dia inicial és festiu. */
    public function test_habilita_l_autoritzacio_abans_si_el_dia_inicial_es_festiu(): void
    {
        DB::table('calendari_escolar')->insert([
            'data' => '2026-10-09',
            'tipus' => 'festiu',
        ]);
        $peticio = $this->crearPeticio('PROF01', '2026-10-16', AssumpteParticular::ESTAT_PENDENT);

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->set('filtreData', '2026-10-16')
            ->assertSee('Professor 01')
            ->assertSeeHtml('wire:click="autoritzar(' . $peticio->id . ')"');
    }

    public function test_ordena_per_dies_gaudits_hores_i_antiguitat(): void
    {
        $data = '2026-10-15';
        $this->crearPeticio('PROF01', '2026-10-01', AssumpteParticular::ESTAT_AUTORITZADA);
        $this->crearPeticio('PROF01', $data, AssumpteParticular::ESTAT_PENDENT, '2026-09-01 08:00:00');
        $this->crearPeticio('PROF02', $data, AssumpteParticular::ESTAT_PENDENT, '2026-09-01 08:00:00');
        $this->crearPeticio('PROF03', $data, AssumpteParticular::ESTAT_PENDENT, '2026-09-01 10:00:00');
        $this->crearPeticio('PROF04', $data, AssumpteParticular::ESTAT_PENDENT, '2026-09-01 09:00:00');

        $grups = app(AssumpteParticularDireccionQueryService::class)->grupsPendents();

        $this->assertCount(1, $grups);
        $this->assertSame(
            ['PROF04', 'PROF03', 'PROF02', 'PROF01'],
            array_column($grups[0]['peticions'], 'dni')
        );
        $this->assertSame([0, 0, 0, 1], array_column($grups[0]['peticions'], 'dies_gaudits'));
        $this->assertSame([1, 1, 2, 1], array_column($grups[0]['peticions'], 'hores_lectives'));
    }

    public function test_mostra_torn_ambdos_i_totes_les_hores_afectades(): void
    {
        $this->crearPeticio(
            'PROF02',
            '2026-10-15',
            AssumpteParticular::ESTAT_PENDENT,
            '2026-09-01 08:00:00',
            AssumpteParticular::TORN_AMBDOS
        );

        $peticio = app(AssumpteParticularDireccionQueryService::class)
            ->grupsPendents()[0]['peticions'][0];

        $this->assertSame(AssumpteParticular::TORN_AMBDOS, $peticio['torn_actual']);
        $this->assertSame(2, $peticio['hores_lectives']);
    }

    public function test_filtra_les_peticions_per_una_data_exacta_i_permet_netejar_el_filtre(): void
    {
        $this->crearPeticio('PROF01', '2026-10-15', AssumpteParticular::ESTAT_PENDENT);
        $this->crearPeticio('PROF02', '2026-10-16', AssumpteParticular::ESTAT_PENDENT);

        $grups = app(AssumpteParticularDireccionQueryService::class)
            ->grupsPendents('2026-10-16');

        $this->assertCount(1, $grups);
        $this->assertSame('2026-10-16', $grups[0]['data']);

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->set('filtreData', '2026-10-16')
            ->assertSee('16/10/2026')
            ->assertDontSee('15/10/2026')
            ->call('netejarFiltreData')
            ->assertSet('filtreData', '')
            ->assertSee('15/10/2026')
            ->assertSee('16/10/2026');
    }

    public function test_mostra_places_globals_i_per_torn(): void
    {
        $data = '2026-10-15';
        $this->crearPeticio('PROF05', $data, AssumpteParticular::ESTAT_AUTORITZADA);
        $this->crearPeticio('PROF01', $data, AssumpteParticular::ESTAT_PENDENT);

        $grup = app(AssumpteParticularDireccionQueryService::class)->grupsPendents()[0];

        $this->assertSame(8, $grup['quota_total']);
        $this->assertSame(1, $grup['autoritzades_total']);
        $this->assertSame(7, $grup['disponibles_total']);
        $this->assertSame(4, $grup['quotes'][AssumpteParticular::TORN_MATI]['quota']);
        $this->assertSame(1, $grup['quotes'][AssumpteParticular::TORN_MATI]['autoritzades']);
        $this->assertSame(3, $grup['quotes'][AssumpteParticular::TORN_MATI]['disponibles']);
    }

    public function test_avisa_de_canvis_de_calendari_torn_saldo_i_quota(): void
    {
        $data = '2026-10-15';
        DB::table('calendari_escolar')->insert([
            'data' => $data,
            'tipus' => 'no lectiu',
            'esdeveniment' => null,
        ]);
        foreach (['2026-09-21', '2026-09-23', '2026-09-25'] as $gaudi) {
            $this->crearPeticio('PROF01', $gaudi, AssumpteParticular::ESTAT_AUTORITZADA);
        }
        $this->crearPeticio(
            'PROF06',
            $data,
            AssumpteParticular::ESTAT_AUTORITZADA,
            null,
            AssumpteParticular::TORN_VESPRADA
        );
        $this->crearPeticio(
            'PROF07',
            $data,
            AssumpteParticular::ESTAT_AUTORITZADA,
            null,
            AssumpteParticular::TORN_VESPRADA
        );
        $this->crearPeticio(
            'PROF01',
            $data,
            AssumpteParticular::ESTAT_PENDENT,
            '2026-09-01 08:00:00',
            AssumpteParticular::TORN_VESPRADA
        );

        $avisos = app(AssumpteParticularDireccionQueryService::class)
            ->grupsPendents()[0]['peticions'][0]['avisos'];

        $this->assertTrue(collect($avisos)->contains(
            fn (string $avis): bool => str_contains($avis, 'tipus del dia ha canviat')
        ));
        $this->assertTrue(collect($avisos)->contains(
            fn (string $avis): bool => str_contains($avis, 'torn docent actual')
        ));
        $this->assertTrue(collect($avisos)->contains(
            fn (string $avis): bool => str_contains($avis, 'dia complet')
        ));
        $this->assertTrue(collect($avisos)->contains(
            fn (string $avis): bool => str_contains($avis, 'places disponibles')
        ));
    }

    public function test_no_avisa_de_quota_de_torn_al_professorat_sense_docencia(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $dni = sprintf('MAT%03d', $i);
            DB::table('profesores')->insert([
                'dni' => $dni,
                'nombre' => $dni,
                'apellido1' => '',
                'apellido2' => '',
                'fecha_ingreso' => '2026-09-01',
                'rol' => config('roles.rol.profesor'),
                'activo' => true,
                'foto' => $dni . '.png',
            ]);
            $this->crearHora($dni, 1);
        }
        $this->crearPeticio(
            'PROF08',
            '2026-10-15',
            AssumpteParticular::ESTAT_PENDENT,
            null,
            AssumpteParticular::TORN_SENSE_DOCENCIA
        );

        $grup = app(AssumpteParticularDireccionQueryService::class)->grupsPendents()[0];

        $this->assertSame(0, $grup['quotes'][AssumpteParticular::TORN_SENSE_DOCENCIA]['quota']);
        $this->assertSame([], $grup['peticions'][0]['avisos']);
    }

    public function test_permet_denegar_amb_motiu_sense_generar_document_ni_falta(): void
    {
        $this->crearPeticio(
            'PROF01',
            '2026-10-15',
            AssumpteParticular::ESTAT_PENDENT,
            '2026-09-01 08:00:00',
            AssumpteParticular::TORN_MATI,
            'Necessitat familiar sobrevinguda'
        );

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->assertSee('15/10/2026')
            ->assertSee('Professor 01')
            ->assertSee('Necessitat familiar sobrevinguda')
            ->assertSee('Excepcional')
            ->assertSeeHtml('wire:click="autoritzar(1)"')
            ->assertSeeHtml('wire:click="seleccionarDenegacio(')
            ->call('seleccionarDenegacio', 1)
            ->set('motiuDenegacio', 'No es pot garantir el servei del centre.')
            ->call('denegar')
            ->assertSet('missatge', 'La petició s’ha denegat correctament.')
            ->assertSet('grups', []);

        $this->assertDatabaseHas('assumptes_particulars', [
            'id' => 1,
            'estat' => AssumpteParticular::ESTAT_DENEGADA,
            'resolucio' => 'No es pot garantir el servei del centre.',
            'resolta_per' => 'DIR001',
            'resolucio_document' => null,
        ]);
        $this->assertDatabaseCount('faltas', 0);
    }

    public function test_la_directora_autoritza_i_arxiva_el_document_amb_una_unica_falta(): void
    {
        $peticio = $this->crearPeticio(
            'PROF01',
            '2026-10-15',
            AssumpteParticular::ESTAT_PENDENT
        );
        $document = 'assumptes-particulars/resolucions/prova.pdf';
        Storage::disk('local')->put($document, 'PDF amb dues rúbriques');
        $documents = Mockery::mock(AssumpteParticularDocumentService::class);
        $documents->shouldReceive('generarAutoritzada')
            ->once()
            ->andReturn($document);
        app()->instance(AssumpteParticularDocumentService::class, $documents);

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->call('autoritzar', $peticio->id)
            ->assertSet('error', '')
            ->assertSet('missatge', 'La petició s’ha autoritzat i arxivat correctament.');

        $peticio->refresh();
        $this->assertSame(AssumpteParticular::ESTAT_AUTORITZADA, $peticio->estat);
        $this->assertSame($document, $peticio->resolucio_document);
        $this->assertNotNull($peticio->falta_id);
        $this->assertDatabaseCount('faltas', 1);
    }

    /** Direcció tramita, però el PDF porta sempre la rúbrica de la directora configurada. */
    public function test_un_altre_membre_de_direccio_autoritza_amb_la_rubrica_de_la_directora(): void
    {
        DB::table('profesores')->insert([
            'dni' => 'DIR002',
            'nombre' => 'Segona direcció',
            'apellido1' => '',
            'apellido2' => '',
            'fecha_ingreso' => '2026-09-01',
            'rol' => config('roles.rol.direccion'),
            'activo' => true,
            'foto' => 'DIR002.png',
        ]);
        $peticio = $this->crearPeticio('PROF01', '2026-10-15', AssumpteParticular::ESTAT_PENDENT);
        $document = 'assumptes-particulars/resolucions/delegada.pdf';
        Storage::disk('local')->put($document, 'PDF amb rúbrica de la directora');
        $documents = Mockery::mock(AssumpteParticularDocumentService::class);
        $documents->shouldReceive('generarAutoritzada')
            ->once()
            ->withArgs(fn ($actual, $directora): bool => $actual->id === $peticio->id
                && $directora->dni === 'DIR001')
            ->andReturn($document);
        app()->instance(AssumpteParticularDocumentService::class, $documents);

        Livewire::actingAs($this->professor('DIR002'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->assertSet('potAutoritzar', true)
            ->assertSet('teRubricaDirectora', true)
            ->call('autoritzar', $peticio->id)
            ->assertSet('error', '');

        $this->assertDatabaseHas('assumptes_particulars', [
            'id' => $peticio->id,
            'estat' => AssumpteParticular::ESTAT_AUTORITZADA,
            'resolta_per' => 'DIR002',
        ]);
    }

    public function test_no_permet_denegar_sense_motiu(): void
    {
        $peticio = $this->crearPeticio(
            'PROF01',
            '2026-10-15',
            AssumpteParticular::ESTAT_PENDENT
        );

        Livewire::actingAs($this->professor('DIR001'), 'profesor')
            ->test(AssumpteParticularDireccionPanel::class)
            ->call('seleccionarDenegacio', $peticio->id)
            ->call('denegar')
            ->assertHasErrors(['motiuDenegacio' => 'required']);

        $this->assertSame(AssumpteParticular::ESTAT_PENDENT, $peticio->fresh()->estat);
    }

    private function professor(string $dni): Profesor
    {
        return Profesor::on('sqlite')->findOrFail($dni);
    }

    private function crearEsquema(): void
    {
        Schema::create('profesores', function (Blueprint $table): void {
            $table->string('dni')->primary();
            $table->string('email')->nullable();
            $table->string('nombre')->nullable();
            $table->string('apellido1')->nullable();
            $table->string('apellido2')->nullable();
            $table->date('fecha_ingreso')->nullable();
            $table->date('fecha_baja')->nullable();
            $table->string('sustituye_a')->nullable();
            $table->unsignedBigInteger('rol')->default(config('roles.rol.profesor'));
            $table->boolean('activo')->default(true);
            $table->string('foto')->nullable();
            $table->timestamps();
        });
        Schema::create('horas', function (Blueprint $table): void {
            $table->unsignedInteger('codigo')->primary();
            $table->string('turno')->nullable();
            $table->string('hora_ini')->nullable();
            $table->string('hora_fin')->nullable();
        });
        Schema::create('horarios', function (Blueprint $table): void {
            $table->id();
            $table->string('idProfesor');
            $table->string('modulo')->nullable();
            $table->string('idGrupo')->nullable();
            $table->string('ocupacion')->nullable();
            $table->string('aula')->nullable();
            $table->string('dia_semana', 1);
            $table->unsignedInteger('sesion_orden');
            $table->unsignedInteger('plantilla')->nullable();
            $table->timestamps();
        });
        Schema::create('faltas', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('idProfesor');
            $table->date('desde');
            $table->date('hasta')->nullable();
            $table->string('motivos', 2);
            $table->string('observaciones', 200)->nullable();
            $table->tinyInteger('estado')->default(0);
            $table->integer('idDocumento')->nullable();
            $table->string('fichero', 100)->nullable();
            $table->time('hora_ini')->nullable();
            $table->time('hora_fin')->nullable();
            $table->boolean('dia_completo')->nullable();
            $table->boolean('baja')->nullable();
            $table->timestamps();
        });
        Schema::create('calendari_escolar', function (Blueprint $table): void {
            $table->id();
            $table->date('data')->unique();
            $table->string('tipus');
            $table->string('esdeveniment')->nullable();
            $table->timestamps();
        });
        Schema::create('assumptes_particulars', function (Blueprint $table): void {
            $table->id();
            $table->string('idProfesor');
            $table->date('data_gaudi');
            $table->string('curs');
            $table->string('tipus');
            $table->string('torn');
            $table->string('estat');
            $table->string('origen')->default(AssumpteParticular::ORIGEN_SOLLICITUD);
            $table->text('motivacio_excepcional')->nullable();
            $table->text('pla_activitats')->nullable();
            $table->text('resolucio')->nullable();
            $table->timestamp('sollicitada_at')->nullable();
            $table->timestamp('resolta_at')->nullable();
            $table->timestamp('cancel_lada_at')->nullable();
            $table->string('resolta_per')->nullable();
            $table->unsignedInteger('falta_id')->nullable();
            $table->string('resolucio_document')->nullable();
            $table->timestamps();
        });
        $migration = require database_path('migrations/2026_09_17_100000_create_assumpte_particular_mail_deliveries_table.php');
        $migration->up();
        Schema::create('documentos', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('tipoDocumento');
            $table->string('curso');
            $table->integer('idDocumento')->nullable();
            $table->string('propietario')->nullable();
            $table->string('propietario_dni')->nullable();
            $table->string('descripcion');
            $table->string('fichero')->nullable();
            $table->integer('rol')->default(1);
            $table->timestamps();
        });
    }

    private function crearPlantilla(): void
    {
        $professors = [
            ['DIR001', 'Direcció', config('roles.rol.direccion'), false],
            ['ADM001', 'Administració', config('roles.rol.administrador'), false],
            ['PROF01', 'Professor 01', config('roles.rol.profesor'), true],
            ['PROF02', 'Professor 02', config('roles.rol.profesor'), true],
            ['PROF03', 'Professor 03', config('roles.rol.profesor'), true],
            ['PROF04', 'Professor 04', config('roles.rol.profesor'), true],
            ['PROF05', 'Professor 05', config('roles.rol.profesor'), true],
            ['PROF06', 'Professor 06', config('roles.rol.profesor'), true],
            ['PROF07', 'Professor 07', config('roles.rol.profesor'), true],
            ['PROF08', 'Professor 08', config('roles.rol.profesor'), true],
        ];

        foreach ($professors as [$dni, $nom, $rol, $actiu]) {
            DB::table('profesores')->insert([
                'dni' => $dni,
                'nombre' => $nom,
                'apellido1' => '',
                'apellido2' => '',
                'fecha_ingreso' => '2026-09-01',
                'rol' => $rol,
                'activo' => $actiu,
                'foto' => $dni . '.png',
            ]);
            Storage::disk('public')->put('signatures/' . $dni . '.png', 'Rúbrica');
        }

        DB::table('horas')->insert([
            ['codigo' => 1, 'turno' => 'M', 'hora_ini' => '08:00', 'hora_fin' => '08:55'],
            ['codigo' => 2, 'turno' => 'M', 'hora_ini' => '08:55', 'hora_fin' => '09:50'],
            ['codigo' => 8, 'turno' => 'V', 'hora_ini' => '15:00', 'hora_fin' => '15:55'],
        ]);

        $this->crearHora('PROF01', 1);
        $this->crearHora('PROF02', 1);
        $this->crearHora('PROF02', 8);
        $this->crearHora('PROF03', 1);
        $this->crearHora('PROF04', 1);
        $this->crearHora('PROF05', 2);
        $this->crearHora('PROF06', 8);
        $this->crearHora('PROF07', 8);
    }

    private function crearHora(string $dni, int $sessio): void
    {
        DB::table('horarios')->insert([
            'idProfesor' => $dni,
            'modulo' => 'M01',
            'dia_semana' => 'J',
            'sesion_orden' => $sessio,
        ]);
    }

    /** Prepara una concessió completa per a comprovar l'anul·lació i els seus efectes. */
    private function crearConcessio(): AssumpteParticular
    {
        $peticio = $this->crearPeticio('PROF01', '2026-10-01', AssumpteParticular::ESTAT_AUTORITZADA);
        $document = 'assumptes-particulars/resolucions/' . $peticio->id . '.pdf';
        $faltaId = DB::table('faltas')->insertGetId([
            'idProfesor' => 'PROF01',
            'desde' => '2026-10-01',
            'hasta' => '2026-10-01',
            'motivos' => '10',
            'estado' => 3,
            'fichero' => $document,
        ]);
        $peticio->forceFill([
            'falta_id' => $faltaId,
            'resolucio_document' => $document,
            'resolta_per' => 'DIR001',
            'resolta_at' => now(),
        ])->save();
        Storage::disk('local')->put($document, 'PDF firmat');
        DB::table('documentos')->insert([
            'tipoDocumento' => 'AssumpteParticular',
            'curso' => '2026-2027',
            'descripcion' => 'Resolució',
            'fichero' => $document,
        ]);

        return $peticio;
    }

    private function crearPeticio(
        string $dni,
        string $data,
        string $estat,
        ?string $sollicitadaAt = null,
        string $torn = AssumpteParticular::TORN_MATI,
        ?string $motivacio = null
    ): AssumpteParticular {
        return AssumpteParticular::query()->create([
            'idProfesor' => $dni,
            'data_gaudi' => $data,
            'curs' => '2026-2027',
            'tipus' => AssumpteParticular::TIPUS_LECTIU,
            'torn' => $torn,
            'estat' => $estat,
            'motivacio_excepcional' => $motivacio,
            'pla_activitats' => 'Pla',
            'sollicitada_at' => $sollicitadaAt,
        ]);
    }
}
