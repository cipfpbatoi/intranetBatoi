<?php

declare(strict_types=1);

namespace Intranet\Application\Horario;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Projecta una instantània lectiva amb els camps requerits pel connector. */
final class HorarisExport
{
    /** @return array<string, mixed> */
    public function read(string $center, string $academicYear): array
    {
        return DB::transaction(function () use ($center, $academicYear): array {
            $latestTemplate = DB::table('horarios')->max('plantilla');
            $template = $latestTemplate === null ? null : (int) $latestTemplate;
            $teaching = DB::table('horarios')
                ->whereNotNull('modulo')->where('modulo', '<>', '')
                ->whereNotNull('idGrupo')->where('idGrupo', '<>', '')
                ->where(fn ($query) => $query->whereNull('ocupacion')->orWhere('ocupacion', ''));
            $sessions = $template === null ? collect() : $teaching
                ->where('plantilla', $template)
                ->leftJoin('horas', 'horas.codigo', '=', 'horarios.sesion_orden')
                ->orderBy('horarios.id')
                ->get([
                    'horarios.idProfesor as teacher_id', 'horarios.idGrupo as group_code', 'horarios.modulo as module_code',
                    'horarios.dia_semana as day', 'horarios.sesion_orden as slot_order',
                    'horas.hora_ini as starts_at', 'horas.hora_fin as ends_at',
                ]);

            return [
                'schema' => 'horaris-intranet-1',
                'center_code' => $center,
                'academic_year' => $academicYear,
                'template' => $template,
                'departments' => DB::table('departamentos')->orderBy('id')
                    ->get(['id', 'depcurt as code', 'vliteral as name']),
                'teachers' => $this->teachers($sessions),
                'cycles' => DB::table('ciclos')->orderBy('id')
                    ->get(['id', 'ciclo as code', 'vliteral as name', 'normativa as plan', 'departamento as department_id']),
                'groups' => DB::table('grupos')->orderBy('codigo')
                    ->get(['codigo as code', 'nombre as name', 'idCiclo as cycle_id', 'curso as level', 'turno as shift']),
                'modules' => DB::table('modulo_grupos')
                    ->join('modulo_ciclos', 'modulo_ciclos.id', '=', 'modulo_grupos.idModuloCiclo')
                    ->join('modulos', 'modulos.codigo', '=', 'modulo_ciclos.idModulo')
                    ->orderBy('modulo_grupos.id')
                    ->get([
                        'modulo_grupos.id', 'modulo_grupos.idGrupo as group_code', 'modulos.codigo as code',
                        'modulos.vliteral as name', 'modulo_ciclos.idDepartamento as department_id',
                    ]),
                'sessions' => $sessions,
            ];
        });
    }

    /** Inclou la dotació i les persones referenciades per una substitució o una sessió. */
    private function teachers(Collection $sessions): Collection
    {
        $rows = DB::table('profesores')->orderBy('dni')->get([
            'dni', 'nombre', 'apellido1', 'apellido2', 'sustituye_a', 'departamento', 'activo', 'especialitat',
        ])->keyBy(fn ($row): string => trim($row->dni));
        $initial = $rows->filter(fn ($row): bool => (bool) $row->activo)->keys()
            ->concat($sessions->pluck('teacher_id'))->unique()->values();
        $teachers = collect();
        foreach ($initial as $id) {
            $id = trim((string) $id);
            while ($id !== '' && $rows->has($id) && ! $teachers->has($id)) {
                $row = $rows->get($id);
                $target = trim((string) $row->sustituye_a);
                $teachers->put($id, [
                    'id' => $id,
                    'name' => trim(implode(' ', array_filter([$row->nombre, $row->apellido1, $row->apellido2]))),
                    'department_id' => $row->departamento,
                    'substitutes_id' => $target === '' ? null : $target,
                    'specialty' => trim((string) $row->especialitat),
                    'active' => (bool) $row->activo,
                ]);
                $id = $target;
            }
        }

        return $teachers->values();
    }
}
