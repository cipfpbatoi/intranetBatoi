<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Intranet\Entities\Alumno;
use Intranet\Entities\Profesor;
use Intranet\Services\UI\FormBuilder;
use Tests\TestCase;

/**
 * Verifica la desvinculació AJAX de substituts i els permisos de Direcció.
 */
class ProfesorSubstitutionFeatureTest extends TestCase
{
    /** Prepara una base de dades aïllada amb les dades del perfil. */
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => str_repeat('a', 32),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('profesores', function (Blueprint $table): void {
            $table->string('dni')->primary();
            $table->string('nombre')->nullable();
            $table->string('apellido1')->nullable();
            $table->string('apellido2')->nullable();
            $table->unsignedBigInteger('rol');
            $table->string('sustituye_a')->default(' ');
            $table->boolean('activo')->default(true);
            $table->date('fecha_baja')->nullable();
            $table->string('email')->nullable();
            $table->string('departamento')->nullable();
            $table->timestamps();
        });
    }

    /** Direcció elimina només el vincle i una repetició no altera altres dades. */
    public function test_direccio_lleva_el_vincle_sense_modificar_la_resta_del_perfil(): void
    {
        $direction = $this->createProfesor('DIR001', 'direccion');
        $this->createProfesor('TIT001', 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');
        $before = $substitute->getAttributes();
        unset($before['sustituye_a'], $before['updated_at']);

        $this->actingAs($direction, 'profesor');
        foreach ([1, 2] as $attempt) {
            $this->deleteJson(route('profesor.substitution.destroy', $substitute->dni), [
                'activo' => false,
                'email' => 'manipulat@example.com',
                'fecha_baja' => '2026-01-01',
            ])->assertOk()->assertJson(['message' => __('perfil.substitution_removed')]);

            $fresh = $substitute->fresh()->getAttributes();
            $this->assertSame('', trim($fresh['sustituye_a']));
            unset($fresh['sustituye_a'], $fresh['updated_at']);
            $this->assertSame($before, $fresh);
            $this->assertStringNotContainsString('data-remove-substitution', $this->renderButton($substitute->fresh()));
        }
    }

    /** Professorat i Administració sense Direcció no poden executar l'acció. */
    public function test_sense_direccio_es_denega_la_peticio_i_s_oculta_el_boto(): void
    {
        $this->createProfesor('TIT001', 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');

        foreach (['profesor', 'administrador'] as $role) {
            $user = $this->createProfesor($role, $role);
            $this->actingAs($user, 'profesor')
                ->deleteJson(route('profesor.substitution.destroy', $substitute->dni))
                ->assertForbidden();

            $this->assertSame('TIT001', $substitute->fresh()->sustituye_a);
            $this->assertStringNotContainsString('data-remove-substitution', $this->renderButton($substitute));
        }
    }

    /** El botó només apareix per a perfils de professorat amb substitució. */
    public function test_direccio_veu_el_boto_nomes_si_hi_ha_una_substitucio(): void
    {
        $this->actingAs($this->createProfesor('DIR001', 'direccion'), 'profesor');
        $titular = $this->createProfesor('TIT001', 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');

        $html = $this->renderButton($substitute);
        $this->assertStringContainsString('data-remove-substitution', $html);
        $this->assertStringContainsString(__('perfil.substitutes_teacher'), $html);
        $this->assertStringContainsString($titular->fullName, $html);
        $this->assertStringContainsString('type="button"', $html);
        $this->assertStringContainsString(route('profesor.substitution.destroy', 'SUB001'), $html);

        foreach ([null, '', ' ', '0', 'INEXISTENT'] as $empty) {
            $substitute->sustituye_a = $empty;
            $substitute->unsetRelation('substituit');
            $this->assertStringNotContainsString('data-remove-substitution', $this->renderButton($substitute));
        }

        $html = view('perfil.partials.substitution', ['formulario' => new FormBuilder(new Alumno())])->render();
        $this->assertStringNotContainsString('data-remove-substitution', $html);
    }

    /** Sense sessió no es pot desvincular un professor. */
    public function test_un_convidat_no_pot_eliminar_la_substitucio(): void
    {
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');
        $response = $this->deleteJson(route('profesor.substitution.destroy', $substitute->dni));
        $this->assertFalse($response->isSuccessful());
        $this->assertSame('TIT001', $substitute->fresh()->sustituye_a);
    }

    /** Un identificador inexistent retorna 404. */
    public function test_direccio_rep_404_si_el_professor_no_existix(): void
    {
        $this->actingAs($this->createProfesor('DIR001', 'direccion'), 'profesor')
            ->deleteJson(route('profesor.substitution.destroy', 'ABSENT'))
            ->assertNotFound();
    }

    /** Crea professorat sense disparar events aliens a la funcionalitat. */
    private function createProfesor(string $dni, string $role, string $substitutes = ' '): Profesor
    {
        DB::table('profesores')->insert([
            'dni' => $dni,
            'nombre' => $dni === 'TIT001' ? 'Anna' : 'Marc',
            'apellido1' => 'Garcia',
            'apellido2' => 'Soler',
            'rol' => (int) config('roles.rol.profesor') * (int) config("roles.rol.$role"),
            'sustituye_a' => $substitutes,
            'email' => 'perfil@example.com',
            'departamento' => '1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Profesor::findOrFail($dni);
    }

    /** Renderitza el control utilitzat pel formulari real del perfil. */
    private function renderButton(Profesor $profesor): string
    {
        return view('perfil.partials.substitution', ['formulario' => new FormBuilder($profesor)])->render();
    }
}
