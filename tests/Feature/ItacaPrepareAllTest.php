<?php

declare(strict_types=1);

namespace Tests\Feature;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Intranet\Application\AlumnoFct\ItacaFctImportRecord;
use Intranet\Application\AlumnoFct\ItacaFeBatchImportService;
use Intranet\Application\AlumnoFct\ItacaFeImportDraftService;
use Intranet\Application\AlumnoFct\ItacaFeWebImportService;
use Intranet\Application\Grupo\GrupoService;
use Intranet\Entities\Grupo;
use Intranet\Entities\ItacaImportDraft;
use Intranet\Entities\ItacaImportRun;
use Intranet\Sao\ItacaFeReader;
use Intranet\Services\Automation\ItacaSessionService;
use Mockery;
use Tests\TestCase;

/** Verifica les passades per lots amb BD aïllada i sense accedir a ITACA. */
class ItacaPrepareAllTest extends TestCase
{
    /** Tutors i cicles vigents que retorna la frontera local de grups. */
    private array $tutors = ['12345678Z' => ['1'], '11223344A' => ['2']];

    /** Crea només l'esquema necessari per preparar esborranys, mai FCT definitives. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'itaca.lock_store' => 'array', 'itaca.batch_dni' => '087654321X', 'itaca.batch_password' => 'SECRET_BATCH_PROVA']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('profesores', function (Blueprint $table): void {
            $table->string('dni')->primary();
            $table->string('apellido1')->nullable();
            $table->integer('rol');
        });
        DB::table('profesores')->insert([
            ['dni' => '87654321X', 'apellido1' => 'CAP', 'rol' => 123],
            ['dni' => '12345678Z', 'apellido1' => 'PRIMER', 'rol' => 51],
            ['dni' => '11223344A', 'apellido1' => 'SEGON', 'rol' => 51],
        ]);
        Schema::create('ciclos', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('ciclo');
            $table->string('cliteral')->nullable();
            $table->string('vliteral')->nullable();
        });
        DB::table('ciclos')->insert([['id' => 1, 'ciclo' => 'LOCAL1'], ['id' => 2, 'ciclo' => 'LOCAL2']]);
        Schema::create('centros', fn (Blueprint $table) => $table->string('itacaCode')->nullable());
        Schema::create('alumno_fcts', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('itacaImportKey')->unique();
        });
        Schema::create('fcts', fn (Blueprint $table) => $table->increments('id'));
        foreach (['2026_12_09_120000_create_itaca_cycle_mappings_table.php',
            '2026_12_09_130000_create_itaca_import_drafts_table.php',
            '2026_12_09_140000_create_itaca_import_runs_table.php',
            '2026_12_11_120000_add_target_teacher_to_itaca_imports.php',
            '2026_12_16_140000_add_tutor_notified_at_to_itaca_import_drafts.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->string('notifiable_id');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        $groups = Mockery::mock(GrupoService::class);
        $groups->shouldReceive('tutoresDniList')->andReturnUsing(fn () => array_keys($this->tutors));
        $groups->shouldReceive('qTutor')->andReturnUsing(fn ($dni) => new \Illuminate\Database\Eloquent\Collection(
            array_map(fn ($id) => new Grupo(['idCiclo' => $id]), $this->tutors[$dni] ?? [])
        ));
        $this->app->instance(GrupoService::class, $groups);
    }

    /** Tanca la connexió temporal. */
    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    /** Dues passades preparen cada estada i cada avís una sola vegada, sense importar FCT. */
    public function test_prepara_tots_els_tutors_i_segona_passada_no_duplica(): void
    {
        $this->browser();
        $first = app(ItacaFeBatchImportService::class)->run();
        $this->assertTrue($first['ok']);
        $this->assertSame([1, 1], array_column($first['rows'], 'new'));
        $this->assertDatabaseCount('itaca_import_drafts', 2);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseCount('fcts', 0);
        $drafts = ItacaImportDraft::all()->keyBy('target_teacher_id');
        $this->assertSame('87654321X', $drafts['12345678Z']->teacher_id);
        $data = json_decode(DB::table('notifications')->where('notifiable_id', '12345678Z')->value('data'), true);
        $this->assertSame(route('itaca.import.index', ['draft' => $drafts['12345678Z']->id]), $data['enlace']);
        $prior = $drafts['12345678Z'];
        $payload = $prior->payload;
        $payload['records'][0]['estades'][0]['centre']['telefono'] = '965000001';
        $prior->update(['payload' => $payload, 'states' => array_fill_keys(array_keys($prior->states), 'omesa')]);
        $states = $prior->fresh()->states;
        $payloads = ItacaImportDraft::all()->pluck('payload', 'id')->all();
        $this->browser();
        $second = app(ItacaFeBatchImportService::class)->run();
        $this->assertSame([0, 0], array_column($second['rows'], 'new'));
        $this->assertSame([1, 1], array_column($second['rows'], 'pending'));
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('itaca_import_drafts', 2);
        $this->assertSame($payloads, ItacaImportDraft::all()->pluck('payload', 'id')->all());
        $this->assertSame($states, $prior->fresh()->states);
    }

