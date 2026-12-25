<?php

declare(strict_types=1);

namespace Intranet\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Intranet\Application\Horario\HorarisExport;

/** Exporta dades lectives del centre al seu connector local. */
final class HorarisExportController
{
    /** Retorna una instantània del curs vigent amb una credencial pròpia de lectura. */
    public function __invoke(Request $request, HorarisExport $export): JsonResponse
    {
        $token = (string) config('services.horaris_export.token');
        abort_if(strlen($token) < 32, 404);
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401);

        $validated = $request->validate([
            'center_code' => ['required', 'string', 'max:32'],
            'academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/'],
        ]);
        $center = (string) config('contacto.codi');
        $year = curso();
        abort_unless($center !== '' && $center === $validated['center_code'], 409, 'El codi de centre no coincidix.');
        abort_unless($year === $validated['academic_year'], 409, 'La intranet només exporta el seu curs vigent.');

        return response()->json($export->read($center, $year))->header('Cache-Control', 'no-store');
    }
}
