<?php

declare(strict_types=1);

namespace Intranet\Policies;

use Intranet\Entities\ItacaImportRun;

/** Protegix tant el progrés com les respostes del procés del tutor. */
class ItacaImportRunPolicy
{
    /** Requerix el mateix perfil que els esborranys. */
    public function viewAny($user): bool
    {
        return (new ItacaImportDraftPolicy())->viewAny($user);
    }

    /** Cada procés pertany exclusivament al professor autenticat. */
    public function view($user, ItacaImportRun $run): bool
    {
        return $this->viewAny($user) && (string) $user->dni === (string) $run->teacher_id;
    }
}
