<?php

declare(strict_types=1);

namespace Intranet\Policies;

use Intranet\Entities\Profesor;
use Intranet\Entities\ItacaImportDraft;

/** Limita els esborranys al propietari i requerix el rol de cap per a importacions delegades. */
class ItacaImportDraftPolicy
{
    /** Els tutors i els caps de FCT poden entrar en l'assistent. */
    public function viewAny($user): bool
    {
        return $user instanceof Profesor && (int) $user->rol > 0
            && ((int) $user->rol % (int) config('roles.rol.tutor') === 0 || $this->canDelegate($user));
    }

    /** El cap de FCT pot operar per compte d'un altre professor. */
    public function canDelegate($user): bool
    {
        return $user instanceof Profesor && (int) $user->rol > 0
            && (int) $user->rol % (int) config('roles.rol.jefe_practicas') === 0;
    }

    /** El propietari conserva accés delegat només mentre siga cap de FCT. */
    public function view($user, ItacaImportDraft $draft): bool
    {
        return $this->viewAny($user) && (string) $user->dni === (string) $draft->teacher_id
            && (!$draft->target_teacher_id || (string) $draft->target_teacher_id === (string) $user->dni || $this->canDelegate($user));
    }

    /** Eliminar l'esborrany no dona accés a les estades d'altres tutors. */
    public function delete($user, ItacaImportDraft $draft): bool
    {
        return $this->view($user, $draft);
    }
}
