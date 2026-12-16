<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Intranet\Application\AlumnoFct\ItacaFctImportRecord;
use Intranet\Application\AlumnoFct\ItacaFeImportService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Verifica la classificació d'estades sobre una BD aïllada sense escriptures. */
class ItacaFePreflightTest extends TestCase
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
        Schema::create('profesores', fn (Blueprint $table) => $table->string('dni'));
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

    /** Una comprovació completa només executa SELECT i compta per estada. */
    public function test_classifica_importables_i_existents_sense_escriure(): void
    {
        $record = $this->record();
        DB::table('alumno_fcts')->insert(['id' => '1', 'itacaImportKey' => $record->identityKey($record->estades[0])]);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $result = (new ItacaFeImportService())->preview($record);

        $this->assertSame(1, $result->importables);
        $this->assertSame(1, $result->existents);
        $this->assertSame(0, $result->pendents);
        $this->assertSame(0, $result->creades);
        foreach (DB::getQueryLog() as $query) {
            $this->assertStringStartsWith('select', strtolower(ltrim($query['query'])));
        }
        $this->assertDatabaseCount('fcts', 0);
        $this->assertDatabaseCount('alumno_fcts', 1);
    }

    /** La descripció es pot rebre en qualsevol dels dos idiomes d'ITACA. */
    public function test_resol_el_cicle_per_descripcio_en_els_dos_idiomes(): void
    {
        foreach (['cliteral', 'vliteral'] as $field) {
            DB::table('ciclos')->update(['ciclo' => 'CODI', 'cliteral' => null, 'vliteral' => null, $field => 'Cicle de proves']);
            $result = (new ItacaFeImportService())->preview($this->record());
            $this->assertSame(2, $result->importables);
            $this->assertSame(0, $result->pendents);
        }
    }

    /** Una descripció compartida no permet triar arbitràriament un cicle. */
    public function test_deixa_pendent_una_descripcio_ambigua(): void
    {
        DB::table('ciclos')->insert(['id' => '9', 'ciclo' => 'ALTRE', 'cliteral' => 'Cicle de proves']);
        $result = (new ItacaFeImportService())->preview($this->record());
        $this->assertSame(0, $result->importables);
        $this->assertSame(2, $result->pendents);
        $this->assertStringContainsString('diversos cicles', $result->avisos()[0]);
    }

    /** Les fitxes absents amb dades suficients són altes previstes, no escriptures. */
    public function test_planifica_i_importa_les_altes_sense_duplicats(): void
    {
        foreach (['colaboraciones', 'instructores', 'centros', 'empresas'] as $table) {
            DB::table($table)->delete();
        }
        $record = $this->record($this->completeDetails());
        $service = new ItacaFeImportService();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $preview = $service->preview($record);
        $this->assertSame(2, $preview->importables);
        foreach (['empresa', 'centre', 'instructor', 'colaboracio'] as $type) {
            $this->assertCount(1, $preview->altes[$type]);
        }
        foreach (DB::getQueryLog() as $query) {
            $this->assertStringStartsWith('select', strtolower(ltrim($query['query'])));
        }
        $this->assertDatabaseCount('empresas', 0);

        $imported = $service->import($record, '12345678A');
        $this->assertSame(2, $imported->creades);
        foreach (['empresas', 'centros', 'instructores', 'colaboraciones'] as $table) {
            $this->assertDatabaseCount($table, 1);
        }
        $this->assertDatabaseHas('centros', ['itacaCode' => 'CT-001', 'idSao' => null]);
        $this->assertDatabaseHas('alumno_fcts', ['autorizacion' => '0', 'idSao' => null]);
        $this->assertSame(2, $service->import($record, '12345678A')->existents);
        $this->assertDatabaseCount('fcts', 1);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Un nom amb accents diferents permet vincular el codi i conservar dades locals. */
    public function test_vincula_centre_per_nom_normalitzat_i_conserva_dades_locals(): void
    {
        DB::table('centros')->update(['nombre' => ' CÉNTRE   DE PROVES ', 'direccion' => 'Adreça local', 'idSao' => 'ANTIC']);
        $record = $this->record($this->completeDetails());
        $service = new ItacaFeImportService();
        $preview = $service->preview($record);
        $this->assertSame(2, $preview->importables);
        $this->assertCount(1, $preview->codisCentres);
        $this->assertDatabaseHas('centros', ['itacaCode' => null]);
        $this->assertSame(2, $service->import($record, '12345678A')->creades);
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseHas('centros', ['itacaCode' => 'CT-001', 'idSao' => 'ANTIC', 'direccion' => 'Adreça local']);
    }

    /** L'adreça és alternativa al nom, sempre dins de l'empresa del CIF. */
    public function test_resol_centre_per_adreca_i_posteriorment_per_codi(): void
    {
        DB::table('centros')->update(['nombre' => 'Nom local diferent', 'direccion' => 'Carrer de Proves 1']);
        $service = new ItacaFeImportService();
        $record = $this->record($this->completeDetails());
        $this->assertSame(2, $service->preview($record)->importables);
        DB::table('centros')->update(['itacaCode' => 'CT-001', 'direccion' => 'Una altra adreça']);
        $this->assertSame(2, $service->preview($record)->importables);
    }

    /** No es reutilitza un centre d'una altra empresa amb el mateix nom o codi. */
    public function test_acota_centres_a_empresa_i_rebutja_codis_en_conflicte(): void
    {
        DB::table('centros')->update(['itacaCode' => 'ALTRE']);
        $service = new ItacaFeImportService();
        $record = $this->record($this->completeDetails());
        $this->assertSame(2, $service->preview($record)->pendents);
        DB::table('centros')->update(['idEmpresa' => '999', 'itacaCode' => 'CT-001']);
        $preview = $service->preview($record);
        $this->assertSame(2, $preview->importables);
        $this->assertCount(1, $preview->altes['centre']);
    }

    /** Nom i adreça que identifiquen centres diferents són una ambigüitat. */
    public function test_rebutja_coincidencies_de_nom_i_adreca_en_centres_distints(): void
    {
        DB::table('centros')->insert(['idEmpresa' => '2', 'nombre' => 'Un altre', 'direccion' => 'Carrer de Proves 1']);
        $preview = (new ItacaFeImportService())->preview($this->record($this->completeDetails()));
        $this->assertSame(2, $preview->pendents);
        $this->assertSame(0, $preview->importables);
    }

    /** El farciment del DNI i la caixa del CIF no generen fitxes noves. */
    public function test_normalitza_identificadors_sense_duplicar_fitxes(): void
    {
        $record = $this->record(['cif_empresa' => ' b12345678 ', 'nif_instructor' => '012345678Z']);
        $preview = (new ItacaFeImportService())->preview($record);
        $this->assertSame(2, $preview->importables);
        $this->assertSame([], $preview->altes);
    }

    /** L'identificador administratiu es conserva, però la relació local usa el CIF fiscal verificat. */
    public function test_resol_empresa_administrativa_pel_cif_fiscal_sense_duplicar_ni_canviar_clau(): void
    {
        $source = $this->record(['cif_empresa' => 'GVA0001', 'nom_empresa' => 'Empresa de proves', 'centre' => ['localidad' => 'Alcoi']]);
        $unverified = (new ItacaFeImportService())->preview($source);
        $this->assertSame(2, $unverified->pendents);
        $placements = array_map(fn ($placement) => $placement->withCompanyDetails('B12345678', 'Empresa de proves', [
            'codi_centre' => 'GVA0001-1', 'nom_centre_verificat' => 'Centre de proves', 'centre' => ['localidad' => 'Alcoi'],
        ]), $source->estades);
        $record = $source->withPlacements($placements);
        $this->assertNull($placements[0]->withDetails(['centre' => ['localidad' => 'Alacant']])->cifFiscalEmpresa);
        $this->assertSame($source->identityKey($source->estades[0]), $record->identityKey($placements[0]));
        $result = (new ItacaFeImportService())->import($record, '12345678A');
        $this->assertSame(2, $result->creades);
        $this->assertDatabaseCount('empresas', 1);
        $this->assertDatabaseMissing('empresas', ['cif' => 'GVA0001']);
    }

    /** Omplir dades d'ITACA no canvia la procedència llegada de l'empresa. */
    public function test_ompli_buits_sense_canviar_sao_ni_dades_informades(): void
    {
        DB::table('empresas')->update(['nombre' => 'Nom local', 'sao' => '0']);
        $result = (new ItacaFeImportService())->import($this->record($this->completeDetails()), '12345678A');
        $this->assertSame(2, $result->creades);
        $this->assertDatabaseHas('empresas', ['nombre' => 'Nom local', 'sao' => '0', 'telefono' => '960000000']);
    }

    /** La migració permet el mateix codi en empreses diferents però no dins de la mateixa. */
    public function test_codi_itaca_es_unic_dins_de_empresa(): void
    {
        DB::table('centros')->update(['itacaCode' => 'CT-001']);
        DB::table('centros')->insert(['idEmpresa' => '999', 'nombre' => 'Centre extern', 'itacaCode' => 'CT-001']);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('centros')->insert(['idEmpresa' => '2', 'nombre' => 'Duplicat', 'itacaCode' => 'CT-001']);
    }

    /** Una fallada de persistència desfà també totes les fitxes creades. */
    public function test_desfa_les_altes_si_falla_la_persistencia_de_estada(): void
    {
        foreach (['colaboraciones', 'instructores', 'centros', 'empresas'] as $table) {
            DB::table($table)->delete();
        }
        DB::statement("CREATE TRIGGER reject_placement BEFORE INSERT ON alumno_fcts BEGIN SELECT RAISE(ABORT, 'Fallada de prova'); END");
        try {
            (new ItacaFeImportService())->import($this->record($this->completeDetails()), '12345678A');
            $this->fail('La fallada SQL ha de propagar-se.');
        } catch (\Illuminate\Database\QueryException) {
            foreach (['empresas', 'centros', 'instructores', 'colaboraciones', 'fcts', 'alumno_fcts'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
        }
    }

    /** El resum mostra l'alumna i el canvi; guardar preserva ID, relacions i dades locals. */
    public function test_pla_renomena_per_adreca_nomes_en_importar_i_reutilitza_en_repetir(): void
    {
        DB::table('centros')->update(['nombre' => 'Nom anterior', 'direccion' => 'Carrer de Proves 1', 'email' => 'local@example.test']);
        $record = $this->record($this->completeDetails());
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$record], fn () => $this->fail('L’adreça única no requerix selecció.'));
        $detail = $plan->entries[0]['detail'];
        $this->assertSame('Alumna De Proves', $detail['alumnat']);
        $this->assertSame('3', $detail['id_centre']);
        $this->assertSame('Nom anterior', $detail['nom_anterior']);
        $this->assertSame('Adreça', $detail['criteri']);
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Nom anterior', 'itacaCode' => null]);
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->creades);
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Centre de proves', 'itacaCode' => 'CT-001', 'email' => 'local@example.test']);
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseHas('colaboraciones', ['id' => 4, 'idCentro' => 3]);
        $plan->prepare([$record], fn () => null);
        $this->assertSame(2, $plan->totals()['existent']);
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->existents);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Un instructor compartit proposa candidats locals únics, mai d'una altra empresa. */
    public function test_candidats_per_vincle_directe_i_historic_exigixen_seleccio(): void
    {
        DB::table('centros')->update(['nombre' => 'Seu antiga', 'direccion' => 'Carrer antic', 'localidad' => 'Alcoi']);
        DB::table('centros')->insert([
            ['id' => 8, 'idEmpresa' => 2, 'nombre' => 'Segona seu', 'direccion' => 'Carrer 8', 'localidad' => 'Alcoi'],
            ['id' => 9, 'idEmpresa' => 999, 'nombre' => 'Empresa aliena', 'direccion' => 'Carrer 9', 'localidad' => 'Alcoi'],
        ]);
        DB::table('centros_instructores')->insert([
            ['idCentro' => 3, 'idInstructor' => '012345678Z'], ['idCentro' => 9, 'idInstructor' => '12345678Z'],
        ]);
        DB::table('colaboraciones')->insert(['id' => 8, 'idCentro' => 8, 'idCiclo' => 1]);
        DB::table('fcts')->insert(['idColaboracion' => 8, 'idInstructor' => '12345678Z']);
        $record = $this->record($this->completeDetails());
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $called = 0;
        $plan->prepare([$record], function ($detail) use (&$called) {
            $called++;
            $this->assertSame(['3', '8'], array_column($detail['candidats'], 'id'));
            return '3';
        });
        $this->assertSame(1, $called);
        $this->assertSame(2, $plan->totals()['importable']);
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->creades);
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Centre de proves']);
        $this->assertDatabaseHas('centros', ['id' => 8, 'nombre' => 'Segona seu']);
        $this->assertDatabaseCount('centros', 3);
    }

    /** Ometre candidats no crea un centre nou encara que l'origen tinga dades suficients. */
    public function test_candidat_sense_seleccio_o_amb_id_alié_queda_pendent(): void
    {
        DB::table('centros')->update(['nombre' => 'Seu antiga']);
        DB::table('centros_instructores')->insert(['idCentro' => 3, 'idInstructor' => '12345678Z']);
        $record = $this->record($this->completeDetails());
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        foreach ([null, '999'] as $choice) {
            $plan->prepare([$record], fn () => $choice);
            $this->assertSame(2, $plan->totals()['pendent']);
            $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->pendents);
        }
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Un mateix centre nou compartit es crea una sola vegada per al lot confirmat. */
    public function test_pla_d_alta_nova_compartit_no_canvia_de_desti_en_el_segon_periode(): void
    {
        DB::table('centros')->delete();
        $record = $this->record($this->completeDetails());
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$record], fn () => null);
        $this->assertNull($plan->entries[0]['detail']['id_centre']);
        $this->assertSame('Carrer de Proves 1', $plan->entries[0]['detail']['adreca']);
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->creades);
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseCount('alumno_fcts', 2);
    }

    /** Noms incompatibles per al mateix ID invaliden totes les estades afectades. */
    public function test_decisions_contradictories_no_renomenen_ni_importen(): void
    {
        DB::table('centros')->update(['itacaCode' => 'CT-001']);
        $first = $this->record($this->completeDetails());
        $second = $this->record(array_replace($this->completeDetails(), ['centre_treball' => 'Un altre nom']));
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$first, $second], fn () => null);
        $this->assertSame(4, $plan->totals()['pendent']);
        $this->assertSame(4, $plan->import('12345678A', fn () => 'importar')->pendents);
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Centre de proves']);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Un canvi extern de nom invalida el pla sense sobreescriure'l. */
    public function test_canvi_d_estat_entre_pla_i_guardat_deixa_pendent(): void
    {
        $record = $this->record($this->completeDetails());
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$record, $record], fn () => null);
        DB::table('centros')->update(['nombre' => 'Canvi extern']);
        $result = $plan->import('12345678A', fn () => 'importar');
        $this->assertSame(4, $result->pendents);
        $this->assertSame(0, $result->existents);
        $this->assertDatabaseHas('centros', ['nombre' => 'Canvi extern', 'itacaCode' => null]);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** L'alta prevista no es redirigix a una fitxa creada després del resum. */
    public function test_alta_que_ara_coincidix_amb_un_altre_centre_no_es_reutilitza_silenciosament(): void
    {
        DB::table('centros')->delete();
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$this->record($this->completeDetails())], fn () => null);
        DB::table('centros')->insert(['id' => 50, 'idEmpresa' => 2, 'nombre' => 'Centre de proves', 'itacaCode' => 'CT-001']);
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->pendents);
        $this->assertDatabaseCount('centros', 1);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Les adreces buides no identifiquen fitxes i els codis conflictius no es canvien. */
    public function test_adreces_buides_i_codi_conflictiu_per_instructor_no_generen_coincidencia(): void
    {
        DB::table('centros')->update(['nombre' => 'Un altre', 'direccion' => '']);
        $record = $this->record(array_replace($this->completeDetails(), ['centre' => ['direccion' => '  ', 'localidad' => 'Alcoi']]));
        $this->assertSame(2, (new ItacaFeImportService())->preview($record)->pendents);
        DB::table('centros_instructores')->insert(['idCentro' => 3, 'idInstructor' => '12345678Z']);
        DB::table('centros')->update(['itacaCode' => 'ALTRE']);
        $preview = (new ItacaFeImportService())->preview($this->record($this->completeDetails()));
        $this->assertSame(2, $preview->pendents);
        $this->assertStringContainsString('altre codi', $preview->avisos()[0]);
    }

    /** Una fallada SQL desfà també el canvi de nom confirmat. */
    public function test_rollback_conserva_el_nom_antic_i_la_decisio(): void
    {
        DB::table('centros')->update(['nombre' => 'Nom antic', 'direccion' => 'Carrer de Proves 1']);
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$this->record($this->completeDetails())], fn () => null);
        DB::statement("CREATE TRIGGER reject_placement BEFORE INSERT ON alumno_fcts BEGIN SELECT RAISE(ABORT, 'Fallada de prova'); END");
        $result = $plan->import('12345678A', fn () => 'importar');
        $this->assertInstanceOf(\Illuminate\Database\QueryException::class, $result->error);
        $this->assertSame('guardar_estada', $result->errorStage);
        $this->assertSame(0, $result->creades);
        $this->assertSame(1, $result->pendents);
        $this->assertSame(1, $result->noProcessades);
        $this->assertSame('Nom antic', $plan->entries[0]['detail']['decisio']->expected['nombre']);
        $this->assertDatabaseHas('centros', ['nombre' => 'Nom antic', 'itacaCode' => null]);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** La revalidació repetix la coincidència i rebutja ambigüitats aparegudes després del resum. */
    public function test_nova_coincidencia_per_adreca_invalida_el_desti_confirmat(): void
    {
        DB::table('centros')->update(['direccion' => 'Carrer de Proves 1']);
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$this->record($this->completeDetails())], fn () => null);
        DB::table('centros')->insert(['idEmpresa' => 2, 'nombre' => 'Una altra seu', 'direccion' => 'Carrer de Proves 1']);
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->pendents);
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseHas('centros', ['id' => 3, 'itacaCode' => null]);
    }

    /** Un vincle d'instructor eliminat invalida la selecció encara que el centre no canvie. */
    public function test_vincle_manual_desaparegut_invalida_el_pla(): void
    {
        DB::table('centros')->update(['nombre' => 'Nom antic']);
        DB::table('centros_instructores')->insert(['idCentro' => 3, 'idInstructor' => '12345678Z']);
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$this->record($this->completeDetails())], fn () => '3');
        DB::table('centros_instructores')->delete();
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->pendents);
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Nom antic', 'itacaCode' => null]);
    }

    /** Un candidat amb codi incompatible no oculta un altre candidat seleccionable. */
    public function test_candidat_incompatible_no_oculta_els_compatibles(): void
    {
        DB::table('centros')->update(['nombre' => 'Seu incompatible', 'itacaCode' => 'ALTRE']);
        DB::table('centros')->insert(['id' => 8, 'idEmpresa' => 2, 'nombre' => 'Seu compatible']);
        DB::table('centros_instructores')->insert([
            ['idCentro' => 3, 'idInstructor' => '12345678Z'], ['idCentro' => 8, 'idInstructor' => '12345678Z'],
        ]);
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$this->record($this->completeDetails())], function ($detail) {
            $this->assertSame(['8'], array_column($detail['candidats'], 'id'));
            return '8';
        });
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->creades);
        $this->assertDatabaseHas('centros', ['id' => 3, 'itacaCode' => 'ALTRE', 'nombre' => 'Seu incompatible']);
        $this->assertDatabaseHas('centros', ['id' => 8, 'itacaCode' => 'CT-001', 'nombre' => 'Centre de proves']);
    }

    /** Els IDs i vincles creats pel mateix lot no invaliden les altres seus ja confirmades. */
    public function test_empresa_nova_amb_dues_seus_noves_i_el_mateix_instructor(): void
    {
        foreach (['colaboraciones', 'instructores', 'centros', 'empresas'] as $table) {
            DB::table($table)->delete();
        }
        $first = $this->record($this->completeDetails());
        $second = $this->record(array_replace($this->completeDetails(), [
            'codi_centre' => 'CT-002', 'centre_treball' => 'Segona seu',
            'centre' => ['direccion' => 'Carrer 2', 'localidad' => 'Alcoi'],
        ]));
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$first, $second], fn () => null);
        $this->assertSame(4, $plan->totals()['importable']);
        $saved = $plan->import('12345678A', fn () => 'importar');
        $this->assertSame([], $saved->avisos());
        $this->assertSame(4, $saved->creades);
        $this->assertDatabaseCount('empresas', 1);
        $this->assertDatabaseCount('centros', 2);
        $this->assertDatabaseCount('alumno_fcts', 4);
        $this->assertSame(1, DB::table('centros')->distinct()->count('idEmpresa'));
    }

    /** El mateix codi d'origen no es pot confirmar per a dos IDs locals. */
    public function test_codi_itaca_amb_dos_destins_locals_deixa_tots_dos_pendents(): void
    {
        DB::table('centros')->update(['nombre' => 'Primera seu', 'direccion' => 'Carrer 1']);
        DB::table('centros')->insert(['id' => 8, 'idEmpresa' => 2, 'nombre' => 'Segona seu', 'direccion' => 'Carrer 2']);
        $first = $this->record(array_replace($this->completeDetails(), [
            'centre_treball' => 'Primera seu', 'centre' => ['direccion' => 'Carrer 1', 'localidad' => 'Alcoi'],
        ]));
        $second = $this->record(array_replace($this->completeDetails(), [
            'centre_treball' => 'Segona seu', 'centre' => ['direccion' => 'Carrer 2', 'localidad' => 'Alcoi'],
        ]));
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$first, $second], fn () => null);
        $this->assertSame(4, $plan->totals()['pendent']);
        $this->assertSame(4, $plan->import('12345678A', fn () => 'importar')->pendents);
        $this->assertSame(0, DB::table('centros')->whereNotNull('itacaCode')->count());
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** Un vincle nou creat en reutilitzar una seu no bloqueja una altra alta confirmada. */
    public function test_vincle_creat_en_centre_reutilitzat_no_bloqueja_una_altra_seu_nova(): void
    {
        $first = $this->record($this->completeDetails());
        $second = $this->record(array_replace($this->completeDetails(), [
            'codi_centre' => 'CT-002', 'centre_treball' => 'Segona seu',
            'centre' => ['direccion' => 'Carrer 2', 'localidad' => 'Alcoi'],
        ]));
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare([$first, $second], fn () => null);
        $this->assertSame(4, $plan->totals()['importable']);
        $saved = $plan->import('12345678A', fn () => 'importar');
        $this->assertSame([], $saved->avisos());
        $this->assertSame(4, $saved->creades);
        $this->assertDatabaseCount('centros', 2);
    }

    /** Les estades ja guardades mostren el destí real i no provoquen canvis de nom. */
    public function test_estades_existents_no_renomenen_el_centre(): void
    {
        $record = $this->record($this->completeDetails());
        $service = new ItacaFeImportService();
        $this->assertSame(2, $service->import($record, '12345678A')->creades);
        DB::table('centros')->update(['nombre' => 'Nom local conservat']);
        $plan = new \Intranet\Application\AlumnoFct\ItacaFeImportPlan($service);
        $plan->prepare([$record], fn () => null);
        $this->assertSame(2, $plan->totals()['existent']);
        $this->assertSame('Nom local conservat', $plan->entries[0]['detail']['centre']);
        $this->assertSame(2, $plan->import('12345678A', fn () => 'importar')->existents);
        $this->assertDatabaseHas('centros', ['id' => 3, 'nombre' => 'Nom local conservat']);
    }

    /** Dades fictícies mínimes per provar altes sense dependre d'ITACA. */
    private function completeDetails(): array
    {
        return [
            'codi_centre' => 'CT-001',
            'empresa' => ['nombre' => 'Empresa de proves', 'direccion' => 'Carrer 2', 'localidad' => 'Alcoi', 'telefono' => '960000000'],
            'centre' => ['direccion' => 'Carrer de Proves 1', 'localidad' => 'Alcoi', 'email' => 'centre@example.test'],
            'instructor' => ['name' => 'Persona', 'surnames' => 'De Proves', 'email' => 'persona@example.test'],
        ];
    }

    /** Cada relació absent deixa les dues estades pendents sense crear fitxes. */
    #[DataProvider('missingRelations')]
    public function test_informa_relacions_pendents(string $table): void
    {
        DB::table($table)->delete();
        $result = (new ItacaFeImportService())->preview($this->record());
        $this->assertSame(0, $result->importables);
        $this->assertSame(2, $result->pendents);
        $this->assertCount(2, $result->avisos());
        $this->assertDatabaseCount('fcts', 0);
        $this->assertDatabaseCount('alumno_fcts', 0);
    }

    /** @return array<string, array{string}> */
    public static function missingRelations(): array
    {
        return array_combine(
            ['alumnat', 'cicle', 'empresa', 'centre', 'instructor'],
            array_map(fn ($table) => [$table], ['alumnos', 'ciclos', 'empresas', 'centros', 'instructores'])
        );
    }

    /** Diversos alumnes i períodes compartixen la FCT compatible de menor ID sense modificar-la. */
    public function test_reutilitza_fct_compatible_per_a_alumnes_i_periodes_distints(): void
    {
        $base = ['idColaboracion' => 4, 'idInstructor' => '12345678Z', 'asociacion' => 4,
            'correoInstructor' => 0, 'erasmus' => 0, 'cotutor' => 'TITULAR'];
        DB::table('fcts')->insert([['id' => 20] + $base, ['id' => 10] + $base]);
        $before = DB::table('fcts')->orderBy('id')->get()->toArray();
        $service = new ItacaFeImportService();
        $record = $this->record();
        $preview = $service->preview($record);
        $this->assertSame(2, $preview->importables);
        $this->assertDatabaseCount('alumno_fcts', 0);
        $this->assertEquals($before, DB::table('fcts')->orderBy('id')->get()->toArray());
        $this->assertSame(2, $service->import($record, 'PROFESSOR')->creades);
        DB::table('alumnos')->insert(['nia' => '87654321', 'nombre' => 'Segon alumne']);
        $second = ItacaFctImportRecord::fromDraft(array_replace($record->toDraft(), ['nia' => '87654321']));
        $this->assertSame(2, $service->import($second, 'ALTRE')->creades);
        $this->assertSame(['10'], array_map('strval', DB::table('alumno_fcts')->distinct()->pluck('idFct')->all()));
        $this->assertDatabaseCount('alumno_fcts', 4);
        $this->assertEquals($before, DB::table('fcts')->orderBy('id')->get()->toArray());
        $this->assertSame(2, $service->import($record, 'PROFESSOR')->existents);
        $this->assertDatabaseCount('alumno_fcts', 4);
        $this->assertDatabaseCount('fcts', 2);
    }

    /** Crea una sola FCT compartida i inicialitza el cotutor com en SAO. */
    public function test_fct_nova_es_reutilitza_i_rep_cotutor_del_propietari(): void
    {
        DB::table('profesores')->insert(['dni' => 'TITULAR']);
        DB::table('colaboraciones')->where('id', 4)->update(['tutor' => 'TITULAR']);
        $service = new ItacaFeImportService();
        $this->assertSame(2, $service->import($this->record(), 'IMPORTADOR')->creades);
        $this->assertDatabaseCount('fcts', 1);
        $this->assertDatabaseCount('alumno_fcts', 2);
        $this->assertDatabaseHas('fcts', ['idColaboracion' => 4, 'idInstructor' => '12345678Z',
            'asociacion' => 4, 'erasmus' => 0, 'correoInstructor' => 0, 'cotutor' => 'TITULAR']);
        $this->assertSame(1, DB::table('alumno_fcts')->distinct()->count('idFct'));
        $this->assertDatabaseHas('alumno_fcts', ['idProfesor' => 'IMPORTADOR']);
    }

    /** Cada criteri del SAO impedix reutilitzar una FCT incompatible. */
    #[DataProvider('incompatibleFct')]
    public function test_no_reutilitza_fct_incompatible(array $changes): void
    {
        $original = array_replace(['id' => 10, 'idColaboracion' => 4, 'idInstructor' => '12345678Z',
            'asociacion' => 4, 'erasmus' => 0, 'correoInstructor' => 0, 'cotutor' => 'ANTIC'], $changes);
        DB::table('fcts')->insert($original);
        $result = (new ItacaFeImportService())->import($this->record(), 'PROFESSOR');
        $this->assertSame(2, $result->creades);
        $this->assertDatabaseCount('fcts', 2);
        $this->assertDatabaseCount('alumno_fcts', 2);
        $this->assertFalse(DB::table('alumno_fcts')->where('idFct', 10)->exists());
        $this->assertSame(1, DB::table('alumno_fcts')->distinct()->count('idFct'));
        $this->assertDatabaseHas('fcts', $original);
    }

    /** Combinacions que diferixen en un dels cinc criteris de compatibilitat. */
    public static function incompatibleFct(): array
    {
        return [
            'col·laboració' => [['idColaboracion' => 999]],
            'instructor' => [['idInstructor' => 'ALTRE']],
            'associació' => [['asociacion' => 1]],
            'erasmus' => [['erasmus' => 1]],
            'correu enviat' => [['correoInstructor' => 1]],
        ];
    }

    /** Un error en guardar l'estada no altera la FCT reutilitzada ni en crea una altra. */
    public function test_rollback_conserva_fct_reutilitzada(): void
    {
        DB::table('fcts')->insert(['id' => 10, 'idColaboracion' => 4, 'idInstructor' => '12345678Z',
            'asociacion' => 4, 'cotutor' => 'ANTIC']);
        $before = DB::table('fcts')->first();
        DB::statement("CREATE TRIGGER reject_reuse BEFORE INSERT ON alumno_fcts BEGIN SELECT RAISE(ABORT, 'Error de prova'); END");
        try {
            (new ItacaFeImportService())->import($this->record(), 'PROFESSOR');
            $this->fail('Cal propagar la fallada de persistència.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseCount('fcts', 1);
            $this->assertDatabaseCount('alumno_fcts', 0);
            $this->assertEquals($before, DB::table('fcts')->first());
        }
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