    /** Les estades definitives s'ometen sense crear esborranys ni enviar avisos. */
    public function test_omet_estades_importades_i_les_lectures_buides(): void
    {
        $record = $this->record('12345678Z');
        DB::table('alumno_fcts')->insert(['itacaImportKey' => $record->identityKey($record->estades[0])]);
        $this->browser(['11223344A' => []]);
        $report = app(ItacaFeBatchImportService::class)->run();
        $this->assertSame(1, $report['rows'][0]['existing']);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    /** El lot avisa també el tutor que coincidix amb el compte d'accés. */
    public function test_compte_lector_que_tambe_es_tutor_rep_esborrany_i_avis(): void
    {
        $this->tutors = ['87654321X' => ['1']];
        $this->browser();
        $report = app(ItacaFeBatchImportService::class)->run();
        $this->assertTrue($report['ok']);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => '87654321X']);
        $this->assertDatabaseHas('itaca_import_runs', ['status' => 'awaiting_tutor']);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Els cicles no resolubles no bloquegen el lot ni guarden correspondències dubtoses. */
    public function test_cicle_ambigu_es_omet_sense_preguntes(): void
    {
        $this->tutors = ['12345678Z' => ['1', '2']];
        $this->browser();
        $report = app(ItacaFeBatchImportService::class)->run();
        $this->assertSame(1, $report['rows'][0]['omitted']);
        $this->assertStringContainsString('correspondència ambigua', $report['rows'][0]['reason']);
        $this->assertDatabaseCount('itaca_cycle_mappings', 0);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
    }

