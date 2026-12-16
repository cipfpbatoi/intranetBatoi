<?php

declare(strict_types=1);

namespace Intranet\Policies;

use Intranet\Entities\ItacaImportRun;

/** Protegix el procés del propietari i revalida el rol de cap en importacions delegades. */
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
        return $this->viewAny($user) && (string) $user->dni === (string) $run->teacher_id
            && (!$run->target_teacher_id || (string) $run->target_teacher_id === (string) $user->dni
                || (new ItacaImportDraftPolicy())->canDelegate($user));
    }
}
