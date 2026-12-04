<?php

declare(strict_types=1);

namespace Tests\Feature;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Intranet\Application\AlumnoFct\ItacaFctImportRecord;
use Intranet\Sao\ItacaFeReader;
use Intranet\Services\Automation\ItacaSessionService;
use Mockery;
use Tests\TestCase;

/** Verifica l'ordre completa amb lectura simulada i persistència en BD aïllada. */
class ItacaFeImportCommandTest extends TestCase
{
    /** Prepara només les columnes necessàries per resoldre relacions locals. */
    protected function setUp(): void
    {
        parent::setUp();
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
            'fcts' => ['id', 'idColaboracion', 'idInstructor', 'asociacion'],
        ] as $table => $columns) {
            Schema::create($table, function (Blueprint $schema) use ($columns): void {
                foreach ($columns as $column) {
                    if ($column === 'id') {
                        $schema->increments('id');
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
        Schema::create('profesores', fn (Blueprint $table) => $table->string('dni'));
        DB::table('profesores')->insert(['dni' => '12345678Z']);
        DB::table('alumnos')->insert(['nia' => '12345678', 'nombre' => 'Alumna', 'apellido1' => 'De', 'apellido2' => 'Proves']);
        DB::table('ciclos')->insert(['id' => '1', 'ciclo' => 'Cicle de proves']);
        DB::table('empresas')->insert(['id' => '2', 'cif' => 'B12345678']);
        DB::table('centros')->insert(['id' => '3', 'idEmpresa' => '2', 'nombre' => 'Centre de proves']);
        DB::table('instructores')->insert(['dni' => '12345678Z']);
        DB::table('colaboraciones')->insert(['id' => '4', 'idCentro' => '3', 'idCiclo' => '1']);
    }

    /** Tanca la BD temporal. */
    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }


    /** Simula únicament la frontera externa; el servei importador és real. */
    private function reading(array $records, array $warnings = []): void
    {
        $reader = Mockery::mock(ItacaFeReader::class);
        $reader->shouldReceive('read')->once()->with('012345678Z', 'PROVES')
            ->andReturn(compact('records', 'warnings'));
        $reader->shouldReceive('stage')->once()->andReturn('company_search');
        $this->app->bind(ItacaFeReader::class, fn () => $reader);
        $sessions = Mockery::mock(ItacaSessionService::class);
        $sessions->shouldReceive('diagnose')->once()->andReturnUsing(
            function ($dni, $password, $onStatus, $manual, $seconds, $onAuthenticated): array {
                $this->assertTrue($manual);
                $this->assertSame('', $password);
                $onAuthenticated(Mockery::mock(RemoteWebDriver::class));
                return ['status' => 'ok'];
            }
        );
        $this->app->instance(ItacaSessionService::class, $sessions);
    }

    /** Sense esquema no s'obri ITACA ni s'escriuen dades. */
    public function test_rebutja_esquema_absent(): void
    {
        Schema::table('centros', fn (Blueprint $table) => $table->dropUnique('centros_empresa_itaca_unique'));
        Schema::table('centros', fn (Blueprint $table) => $table->dropColumn('itacaCode'));
        $this->withoutReading();
        $this->artisan('itaca:import --manual')->expectsOutputToContain('Falta l’esquema')->assertFailed();
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Professors absents o amb la mateixa identitat normalitzada impedixen importar. */
    public function test_rebutja_professor_absent_i_ambigu(): void
    {
        $this->withoutReading();
        DB::table('profesores')->delete();
        $this->attemptUnknownTeacher();
        DB::table('profesores')->insert([['dni' => '12345678Z'], ['dni' => '012345678Z']]);
        $this->attemptUnknownTeacher();
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Executa l'entrada amb un professor que no té correspondència única. */
    private function attemptUnknownTeacher(): void
    {
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsOutputToContain('únic professor local')->assertFailed();
    }

    /** Assegura que les comprovacions prèvies no arriben al navegador. */
    private function withoutReading(): void
    {
        $session = Mockery::mock(ItacaSessionService::class);
        $session->shouldNotReceive('diagnose');
        $this->app->instance(ItacaSessionService::class, $session);
    }

    /** Una lectura parcial no pot importar ni tan sols les FE ja llegides. */
    public function test_lectura_incompleta_no_persistix(): void
    {
        $this->reading([$this->record()], ['Fitxa incompleta.']);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsOutputToContain('Lectura incompleta')->assertFailed();
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseCount('fcts', 0);
    }

    /** Rebutjar el resum deixa intactes estades i relacions. */
    public function test_cancel_lacio_no_persistix(): void
    {
        $this->reading([$this->record()]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsConfirmation('Vols importar les estades vàlides en la intranet?', 'no')
            ->expectsOutputToContain('Importació cancel·lada')->assertSuccessful();
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseCount('fcts', 0);
        $this->assertDatabaseCount('centros', 1);
    }

    /** Importa vàlides, avisa d'alumnat absent i conserva el DNI local sense farciment. */
    public function test_importa_valides_omet_alumnat_absent_i_no_duplica(): void
    {
        $record = $this->record();
        $missing = ItacaFctImportRecord::fromItaca([
            'nia' => '99999999', 'cicle' => 'Cicle de proves', 'tipus' => 'GEN',
            'data_inici' => '01/03/2026', 'data_fi' => '30/06/2026',
            'autoritzacio' => 'NO REQUERIDA', 'hores_previstes' => '100',
            'estades' => [['cif_empresa' => 'B12345678', 'centre_treball' => 'Centre de proves',
                'nif_instructor' => '12345678Z', 'data_inici' => '01/03/2026', 'data_fi' => '30/04/2026', 'hores' => '100']],
        ]);
        $this->reading([$missing, $record]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsOutput("No s'ha trobat l'alumnat amb NIA 99999999.")
            ->expectsConfirmation('Vols importar les estades vàlides en la intranet?', 'yes')
            ->expectsOutput('Estades creades: 2. Existents: 0. Pendents: 1.')->assertSuccessful();
        $this->assertDatabaseCount('alumnos', 1);
        $this->assertDatabaseCount('alumno_fcts', 2);
        $this->assertSame(['12345678Z'], DB::table('alumno_fcts')->distinct()->pluck('idProfesor')->all());

        $this->reading([$record]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsOutput('Estades importables: 0. Existents: 2. Pendents: 0.')->assertSuccessful();
        $this->assertDatabaseCount('alumno_fcts', 2);
        $this->assertDatabaseCount('fcts', 2);
    }

    /** Les repeticions en una lectura no inflen el recompte d'altes del resum. */
    public function test_claus_repetides_en_la_lectura_coincidixen_amb_el_resum_final(): void
    {
        $record = $this->record();
        DB::table('centros')->where('id', 3)->update(['itacaCode' => 'CT-1']);
        $conflicting = $this->record(['codi_centre' => 'CT-2']);
        $this->reading([$record, $conflicting]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsOutput('Estades importables: 2. Existents: 2. Pendents: 0.')
            ->expectsConfirmation('Vols importar les estades vàlides en la intranet?', 'yes')
            ->expectsOutput('Estades creades: 2. Existents: 2. Pendents: 0.')->assertSuccessful();
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** El detall i el canvi de nom es mostren abans de confirmar; cancel·lar no renomena. */
    public function test_mostra_alumna_desti_i_canvi_de_nom_abans_de_cancel_lar(): void
    {
        DB::table('empresas')->update(['nombre' => 'Empresa de proves']);
        DB::table('centros')->update(['nombre' => 'Seu antiga', 'direccion' => 'Carrer 1', 'localidad' => 'Alcoi']);
        $record = $this->record(['codi_centre' => 'CT-1', 'centre' => ['direccion' => 'Carrer 1', 'localidad' => 'Alcoi']]);
        $this->reading([$record]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsTable(['Alumnat', 'NIA', 'Empresa / CIF', 'Centre de destí', 'Inici', 'Fi', 'Hores', 'Resultat'], [
                ['Alumna De Proves', '12345678', 'Empresa de proves (B12345678)', '#3 Seu antiga', '2026-03-01', '2026-04-30', 100, 'importable'],
                ['Alumna De Proves', '12345678', 'Empresa de proves (B12345678)', '#3 Seu antiga', '2026-05-01', '2026-06-30', 100, 'importable'],
            ])
            ->expectsTable(['ID', 'Nom anterior', 'Nom d’ITACA', 'Criteri'], [[3, 'Seu antiga', 'Centre de proves', 'Adreça']])
            ->expectsConfirmation('Vols importar les estades vàlides en la intranet?', 'no')
            ->assertSuccessful();
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Seu antiga', 'itacaCode' => null]);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** L'alta de centre apareix una sola vegada, amb adreça, codi i empresa. */
    public function test_llista_centres_nous_sense_duplicats_abans_de_confirmar(): void
    {
        DB::table('empresas')->update(['nombre' => 'Empresa de proves']);
        DB::table('centros')->delete();
        $record = $this->record(['codi_centre' => 'CT-1', 'centre' => ['direccion' => 'Carrer 1', 'localidad' => 'Alcoi']]);
        $this->reading([$record]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsOutput('Centres nous: 1')
            ->expectsTable(['Empresa', 'CIF', 'Centre nou', 'Codi ITACA', 'Adreça', 'Localitat'], [
                ['Empresa de proves', 'B12345678', 'Centre de proves', 'CT-1', 'Carrer 1', 'Alcoi'],
            ])
            ->expectsConfirmation('Vols importar les estades vàlides en la intranet?', 'yes')
            ->expectsOutput('Estades creades: 2. Existents: 0. Pendents: 0.')->assertSuccessful();
        $this->assertDatabaseCount('centros', 1);
    }

    /** La selecció d'instructor es demana una vegada i la confirmació global aplica el nom. */
    public function test_selecciona_centre_per_instructor_i_confirma_el_canvi_de_nom(): void
    {
        DB::table('centros')->update(['nombre' => 'Seu antiga']);
        DB::table('centros_instructores')->insert(['idCentro' => 3, 'idInstructor' => '12345678Z']);
        $this->reading([$this->record(['codi_centre' => 'CT-1'])]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsChoice('Quin centre existent correspon al centre d’ITACA?', '#3 Seu antiga', ['Deixar pendent', '#3 Seu antiga'])
            ->expectsConfirmation('Vols importar les estades vàlides en la intranet?', 'yes')
            ->expectsOutput('Estades creades: 2. Existents: 0. Pendents: 0.')->assertSuccessful();
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Centre de proves', 'itacaCode' => 'CT-1']);
        $this->assertDatabaseCount('centros', 1);
    }

    /** Si es deixa pendent, no es crea un duplicat ni es demana confirmar una alta. */
    public function test_deixar_centre_pendent_no_crea_cap_fitxa(): void
    {
        DB::table('centros')->update(['nombre' => 'Seu antiga']);
        DB::table('centros_instructores')->insert(['idCentro' => 3, 'idInstructor' => '12345678Z']);
        $this->reading([$this->record(['codi_centre' => 'CT-1'])]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsChoice('Quin centre existent correspon al centre d’ITACA?', 'Deixar pendent', ['Deixar pendent', '#3 Seu antiga'])
            ->expectsOutput('Estades importables: 0. Existents: 0. Pendents: 2.')->assertSuccessful();
        $this->assertDatabaseHas('centros', ['nombre' => 'Seu antiga', 'itacaCode' => null]);
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseCount('alumno_fcts', 0);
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
