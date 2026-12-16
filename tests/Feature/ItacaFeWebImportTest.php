<?php

declare(strict_types=1);

namespace Tests\Feature;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Intranet\Application\AlumnoFct\ItacaFctImportRecord;
use Intranet\Application\AlumnoFct\ItacaFeImportDraftService;
use Intranet\Application\AlumnoFct\ItacaFeWebImportService;
use Intranet\Entities\ItacaImportRun;
use Intranet\Entities\Profesor;
use Intranet\Jobs\ReadItacaFeImport;
use Intranet\Sao\ItacaFeReader;
use Intranet\Services\Automation\ItacaSessionService;
use Intranet\Livewire\ItacaImportAssistant;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/** Verifica l'assistent web amb BD aïllada i navegador simulat. */
class ItacaFeWebImportTest extends TestCase
{
    /** Tutor real de la sessió de prova. */
    private Profesor $user;
    /** Servei real que aplica permisos i decisions. */
    private ItacaFeWebImportService $web;
    /** Cicles que pot gestionar cada professor durant la prova. */
    private array $allowed = [];

    /** Prepara només les columnes necessàries per resoldre relacions locals. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['itaca.secret_store' => 'array', 'itaca.lock_store' => 'array', 'cache.stores.array.serialize' => false]);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::setDefaultConnection('sqlite');
        DB::purge('sqlite');
        foreach ([
            'alumnos' => ['nia', 'nombre', 'apellido1', 'apellido2'], 'ciclos' => ['id', 'ciclo', 'cliteral', 'vliteral'],
            'empresas' => ['id', 'cif', 'nombre', 'direccion', 'localidad', 'telefono', 'email', 'creador',
                'europa', 'sao', 'dependent_gva', 'data_signatura', 'created_at', 'updated_at'],
            'centros' => ['id', 'idEmpresa', 'nombre', 'direccion', 'localidad', 'telefono', 'email',
                'codiPostal', 'idSao', 'created_at', 'updated_at'],
            'centros_instructores' => ['idCentro', 'idInstructor'],
            'instructores' => ['dni', 'name', 'surnames', 'telefono', 'email', 'departamento'],
            'colaboraciones' => ['id', 'idCentro', 'idCiclo', 'tutor', 'contacto', 'telefono', 'email',
                'puestos', 'estado', 'created_at', 'updated_at'],
            'alumno_fcts' => ['id', 'itacaImportKey', 'idSao', 'idFct', 'idAlumno', 'idProfesor',
                'desde', 'hasta', 'horas', 'autorizacion'],
            'fcts' => ['id', 'idColaboracion', 'idInstructor', 'asociacion', 'correoInstructor', 'erasmus', 'cotutor'],
        ] as $table => $columns) {
            Schema::create($table, function (Blueprint $schema) use ($columns): void {
                foreach ($columns as $column) {
                    if ($column === 'id') {
                        $schema->increments('id');
                    } elseif (in_array($column, ['correoInstructor', 'erasmus'], true)) {
                        $schema->boolean($column)->default(false);
                    } else {
                        $schema->string($column)->nullable();
                    }
                }
            });
        }
        (require database_path('migrations/2026_11_27_120000_add_itaca_code_to_centros_table.php'))->up();
        \Illuminate\Support\Facades\Event::fake([
            \Intranet\Events\ActivityReport::class, \Intranet\Events\FctCreated::class,
        ]);
        (require database_path('migrations/2026_12_09_120000_create_itaca_cycle_mappings_table.php'))->up();
        (require database_path('migrations/2026_12_09_130000_create_itaca_import_drafts_table.php'))->up();
        Schema::create('profesores', fn (Blueprint $table) => $table->string('dni'));
        DB::table('profesores')->insert(['dni' => '12345678Z']);
        DB::table('alumnos')->insert(['nia' => '12345678', 'nombre' => 'Alumna', 'apellido1' => 'De', 'apellido2' => 'Proves']);
        DB::table('ciclos')->insert(['id' => '1', 'ciclo' => 'Cicle de proves']);
        DB::table('empresas')->insert(['id' => '2', 'cif' => 'B12345678']);
        DB::table('centros')->insert(['id' => '3', 'idEmpresa' => '2', 'nombre' => 'Centre de proves']);
        DB::table('instructores')->insert(['dni' => '12345678Z']);
        DB::table('colaboraciones')->insert(['id' => '4', 'idCentro' => '3', 'idCiclo' => '1']);
        Schema::table('profesores', function (Blueprint $table): void {
            $table->string('apellido1')->nullable();
            $table->integer('rol')->nullable();
        });
        DB::table('profesores')->update(['apellido1' => 'PROVES', 'rol' => 51]);
        (require database_path('migrations/2026_12_09_140000_create_itaca_import_runs_table.php'))->up();
        (require database_path('migrations/2026_12_11_120000_add_target_teacher_to_itaca_imports.php'))->up();
        (require database_path('migrations/2026_12_16_140000_add_tutor_notified_at_to_itaca_import_drafts.php'))->up();
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->string('notifiable_id');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('jobs', fn (Blueprint $table) => $table->increments('id'));
        $groups = Mockery::mock(\Intranet\Application\Grupo\GrupoService::class);
        $groups->shouldReceive('qTutor')->andReturnUsing(fn ($dni) => new \Illuminate\Database\Eloquent\Collection(
            array_map(fn ($id) => new \Intranet\Entities\Grupo(['idCiclo' => $id]), $this->allowed[$dni] ?? ['1'])
        ));
        $this->app->instance(\Intranet\Application\Grupo\GrupoService::class, $groups);
        $this->user = \Intranet\Entities\Profesor::findOrFail('12345678Z');
        $this->actingAs($this->user, 'profesor');
        $this->web = app(\Intranet\Application\AlumnoFct\ItacaFeWebImportService::class);
    }


    /** Tanca la connexió aïllada. */
    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    /** Crea un pla web sense executar cap lectura externa. */
    private function ready(): ItacaImportRun
    {
        $draft = app(ItacaFeImportDraftService::class)->create($this->user->dni, [$this->record()->withLocalCycle('1')]);
        return $this->web->resume($this->user, $draft->id);
    }

    /** Importar activa la col·laboració i conserva un titular existent. */
    public function test_activa_colaboracio_en_web_i_conserva_titular(): void
    {
        DB::table('colaboraciones')->update(['estado' => 1, 'tutor' => 'ALTRE']);
        $run = $this->ready();
        $key = $run->review['entries'][0]['key'];
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
        $this->assertDatabaseHas('colaboraciones', ['id' => 4, 'estado' => 2, 'tutor' => 'ALTRE']);
        $this->assertDatabaseCount('alumno_fcts', 1);
        $this->assertTrue(\Intranet\Entities\Colaboracion::MiColaboracion(null, $this->user->dni)->whereKey(4)->exists());
        $this->assertSame('creada', $run->fresh()->review['states'][$key]);
    }

