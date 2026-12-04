<?php

namespace Intranet\Services\School;

use Illuminate\Support\Facades\DB;
use Intranet\Application\Expediente\ExpedienteService;
use Intranet\Entities\Expediente;
use Intranet\Services\General\StateService;

/**
 * Fluxos d'expedients amb validació de l'estat d'origen sota bloqueig de fila.
 */
class ExpedienteWorkflowService
{
    private ?ExpedienteService $expedienteService = null;

    public function __construct(?ExpedienteService $expedienteService = null)
    {
        $this->expedienteService = $expedienteService;
    }

    private function expedients(): ExpedienteService
    {
        if ($this->expedienteService === null) {
            $this->expedienteService = app(ExpedienteService::class);
        }

        return $this->expedienteService;
    }

    /**
     * Autoritza en lot tots els expedients pendents (estat 1 -> 2).
     *
     * @return void
     */
    public function authorizePending(): void
    {
        foreach ($this->expedients()->pendingAuthorization() as $expediente) {
            $this->accept($expediente->id);
        }
    }

    /**
     * Inicialitza únicament un expedient no comunicat o rebutjat (estat 0).
     *
     * - Si és d'orientació, passa a estat 4.
     * - En cas contrari, passa a estat 1.
     *
     * @param int|string $id
     * @return bool
     */
    public function init(int|string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $expediente = Expediente::query()->lockForUpdate()->find($id);
            if (!$expediente || (int) $expediente->estado !== 0) {
                return false;
            }

            $staSrv = new StateService($expediente);
            if (($expediente->tipoExpediente->orientacion ?? 0) >= 1) {
                $grupo = $expediente->Alumno?->Grupo?->first()?->nombre;
                $mensaje = trim(($expediente->explicacion ?? '') . ($grupo ? ' .Grup ' . $grupo : ''));

                return $staSrv->putEstado(4, $mensaje) !== false;
            }

            return $staSrv->putEstado(1) !== false;
        });
    }

    /**
     * Autoritza únicament expedients pendents (1 -> 2).
     *
     * @return array{initial:int,final:int}|false
     */
    public function accept(int|string $id): array|false
    {
        return $this->transition($id, 1, 2);
    }

    /**
     * Desfà únicament una autorització vigent (2 -> 1).
     *
     * @return array{initial:int,final:int}|false
     */
    public function resign(int|string $id): array|false
    {
        return $this->transition($id, 2, 1);
    }

    /**
     * Rebutja únicament expedients pendents (1 -> 0).
     *
     * @return array{initial:int,final:int}|false
     */
    public function refuse(int|string $id, ?string $mensaje = null): array|false
    {
        return $this->transition($id, 1, 0, $mensaje);
    }

    /**
     * Comprova l'estat actual i aplica la transició en la mateixa transacció.
     *
     * @return array{initial:int,final:int}|false
     */
    private function transition(int|string $id, int $from, int $to, ?string $mensaje = null): array|false
    {
        return DB::transaction(function () use ($id, $from, $to, $mensaje): array|false {
            $expediente = Expediente::query()->lockForUpdate()->find($id);
            if (!$expediente || (int) $expediente->estado !== $from) {
                return false;
            }

            if ((new StateService($expediente))->putEstado($to, $mensaje) === false) {
                return false;
            }

            return ['initial' => $from, 'final' => $to];
        });
    }

    /**
     * Passa l'expedient a orientació tancada (estat 5) i fixa data de solució.
     *
     * @param int|string $id
     * @return bool
     */
    public function passToOrientation(int|string $id): bool
    {
        $expediente = $this->expedients()->find($id);
        if (!$expediente) {
            return false;
        }

        $staSrv = new StateService($expediente);
        $staSrv->putEstado(5);
        $expediente->fechasolucion = Hoy();
        $expediente->save();

        return true;
    }

    /**
     * Assigna professor acompanyant i passa l'expedient a estat 5.
     *
     * @param int|string $id
     * @param string|null $idAcompanyant
     * @return bool
     */
    public function assignCompanion(int|string $id, ?string $idAcompanyant): bool
    {
        $expediente = $this->expedients()->find($id);
        if (!$expediente) {
            return false;
        }

        $staSrv = new StateService($expediente);
        $expediente->idAcompanyant = $idAcompanyant;
        $expediente->fechasolucion = Hoy();
        $expediente->save();

        $name = $expediente->Acompanyant?->fullName ?? '';
        $staSrv->putEstado(5, "Assignat professor Acompanyant $name");

        return true;
    }
}
