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
    /** Mostra l'assistent al tutor o cap de FCT autenticat. */
    public function index()
    {
        Gate::authorize('viewAny', ItacaImportDraft::class);
        return view('fct.itaca-import');
    }

    /** Publica la lectura amb les credencials de sessió i el destinatari local validat. */
    public function open(#[\SensitiveParameter] StartItacaImportRequest $request, ItacaFeWebImportService $imports)
    {
        try {
            $imports->start($request->user(), (string) $request->input('password'), $request->input('target_teacher_id'));
        } finally {
            $request->request->remove('password');
        }
        return redirect()->route('itaca.import.index');
    }
}
