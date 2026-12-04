<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use Intranet\Entities\Centro;
use RuntimeException;

/** Destí confirmable en memòria, actualitzat només després de transaccions pròpies. */
final class ItacaFeCentreDecision
{
    /** @var array<string, list<string>> Vincles instructor-centre guardats pel mateix lot. */
    public array $ownInstructorLinks = [];

    /** @param array<string, string|null> $expected Estat local mostrat abans de confirmar. */
    public function __construct(
        public array $expected,
        public readonly string $companyDocument,
        public readonly string $name,
        public readonly ?string $code,
        public readonly string $reason,
    ) {
    }

    /** Captura només la identitat i les dades del centre rellevants per a la decisió. */
    public static function snapshot(Centro $centre): array
    {
        $snapshot = [];
        foreach (['id', 'idEmpresa', 'nombre', 'direccion', 'localidad', 'itacaCode'] as $field) {
            $snapshot[$field] = $centre->getAttribute($field) === null ? null : (string) $centre->getAttribute($field);
        }
        return $snapshot;
    }

    /** Impedix canviar de destí o renomenar sobre un estat no confirmat. */
    public function validate(Centro $centre, ItacaFePlacement $placement): void
    {
        if ($this->expected !== self::snapshot($centre)
            || $this->companyDocument !== $placement->companyDocument()
            || $this->name !== $placement->centreTreball || $this->code !== $placement->codiCentre) {
            throw new RuntimeException('El pla del centre ha canviat; cal tornar a previsualitzar i confirmar.');
        }
    }
}
