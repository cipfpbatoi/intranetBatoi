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
 * Verifica la desvinculació de substituts en guardar el perfil i els permisos de Direcció.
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

    /** Direcció elimina el vincle i guarda els altres camps del formulari. */
    public function test_direccio_lleva_el_vincle_sense_modificar_la_resta_del_perfil(): void
    {
        $direction = $this->createProfesor('DIR001', 'direccion');
        $this->createProfesor('TIT001', 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');
        $before = $substitute->getAttributes();
        unset($before['sustituye_a'], $before['updated_at'], $before['email']);

        $this->actingAs($direction, 'profesor');
        foreach ([1, 2] as $attempt) {
            $this->from('/profesor/SUB001/edit')->put('/profesor/SUB001/edit', [
                'remove_substitution' => '1',
                'activo' => false,
                'email' => 'nou@example.com',
                'fecha_baja' => '2026-01-01',
            ])->assertRedirect('/profesor/SUB001/edit')->assertSessionHasNoErrors();

            $fresh = $substitute->fresh()->getAttributes();
            $this->assertSame('', trim($fresh['sustituye_a']));
            $this->assertSame('nou@example.com', $fresh['email']);
            unset($fresh['sustituye_a'], $fresh['updated_at'], $fresh['email']);
            $this->assertSame($before, $fresh);
            $this->assertStringNotContainsString('name="remove_substitution"', $this->renderControl($substitute->fresh()));
        }
    }

    /** Sense marcar la casella, guardar conserva la vinculació. */
    public function test_guardar_sense_marcar_la_casella_conserva_la_vinculacio(): void
    {
        $this->actingAs($this->createProfesor('DIR001', 'direccion'), 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');

        foreach ([['email' => 'nou@example.com'], ['email' => 'nou@example.com', 'remove_substitution' => '0']] as $fields) {
            $this->put('/profesor/SUB001/edit', $fields)->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame('TIT001', $substitute->fresh()->sustituye_a);
            $this->assertSame('nou@example.com', $substitute->fresh()->email);
        }
    }

    /** Professorat i Administració sense Direcció no poden llevar el vincle. */
    public function test_sense_direccio_es_conserva_el_vincle_i_s_oculta_la_casella(): void
    {
        $this->createProfesor('TIT001', 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');

        foreach (['profesor', 'administrador'] as $role) {
            $user = $this->createProfesor($role, $role);
            $response = $this->actingAs($user, 'profesor')
                ->put('/profesor/SUB001/edit', ['email' => 'admin@example.com', 'remove_substitution' => '1']);

            if ($role === 'administrador') {
                $response->assertRedirect()->assertSessionHasNoErrors();
                $this->assertSame('admin@example.com', $substitute->fresh()->email);
            } else {
                $response->assertForbidden();
            }

            $this->assertSame('TIT001', $substitute->fresh()->sustituye_a);
            $this->assertStringNotContainsString('name="remove_substitution"', $this->renderControl($substitute));
        }
    }

    /** La casella només apareix per a perfils de professorat amb substitució. */
    public function test_direccio_veu_la_casella_nomes_si_hi_ha_una_substitucio(): void
    {
        $this->actingAs($this->createProfesor('DIR001', 'direccion'), 'profesor');
        $titular = $this->createProfesor('TIT001', 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');

        $html = $this->renderControl($substitute);
        $this->assertStringContainsString('name="remove_substitution"', $html);
        $this->assertStringContainsString(__('perfil.substitutes_teacher'), $html);
        $this->assertStringContainsString($titular->fullName, $html);
        $this->assertStringContainsString('type="checkbox"', $html);

        foreach ([null, '', ' ', '0', 'INEXISTENT'] as $empty) {
            $substitute->sustituye_a = $empty;
            $substitute->unsetRelation('substituit');
            $this->assertStringNotContainsString('name="remove_substitution"', $this->renderControl($substitute));
        }

        $html = view('perfil.partials.substitution', ['formulario' => new FormBuilder(new Alumno())])->render();
        $this->assertStringNotContainsString('name="remove_substitution"', $html);
    }

    /** La casella es troba dins del formulari que envia el botó Guardar. */
    public function test_la_casella_esta_dins_del_formulari_del_perfil(): void
    {
        $this->actingAs($this->createProfesor('DIR001', 'direccion'), 'profesor');
        $this->createProfesor('TIT001', 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');
        $form = new FormBuilder($substitute, ['email' => ['type' => 'email']]);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $html = $form->render('put', 'perfil.partials.edit-fields')->render();

        $position = strpos($html, 'name="remove_substitution"');
        $this->assertNotFalse($position);
        $this->assertLessThan($position, strpos($html, '<form'));
        $this->assertGreaterThan($position, strpos($html, '</form>'));
        $this->assertStringContainsString('name="_method" value="put"', $html);
    }

    /** Una validació fallida no lleva la vinculació encara que la casella estiga marcada. */
    public function test_una_validacio_fallida_conserva_la_vinculacio(): void
    {
        $this->actingAs($this->createProfesor('DIR001', 'direccion'), 'profesor');
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');

        $this->from('/profesor/SUB001/edit')->put('/profesor/SUB001/edit', [
            'email' => 'correu-invalid',
            'remove_substitution' => '1',
        ])->assertRedirect('/profesor/SUB001/edit')->assertSessionHasErrors('email');

        $this->assertSame('TIT001', $substitute->fresh()->sustituye_a);
    }

    /** Sense sessió no es pot desvincular un professor. */
    public function test_un_convidat_no_pot_eliminar_la_substitucio(): void
    {
        $substitute = $this->createProfesor('SUB001', 'profesor', 'TIT001');
        $response = $this->put('/profesor/SUB001/edit', ['email' => 'nou@example.com', 'remove_substitution' => '1']);
        $this->assertFalse($response->isSuccessful());
        $this->assertSame('TIT001', $substitute->fresh()->sustituye_a);
    }

    /** Un identificador inexistent retorna 404. */
    public function test_direccio_rep_404_si_el_professor_no_existix(): void
    {
        $this->actingAs($this->createProfesor('DIR001', 'direccion'), 'profesor')
            ->put('/profesor/ABSENT/edit', ['email' => 'nou@example.com', 'remove_substitution' => '1'])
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
    private function renderControl(Profesor $profesor): string
    {
        return view('perfil.partials.substitution', ['formulario' => new FormBuilder($profesor)])->render();
    }
}
