<?php

declare(strict_types=1);

namespace Intranet\Policies;

use Intranet\Entities\Profesor;
use Intranet\Entities\ItacaImportDraft;

/** Limita els esborranys web al tutor autenticat propietari. */
class ItacaImportDraftPolicy
{
    /** Només el perfil tutor pot entrar en l'assistent. */
    public function viewAny($user): bool
    {
        return $user instanceof Profesor && (int) $user->rol > 0
            && (int) $user->rol % (int) config('roles.rol.tutor') === 0;
    }

    /** El tutor només pot consultar el seu esborrany. */
    public function view($user, ItacaImportDraft $draft): bool
    {
        return $this->viewAny($user) && (string) $user->dni === (string) $draft->teacher_id;
    }

    /** Eliminar l'esborrany no dona accés a les estades d'altres tutors. */
    public function delete($user, ItacaImportDraft $draft): bool
    {
        return $this->view($user, $draft);
    }
}
