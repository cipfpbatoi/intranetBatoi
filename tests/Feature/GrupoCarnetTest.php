<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Intranet\Http\Controllers\GrupoController;
use Intranet\Entities\Grupo;
use Intranet\Entities\Profesor;
use Intranet\Services\Document\PdfService;
use Intranet\UI\Botones\BotonImg;
use Intranet\UI\Panels\Panel;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionClass;
use Tests\TestCase;

/**
 * Verifica la selecció d'alumnat i la visibilitat dels carnets amb una BD aïllada.
 */
class GrupoCarnetTest extends TestCase
{
    /**
     * Prepara les dades mínimes sense utilitzar la BD de l'aplicació.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('alumnos', function (Blueprint $table): void {
            $table->string('nia')->primary();
            $table->string('apellido1');
            $table->string('apellido2');
            $table->string('foto')->nullable();
        });
        Schema::create('alumnos_grupos', function (Blueprint $table): void {
            $table->string('idAlumno');
            $table->string('idGrupo');
        });
        Schema::create('cursos', function (Blueprint $table): void {
            $table->id();
            $table->boolean('activo');
        });
    }

    /**
     * Evita duplicats i conserva l'accés de Direcció i dels tutors al seu grup.
     * Aïlla els helpers d'autenticació substituïts per altres proves de controladors.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_boto_carnet_unic_amb_rols_solapats_i_visibilitat_correcta(): void
    {
        foreach ([
            [3 * 2 * 17, 'DOCENT', 1],
            [3 * 2 * 17, 'ALTRE', 1],
            [3 * 2, 'ALTRE', 1],
            [3 * 17, 'DOCENT', 1],
            [3 * 17, 'ALTRE', 0],
            [3, 'DOCENT', 0],
        ] as [$roles, $tutor, $expected]) {
            $teacher = new Profesor();
            $teacher->setRawAttributes(['dni' => 'DOCENT', 'rol' => $roles, 'departamento' => null]);
            $this->actingAs($teacher, 'profesor');

            $group = new Grupo();
            $group->setRawAttributes(['codigo' => 'G1', 'tutor' => $tutor]);
            $visibleButtons = 0;
            $panel = Mockery::mock(Panel::class);
            $panel->shouldReceive('setBotonera')->once();
            $panel->shouldReceive('setBoton')->andReturnUsing(
                function (string $area, BotonImg $button) use ($group, &$visibleButtons): void {
                    if ($this->getProtectedProperty($button, 'href') === 'grupo.carnet'
                        && $button->render($group) !== '') {
                        $visibleButtons++;
                    }
                }
            );

            $reflection = new ReflectionClass(GrupoController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $reflection->getProperty('panel')->setValue($controller, $panel);
            $this->callProtectedMethod($controller, 'iniBotones');

            $this->assertSame($expected, $visibleButtons, "Rols {$roles}, tutor {$tutor}");
        }
    }

    /**
     * Exclou fotos nul·les o buides i alumnat d'altres grups.
     */
    public function test_carnets_nomes_inclouen_alumnat_del_grup_amb_foto(): void
    {
        $this->insertAlumne('1', 'Zulu', 'A', '1.jpg');
        $this->insertAlumne('2', 'Alpha', 'B', null);
        $this->insertAlumne('3', 'Alpha', 'C', '');
        $this->insertAlumne('4', 'Alpha', 'A', '4.jpg');
        $this->insertAlumne('5', 'Altre', 'A', '5.jpg', 'G2');

        $this->assertCarnets(['4', '1']);
    }

    /**
     * Conserva tots els carnets i l'ordre pels dos cognoms quan hi ha foto.
     */
    public function test_conserva_tot_lalumnat_amb_foto_ordenat_per_cognoms(): void
    {
        $this->insertAlumne('1', 'Zulu', 'A', '1.jpg');
        $this->insertAlumne('2', 'Alpha', 'B', '2.jpg');
        $this->insertAlumne('3', 'Alpha', 'A', '3.jpg');

        $this->assertCarnets(['3', '2', '1']);
    }

    /**
     * No envia cap alumne al PDF si ningú té foto.
     */
    public function test_grup_sense_fotos_no_envia_carnets_al_pdf(): void
    {
        $this->insertAlumne('1', 'Alpha', 'A', null);
        $this->insertAlumne('2', 'Beta', 'B', '');

        $this->assertCarnets([]);
    }

    /**
     * Crea un alumne i la seua matrícula en el grup indicat.
     */
    private function insertAlumne(string $nia, string $primer, string $segon, ?string $foto, string $grup = 'G1'): void
    {
        DB::table('alumnos')->insert(['nia' => $nia, 'apellido1' => $primer, 'apellido2' => $segon, 'foto' => $foto]);
        DB::table('alumnos_grupos')->insert(['idAlumno' => $nia, 'idGrupo' => $grup]);
    }

    /**
     * Comprova les dades reals de la consulta abans del renderitzat del PDF.
     *
     * @param array<int, string> $nias Identificadors esperats en ordre.
     */
    private function assertCarnets(array $nias): void
    {
        $document = Mockery::mock();
        $document->shouldReceive('stream')->once()->andReturn('pdf');
        $pdf = Mockery::mock(PdfService::class);
        $pdf->shouldReceive('hazPdf')->once()->withArgs(function ($vista, Collection $alumnat) use ($nias): bool {
            $this->assertSame('pdf.carnet', $vista);
            $this->assertSame($nias, $alumnat->pluck('nia')->all());

            return true;
        })->andReturn($document);
        $this->app->instance(PdfService::class, $pdf);

        $controller = (new ReflectionClass(GrupoController::class))->newInstanceWithoutConstructor();
        $this->assertSame('pdf', $controller->carnet('G1'));
    }
}
