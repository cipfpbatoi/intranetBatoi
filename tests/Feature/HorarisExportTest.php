<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Verifica l’export limitat de la intranet amb dades sintètiques. */
final class HorarisExportTest extends TestCase
{
    private const TOKEN = 'credencial-ficticia-de-prova-123456789';

    /** Prepara una base de dades aïllada per a cada petició. */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.horaris_export.token' => self::TOKEN,
            'contacto.codi' => '00000001',
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');

        DB::statement('CREATE TABLE profesores (dni TEXT, nombre TEXT, apellido1 TEXT, apellido2 TEXT, sustituye_a TEXT, departamento INTEGER, activo INTEGER, especialitat TEXT, domicilio TEXT)');
        DB::statement('CREATE TABLE departamentos (id INTEGER, depcurt TEXT, vliteral TEXT)');
        DB::statement('CREATE TABLE ciclos (id INTEGER, ciclo TEXT, vliteral TEXT, normativa TEXT, departamento INTEGER)');
        DB::statement('CREATE TABLE grupos (codigo TEXT, nombre TEXT, idCiclo INTEGER, curso INTEGER, turno TEXT)');
        DB::statement('CREATE TABLE modulos (codigo TEXT, vliteral TEXT)');
        DB::statement('CREATE TABLE modulo_ciclos (id INTEGER, idModulo TEXT, idDepartamento INTEGER)');
        DB::statement('CREATE TABLE modulo_grupos (id INTEGER, idGrupo TEXT, idModuloCiclo INTEGER)');
        DB::statement('CREATE TABLE horas (codigo INTEGER, hora_ini TEXT, hora_fin TEXT)');
        DB::statement('CREATE TABLE horarios (id INTEGER, idProfesor TEXT, idGrupo TEXT, modulo TEXT, dia_semana TEXT, sesion_orden INTEGER, plantilla INTEGER, ocupacion TEXT, aula TEXT)');
    }

    /** La credencial d’exportació i el centre i curs correctes són obligatoris. */
    public function test_it_checks_the_credential_center_and_course(): void
    {
        $this->getJson($this->exportUrl())->assertUnauthorized();
        $this->withToken(self::TOKEN)->getJson($this->exportUrl('00000002'))->assertConflict();
        $this->getJson($this->exportUrl(year: cursoAnterior()))->assertConflict();
        config(['services.horaris_export.token' => null]);
        $this->getJson($this->exportUrl())->assertNotFound();
    }

    /** Retorna únicament les sessions lectives i la correspondència necessària. */
    public function test_it_includes_the_replaced_teacher_and_filters_non_teaching_data(): void
    {
        DB::table('profesores')->insert([
            ['dni' => 'SUB', 'nombre' => 'Docent', 'apellido1' => 'Substitut', 'apellido2' => '', 'sustituye_a' => 'BASE', 'departamento' => 1, 'activo' => 1, 'especialitat' => '0590107', 'domicilio' => 'Dada privada de prova'],
            ['dni' => 'BASE', 'nombre' => 'Docent', 'apellido1' => 'Titular', 'apellido2' => '', 'sustituye_a' => null, 'departamento' => 1, 'activo' => 0, 'especialitat' => null, 'domicilio' => 'Dada privada de prova'],
            ['dni' => 'OLD', 'nombre' => 'Docent', 'apellido1' => 'Antic', 'apellido2' => '', 'sustituye_a' => null, 'departamento' => 1, 'activo' => 0, 'especialitat' => null, 'domicilio' => 'Dada privada de prova'],
        ]);
        DB::table('departamentos')->insert(['id' => 1, 'depcurt' => 'INF', 'vliteral' => 'Informàtica']);
        DB::table('ciclos')->insert(['id' => 8, 'ciclo' => 'C1', 'vliteral' => 'Cicle de prova', 'normativa' => 'LOE', 'departamento' => 1]);
        DB::table('grupos')->insert(['codigo' => 'G1', 'nombre' => 'Grup de prova', 'idCiclo' => 8, 'curso' => 1, 'turno' => 'M']);
        DB::table('modulos')->insert(['codigo' => 'M1', 'vliteral' => 'Mòdul de prova']);
        DB::table('modulo_ciclos')->insert(['id' => 1, 'idModulo' => 'M1', 'idDepartamento' => 1]);
        DB::table('modulo_grupos')->insert(['id' => 2, 'idModuloCiclo' => 1, 'idGrupo' => 'G1']);
        DB::table('horas')->insert(['codigo' => 1, 'hora_ini' => '08:00', 'hora_fin' => '08:55']);
        $this->addSession(1);
        $this->addSession(2, occupation: 'GUARDIA');

        $this->withToken(self::TOKEN)->getJson($this->exportUrl())->assertOk()
            ->assertJsonPath('schema', 'horaris-intranet-1')
            ->assertJsonPath('groups.0.cycle_id', 8)
            ->assertJsonPath('teachers.0.substitutes_id', 'BASE')
            ->assertJsonPath('teachers.0.specialty', '0590107')
            ->assertJsonPath('teachers.1.active', false)
            ->assertJsonCount(2, 'teachers')
            ->assertJsonCount(1, 'sessions')
            ->assertJsonPath('sessions.0.ends_at', '08:55')
            ->assertJsonMissingPath('sessions.0.aula')
            ->assertDontSee('Dada privada de prova');
    }

    /** L’export usa exclusivament la plantilla del número més alt. */
    public function test_it_exports_only_the_highest_numbered_template(): void
    {
        $this->addSession(1, template: 2);
        $this->addSession(2, template: 12);
        $this->addSession(3, template: 12);

        $this->withToken(self::TOKEN)->getJson($this->exportUrl())->assertOk()
            ->assertJsonPath('template', 12)->assertJsonCount(2, 'sessions');
    }

    /** La plantilla vigent conserva el seu número encara que no tinga sessions de mòdul. */
    public function test_it_keeps_the_latest_template_even_without_teaching_sessions(): void
    {
        $this->addSession(1, template: 2);
        $this->addSession(2, template: 12, occupation: 'GUARDIA');

        $this->withToken(self::TOKEN)->getJson($this->exportUrl())->assertOk()
            ->assertJsonPath('template', 12)->assertJsonCount(0, 'sessions');
    }

    /** Afig una sessió mínima per provar el filtre de l’export. */
    private function addSession(int $id, int $template = 0, ?string $occupation = null): void
    {
        DB::table('horarios')->insert([
            'id' => $id, 'idProfesor' => 'SUB', 'idGrupo' => 'G1', 'modulo' => 'M1',
            'dia_semana' => 'L', 'sesion_orden' => 1, 'plantilla' => $template,
            'ocupacion' => $occupation, 'aula' => 'AULA',
        ]);
    }

    /** Construïx la URL per a un centre i curs sintètics. */
    private function exportUrl(string $center = '00000001', ?string $year = null): string
    {
        return '/api/horaris/v1/export?'.http_build_query(['center_code' => $center, 'academic_year' => $year ?? curso()]);
    }
}
