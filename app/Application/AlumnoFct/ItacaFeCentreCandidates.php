<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use RuntimeException;

/** Interromp la resolució automàtica perquè cal triar un centre candidat. */
final class ItacaFeCentreCandidates extends RuntimeException
{
    /** @param list<array<string, mixed>> $candidates Centres de la mateixa empresa. */
    public function __construct(public readonly array $candidates)
    {
        parent::__construct('Cal seleccionar un centre candidat o deixar l’estada pendent.');
    }
}
