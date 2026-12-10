<?php

declare(strict_types=1);

namespace Intranet\Http\Controllers;

use Illuminate\Support\Facades\Gate;
use Intranet\Application\AlumnoFct\ItacaFeWebImportService;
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

    /** Publica la lectura amb el tutor de sessió i la contrasenya efímera d’ITACA. */
    public function open(#[\SensitiveParameter] StartItacaImportRequest $request, ItacaFeWebImportService $imports)
    {
        try {
            $imports->start($request->user(), (string) $request->input('password'));
        } finally {
            $request->request->remove('password');
        }
        return redirect()->route('itaca.import.index');
    }
}
