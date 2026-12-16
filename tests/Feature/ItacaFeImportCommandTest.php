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
    }

    /** Tanca la BD temporal. */
    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }


    /** Simula únicament la frontera externa; el servei importador és real. */
    private function reading(array $records, array $warnings = [], bool $externalReader = false): void
    {
        if (!$externalReader) {
            $reader = Mockery::mock(ItacaFeReader::class);
            $reader->shouldReceive('read')->once()->with('012345678Z', 'PROVES', Mockery::type('callable'))
                ->andReturn(compact('records', 'warnings'));
            $reader->shouldReceive('stage')->once()->andReturn('company_search');
            $this->app->bind(ItacaFeReader::class, fn () => $reader);
        }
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
            ->expectsQuestion('Què vols fer amb esta estada?', 'Aturar el lot')
            ->expectsOutputToContain('Importació aturada')->assertSuccessful();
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
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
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
        $this->assertDatabaseCount('fcts', 1);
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
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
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
            ->expectsQuestion('Què vols fer amb esta estada?', 'Aturar el lot')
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
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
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
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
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

    /** L'equivalència conserva la normativa i es reutilitza sense escriptures en preview. */
    public function test_equivalencia_compartida_i_previsualitzacio_sense_escriptures(): void
    {
        $resolver = new \Intranet\Application\AlumnoFct\ItacaFeCycleResolver();
        $name = 'SISTEMAS MICROINFORMÁTICOS Y REDES (LFP)';
        $this->assertNull($resolver->resolve($name)['cycle']);
        $resolver->remember($name, '1');
        $this->assertSame('1', (string) $resolver->resolve(' sistemas  microinformáticos y redes (lfp) ')['cycle']->id);
        $this->assertNull($resolver->resolve('SISTEMAS MICROINFORMÁTICOS Y REDES')['cycle']);
        $record = $this->record();
        DB::table('ciclos')->update(['ciclo' => 'Un altre nom']);
        $resolver->remember($record->cicle, '1');
        $before = DB::table('itaca_cycle_mappings')->get()->toJson();
        $this->assertSame(2, (new \Intranet\Application\AlumnoFct\ItacaFeImportService())->preview($record)->importables);
        $this->assertSame($before, DB::table('itaca_cycle_mappings')->get()->toJson());
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Una equivalència existent evita preguntar i fixa el cicle local en importar. */
    public function test_reutilitza_equivalencia_sense_preguntar(): void
    {
        DB::table('ciclos')->update(['ciclo' => 'Local']);
        (new \Intranet\Application\AlumnoFct\ItacaFeCycleResolver())->remember('Cicle de proves', '1');
        $this->readingWithCycleChoice([$this->record()]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsOutput('Estades creades: 2. Existents: 0. Pendents: 0.')
            ->assertSuccessful();
        $this->assertDatabaseCount('itaca_cycle_mappings', 1);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** L'esquema d'equivalències es comprova abans d'autenticar-se en ITACA. */
    public function test_falta_taula_equivalencies_impedix_obrir_sessio(): void
    {
        Schema::drop('itaca_cycle_mappings');
        $this->withoutReading();
        $this->artisan('itaca:import --manual')->expectsOutputToContain('itaca_cycle_mappings.cycle_id')->assertFailed();
    }

    /** Els destins desapareguts o contradictoris requerixen intervenció. */
    public function test_equivalencia_invalida_o_contradictoria_no_tria_cicle(): void
    {
        $resolver = new \Intranet\Application\AlumnoFct\ItacaFeCycleResolver();
        $resolver->remember('Origen', '1');
        DB::table('ciclos')->insert(['id' => 2, 'ciclo' => 'Origen']);
        $this->assertNull($resolver->resolve('Origen')['cycle']);
        DB::table('ciclos')->where('id', 1)->delete();
        $this->assertNull($resolver->resolve('Origen')['cycle']);
        $this->expectException(\RuntimeException::class);
        $resolver->remember('Origen', '1');
    }

    /** El destí fixat sobreviu al pla sense canviar les claus i es revalida en guardar. */
    public function test_cicle_seleccionat_conserva_claus_i_es_revalida(): void
    {
        $record = $this->record();
        $selected = $record->withLocalCycle('1');
        $this->assertSame($record->identityKey($record->estades[0]), $selected->identityKey($selected->estades[0]));
        DB::table('ciclos')->update(['ciclo' => 'Nom local diferent']);
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new \Intranet\Application\AlumnoFct\ItacaFeImportService());
        $plan->prepare([$selected], fn () => null);
        $this->assertSame(2, $plan->totals()['importable']);
        DB::table('ciclos')->delete();
        $result = $plan->import('12345678Z', fn () => 'importar');
        $this->assertSame(2, $result->pendents);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** L'elecció es pot guardar encara que després es cancel·le la importació. */
    public function test_selecciona_i_guarda_equivalencia_abans_de_cancel_lar(): void
    {
        DB::table('ciclos')->update(['ciclo' => 'Local']);
        $this->readingWithCycleChoice([$this->record()]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsChoice('Quin cicle local correspon al cicle d’ITACA?', '#1 | Local |  /  | ', ['Ometre este cicle', 'Cancel·lar la lectura', '#1 | Local |  /  | '])
            ->expectsConfirmation('Vols guardar esta equivalència per a futures importacions?', 'yes')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Aturar el lot')
            ->assertSuccessful();
        $this->assertDatabaseHas('itaca_cycle_mappings', ['source_name' => 'Cicle de proves', 'cycle_id' => 1]);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** La selecció temporal permet importar sense escriure equivalències. */
    public function test_seleccio_temporal_importa_i_no_duplica(): void
    {
        DB::table('ciclos')->update(['ciclo' => 'Local']);
        for ($run = 0; $run < 2; $run++) {
            $this->readingWithCycleChoice([$this->record()]);
            $command = $this->artisan('itaca:import --manual')
                ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
                ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
                ->expectsQuestion('Quin cicle local correspon al cicle d’ITACA?', '#1 | Local |  /  | ')
                ->expectsConfirmation('Vols guardar esta equivalència per a futures importacions?', 'no');
            if ($run === 0) {
                $command->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar');
            }
            $command->assertSuccessful();
            unset($command);
        }
        $this->assertDatabaseCount('itaca_cycle_mappings', 0);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Ometre i cancel·lar no importen dades ni creen equivalències. */
    public function test_omet_o_cancel_la_cicle_desconegut(): void
    {
        DB::table('ciclos')->update(['ciclo' => 'Local']);
        foreach (['Ometre este cicle', 'Cancel·lar la lectura'] as $choice) {
            $this->readingWithCycleChoice([$this->record()]);
            $command = $this->artisan('itaca:import --manual')
                ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
                ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
                ->expectsQuestion('Quin cicle local correspon al cicle d’ITACA?', $choice);
            $command->expectsOutputToContain($choice === 'Ometre este cicle' ? 'Formacions omeses per cicle: 1.' : 'Importació cancel·lada')
                ->assertSuccessful();
            unset($command);
        }
        $this->assertDatabaseCount('itaca_cycle_mappings', 0);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Simula el punt d'interacció anticipada del lector i conserva el destí triat. */
    private function readingWithCycleChoice(array $records): void
    {
        $this->reading([], [], true);
        $reader = Mockery::mock(ItacaFeReader::class);
        $reader->shouldReceive('read')->once()->andReturnUsing(function ($dni, $surname, $choose) use ($records): array {
            $accepted = [];
            $omitted = 0;
            foreach ($records as $record) {
                $id = $choose($record->cicle);
                if ($id === null) {
                    $omitted++;
                } else {
                    $accepted[] = $record->withLocalCycle($id);
                }
            }
            return ['records' => $accepted, 'warnings' => [], 'omitted' => $omitted];
        });
        $reader->shouldReceive('stage')->once()->andReturn('cycle_resolution');
        $this->app->bind(ItacaFeReader::class, fn () => $reader);
    }

    /** Ometre no impedix importar l'estada següent i el resum les distingix. */
    public function test_confirmacio_individual_omet_i_importa_la_seguent(): void
    {
        $this->reading([$this->record()]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsChoice('Què vols fer amb esta estada?', 'Ometre', ['Ometre', 'Importar', 'Aturar el lot'])
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsOutput('Estades creades: 1. Existents: 0. Pendents: 0.')
            ->expectsOutput('Omeses manualment: 1. No processades: 0. Resultat desconegut: 0.')
            ->assertSuccessful();
        $this->assertDatabaseHas('alumno_fcts', ['desde' => '2026-05-01']);
        $this->assertDatabaseCount('alumno_fcts', 1);
    }

    /** Aturar conserva l'estada anterior i no executa les restants. */
    public function test_aturada_conserva_nomes_les_estades_confirmades(): void
    {
        $this->reading([$this->record()]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Aturar el lot')
            ->expectsOutput('Estades creades: 1. Existents: 0. Pendents: 0.')
            ->expectsOutput('Omeses manualment: 0. No processades: 1. Resultat desconegut: 0.')
            ->assertSuccessful();
        $this->assertDatabaseHas('alumno_fcts', ['desde' => '2026-03-01']);
        $this->assertDatabaseCount('alumno_fcts', 1);
    }

    /** Una repetició omesa no compta com existent ni es torna a preguntar. */
    public function test_repeticions_omeses_no_s_importen_ni_compten_com_existents(): void
    {
        $record = $this->record();
        $this->reading([$record, $record]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Ometre')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Ometre')
            ->expectsOutput('Estades creades: 0. Existents: 0. Pendents: 0.')
            ->expectsOutput('Omeses manualment: 4. No processades: 0. Resultat desconegut: 0.')
            ->assertSuccessful();
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** La selecció posa les dades ITACA al costat dels candidats, inclosos els codis. */
    public function test_compara_origen_itaca_amb_candidates_locals(): void
    {
        DB::table('empresas')->update(['nombre' => 'Empresa de proves']);
        DB::table('centros')->update(['nombre' => 'Seu local', 'direccion' => 'Adreça local', 'localidad' => 'Alcoi']);
        DB::table('centros_instructores')->insert(['idCentro' => 3, 'idInstructor' => '12345678Z']);
        $this->reading([$this->record(['codi_centre' => 'CT-1', 'centre' => ['direccion' => 'Adreça ITACA', 'localidad' => 'Cocentaina']])]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsTable(['Origen', 'Nom', 'Codi ITACA', 'Empresa / CIF', 'Adreça', 'Localitat'], [
                ['ITACA', 'Centre de proves', 'CT-1', 'No informat (B12345678)', 'Adreça ITACA', 'Cocentaina'],
            ])
            ->expectsTable(['ID', 'Centre existent', 'Codi ITACA', 'Adreça', 'Localitat', 'Criteri'], [
                ['3', 'Seu local', 'No informat', 'Adreça local', 'Alcoi', 'Instructor vinculat al centre'],
            ])
            ->expectsQuestion('Quin centre existent correspon al centre d’ITACA?', 'Deixar pendent')
            ->assertSuccessful();
    }

    /** L'error SQL informa del progrés real i no exposa la consulta ni les dades. */
    public function test_error_tecnic_registra_diagnostic_sanejat_i_conserva_commit_anterior(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        DB::statement("CREATE TRIGGER reject_second BEFORE INSERT ON alumno_fcts WHEN NEW.desde = '2026-05-01' BEGIN SELECT RAISE(ABORT, 'DADA_PRIVADA_SQL'); END");
        $this->reading([$this->record()]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsOutputToContain('Pas: guardar_estada')
            ->expectsOutput('Estades creades: 1. Existents: 0. Pendents: 1.')
            ->doesntExpectOutputToContain('DADA_PRIVADA_SQL')
            ->assertFailed();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once()->with(
            'Error tècnic en la importació ITACA', Mockery::on(function (array $context): bool {
                $encoded = json_encode($context);
                $this->assertArrayNotHasKey('exception', $context);
                $this->assertArrayNotHasKey('message', $context);
                $this->assertStringNotContainsString('DADA_PRIVADA_SQL', $encoded);
                $this->assertStringNotContainsString('B12345678', $encoded);
                foreach ($context['trace'] as $frame) {
                    $this->assertArrayNotHasKey('args', $frame);
                    $this->assertArrayNotHasKey('object', $frame);
                }
                return $context['stage'] === 'guardar_estada' && strlen($context['reference']) === 36;
            })
        );
        $this->assertDatabaseCount('alumno_fcts', 1);
        $this->assertDatabaseCount('fcts', 1);
    }

    /** Una excepció posterior al commit no provoca un resum fals ni duplica en repetir. */
    public function test_reconcilia_error_posterior_al_commit(): void
    {
        $dispatcher = \Illuminate\Support\Facades\Event::getFacadeRoot()->dispatcher;
        \Illuminate\Support\Facades\Event::swap($dispatcher);
        \Illuminate\Database\Eloquent\Model::setEventDispatcher($dispatcher);
        $dispatcher->listen(\Intranet\Events\FctCreated::class, function (): void {
            DB::afterCommit(function (): void {
                throw new \LogicException('Error després del commit');
            });
        });
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new \Intranet\Application\AlumnoFct\ItacaFeImportService());
        $plan->prepare([$this->record()], fn () => null);
        $result = $plan->import('12345678Z', fn () => 'importar');
        $this->assertInstanceOf(\LogicException::class, $result->error);
        $this->assertSame(1, $result->creades);
        $this->assertSame(0, $result->pendents);
        $this->assertSame(1, $result->noProcessades);
        $this->assertDatabaseCount('alumno_fcts', 1);
        \Illuminate\Support\Facades\Event::fake([\Intranet\Events\FctCreated::class]);
        $plan->prepare([$this->record()], fn () => null);
        $repeated = $plan->import('12345678Z', fn () => 'importar');
        $this->assertSame(1, $repeated->existents);
        $this->assertSame(1, $repeated->creades);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Els listeners reals funcionen en consola sense sessió autenticada. */
    public function test_importacio_amb_listeners_reals_en_consola(): void
    {
        $dispatcher = \Illuminate\Support\Facades\Event::getFacadeRoot()->dispatcher;
        \Illuminate\Support\Facades\Event::swap($dispatcher);
        \Illuminate\Database\Eloquent\Model::setEventDispatcher($dispatcher);
        $this->strictPlacementSchema();
        $this->assertNotEmpty($dispatcher->getListeners(\Intranet\Events\FctCreated::class));
        $this->assertNull(authUser());
        $this->reading([$this->record()]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsOutput('Estades creades: 2. Existents: 0. Pendents: 0.')
            ->assertSuccessful();
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Un instructor nou conserva el NIF com a clau i les FCT hi apunten. */
    public function test_instructor_nou_conserva_nif_amb_clau_forana_real(): void
    {
        $dispatcher = \Illuminate\Support\Facades\Event::getFacadeRoot()->dispatcher;
        \Illuminate\Support\Facades\Event::swap($dispatcher);
        \Illuminate\Database\Eloquent\Model::setEventDispatcher($dispatcher);
        DB::table('instructores')->delete();
        $this->strictPlacementSchema();
        $this->reading([$this->record(['instructor' => [
            'name' => 'Persona', 'surnames' => 'De Proves', 'email' => 'persona@example.test',
        ]])]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsOutput('Estades creades: 2. Existents: 0. Pendents: 0.')
            ->assertSuccessful();
        $this->assertDatabaseHas('instructores', ['dni' => '12345678Z']);
        $this->assertSame(['12345678Z'], DB::table('fcts')->distinct()->pluck('idInstructor')->all());
    }

    /** Reproduïx les claus foranes i els valors obligatoris del destí real. */
    private function strictPlacementSchema(): void
    {
        DB::statement('PRAGMA foreign_keys = ON');
        Schema::table('alumnos', fn (Blueprint $table) => $table->unique('nia'));
        Schema::table('profesores', fn (Blueprint $table) => $table->unique('dni'));
        Schema::table('instructores', fn (Blueprint $table) => $table->unique('dni'));
        Schema::drop('alumno_fcts');
        Schema::drop('fcts');
        Schema::create('fcts', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('idColaboracion')->nullable();
            $table->string('idInstructor', 12)->nullable();
            $table->tinyInteger('asociacion');
            $table->boolean('correoInstructor')->default(false);
            $table->boolean('erasmus')->default(false);
            $table->string('cotutor', 10)->nullable();
            $table->foreign('idColaboracion')->references('id')->on('colaboraciones');
            $table->foreign('idInstructor')->references('dni')->on('instructores');
        });
        Schema::create('alumno_fcts', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('idFct');
            $table->string('idAlumno', 8);
            $table->string('idProfesor', 10)->nullable();
            $table->date('desde')->nullable();
            $table->date('hasta')->nullable();
            $table->smallInteger('horas')->nullable();
            $table->boolean('autorizacion')->default(false);
            $table->string('idSao')->nullable();
            $table->string('itacaImportKey')->nullable()->unique();
            $table->foreign('idFct')->references('id')->on('fcts');
            $table->foreign('idAlumno')->references('nia')->on('alumnos');
            $table->foreign('idProfesor')->references('dni')->on('profesores');
        });
    }

    /** El detall individual reflectix les altes pròpies ja guardades en el mateix lot. */
    public function test_revalida_altes_abans_de_cada_confirmacio(): void
    {
        DB::table('centros')->delete();
        $record = $this->record(['codi_centre' => 'CT-1', 'centre' => ['direccion' => 'Carrer 1', 'localidad' => 'Alcoi']]);
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new \Intranet\Application\AlumnoFct\ItacaFeImportService());
        $plan->prepare([$record], fn () => null);
        $details = [];
        $result = $plan->import('12345678Z', function (array $detail) use (&$details): string {
            $details[] = $detail;
            return 'importar';
        });
        $this->assertNull($result->error);
        $this->assertSame(2, $result->creades);
        $this->assertContains('centre', $details[0]['altes_previstes']);
        $this->assertNotContains('centre', $details[1]['altes_previstes']);
        $this->assertNotNull($details[1]['id_centre']);
    }

    /** La lectura queda guardada abans de confirmar i les omissions no es perden. */
    public function test_guarda_automaticament_esborrany_i_els_estats(): void
    {
        $record = $this->record()->withLocalCycle('1');
        $this->reading([$record]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Ometre')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Aturar el lot')
            ->assertSuccessful();
        $draft = \Intranet\Entities\ItacaImportDraft::sole();
        $this->assertSame('12345678Z', $draft->teacher_id);
        $this->assertSame(1, $draft->payload['version']);
        $this->assertSame(['omesa', 'no_processada'], array_values($draft->states));
        $restored = (new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService())->records($draft)[0];
        $this->assertSame($record->toDraft(), $restored->toDraft());
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseCount('empresas', 1);
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseCount('fcts', 0);
        $this->assertArrayNotHasKey('payload', $draft->toArray());
    }

    /** Sense esquema d'esborranys no comença una lectura que després es perdria. */
    public function test_rebutja_esquema_esborrany_absent_abans_de_llegir(): void
    {
        Schema::drop('itaca_import_drafts');
        $this->withoutReading();
        $this->artisan('itaca:import --manual')->expectsOutputToContain('itaca_import_drafts.payload')->assertFailed();
    }

    /** Reprendre no obri ITACA i reconcilia els commits encara que els estats siguen antics. */
    public function test_repren_sense_navegador_i_no_duplica_amb_estats_desactualitzats(): void
    {
        $service = new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService();
        $record = $this->record()->withLocalCycle('1');
        $draft = $service->create('12345678Z', [$record]);
        $this->withoutReading();
        $this->artisan('itaca:import --resume='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Ometre')
            ->expectsOutput('Estades creades: 1. Existents: 0. Pendents: 0.')
            ->assertSuccessful();
        $this->assertSame(['creada', 'omesa'], array_values($draft->fresh()->states));
        $draft->states = array_fill_keys(array_keys($draft->states), 'pendent');
        $draft->save();
        $this->artisan('itaca:import --resume='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsOutput('Estades creades: 1. Existents: 1. Pendents: 0.')
            ->assertSuccessful();
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertDatabaseCount('alumno_fcts', 2);
        $this->assertSame(['existent', 'creada'], array_values($draft->fresh()->states));
    }

    /** Una fallada de BD conserva l'esborrany i permet importar només la resta després. */
    public function test_esborrany_sobreviu_a_error_i_es_repren(): void
    {
        DB::statement("CREATE TRIGGER reject_second BEFORE INSERT ON alumno_fcts WHEN NEW.desde = '2026-05-01' BEGIN SELECT RAISE(ABORT, 'Error de prova'); END");
        $this->reading([$this->record()->withLocalCycle('1')]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->assertFailed();
        $draft = \Intranet\Entities\ItacaImportDraft::sole();
        $this->assertSame(['creada', 'pendent'], array_values($draft->states));
        DB::statement('DROP TRIGGER reject_second');
        $this->withoutReading();
        $this->artisan('itaca:import --resume='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->assertSuccessful();
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Ni la represa ni l'eliminació admeten un ID vinculat a un altre professor. */
    public function test_esborranys_acotats_al_professor(): void
    {
        $service = new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService();
        $draft = $service->create('99999999R', [$this->record()]);
        $this->withoutReading();
        foreach (['--resume=', '--delete-draft='] as $option) {
            $this->artisan('itaca:import '.$option.$draft->id)
                ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
                ->doesntExpectOutputToContain('12345678')
                ->assertFailed();
        }
        $this->assertSame([], $service->summaries('12345678Z'));
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** El llistat només mostra ID, data i recomptes del professor actual. */
    public function test_llista_metadades_d_esborranys_sense_dades_de_la_lectura(): void
    {
        $service = new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService();
        $draft = $service->create('12345678Z', [$this->record()]);
        $service->create('99999999R', [$this->record()]);
        $this->withoutReading();
        $this->artisan('itaca:import --drafts')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsTable(['ID', 'Data de lectura', 'Estades', 'Importades / existents', 'Omeses', 'Pendents'], [
                [$draft->id, $draft->created_at->format('d/m/Y H:i'), 2, 0, 0, 2],
            ])->assertSuccessful();
    }

    /** Eliminar l'esborrany requerix confirmació i no desfà cap estada. */
    public function test_elimina_nomes_esborrany_amb_confirmacio(): void
    {
        $service = new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService();
        $record = $this->record();
        $draft = $service->create('12345678Z', [$record]);
        (new \Intranet\Application\AlumnoFct\ItacaFeImportService())->import($record, '12345678Z');
        $this->withoutReading();
        $this->artisan('itaca:import --delete-draft='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsConfirmation('Vols eliminar este esborrany? Les estades importades es conserven.', 'no')
            ->assertSuccessful();
        $this->assertDatabaseCount('itaca_import_drafts', 1);
        $this->artisan('itaca:import --delete-draft='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsConfirmation('Vols eliminar este esborrany? Les estades importades es conserven.', 'yes')
            ->assertSuccessful();
        $this->assertDatabaseCount('itaca_import_drafts', 0);
        $this->assertDatabaseCount('alumno_fcts', 2);
        $this->assertDatabaseCount('fcts', 1);
    }

    /** Un cicle desaparegut obliga a triar un nou destí local durant la represa. */
    public function test_represa_revalida_cicle_desaparegut(): void
    {
        $draft = (new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService())->create('12345678Z', [$this->record()->withLocalCycle('1')]);
        DB::table('ciclos')->delete();
        DB::table('ciclos')->insert(['id' => 2, 'ciclo' => 'Nou cicle']);
        $this->withoutReading();
        $this->artisan('itaca:import --resume='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Quin cicle local correspon al cicle d’ITACA?', '#2 | Nou cicle |  /  | ')
            ->expectsConfirmation('Vols guardar esta equivalència per a futures importacions?', 'no')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->assertSuccessful();
        $this->assertDatabaseHas('colaboraciones', ['idCiclo' => 2]);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Una nova lectura incompleta no crea un esborrany importable. */
    public function test_lectura_incompleta_no_crea_esborrany(): void
    {
        $this->reading([$this->record()], ['Lectura incompleta.']);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->assertFailed();
        $this->assertDatabaseCount('itaca_import_drafts', 0);
    }

    /** La reconstrucció rebutja versions desconegudes abans de mostrar o importar dades. */
    public function test_rebutja_versio_d_esborrany_desconeguda(): void
    {
        $draft = (new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService())->create('12345678Z', [$this->record()]);
        $draft->payload = ['version' => 999, 'records' => []];
        $draft->save();
        $this->withoutReading();
        $this->artisan('itaca:import --resume='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsOutputToContain('format no compatible')->assertFailed();
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** La represa reconstruïx els candidats amb les dades locals actuals. */
    public function test_represa_torna_a_demanar_centre_amb_dades_locals_canviades(): void
    {
        $record = $this->record()->withLocalCycle('1');
        $draft = (new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService())->create('12345678Z', [$record]);
        DB::table('centros')->update(['nombre' => 'Seu local actual']);
        DB::table('centros_instructores')->insert(['idCentro' => 3, 'idInstructor' => '12345678Z']);
        $this->withoutReading();
        $this->artisan('itaca:import --resume='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsChoice('Quin centre existent correspon al centre d’ITACA?', '#3 Seu local actual', ['Deixar pendent', '#3 Seu local actual'])
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->assertSuccessful();
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Centre de proves']);
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Un canvi d'equivalència no redirigix silenciosament el cicle proposat en l'esborrany. */
    public function test_represa_demana_cicle_si_equivalencia_canvia(): void
    {
        $draft = (new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService())->create('12345678Z', [$this->record()->withLocalCycle('1')]);
        DB::table('ciclos')->update(['ciclo' => 'Antic']);
        DB::table('ciclos')->insert(['id' => 2, 'ciclo' => 'Nou']);
        (new \Intranet\Application\AlumnoFct\ItacaFeCycleResolver())->remember('Cicle de proves', '2');
        $this->withoutReading();
        $this->artisan('itaca:import --resume='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Quin cicle local correspon al cicle d’ITACA?', '#2 | Nou |  /  | ')
            ->expectsConfirmation('Vols guardar esta equivalència per a futures importacions?', 'no')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Aturar el lot')
            ->assertSuccessful();
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseCount('itaca_import_drafts', 1);
    }

    /** Una fallada en guardar el progrés no perd la lectura ni duplica el commit en reprendre. */
    public function test_represa_despres_de_fallada_en_guardar_progres(): void
    {
        $record = $this->record()->withLocalCycle('1');
        $draft = (new \Intranet\Application\AlumnoFct\ItacaFeImportDraftService())->create('12345678Z', [$record]);
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new \Intranet\Application\AlumnoFct\ItacaFeImportService());
        $plan->prepare([$record], fn () => null);
        $result = $plan->import('12345678Z', fn () => 'importar', function (): void {
            throw new \LogicException('Error de progrés de prova');
        });
        $this->assertSame('guardar_esborrany', $result->errorStage);
        $this->assertSame(1, $result->creades);
        $this->assertSame(1, $result->noProcessades);
        $this->assertSame(['pendent', 'pendent'], array_values($draft->fresh()->states));
        $this->withoutReading();
        $this->artisan('itaca:import --resume='.$draft->id)
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsOutput('Estades creades: 1. Existents: 1. Pendents: 0.')
            ->assertSuccessful();
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** La consola activa la col·laboració sense dependre d'una sessió web. */
    public function test_consola_activa_colaboracio_i_assigna_tutor_buit(): void
    {
        $this->assertNull(authUser());
        DB::table('colaboraciones')->update(['estado' => 1, 'tutor' => null]);
        $this->reading([$this->record()]);
        $this->artisan('itaca:import --manual')
            ->expectsQuestion('DNI del professor que s’autentica', '012345678Z')
            ->expectsQuestion('Cognom del tutor per cercar candidats', 'PROVES')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Importar')
            ->expectsQuestion('Què vols fer amb esta estada?', 'Aturar el lot')
            ->assertSuccessful();
        $this->assertDatabaseHas('colaboraciones', ['estado' => 2, 'tutor' => '12345678Z']);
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
