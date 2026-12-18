<?php

namespace Intranet\Http\Controllers\Direccion\Actividad;

use Intranet\Entities\Actividad;
use Intranet\Http\Controllers\Controller;
use Intranet\Services\Calendar\ActividadCalendarSyncService;
use Intranet\Services\General\StateService;

/**
 * Autorització massiva d'activitats des del panell de Direcció.
 */
class AuthorizeController extends Controller
{
    /**
     * Autoritza totes les activitats pendents i sincronitza el calendari.
     *
     * Publica cada activitat pendent (estat 1) al calendari extern abans
     * d'aplicar el canvi d'estat massiu a autoritzada (estat 2).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function __invoke()
    {
        $this->authorize('create', Actividad::class);

        $activitats = Actividad::where('estado', 1)->get();

        $syncService = app(ActividadCalendarSyncService::class);

        foreach ($activitats as $activitat) {
            $syncService->sync($activitat);
        }

        StateService::makeAll($activitats, 2);

        return back();
    }
}