    /** Una lectura incompleta no es publica i els tutors següents encara es processen. */
    public function test_lectura_incompleta_no_publica_dades_parcials(): void
    {
        $this->browser(['12345678Z' => ['warnings' => ['Lectura incompleta.']]]);
        $report = app(ItacaFeBatchImportService::class)->run();
        $this->assertFalse($report['ok']);
        $this->assertTrue($report['rows'][0]['error']);
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => '11223344A']);
        $this->assertDatabaseMissing('notifications', ['notifiable_id' => '12345678Z']);
    }

    /** Una fallada global d'accés no repetix credencials ni publica lectures. */
    public function test_autenticacio_fallida_atura_el_lot_i_allibera_bloqueig(): void
    {
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturn(['status' => 'error', 'code' => 'authentication_rejected']);
        $this->app->instance(ItacaSessionService::class, $sessions);
        $report = app(ItacaFeBatchImportService::class)->run();
        $this->assertFalse($report['ok']);
        $this->assertNotNull($report['reference']);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $this->assertDatabaseCount('notifications', 0);
        $lock = Cache::store('array')->lock(ItacaFeWebImportService::BROWSER_LOCK, 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    /** --check no obri navegador ni modifica correspondències o notificacions. */
    public function test_check_valida_sense_connectar_ni_guardar(): void
    {
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldNotReceive('diagnose');
        $this->app->instance(ItacaSessionService::class, $sessions);
        $this->artisan('itaca:prepare-all', ['--check' => true])->assertSuccessful();
        $this->assertDatabaseCount('itaca_cycle_mappings', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    /** El filtre restringix la passada a un únic tutor i el comando no demana secrets. */
    public function test_comando_filtra_un_tutor_i_no_mostra_la_contrasenya(): void
    {
        $this->browser();
        $this->artisan('itaca:prepare-all', ['--tutor' => '012345678Z'])
            ->doesntExpectOutputToContain('SECRET_BATCH_PROVA')->assertSuccessful();
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => '12345678Z']);
    }

    /** Credencials absents, operador sense rol i tutor invàlid fallen abans del navegador. */
    public function test_rebutja_configuracio_i_destinataris_invalids(): void
    {
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldNotReceive('diagnose');
        $this->app->instance(ItacaSessionService::class, $sessions);
        config(['itaca.batch_password' => '']);
        $this->artisan('itaca:prepare-all')->assertFailed();
        config(['itaca.batch_password' => 'SECRET_BATCH_PROVA']);
        DB::table('profesores')->where('dni', '87654321X')->update(['rol' => 51]);
        $this->artisan('itaca:prepare-all')->assertFailed();
        DB::table('profesores')->where('dni', '87654321X')->update(['rol' => 123]);
        $this->artisan('itaca:prepare-all', ['--tutor' => 'INEXISTENT'])->assertFailed();
        $this->assertDatabaseCount('itaca_import_drafts', 0);
    }

    /** Una altra lectura activa impedix executar el lot. */
    public function test_rebutja_navegador_ocupat(): void
    {
        $lock = Cache::store('array')->lock(ItacaFeWebImportService::BROWSER_LOCK, 60);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('itaca:prepare-all')->assertFailed();
        } finally {
            $lock->release();
        }
        $this->assertDatabaseCount('itaca_import_drafts', 0);
    }

    /** Una notificació fallida es recupera en la segona passada sense crear un altre esborrany. */
    public function test_reintenta_avís_sense_duplicar_esborranys(): void
    {
        $notices = Mockery::mock(\Intranet\Services\Notifications\NotificationService::class);
        $notices->shouldReceive('send')->once()->andThrow(new \RuntimeException('Fallada de notificació'));
        $this->app->instance(\Intranet\Services\Notifications\NotificationService::class, $notices);
        $this->browser();
        $report = app(ItacaFeBatchImportService::class)->run('12345678Z');
        $this->assertFalse($report['ok']);
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertNull(ItacaImportDraft::sole()->tutor_notified_at);
        $this->app->forgetInstance(\Intranet\Services\Notifications\NotificationService::class);
        $this->browser();
        $report = app(ItacaFeBatchImportService::class)->run('12345678Z');
        $this->assertTrue($report['ok']);
        $this->assertSame(0, $report['rows'][0]['new']);
        $this->assertSame(1, $report['rows'][0]['notified']);
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame('awaiting_tutor', ItacaImportRun::sole()->stage);
    }

    /** Una equivalència que apunta a un altre cicle no se sobreescriu en el lot. */
    public function test_cicle_contradictori_conserva_equivalencia_i_no_publica_estades(): void
    {
        (new \Intranet\Application\AlumnoFct\ItacaFeCycleResolver())->remember('ITACA 12345678Z', '2');
        $this->browser();
        $report = app(ItacaFeBatchImportService::class)->run('12345678Z');
        $this->assertSame(1, $report['rows'][0]['omitted']);
        $this->assertDatabaseHas('itaca_cycle_mappings', ['source_name' => 'ITACA 12345678Z', 'cycle_id' => 2]);
        $this->assertDatabaseCount('notifications', 0);
    }

    /** Un tutor sense dades s'informa i no impedix processar els altres. */
    public function test_tutor_incomplet_es_omet_i_continua_el_lot(): void
    {
        DB::table('profesores')->where('dni', '12345678Z')->update(['apellido1' => null]);
        $this->browser();
        $report = app(ItacaFeBatchImportService::class)->run();
        $this->assertFalse($report['ok']);
        $this->assertTrue($report['rows'][0]['error']);
        $this->assertSame(1, $report['rows'][1]['new']);
        $this->assertDatabaseCount('notifications', 1);
    }

    /** Perdre la sessió conserva les lectures completes i no intenta autenticar de nou. */
    public function test_sessio_caducada_conserva_lectures_anteriors_i_atura_el_lot(): void
    {
        $this->browser([], 2);
        $report = app(ItacaFeBatchImportService::class)->run();
        $this->assertFalse($report['ok']);
        $this->assertNotNull($report['reference']);
        $this->assertSame(1, $report['rows'][0]['new']);
        $this->assertStringContainsString('No processat', $report['rows'][1]['reason']);
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertDatabaseCount('notifications', 1);
    }

    /** Autentica una sola vegada i simula la lectura per DNI, amb resolució després de verificar-lo. */
    private function browser(array $overrides = [], int $expireAt = 0): void
    {
        $driver = Mockery::mock(RemoteWebDriver::class);
        $navigation = 0;
        $driver->shouldReceive('get')->with(config('itaca.url'))->andReturnUsing(function () use ($driver, &$navigation) {
            $navigation++;
            return $driver;
        });
        $form = Mockery::mock(\Facebook\WebDriver\Remote\RemoteWebElement::class);
        $form->shouldReceive('isDisplayed')->andReturn(true);
        $driver->shouldReceive('findElements')->andReturnUsing(function () use ($expireAt, &$navigation, $form) {
            return $expireAt > 0 && $navigation >= $expireAt ? [$form] : [];
        });
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturnUsing(function ($dni, $password, $status, $manual, $inspect, $callback) use ($driver): array {
            $this->assertSame('87654321X', $dni);
            $this->assertSame('SECRET_BATCH_PROVA', $password);
            $this->assertFalse($manual);
            $callback($driver);
            return ['status' => 'ok'];
        });
        $this->app->instance(ItacaSessionService::class, $sessions);
        $reader = Mockery::mock(ItacaFeReader::class);
        $reader->shouldReceive('read')->andReturnUsing(function ($dni, $surname, $cycle, $verified) use ($overrides): array {
            $this->assertTrue($verified);
            if (array_key_exists($dni, $overrides) && $overrides[$dni] === []) {
                return ['records' => [], 'warnings' => []];
            }
            $record = $this->record($dni);
            $id = $cycle($record->cicle);
            return array_replace(['records' => $id === null ? [] : [$record->withLocalCycle($id)],
                'warnings' => [], 'omitted' => $id === null ? 1 : 0], $overrides[$dni] ?? []);
        });
        $this->app->bind(ItacaFeReader::class, fn () => $reader);
    }

    /** Dades fictícies diferents per tutor que conserven les claus entre passades. */
    private function record(string $dni): ItacaFctImportRecord
    {
        return ItacaFctImportRecord::fromItaca([
            'nia' => $dni === '11223344A' ? '22222222' : '11111111', 'cicle' => 'ITACA '.$dni,
            'tipus' => 'GEN', 'data_inici' => '2026-03-01', 'data_fi' => '2026-06-30',
            'autoritzacio' => 'NO REQUERIDA', 'hores_previstes' => '100',
            'estades' => [['cif_empresa' => 'B12345678', 'centre_treball' => 'Centre de proves',
                'nif_instructor' => '12345678Z', 'data_inici' => '2026-03-01', 'data_fi' => '2026-06-30', 'hores' => '100']],
        ]);
    }
}
