<?php

declare(strict_types=1);

namespace Intranet\Policies;

use Intranet\Entities\Profesor;
use Intranet\Entities\ItacaImportDraft;

/** Separa la consulta de l'iniciador i les decisions del tutor destinatari. */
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
        return $this->confirm($user, $draft)
            || ($this->viewAny($user) && (string) $user->dni === (string) $draft->teacher_id && $this->canDelegate($user));
    }

    /** Només el destinatari pot reprendre i decidir sobre una lectura completa. */
    public function confirm($user, ItacaImportDraft $draft): bool
    {
        return $this->viewAny($user)
            && (string) $user->dni === (string) ($draft->target_teacher_id ?: $draft->teacher_id);
    }

    /** El tutor destinatari controla també l'eliminació de la seua lectura pendent. */
    public function delete($user, ItacaImportDraft $draft): bool
    {
        return $this->confirm($user, $draft);
    }
}
