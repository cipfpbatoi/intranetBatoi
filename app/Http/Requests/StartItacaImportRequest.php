<?php

declare(strict_types=1);

namespace Intranet\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Intranet\Entities\ItacaImportDraft;

/** Valida l'entrada des del modal amb contrasenya efímera i identitat de la sessió. */
class StartItacaImportRequest extends FormRequest
{
    /** Requerix el tutor de la sessió actual. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', ItacaImportDraft::class) ?? false;
    }

    /** Només l'operació d'importació es desvia cap a ITACA. */
    public function rules(): array
    {
        return ['accion' => 'required|in:importa', 'password' => 'required|string'];
    }
}
