<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Intranet\Entities\Profesor;
use Intranet\Entities\Expediente;
use Intranet\Application\Expediente\ExpedienteService;
use Intranet\Http\Controllers\Direccion\Expediente\PrintController;
use Intranet\Livewire\ExpedienteDireccionPanel;
use Intranet\Services\Document\PdfService;
use Intranet\Services\School\ExpedienteWorkflowService;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Proves de transicions de Direcció, incloses pantalles desactualitzades. */
class ExpedienteDireccionPanelTest extends TestCase
{
    private string $sqlitePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sqlitePath = storage_path('expediente_direccion_panel_testing.sqlite');
        if (file_exists($this->sqlitePath)) {
            @unlink($this->sqlitePath);
        }

        touch($this->sqlitePath);
        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => $this->sqlitePath]);

        DB::setDefaultConnection('sqlite');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
        $this->seedBaseData();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Schema::connection('sqlite')->dropIfExists('activities');
        Schema::connection('sqlite')->dropIfExists('tipo_expedientes');
        Schema::connection('sqlite')->dropIfExists('modulos');
        Schema::connection('sqlite')->dropIfExists('alumnos');
        Schema::connection('sqlite')->dropIfExists('expedientes');
        Schema::connection('sqlite')->dropIfExists('profesores');

        if (file_exists($this->sqlitePath)) {
            @unlink($this->sqlitePath);
        }

        parent::tearDown();
    }

    public function test_renderitza_llistat_i_textos_clau(): void
    {
        $component = Livewire::actingAs($this->direccionUser(), 'profesor')
            ->test(ExpedienteDireccionPanel::class);

        $component
            ->assertDontSee('Pilot funcional')
            ->assertSee('Imprimir expedients autoritzats (1)')
            ->assertSee('Autoritzar expedients pendents (1)')
            ->assertSee('Maria Garcia Lopez')
            ->assertSee('Conducta');

        $expedientes = $component->get('expedientes');

        $this->assertCount(4, $expedientes);
        $this->assertTrue(collect($expedientes)->contains(fn (array $expediente): bool => (bool) $expediente['hasDocument']));
    }

    public function test_filtra_per_text_i_estat(): void
    {
        $component = Livewire::actingAs($this->direccionUser(), 'profesor')
            ->test(ExpedienteDireccionPanel::class);

        $component->set('filterText', 'Informe');

        $expedientes = $component->get('expedientes');
        $this->assertCount(1, $expedientes);
        $this->assertSame('Informe', $expedientes[0]['tipo']);

        $component->set('filterText', '');
        $component->set('filterEstat', '2');

        $expedientes = $component->get('expedientes');
        $this->assertCount(1, $expedientes);
        $this->assertSame(2, $expedientes[0]['estado']);
    }

    public function test_acceptar_i_desautoritzar_actualitzen_estat(): void
    {
        $component = Livewire::actingAs($this->direccionUser(), 'profesor')
            ->test(ExpedienteDireccionPanel::class);

        $component->call('acceptar', 1)
            ->assertSet('error', '')
            ->assertSet('message', 'Expedient autoritzat correctament.');

        $this->assertSame(2, (int) DB::connection('sqlite')->table('expedientes')->where('id', 1)->value('estado'));

        $component->call('desautoritzar', 2)
            ->assertSet('error', '')
            ->assertSet('message', 'Expedient retornat a pendent.');

        $this->assertSame(1, (int) DB::connection('sqlite')->table('expedientes')->where('id', 2)->value('estado'));
    }

    public function test_mostrar_carrega_l_expedient_seleccionat(): void
    {
        $component = Livewire::actingAs($this->direccionUser(), 'profesor')
            ->test(ExpedienteDireccionPanel::class);

        $component->call('mostrar', 3)
            ->assertSet('selectedExpediente.id', 3)
            ->assertSet('selectedExpediente.nomAlum', 'Joan Soler Perez')
            ->assertSet('selectedExpediente.tipo', 'Conducta');
    }

    /**
     * El servidor valida l'estat encara que s'invoque un botó ocult o antic.
     */
    #[DataProvider('transicionsDireccio')]
    public function test_accions_direccio_rebutgen_estats_incorrectes(string $action, int $from, int $to, int $estado): void
    {
        $component = Livewire::actingAs($this->direccionUser(), 'profesor')
            ->test(ExpedienteDireccionPanel::class);

        DB::table('expedientes')->where('id', 1)->update([
            'estado' => $estado,
            'idDocumento' => 88,
            'fechasolucion' => '2026-03-01',
        ]);
        $before = DB::table('expedientes')->where('id', 1)->first();

        if ($action === 'confirmarRebutjar') {
            $component->call('obrirRebutjar', 1)->call($action);
        } else {
            $component->call($action, 1);
        }

        $after = DB::table('expedientes')->where('id', 1)->first();
        if ($estado === $from) {
            $component->assertSet('error', '');
            $this->assertSame($to, (int) $after->estado);
            $this->assertSame($before->idDocumento, $after->idDocumento);
            $this->assertSame($before->fechasolucion, $after->fechasolucion);
        } else {
            $this->assertNotSame('', $component->get('error'));
            $component->assertSet('message', '');
            $this->assertEquals($before, $after);
            Notification::assertNothingSent();
        }
    }

    /** Matriu de transicions autoritzades i rebutjades per a cada estat. */
    public static function transicionsDireccio(): array
    {
        $cases = [];
        foreach (['acceptar' => [1, 2], 'desautoritzar' => [2, 1], 'confirmarRebutjar' => [1, 0]] as $action => [$from, $to]) {
            foreach (range(0, 5) as $estado) {
                $cases["$action des de $estado"] = [$action, $from, $to, $estado];
            }
        }

        return $cases;
    }

    /** Repetir un clic no incrementa l'estat ni desfà dos vegades l'autorització. */
    public function test_peticions_repetides_no_modifiquen_un_estat_ja_actualitzat(): void
    {
        $component = Livewire::actingAs($this->direccionUser(), 'profesor')
            ->test(ExpedienteDireccionPanel::class);

        $component->call('acceptar', 1)->call('acceptar', 1);
        $this->assertNotSame('', $component->get('error'));
        $this->assertSame(2, (int) DB::table('expedientes')->where('id', 1)->value('estado'));

        $component->call('desautoritzar', 1)->call('desautoritzar', 1);
        $this->assertNotSame('', $component->get('error'));
        $this->assertSame(1, (int) DB::table('expedientes')->where('id', 1)->value('estado'));
    }

    /** Una selecció antiga del lot no pot tornar a autoritzar un expedient resolt. */
    public function test_autoritzacio_en_lot_revalida_cada_expedient(): void
    {
        $stale = Expediente::where('id', 1)->get();
        DB::table('expedientes')->where('id', 1)->update(['estado' => 3]);
        $service = Mockery::mock(ExpedienteService::class);
        $service->shouldReceive('pendingAuthorization')->once()->andReturn($stale);

        (new ExpedienteWorkflowService($service))->authorizePending();

        $this->assertSame(3, (int) DB::table('expedientes')->where('id', 1)->value('estado'));
    }

    /** La impressió descarta un lot obsolet sense generar documents ni reobrir-lo. */
    public function test_impressio_descarta_expedients_que_ja_no_estan_autoritzats(): void
    {
        $stale = Expediente::where('id', 2)->get();
        DB::table('expedientes')->where('id', 2)->update(['estado' => 3]);
        $before = DB::table('expedientes')->where('id', 2)->first();
        $service = Mockery::mock(ExpedienteService::class);
        $service->shouldReceive('readyToPrint')->once()->andReturn($stale);
        $service->shouldNotReceive('allTypes');

        $response = (new PrintController())($service);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertEquals($before, DB::table('expedientes')->where('id', 2)->first());
    }

    /** El lot es torna a llegir dins d'una transacció abans de generar el PDF. */
    public function test_impressio_nomes_genera_pdf_amb_els_que_continuen_en_estat_dos(): void
    {
        $service = Mockery::mock(ExpedienteService::class);
        $service->shouldReceive('readyToPrint')->once()->andReturn(Expediente::all());
        $service->shouldReceive('allTypes')->once()->andReturn(\Intranet\Entities\TipoExpediente::all());
        $pdf = Mockery::mock(PdfService::class);
        $pdf->shouldReceive('hazPdf')->once()->withArgs(function ($view, $todos): bool {
            $this->assertGreaterThan(0, DB::transactionLevel());
            $this->assertSame([2], $todos->modelKeys());
            $this->assertSame(2, (int) $todos->first()->estado);

            return true;
        })->andThrow(new \RuntimeException('PDF de prova interromput'));
        $this->app->instance(PdfService::class, $pdf);
        $before = DB::table('expedientes')->orderBy('id')->get();

        try {
            (new PrintController())($service);
            $this->fail('S’esperava l’error simulat del PDF.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('PDF de prova interromput', $exception->getMessage());
        }

        $this->assertEquals($before, DB::table('expedientes')->orderBy('id')->get());
        $this->assertSame(0, DB::transactionLevel());
    }

    private function direccionUser(): Profesor
    {
        return Profesor::on('sqlite')->findOrFail('DIR001');
    }

    private function createSchema(): void
    {
        Schema::connection('sqlite')->create('profesores', function (Blueprint $table): void {
            $table->string('dni', 10)->primary();
            $table->string('nombre')->nullable();
            $table->string('apellido1')->nullable();
            $table->string('apellido2')->nullable();
            $table->string('email')->nullable();
            $table->unsignedInteger('rol')->default(config('roles.rol.profesor'));
            $table->boolean('activo')->default(true);
            $table->date('fecha_baja')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlite')->create('alumnos', function (Blueprint $table): void {
            $table->string('nia', 10)->primary();
            $table->string('nombre')->nullable();
            $table->string('apellido1')->nullable();
            $table->string('apellido2')->nullable();
            $table->string('email')->nullable();
        });

        Schema::connection('sqlite')->create('modulos', function (Blueprint $table): void {
            $table->string('codigo', 10)->primary();
            $table->string('cliteral')->nullable();
            $table->string('vliteral')->nullable();
        });

        Schema::connection('sqlite')->create('tipo_expedientes', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('titulo')->nullable();
            $table->string('vista')->nullable();
            $table->boolean('informe')->default(false);
            $table->boolean('orientacion')->default(false);
            $table->unsignedInteger('rol')->nullable();
        });

        Schema::connection('sqlite')->create('expedientes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('tipo')->nullable();
            $table->string('idModulo')->nullable();
            $table->string('idAlumno')->nullable();
            $table->string('idProfesor')->nullable();
            $table->text('explicacion')->nullable();
            $table->date('fecha')->nullable();
            $table->date('fechatramite')->nullable();
            $table->date('fechasolucion')->nullable();
            $table->unsignedBigInteger('idDocumento')->nullable();
            $table->tinyInteger('estado')->default(0);
        });

        Schema::connection('sqlite')->create('activities', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('action')->nullable();
            $table->text('comentari')->nullable();
            $table->string('document')->nullable();
            $table->string('model_class')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->string('author_id')->nullable();
            $table->timestamps();
        });
    }

    private function seedBaseData(): void
    {
        DB::connection('sqlite')->table('profesores')->insert([
            [
                'dni' => 'DIR001',
                'nombre' => 'Direccio',
                'apellido1' => 'Centre',
                'apellido2' => 'Test',
                'email' => 'dir@test.local',
                'rol' => config('roles.rol.direccion'),
                'activo' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'dni' => 'PR100',
                'nombre' => 'Maria',
                'apellido1' => 'Garcia',
                'apellido2' => 'Lopez',
                'email' => 'pr100@test.local',
                'rol' => config('roles.rol.profesor'),
                'activo' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'dni' => 'PR200',
                'nombre' => 'Joan',
                'apellido1' => 'Soler',
                'apellido2' => 'Perez',
                'email' => 'pr200@test.local',
                'rol' => config('roles.rol.profesor'),
                'activo' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::connection('sqlite')->table('alumnos')->insert([
            ['nia' => 'AL001', 'nombre' => 'Maria', 'apellido1' => 'Garcia', 'apellido2' => 'Lopez', 'email' => 'al001@test.local'],
            ['nia' => 'AL002', 'nombre' => 'Joan', 'apellido1' => 'Soler', 'apellido2' => 'Perez', 'email' => 'al002@test.local'],
        ]);

        DB::connection('sqlite')->table('modulos')->insert([
            ['codigo' => 'M01', 'cliteral' => 'Tutoria', 'vliteral' => 'Tutoria'],
            ['codigo' => 'M02', 'cliteral' => 'Convivencia', 'vliteral' => 'Convivencia'],
        ]);

        DB::connection('sqlite')->table('tipo_expedientes')->insert([
            ['id' => 1, 'titulo' => 'Conducta', 'vista' => 'conducta', 'informe' => 0, 'orientacion' => 0, 'rol' => config('roles.rol.direccion')],
            ['id' => 2, 'titulo' => 'Informe', 'vista' => 'informe', 'informe' => 1, 'orientacion' => 0, 'rol' => config('roles.rol.direccion')],
        ]);

        DB::connection('sqlite')->table('expedientes')->insert([
            [
                'id' => 1,
                'tipo' => 1,
                'idModulo' => 'M01',
                'idAlumno' => 'AL001',
                'idProfesor' => 'PR100',
                'explicacion' => 'Expedient pendent',
                'fecha' => '2026-03-10',
                'fechatramite' => null,
                'idDocumento' => null,
                'estado' => 1,
            ],
            [
                'id' => 2,
                'tipo' => 2,
                'idModulo' => 'M02',
                'idAlumno' => 'AL001',
                'idProfesor' => 'PR100',
                'explicacion' => 'Expedient autoritzat',
                'fecha' => '2026-03-11',
                'fechatramite' => '2026-03-12',
                'idDocumento' => 88,
                'estado' => 2,
            ],
            [
                'id' => 3,
                'tipo' => 1,
                'idModulo' => 'M02',
                'idAlumno' => 'AL002',
                'idProfesor' => 'PR200',
                'explicacion' => 'Expedient resolt',
                'fecha' => '2026-03-09',
                'fechatramite' => '2026-03-13',
                'idDocumento' => null,
                'estado' => 3,
            ],
            [
                'id' => 4,
                'tipo' => 1,
                'idModulo' => 'M01',
                'idAlumno' => 'AL002',
                'idProfesor' => 'PR200',
                'explicacion' => 'Expedient imprés',
                'fecha' => '2026-03-08',
                'fechatramite' => '2026-03-14',
                'idDocumento' => 99,
                'estado' => 4,
            ],
        ]);
    }
}
