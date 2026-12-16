<?php

declare(strict_types=1);

namespace Intranet\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Intranet\Entities\ItacaImportDraft;

/** Valida les credencials efímeres i la confirmació del destinatari en importacions delegades. */
class StartItacaImportRequest extends FormRequest
{
    /** Requerix un tutor o cap de FCT en la sessió actual. */
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', ItacaImportDraft::class) ?? false;
    }

    /** Només l'operació d'importació es desvia cap a ITACA. */
    public function rules(): array
    {
        $delegated = filled($this->input('target_teacher_id'))
            && mb_strtoupper(trim((string) $this->input('target_teacher_id'))) !== (string) $this->user()->dni;
        return [
            'accion' => 'required|in:importa',
            'password' => 'required|string',
            'target_teacher_id' => 'nullable|string|max:10',
            'confirm_target' => $delegated ? 'required|accepted' : 'nullable',
        ];
    }

    /** Missatges del nou formulari en valencià. */
    public function messages(): array
    {
        return [
            'target_teacher_id.string' => 'El DNI del professor destinatari ha de ser un text.',
            'target_teacher_id.max' => 'El DNI del professor destinatari no pot superar els 10 caràcters.',
            'confirm_target.required' => 'Cal confirmar el professor destinatari abans de començar.',
            'confirm_target.accepted' => 'Cal confirmar el professor destinatari abans de començar.',
        ];
    }

}
