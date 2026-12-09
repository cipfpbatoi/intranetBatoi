<?php

declare(strict_types=1);

namespace Intranet\Http\Controllers;

use Illuminate\Support\Facades\Gate;
use Intranet\Entities\ItacaImportDraft;
use Intranet\Http\Requests\StartItacaImportRequest;

/** Punt d'entrada del flux ITACA des de la pantalla d'alumnat FCT. */
class ItacaImportController extends Controller
{
    /** Mostra l'assistent només al tutor autenticat. */
    public function index()
    {
        Gate::authorize('viewAny', ItacaImportDraft::class);
        return view('fct.itaca-import');
    }

    /** L'opció d'importació del modal no requerix ni transmet una contrasenya SAO. */
    public function open(StartItacaImportRequest $request)
    {
        return redirect()->route('itaca.import.index');
    }
}