    /** Una col·laboració sense titular queda vinculada al tutor de la sessió. */
    public function test_assigna_tutor_buit_i_no_activa_si_omet_o_falla(): void
    {
        DB::table('colaboraciones')->update(['estado' => 1, 'tutor' => null]);
        $run = $this->ready();
        $key = $run->review['entries'][0]['key'];
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'ometre');
        $this->assertDatabaseHas('colaboraciones', ['estado' => 1, 'tutor' => null]);
        $run = $this->ready();
        $key = $run->review['entries'][0]['key'];
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
        $this->assertDatabaseHas('colaboraciones', ['estado' => 2, 'tutor' => '12345678Z']);
        $this->assertSame(3, (int) \Intranet\Entities\Colaboracion::find(4)->situation);
    }

    /** Una confirmació repetida no es consumix una segona vegada. */
    public function test_rebutja_confirmacio_repetida_i_cicle_fora_de_tutoria(): void
    {
        $run = $this->ready();
        $key = $run->review['entries'][0]['key'];
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
        try {
            $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
            $this->fail('Cal rebutjar una resposta repetida.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('alumno_fcts', 1);
        }
        $run->refresh();
        $otherKey = $run->review['entries'][1]['key'];
        $this->allowed[$this->user->dni] = [];
        $this->expectException(ValidationException::class);
        $this->web->decide($this->user, $run->id, $run->review['token'], $otherKey, 'importar');
    }

    /** Les dades del centre es revaliden després de mostrar el pla. */
    public function test_un_canvi_local_no_es_confirma_silenciosament(): void
    {
        DB::table('colaboraciones')->update(['estado' => 1]);
        $run = $this->ready();
        DB::table('centros')->update(['nombre' => 'Canvi extern']);
        $key = $run->review['entries'][0]['key'];
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseHas('colaboraciones', ['estado' => 1]);
        $this->assertSame('pendent', $run->fresh()->review['states'][$key]);
    }

    /** El tutor només pot consultar i respondre processos i esborranys propis. */
    public function test_rebutja_processos_i_esborranys_aliens(): void
    {
        $run = $this->ready();
        $other = new Profesor(['dni' => '99999999R', 'rol' => 17]);
        foreach (['view', 'resume', 'delete', 'answer', 'cancel'] as $action) {
            try {
                match ($action) {
                    'view' => $this->web->owned($other, $run->id),
                    'resume' => $this->web->resume($other, $run->draft_id),
                    'delete' => $this->web->deleteDraft($other, $run->draft_id),
                    'answer' => $this->web->answerCycle($other, $run->id, $run->review['token'], '1', false),
                    'cancel' => $this->web->cancel($other, $run->id),
                };
                $this->fail('Cal rebutjar dades alienes.');
            } catch (\Illuminate\Auth\Access\AuthorizationException) {
                $this->assertDatabaseCount('itaca_import_runs', 1);
            }
        }
    }

    /** La cua només rep l'ID del procés i el bloqueig impedix una segona lectura. */
    public function test_encua_sense_credencials_i_reserva_navegador(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        Queue::assertPushed(ReadItacaFeImport::class, fn ($job) => $job->runId === $run->id && $job->queue === 'itaca');
        $this->assertSame('queued', $run->status);
        $this->assertStringNotContainsString('password', json_encode($run->toArray()));
        try {
            $this->web->start($this->user, 'SECRET_ITACA_PROVA');
            $this->fail('Cal reservar el navegador.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('itaca_import_runs', 1);
        }
        $this->web->cancel($this->user, $run->id);
        $next = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $this->assertNotSame($run->id, $next->id);
    }

    /** Una cua síncrona es rebutja abans de crear el procés o obrir Firefox. */
    public function test_rebutja_cua_sincrona_i_esquema_absent(): void
    {
        config(['itaca.web_connection' => 'sync']);
        try {
            $this->web->start($this->user, 'SECRET_ITACA_PROVA');
            $this->fail('No es pot esperar en HTTP.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('itaca_import_runs', 0);
        }
        Schema::drop('itaca_import_runs');
        $this->expectException(ValidationException::class);
        $this->web->start($this->user, 'SECRET_ITACA_PROVA');
    }

    /** El job conserva la lectura completa i publica un pla sense importar automàticament. */
    public function test_job_llegeix_i_prepara_esborrany_amb_tutor_verificat(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturnUsing(function ($dni, $password, $onStatus, $manual, $seconds, $read): array {
            $this->assertSame('12345678Z', $dni);
            $this->assertSame('SECRET_ITACA_PROVA', $password);
            $this->assertFalse($manual);
            $read(Mockery::mock(RemoteWebDriver::class));
            return ['status' => 'ok'];
        });
        $reader = Mockery::mock(ItacaFeReader::class);
        $reader->shouldReceive('read')->once()->andReturnUsing(function ($dni, $surname, $cycle): array {
            $this->assertSame('PROVES', $surname);
            return ['records' => [$this->record()->withLocalCycle($cycle('Cicle de proves'))], 'warnings' => []];
        });
        $reader->shouldReceive('stage')->once()->andReturn('company_search');
        $this->app->bind(ItacaFeReader::class, fn () => $reader);
        (new ReadItacaFeImport($run->id))->handle($sessions, $this->web, app(ItacaFeImportDraftService::class));
        $run->refresh();
        $this->assertSame('ready', $run->status);
        $this->assertNotNull($run->draft_id);
        $this->assertDatabaseCount('alumno_fcts', 0);
        $lock = Cache::store('array')->lock(ItacaFeWebImportService::BROWSER_LOCK, 30);
        $this->assertTrue($lock->get());
        $lock->release();
        $this->assertDatabaseCount('notifications', 0);
    }

    /** La resposta de cicle és d'un únic ús i es limita als cicles de tutoria. */
    public function test_respon_cicle_una_vegada_i_només_de_tutoria(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $run->update(['status' => 'cycle', 'question' => ['name' => 'ITACA desconegut', 'token' => 'question-1']]);
        try {
            $this->web->answerCycle($this->user, $run->id, 'question-1', '999', false);
            $this->fail('No s’admet un cicle alié.');
        } catch (ValidationException) {
            $this->assertNull($run->fresh()->response);
        }
        $this->web->answerCycle($this->user, $run->id, 'question-1', '1', true);
        $this->assertSame(['cycle_id' => '1'], $run->fresh()->response);
        $this->assertDatabaseHas('itaca_cycle_mappings', ['cycle_id' => 1, 'source_name' => 'ITACA desconegut']);
        $this->expectException(ValidationException::class);
        $this->web->answerCycle($this->user, $run->id, 'question-1', '1', true);
    }

    /** El modal redirigix a l'assistent sense requerir cap contrasenya SAO. */
    public function test_entrada_web_amb_password_itaca_i_policy_tutor(): void
    {
        Queue::fake();
        $this->post(route('itaca.import.open'), ['accion' => 'importa', 'password' => 'SECRET_ITACA_PROVA', 'dni' => 'IGNORAT', 'surname' => 'IGNORAT'])->assertRedirect(route('itaca.import.index'));
        $this->post(route('itaca.import.open'), ['accion' => 'annexes'])->assertSessionHasErrors('accion');
        $this->user->rol = 3;
        $this->post(route('itaca.import.open'), ['accion' => 'importa'])->assertForbidden();
    }

    /** El component mostra i confirma només les estades del professor autenticat. */
    public function test_livewire_repren_i_confirma_una_estada(): void
    {
        $draft = app(ItacaFeImportDraftService::class)->create($this->user->dni, [$this->record()->withLocalCycle('1')]);
        $component = Livewire::test(ItacaImportAssistant::class)->call('resume', $draft->id)->assertSee('Centre de proves');
        $run = ItacaImportRun::findOrFail($component->get('runId'));
        $key = $run->review['entries'][0]['key'];
        $component->call('decide', $key, 'importar')->assertSee('Importada');
        $this->assertDatabaseCount('alumno_fcts', 1);
        $this->assertDatabaseHas('colaboraciones', ['estado' => 2]);
    }

    /** El job publica una pregunta abans de continuar i consumix la resposta de la pantalla. */
    public function test_job_espera_resposta_de_cicle_i_continua(): void
    {
        DB::table('ciclos')->update(['ciclo' => 'Cicle local autoritzat']);
        DB::table('ciclos')->insert(['id' => 2, 'ciclo' => 'Cicle de proves']);
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $questions = 0;
        Event::listen('eloquent.updated: '.ItacaImportRun::class, function ($updated) use (&$questions): void {
            if ($updated->status === 'cycle' && $updated->response === null) {
                $questions++;
                $this->web->answerCycle($this->user, $updated->id, $updated->question['token'], '1', false);
            }
        });
        $this->executeJob($run, function ($cycle): array {
            $id = $cycle('Cicle de proves');
            $this->assertSame('1', $id);
            return ['records' => [$this->record()->withLocalCycle($id)], 'warnings' => []];
        });
        $this->assertSame(1, $questions);
        $this->assertSame([], $run->fresh()->review['cycle_questions']);
        $this->assertSame('ready', $run->fresh()->status);
        $this->assertNull($run->fresh()->question);
        $this->assertNull($run->fresh()->response);
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Un nom desconegut es resol i es guarda sense preguntar quan el tutor té un cicle. */
    public function test_job_deduix_i_guarda_cicle_unic_del_tutor(): void
    {
        DB::table('ciclos')->update(['ciclo' => 'Cicle local']);
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $this->executeJob($run, function ($cycle): array {
            $this->assertSame('1', $id = $cycle('Cicle de proves'));
            return ['records' => [$this->record()->withLocalCycle($id)], 'warnings' => []];
        });
        $this->assertSame('ready', $run->fresh()->status);
        $this->assertSame([], $run->fresh()->review['cycle_questions']);
        $this->assertDatabaseHas('itaca_cycle_mappings', ['source_name' => 'Cicle de proves', 'cycle_id' => 1]);
    }

    /** La represa usa el cicle del destinatari encara que l'operador tinga un altre cicle. */
    public function test_represa_delegada_deduix_cicle_del_destinatari(): void
    {
        DB::table('ciclos')->update(['ciclo' => 'Cicle local']);
        DB::table('ciclos')->insert(['id' => 2, 'ciclo' => 'Cicle del cap']);
        $head = $this->headTeacher();
        $this->allowed[$head->dni] = ['2'];
        $this->actingAs($this->user, 'profesor');
        $draft = app(ItacaFeImportDraftService::class)->create($head->dni, [$this->record()], $this->user->dni);
        $run = $this->web->resume($this->user, $draft->id);
        $this->assertSame([], $run->review['cycle_questions']);
        $this->assertDatabaseHas('itaca_cycle_mappings', ['source_name' => 'Cicle de proves', 'cycle_id' => 1]);
        $this->assertNotEmpty($run->review['entries']);
    }

    /** Les equivalències vàlides es reutilitzen i les alienes o invàlides no se substituïxen. */
    public function test_resolucio_contextual_conserva_correspondencies_existents(): void
    {
        $resolver = new \Intranet\Application\AlumnoFct\ItacaFeCycleResolver();
        DB::table('ciclos')->insert(['id' => 2, 'ciclo' => 'Altre cicle']);
        $resolver->remember('Cicle vàlid', '1');
        $resolver->remember('Cicle alié', '2');
        $resolver->remember('Cicle eliminat', '2');
        $this->assertSame('1', (string) $resolver->resolveForTutor('Cicle vàlid', ['1'])['cycle']->id);
        $this->assertSame('2', (string) $resolver->resolveForTutor('Cicle alié', ['1'])['cycle']->id);
        DB::table('ciclos')->where('id', 2)->delete();
        $this->assertNull($resolver->resolveForTutor('Cicle eliminat', ['1'])['cycle']);
        $this->assertDatabaseHas('itaca_cycle_mappings', ['source_name' => 'Cicle eliminat', 'cycle_id' => 2]);
    }

    /** Sense un únic cicle o davant coincidències locals ambigües no s'inventa una equivalència. */
    public function test_resolucio_no_deduix_amb_diversos_cicles_o_coincidencies_ambigues(): void
    {
        $resolver = new \Intranet\Application\AlumnoFct\ItacaFeCycleResolver();
        DB::table('ciclos')->insert(['id' => 2, 'ciclo' => 'Cicle de proves']);
        $this->assertNull($resolver->resolveForTutor('Desconegut', ['1', '2'])['cycle']);
        $this->assertNull($resolver->resolveForTutor('Desconegut', [])['cycle']);
        $this->assertNull($resolver->resolveForTutor('Desconegut', ['999'])['cycle']);
        $this->assertNull($resolver->resolveForTutor('Cicle de proves', ['1'])['cycle']);
        $this->assertDatabaseCount('itaca_cycle_mappings', 0);
        $this->assertSame('1', (string) $resolver->resolveForTutor('Desconegut', ['1', '1'])['cycle']->id);
    }

    /** Una omissió manual consumida no crea correspondències durant la preparació. */
    public function test_represa_conserva_omissio_manual_sense_deduir_correspondencia(): void
    {
        DB::table('ciclos')->update(['ciclo' => 'Cicle local']);
        $draft = app(ItacaFeImportDraftService::class)->create($this->user->dni, [$this->record()]);
        $run = $this->web->resume($this->user, $draft->id);
        DB::table('itaca_cycle_mappings')->delete();
        $run->update(['review' => ['cycle_choices' => [
            \Intranet\Application\AlumnoFct\ItacaFeCycleResolver::key('Cicle de proves') => null,
        ]]]);
        $this->web->prepare($this->user, $run);
        $this->assertSame([], $run->fresh()->review['cycle_questions']);
        $this->assertSame([], $run->fresh()->review['entries']);
        $this->assertDatabaseCount('itaca_cycle_mappings', 0);
    }

    /** Caducar la pregunta deixa la lectura incompleta, sense esborrany parcial ni bloqueig. */
    public function test_job_caduca_si_no_es_respon_el_cicle(): void
    {
        Queue::fake();
        config(['itaca.cycle_wait_seconds' => 0]);
        DB::table('ciclos')->insert(['id' => 2, 'ciclo' => 'Segon cicle']);
        $this->allowed[$this->user->dni] = ['1', '2'];
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $this->executeJob($run, function ($cycle): array {
            $cycle('Cicle sense resposta');
            return ['records' => [], 'warnings' => []];
        });
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertNotNull($run->fresh()->error_reference);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $lock = Cache::store('array')->lock(ItacaFeWebImportService::BROWSER_LOCK, 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    /** Cancel·lar durant la lectura no publica un esborrany com si estiguera complet. */
    public function test_job_cancel_lat_no_guarda_esborrany(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $this->executeJob($run, function ($cycle) use ($run): array {
            $this->web->cancel($this->user, $run->id);
            return ['records' => [$this->record()->withLocalCycle('1')], 'warnings' => []];
        });
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    /** La fallada del worker allibera també una reserva ja adquirida. */
    public function test_timeout_del_worker_allibera_reserva(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        (new ReadItacaFeImport($run->id))->failed(new \RuntimeException('DADA_PRIVADA_NO_LOG'));
        $this->assertSame('failed', $run->fresh()->status);
        $next = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $this->assertNotSame($run->id, $next->id);
    }

    /** Les lectures incompletes no creen esborranys ni importacions. */
    public function test_job_lectura_incompleta_no_es_importable(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $this->executeJob($run, fn ($cycle) => ['records' => [$this->record()], 'warnings' => ['Lectura incompleta.']]);
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    /** Els centres es comparen i es trien abans d'importar; no es pot injectar un ID alié. */
    public function test_seleccio_de_centre_exigix_candidat_i_nova_confirmacio(): void
    {
        DB::table('centros')->update(['nombre' => 'Seu local']);
        DB::table('centros_instructores')->insert(['idCentro' => 3, 'idInstructor' => '12345678Z']);
        $run = $this->ready();
        $key = $run->review['entries'][0]['key'];
        $this->assertSame('centre_pendent', $run->review['states'][$key]);
        try {
            $this->web->chooseCentre($this->user, $run->id, $run->review['token'], $key, '999');
            $this->fail('Cal rebutjar un centre alié.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('alumno_fcts', 0);
        }
        $this->web->chooseCentre($this->user, $run->id, $run->review['token'], $key, '3');
        $run->refresh();
        $this->assertSame('per_confirmar', $run->review['states'][$key]);
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Centre de proves']);
    }

    /** Un error en activar la col·laboració desfà FCT, estada i assignació de tutor. */
    public function test_error_activant_colaboracio_desfa_transaccio(): void
    {
        DB::table('colaboraciones')->update(['estado' => 1, 'tutor' => null]);
        DB::statement("CREATE TRIGGER reject_colab BEFORE UPDATE ON colaboraciones WHEN NEW.estado = '2' BEGIN SELECT RAISE(ABORT, 'Error de prova'); END");
        $run = $this->ready();
        $key = $run->review['entries'][0]['key'];
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame('activar_colaboracio', $run->fresh()->stage);
        $this->assertDatabaseHas('colaboraciones', ['estado' => 1, 'tutor' => null]);
        $this->assertDatabaseCount('fcts', 0);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Aturar conserva el commit anterior i la represa reconeix les estades existents. */
    public function test_aturada_web_i_represa_sense_duplicats(): void
    {
        $run = $this->ready();
        $keys = array_column($run->review['entries'], 'key');
        $this->web->decide($this->user, $run->id, $run->review['token'], $keys[0], 'importar');
        $run->refresh();
        $this->web->decide($this->user, $run->id, $run->review['token'], $keys[1], 'aturar');
        $this->assertSame('stopped', $run->fresh()->status);
        $this->assertSame('no_processada', $run->fresh()->review['states'][$keys[1]]);
        $this->assertDatabaseCount('alumno_fcts', 1);
        $resumed = $this->web->resume($this->user, $run->draft_id);
        $this->assertSame('existent', $resumed->review['states'][$keys[0]]);
        $this->web->decide($this->user, $resumed->id, $resumed->review['token'], $keys[1], 'importar');
        $this->assertDatabaseCount('alumno_fcts', 2);
        $this->assertDatabaseCount('fcts', 1);
        $this->assertSame(1, DB::table('alumno_fcts')->distinct()->count('idFct'));
    }

    /** L'alta de centre deixa de mostrar-se com a nova després de la primera estada. */
    public function test_pla_web_avanca_canvis_propis_entre_confirmacions(): void
    {
        DB::table('centros')->delete();
        $record = $this->record(['codi_centre' => 'CT-1', 'centre' => ['direccion' => 'Carrer 1', 'localidad' => 'Alcoi']])->withLocalCycle('1');
        $draft = app(ItacaFeImportDraftService::class)->create($this->user->dni, [$record]);
        $run = $this->web->resume($this->user, $draft->id);
        $keys = array_column($run->review['entries'], 'key');
        $this->web->decide($this->user, $run->id, $run->review['token'], $keys[0], 'importar');
        $run->refresh();
        $second = $run->review['entries'][1]['detail'];
        $this->assertNotNull($second['id_centre']);
        $this->assertNotContains('centre', $second['altes_previstes']);
        $this->web->decide($this->user, $run->id, $run->review['token'], $keys[1], 'importar');
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Eliminar l'esborrany elimina també còpies del pla, sense tocar les estades importades. */
    public function test_livewire_eliminacio_confirmada_no_deixa_copies_de_lectura(): void
    {
        $run = $this->ready();
        $key = $run->review['entries'][0]['key'];
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
        $component = Livewire::test(ItacaImportAssistant::class)->call('askDelete', $run->draft_id)->assertSee('Vols eliminar este esborrany');
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $component->call('keepDraft');
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $component->call('askDelete', $run->draft_id)->call('deleteDraft');
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $this->assertDatabaseCount('itaca_import_runs', 0);
        $this->assertDatabaseCount('alumno_fcts', 1);
    }

    /** El job de prova travessa la mateixa frontera de sessió i lector que el worker real. */
    private function executeJob(ItacaImportRun $run, callable $read): void
    {
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturnUsing(function ($dni, $password, $onStatus, $manual, $seconds, $callback): array {
            $callback(Mockery::mock(RemoteWebDriver::class));
            return ['status' => 'ok'];
        });
        $reader = Mockery::mock(ItacaFeReader::class);
        $reader->shouldReceive('read')->once()->andReturnUsing(function ($dni, $surname, $cycle) use ($read): array {
            $this->assertSame((string) $this->user->dni, $dni);
            $this->assertSame('PROVES', $surname);
            return $read($cycle);
        });
        $reader->shouldReceive('stage')->once()->andReturn('reading');
        $this->app->bind(ItacaFeReader::class, fn () => $reader);
        (new ReadItacaFeImport($run->id))->handle($sessions, $this->web, app(ItacaFeImportDraftService::class));
    }

    /** Recarregar la pàgina recupera el procés propi que encara espera resposta. */
    public function test_livewire_recupera_lectura_activa_en_recarregar(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        Livewire::test(ItacaImportAssistant::class)->assertSet('runId', $run->id)->assertSee('Lectura en espera');
    }

    /** La contrasenya és obligatòria i no es conserva en el retorn de validació. */
    public function test_formulari_exigix_password_i_no_el_repobla_en_errors(): void
    {
        Queue::fake();
        $this->post(route('itaca.import.open'), ['accion' => 'importa'])->assertSessionHasErrors('password');
        $this->assertDatabaseCount('itaca_import_runs', 0);
        $this->post(route('itaca.import.open'), ['accion' => 'incorrecta', 'password' => 'SECRET_ITACA_PROVA'])
            ->assertSessionHasErrors('accion');
        $this->assertNull(session('_old_input.password'));
        Queue::assertNothingPushed();
    }

    /** El DNI i el cognom enviats pel client no substituïxen la fitxa de la sessió. */
    public function test_post_usa_identitat_de_fitxa_i_no_la_del_navegador(): void
    {
        Queue::fake();
        $this->post(route('itaca.import.open'), ['accion' => 'importa', 'password' => 'SECRET_ITACA_PROVA',
            'dni' => '99999999R', 'surname' => 'ALIÉ'])->assertRedirect(route('itaca.import.index'));
        $run = ItacaImportRun::sole();
        $this->assertSame($this->user->dni, $run->teacher_id);
        $this->executeJob($run, function ($cycle): array {
            return ['records' => [$this->record()->withLocalCycle($cycle('Cicle de proves'))], 'warnings' => []];
        });
        $this->assertSame('ready', $run->fresh()->status);
    }

    /** Sense primer cognom local no es publica una lectura ni es reserva Firefox. */
    public function test_fitxa_incompleta_impedix_iniciar_lectura(): void
    {
        Queue::fake();
        DB::table('profesores')->update(['apellido1' => null]);
        $this->user->refresh();
        try {
            $this->web->start($this->user, 'SECRET_ITACA_PROVA');
            $this->fail('Cal un cognom local per cercar.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('itaca_import_runs', 0);
        }
        Queue::assertNothingPushed();
    }

    /** El secret viatja xifrat i es consumix una sola vegada, sense alterar-ne els espais. */
    public function test_secret_xifrat_i_consum_unic_sense_serialitzacio_en_cua(): void
    {
        Queue::fake();
        $password = '  SECRET_ITACA_PROVA  ';
        $run = $this->web->start($this->user, $password);
        $key = 'itaca-fe-secret:'.$run->id;
        $encrypted = Cache::store('array')->get($key);
        $this->assertIsString($encrypted);
        $this->assertStringNotContainsString('SECRET_ITACA_PROVA', $encrypted);
        $packet = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($encrypted), true);
        $this->assertSame($run->id, $packet['run_id']);
        $this->assertSame((string) $this->user->dni, $packet['teacher_id']);
        $this->assertStringNotContainsString('SECRET_ITACA_PROVA', json_encode($run->getAttributes()));
        Queue::assertPushed(ReadItacaFeImport::class, function ($job): bool {
            $this->assertStringNotContainsString('SECRET_ITACA_PROVA', serialize($job));
            return true;
        });
        $this->assertSame($password, $this->web->takePassword($run));
        $this->assertNull(Cache::store('array')->get($key));
        $this->assertNull($this->web->takePassword($run));
    }

    /** El límit de cinc minuts s'aplica encara que la configuració demane més temps. */
    public function test_secret_caduca_com_a_maxim_en_cinc_minuts(): void
    {
        Queue::fake();
        config(['itaca.secret_ttl' => 900]);
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $packet = json_decode(\Illuminate\Support\Facades\Crypt::decryptString(Cache::store('array')->get('itaca-fe-secret:'.$run->id)), true);
        $this->assertLessThanOrEqual(now()->getTimestamp() + 300, $packet['expires_at']);
        $this->travel(301)->seconds();
        $this->assertNull($this->web->takePassword($run));
    }

    /** Un paquet d'un altre procés o professor no es pot reutilitzar. */
    public function test_secret_rebutja_vinculacio_aliena_i_xifrat_corromput(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $key = 'itaca-fe-secret:'.$run->id;
        $packet = json_decode(\Illuminate\Support\Facades\Crypt::decryptString(Cache::store('array')->get($key)), true);
        foreach (['run_id', 'teacher_id'] as $field) {
            $invalid = array_replace($packet, [$field => 'ALIÉ']);
            Cache::store('array')->put($key, \Illuminate\Support\Facades\Crypt::encryptString(json_encode($invalid)), 300);
            $this->assertNull($this->web->takePassword($run));
        }
        Cache::store('array')->put($key, 'PAQUET_CORROMPUT', 300);
        $this->assertNull($this->web->takePassword($run));
        $this->assertNull(Cache::store('array')->get($key));
    }

    /** Cancel·lar o fallar el worker elimina també qualsevol credencial encara no consumida. */
    public function test_secret_es_neteja_en_cancel_lacio_i_fallada(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $this->web->cancel($this->user, $run->id);
        $this->assertNull(Cache::store('array')->get('itaca-fe-secret:'.$run->id));
        $other = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        (new ReadItacaFeImport($other->id))->failed(new \RuntimeException('SECRET_ITACA_PROVA'));
        $this->assertNull(Cache::store('array')->get('itaca-fe-secret:'.$other->id));
        $this->assertSame('failed', $other->fresh()->status);
    }

    /** Si publicar el job falla, no queda una contrasenya òrfena ni la reserva bloquejada. */
    public function test_secret_es_neteja_si_falla_publicar_el_job(): void
    {
        Queue::fake();
        $bus = Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $bus->shouldReceive('dispatch')->once()->andThrow(new \LogicException('SECRET_ITACA_PROVA'));
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $bus);
        try {
            $this->web->start($this->user, 'SECRET_ITACA_PROVA');
            $this->fail('La publicació ha de fallar.');
        } catch (ValidationException $exception) {
            $this->assertStringNotContainsString('SECRET_ITACA_PROVA', json_encode($exception->errors()));
        }
        $run = ItacaImportRun::sole();
        $this->assertSame('failed', $run->status);
        $this->assertNull(Cache::store('array')->get('itaca-fe-secret:'.$run->id));
        $lock = Cache::store('array')->lock(ItacaFeWebImportService::BROWSER_LOCK, 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    /** Sense secret vigent no es contacta amb Selenium i l'assistent informa de la caducitat. */
    public function test_secret_absent_no_obri_navegador_i_mostra_motiu(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $component = Livewire::test(ItacaImportAssistant::class);
        $this->web->forgetPassword($run->id);
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldNotReceive('diagnose');
        (new ReadItacaFeImport($run->id))->handle($sessions, $this->web, app(ItacaFeImportDraftService::class));
        $this->assertSame('credentials_expired', $run->fresh()->stage);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $component->call('refreshStatus')->assertSee('La contrasenya temporal ha caducat')->assertDontSee('Obri Firefox')
            ->assertDontSee('SECRET_ITACA_PROVA');
        $this->assertFalse(property_exists($component->instance(), 'password'));
    }

    /** Un login rebutjat no crea cap lectura i el diagnòstic no registra la contrasenya. */
    public function test_login_rebutjat_neteja_secret_i_no_el_registra(): void
    {
        Queue::fake();
        \Illuminate\Support\Facades\Log::spy();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturn(['status' => 'error', 'code' => 'authentication_rejected']);
        (new ReadItacaFeImport($run->id))->handle($sessions, $this->web, app(ItacaFeImportDraftService::class));
        $this->assertSame('authentication_rejected', $run->fresh()->stage);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $this->assertNull(Cache::store('array')->get('itaca-fe-secret:'.$run->id));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()->with(
            'Error tècnic en l’assistent ITACA', Mockery::on(function ($context): bool {
                $this->assertStringNotContainsString('SECRET_ITACA_PROVA', json_encode($context));
                $this->assertArrayNotHasKey('message', $context);
                return true;
            })
        );
    }

    /** Crea un cap sense tutoria, mantenint el tutor original com a destinatari. */
    private function headTeacher(): Profesor
    {
        DB::table('profesores')->insert(['dni' => '87654321X', 'apellido1' => 'CAP', 'rol' => 123]);
        $this->allowed['87654321X'] = [];
        return Profesor::findOrFail('87654321X');
    }

    /** L'accés usa el cap; el lector verifica el destinatari i les altes s'assignen a este. */
    public function test_cap_importa_amb_credencials_propies_per_a_un_altre_tutor(): void
    {
        Queue::fake();
        $head = $this->headTeacher();
        $this->actingAs($head, 'profesor');
        Livewire::test(ItacaImportAssistant::class)->set('targetTeacherId', $this->user->dni)
            ->assertSee('Proves', false)->assertSee('confirm_target', false);
        $this->post(route('itaca.import.open'), ['accion' => 'importa', 'password' => 'SECRET_CAP',
            'target_teacher_id' => $this->user->dni, 'confirm_target' => '1'])->assertRedirect(route('itaca.import.index'));
        $run = ItacaImportRun::sole();
        $this->assertSame($head->dni, $run->teacher_id);
        $this->assertSame($this->user->dni, $run->target_teacher_id);
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturnUsing(function ($dni, $password, $status, $manual, $seconds, $callback) use ($head): array {
            $this->assertSame($head->dni, $dni);
            $this->assertSame('SECRET_CAP', $password);
            $this->assertFalse($manual);
            $callback(Mockery::mock(RemoteWebDriver::class));
            return ['status' => 'ok'];
        });
        $reader = Mockery::mock(ItacaFeReader::class);
        $reader->shouldReceive('read')->once()->andReturnUsing(function ($dni, $surname, $cycle): array {
            $this->assertSame($this->user->dni, $dni);
            $this->assertSame('PROVES', $surname);
            return ['records' => [$this->record()->withLocalCycle($cycle('Cicle de proves'))], 'warnings' => []];
        });
        $reader->shouldReceive('stage')->once()->andReturn('reading');
        $this->app->bind(ItacaFeReader::class, fn () => $reader);
        (new ReadItacaFeImport($run->id))->handle($sessions, $this->web, app(ItacaFeImportDraftService::class));
        $run->refresh();
        $this->assertSame('awaiting_tutor', $run->status);
        $this->assertNull($run->review);
        $this->assertDatabaseHas('itaca_import_drafts', ['id' => $run->draft_id,
            'teacher_id' => $head->dni, 'target_teacher_id' => $this->user->dni]);
        $this->assertDatabaseCount('notifications', 1);
        $notice = json_decode(DB::table('notifications')->value('data'), true);
        $this->assertSame(route('itaca.import.index', ['draft' => $run->draft_id]), $notice['enlace']);
        $this->assertSame('Importació ITACA', $notice['emissor']);
        $this->assertSame($this->user->dni, DB::table('notifications')->value('notifiable_id'));
        $this->web->handoff($head, $run);
        $this->assertDatabaseCount('notifications', 1);
        Livewire::test(ItacaImportAssistant::class)->assertSee('pendent de revisió');
        $this->actingAs($this->user, 'profesor');
        $component = Livewire::withQueryParams(['draft' => $run->draft_id])->test(ItacaImportAssistant::class);
        $resumed = ItacaImportRun::findOrFail($component->get('runId'));
        $this->assertDatabaseCount('alumno_fcts', 0);
        $key = $resumed->review['entries'][0]['key'];
        $this->web->decide($this->user, $resumed->id, $resumed->review['token'], $key, 'importar');
        $this->assertDatabaseHas('alumno_fcts', ['idProfesor' => $this->user->dni]);
        $this->assertDatabaseHas('colaboraciones', ['tutor' => $this->user->dni, 'estado' => 2]);
        $resumed = $this->web->resume($this->user, $run->draft_id);
        $this->assertSame($this->user->dni, $resumed->target_teacher_id);
        $this->assertSame('creada', $resumed->review['states'][$key]);
        $this->assertDatabaseCount('alumno_fcts', 1);
        $this->assertNull(Cache::store('array')->get('itaca-fe-secret:'.$run->id));
    }

    /** Els plans antics del cap no permeten confirmar ni canviar les decisions del tutor. */
    public function test_cap_no_pot_reprendre_confirmar_ni_modificar_lectura_delegada(): void
    {
        $head = $this->headTeacher();
        $draft = app(ItacaFeImportDraftService::class)->create($head->dni, [$this->record()->withLocalCycle('1')], $this->user->dni);
        $tutorRun = $this->web->resume($this->user, $draft->id);
        $legacy = ItacaImportRun::create(['id' => (string) \Illuminate\Support\Str::uuid(),
            'teacher_id' => $head->dni, 'target_teacher_id' => $this->user->dni,
            'draft_id' => $draft->id, 'status' => 'ready', 'review' => $tutorRun->review]);
        $key = $tutorRun->review['entries'][0]['key'];
        foreach ([
            fn () => $this->web->resume($head, $draft->id),
            fn () => $this->web->prepare($head, $legacy),
            fn () => $this->web->decide($head, $legacy->id, $legacy->review['token'], $key, 'importar'),
            fn () => $this->web->chooseCentre($head, $legacy->id, $legacy->review['token'], $key, '3'),
            fn () => $this->web->answerCycle($head, $legacy->id, $legacy->review['token'], '1', false),
            fn () => $this->web->deleteDraft($head, $draft->id),
        ] as $action) {
            try {
                $action();
                $this->fail('El cap no pot decidir per al tutor destinatari.');
            } catch (\Illuminate\Auth\Access\AuthorizationException | \Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpException) {
                    $this->assertSame(403, $exception->getStatusCode());
                }
            }
        }
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseHas('itaca_import_drafts', ['id' => $draft->id, 'teacher_id' => $head->dni]);
    }

    /** Si falla l'avís, la lectura continua disponible i el reintent és únic. */
    public function test_avís_fallit_es_pot_reintentar_sense_repetir_lectura(): void
    {
        $head = $this->headTeacher();
        $draft = app(ItacaFeImportDraftService::class)->create($head->dni, [$this->record()->withLocalCycle('1')], $this->user->dni);
        $run = ItacaImportRun::create(['id' => (string) \Illuminate\Support\Str::uuid(),
            'teacher_id' => $head->dni, 'target_teacher_id' => $this->user->dni,
            'draft_id' => $draft->id, 'status' => 'ready']);
        $notices = Mockery::mock(\Intranet\Services\Notifications\NotificationService::class);
        $notices->shouldReceive('send')->once()->andThrow(new \RuntimeException('Fallada de notificació'));
        $this->app->instance(\Intranet\Services\Notifications\NotificationService::class, $notices);
        $this->web->handoff($head, $run);
        $this->assertSame('awaiting_tutor', $run->fresh()->status);
        $this->assertSame('notification_pending', $run->fresh()->stage);
        $this->assertNull($draft->fresh()->tutor_notified_at);
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertDatabaseCount('notifications', 0);
        $this->app->forgetInstance(\Intranet\Services\Notifications\NotificationService::class);
        $this->web->handoff($head, $run->fresh());
        $this->web->handoff($head, $run->fresh());
        $this->assertDatabaseCount('notifications', 1);
        $this->assertNotNull($draft->fresh()->tutor_notified_at);
        $this->assertNull($run->fresh()->error_reference);
        $this->assertSame('awaiting_tutor', $run->fresh()->stage);
        $this->assertSame('ready', $this->web->resume($this->user, $draft->id)->status);
    }

    /** Un altre tutor no accedix a l'enllaç, encara que conega l'UUID. */
    public function test_enllac_esborrany_delegat_rebutja_un_altre_tutor(): void
    {
        $head = $this->headTeacher();
        $draft = app(ItacaFeImportDraftService::class)->create($head->dni, [$this->record()], $this->user->dni);
        DB::table('profesores')->insert(['dni' => '11223344A', 'apellido1' => 'ALTRE', 'rol' => 51]);
        $other = Profesor::findOrFail('11223344A');
        $this->actingAs($other, 'profesor');
        Livewire::withQueryParams(['draft' => $draft->id])->test(ItacaImportAssistant::class)->assertForbidden();
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** La marca d'avís és nullable i el rollback conserva el contingut dels esborranys. */
    public function test_migracio_avis_preserva_lectures_anteriors(): void
    {
        $draft = app(ItacaFeImportDraftService::class)->create($this->user->dni, [$this->record()]);
        $migration = require database_path('migrations/2026_12_16_140000_add_tutor_notified_at_to_itaca_import_drafts.php');
        $migration->down();
        $payload = $draft->fresh()->payload;
        $migration->up();
        $this->assertNull($draft->fresh()->tutor_notified_at);
        $this->assertSame($payload, $draft->fresh()->payload);
    }

    /** La confirmació i la fitxa del destinatari es comproven abans d'encuar. */
    public function test_cap_rebutja_destinataris_invalids_i_exigix_confirmacio(): void
    {
        Queue::fake();
        $head = $this->headTeacher();
        $this->actingAs($head, 'profesor');
        $post = ['accion' => 'importa', 'password' => 'SECRET_CAP', 'target_teacher_id' => $this->user->dni];
        $this->post(route('itaca.import.open'), $post)->assertSessionHasErrors('confirm_target');
        foreach (['INEXISTENT', $this->user->dni] as $dni) {
            DB::table('profesores')->where('dni', $this->user->dni)->update(['apellido1' => null]);
            $this->post(route('itaca.import.open'), array_replace($post, ['target_teacher_id' => $dni, 'confirm_target' => '1']))
                ->assertSessionHasErrors('itaca');
        }
        DB::table('profesores')->where('dni', $this->user->dni)->update(['apellido1' => 'PROVES']);
        $this->allowed[$this->user->dni] = [];
        $this->post(route('itaca.import.open'), $post + ['confirm_target' => '1'])->assertSessionHasErrors('itaca');
        $this->assertDatabaseCount('itaca_import_runs', 0);
        Queue::assertNothingPushed();
    }

    /** Un tutor no pot substituir el destinatari ni accedir als esborranys del cap. */
    public function test_tutor_no_pot_delegar_pero_pot_reprendre_el_seu_esborrany_delegat(): void
    {
        Queue::fake();
        $head = $this->headTeacher();
        $this->post(route('itaca.import.open'), ['accion' => 'importa', 'password' => 'SECRET',
            'target_teacher_id' => $head->dni, 'confirm_target' => '1'])->assertForbidden();
        $draft = app(ItacaFeImportDraftService::class)->create($head->dni, [$this->record()->withLocalCycle('1')], $this->user->dni);
        $run = $this->web->resume($this->user, $draft->id);
        $this->assertTrue($this->user->can('confirm', $draft));
        $this->assertTrue($this->user->can('view', $run));
        $head->rol = 51;
        $this->assertFalse($head->can('view', $draft));
        $this->assertFalse($head->can('view', $run));
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** La retirada de tutoria del destinatari invalida una confirmació pendent. */
    public function test_delegacio_revalida_cicles_i_rol_abans_de_confirmar(): void
    {
        $head = $this->headTeacher();
        $draft = app(ItacaFeImportDraftService::class)->create($head->dni, [$this->record()->withLocalCycle('1')], $this->user->dni);
        $run = $this->web->resume($this->user, $draft->id);
        $key = $run->review['entries'][0]['key'];
        $this->allowed[$this->user->dni] = [];
        try {
            $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
            $this->fail('Cal revalidar la tutoria del destinatari.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('alumno_fcts', 0);
        }
        $this->allowed[$this->user->dni] = ['1'];
        $this->user->rol = 1;
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $this->web->decide($this->user, $run->id, $run->review['token'], $key, 'importar');
    }

    /** La retirada del rol abans d'executar el job impedix usar les credencials del cap. */
    public function test_worker_revalida_cap_i_neteja_secret_si_perd_el_rol(): void
    {
        Queue::fake();
        $head = $this->headTeacher();
        $run = $this->web->start($head, 'SECRET_CAP', $this->user->dni);
        DB::table('profesores')->where('dni', $head->dni)->update(['rol' => 51]);
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldNotReceive('diagnose');
        (new ReadItacaFeImport($run->id))->handle($sessions, $this->web, app(ItacaFeImportDraftService::class));
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $this->assertNull(Cache::store('array')->get('itaca-fe-secret:'.$run->id));
        $lock = Cache::store('array')->lock(ItacaFeWebImportService::BROWSER_LOCK, 30);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    /** El desplegament preserva els esborranys previs i pot revertir les columnes auxiliars. */
    public function test_migracio_delegacio_preserva_esborranys_anteriors(): void
    {
        $draft = app(ItacaFeImportDraftService::class)->create($this->user->dni, [$this->record()->withLocalCycle('1')]);
        $payload = $draft->payload;
        $migration = require database_path('migrations/2026_12_11_120000_add_target_teacher_to_itaca_imports.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('itaca_import_drafts', 'target_teacher_id'));
        $migration->up();
        $draft->refresh();
        $this->assertNull($draft->target_teacher_id);
        $this->assertSame($payload, $draft->payload);
        $run = $this->web->resume($this->user, $draft->id);
        $this->assertSame($this->user->dni, $run->target_teacher_id);
        $this->assertSame('ready', $run->status);
    }

    /** El diagnòstic d'accés queda vinculat a la referència amb una llista estricta de camps. */
    public function test_diagnostic_acces_es_sanejat_i_mostra_el_motiu_detectat(): void
    {
        Queue::fake();
        \Illuminate\Support\Facades\Log::spy();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $component = Livewire::test(ItacaImportAssistant::class);
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturn([
            'status' => 'error', 'code' => 'authentication_form_still_visible',
            'diagnostic' => ['form_visible' => true, 'authenticated_menu_visible' => false,
                'error_visible' => false, 'challenge_visible' => false, 'duration_ms' => 45001,
                'html' => 'SECRET_ITACA_PROVA', 'password' => 'SECRET_ITACA_PROVA', 'url' => 'SECRET_ITACA_PROVA'],
        ]);
        (new ReadItacaFeImport($run->id))->handle($sessions, $this->web, app(ItacaFeImportDraftService::class));
        $run->refresh();
        $this->assertSame('authentication_form_still_visible', $run->stage);
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $component->call('refreshStatus')->assertSee('ITACA continua mostrant el formulari')->assertSee($run->error_reference)
            ->assertDontSee('SECRET_ITACA_PROVA');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()->with(
            'Error tècnic en l’assistent ITACA', Mockery::on(function ($context) use ($run): bool {
                $this->assertSame($run->error_reference, $context['reference']);
                $this->assertSame(['form_visible' => true, 'authenticated_menu_visible' => false,
                    'error_visible' => false, 'challenge_visible' => false, 'duration_ms' => 45001], $context['authentication']);
                $this->assertStringNotContainsString('SECRET_ITACA_PROVA', json_encode($context));
                return true;
            })
        );
    }

    /** La pantalla desconeguda té un missatge propi, sense suggerir una contrasenya incorrecta. */
    public function test_ui_mostra_pantalla_no_reconeguda(): void
    {
        Queue::fake();
        $run = $this->web->start($this->user, 'SECRET_ITACA_PROVA');
        $component = Livewire::test(ItacaImportAssistant::class);
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturn(['status' => 'error', 'code' => 'authentication_screen_unrecognized']);
        (new ReadItacaFeImport($run->id))->handle($sessions, $this->web, app(ItacaFeImportDraftService::class));
        $component->call('refreshStatus')->assertSee('pantalla que l’assistent no reconeix');
        $this->assertDatabaseCount('itaca_import_drafts', 0);
    }

    /** Retorna una FE amb dos períodes distingibles i dades fictícies. */
    private function record(array $changes = []): ItacaFctImportRecord
    {
        $placement = ['cif_empresa' => 'B12345678', 'centre_treball' => 'Centre de proves',
            'nif_instructor' => '12345678Z', 'data_inici' => '01/03/2026', 'data_fi' => '30/04/2026', 'hores' => '100'];

        $placement = array_replace($placement, $changes);

        return ItacaFctImportRecord::fromItaca([
            'nia' => '12345678', 'cicle' => 'Cicle de proves', 'tipus' => 'GEN',
            'data_inici' => '01/03/2026', 'data_fi' => '30/06/2026',
            'autoritzacio' => 'NO REQUERIDA', 'hores_previstes' => '200',
            'estades' => [$placement, array_replace($placement, ['data_inici' => '01/05/2026', 'data_fi' => '30/06/2026'])],
        ]);
    }
}
