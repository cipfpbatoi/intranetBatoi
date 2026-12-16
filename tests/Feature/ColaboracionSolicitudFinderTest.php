<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Intranet\Entities\Colaboracion;
use Intranet\Entities\Profesor;
use Intranet\Finders\ColaboracionFinder;
use Intranet\Support\Fct\DocumentoFctConfig;
use Tests\TestCase;

/**
 * Regressions dels candidats a sol·licitud de pràctiques i revisió documental.
 */
class ColaboracionSolicitudFinderTest extends TestCase
{
    /**
     * Prepara dades aïllades amb dos cicles i diferents estats i assignacions.
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('profesores', function (Blueprint $table): void {
            $table->string('dni')->primary();
            $table->string('sustituye_a')->nullable();
        });
        Schema::create('grupos', function (Blueprint $table): void {
            $table->string('codigo')->primary();
            $table->string('tutor');
            $table->integer('idCiclo');
        });
        Schema::create('colaboraciones', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('tutor');
            $table->integer('idCiclo');
            $table->integer('estado');
        });
        Schema::create('fcts', function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('idColaboracion');
        });
        Schema::create('activities', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('model_class');
            $table->integer('model_id');
            $table->string('document')->nullable();
        });

        DB::table('profesores')->insert(['dni' => 'TUTOR001']);
        DB::table('grupos')->insert(['codigo' => 'GRUP1', 'tutor' => 'TUTOR001', 'idCiclo' => 35]);
        $profesor = new Profesor();
        $profesor->setRawAttributes(['dni' => 'TUTOR001']);
        $this->actingAs($profesor, 'profesor');

        foreach ([0, 1, 2, 3] as $estado) {
            DB::table('colaboraciones')->insert([
                'id' => $estado + 1, 'tutor' => 'TUTOR001', 'idCiclo' => 35, 'estado' => $estado,
            ]);
        }
        DB::table('colaboraciones')->insert([
            ['id' => 5, 'tutor' => 'ALTRE', 'idCiclo' => 35, 'estado' => 0],
            ['id' => 6, 'tutor' => 'TUTOR001', 'idCiclo' => 32, 'estado' => 0],
        ]);
    }

    /**
     * Inclou no contactades i indecises i manté els filtres de tutor i cicle.
     */
    public function test_sollicitud_inclou_estats_zero_i_u_assignats_del_cicle(): void
    {
        $elements = (new ColaboracionFinder(new DocumentoFctConfig('contacto')))->exec();

        $this->assertEqualsCanonicalizing([1, 2], $elements->pluck('id')->all());
        $this->assertTrue((bool) $elements->firstWhere('id', 1)->marked);
        $this->assertTrue((bool) $elements->firstWhere('id', 2)->marked);
        $this->assertDatabaseHas('colaboraciones', ['id' => 1, 'estado' => 0]);
    }

    /**
     * Les FCT i els enviaments previs desmarquen candidates sense ocultar-les.
     */
    public function test_candidates_amb_fct_o_enviament_previ_no_es_marquen(): void
    {
        DB::table('fcts')->insert(['idColaboracion' => 1]);
        DB::table('activities')->insert([
            'model_class' => Colaboracion::class,
            'model_id' => 2,
            'document' => (new DocumentoFctConfig('contacto'))->subject,
        ]);

        $elements = (new ColaboracionFinder(new DocumentoFctConfig('contacto')))->exec();

        $this->assertEqualsCanonicalizing([1, 2], $elements->pluck('id')->all());
        $this->assertFalse((bool) $elements->firstWhere('id', 1)->marked);
        $this->assertFalse((bool) $elements->firstWhere('id', 2)->marked);
    }

    /**
     * La revisió continua acceptant únicament l'estat escalar dos.
     */
    public function test_revisio_documental_conserva_el_filtre_original(): void
    {
        $elements = (new ColaboracionFinder(new DocumentoFctConfig('revision')))->exec();

        $this->assertSame([3], $elements->pluck('id')->all());
    }
}
