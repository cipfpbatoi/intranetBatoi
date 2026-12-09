<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Contracte normalitzat d'una FE d'ITACA i de les seues estades.
 *
 * Una FE pot contindre més d'una estada en empresa. Esta classe no depén de
 * Selenium ni d'Eloquent perquè el lector i la persistència siguen separats.
 */
final class ItacaFctImportRecord
{
    /** @param list<ItacaFePlacement> $estades */
    private function __construct(
        public readonly string $nia,
        public readonly string $cicle,
        public readonly string $dataInici,
        public readonly string $dataFi,
        public readonly string $tipus,
        public readonly bool $autoritzacio,
        public readonly int $horesPrevistes,
        public readonly ?string $confirmacio,
        public readonly ?int $horesRealitzades,
        public readonly array $estades,
        public readonly ?string $localCycleId = null,
    ) {
    }

    /** @param array<string, mixed> $source */
    public static function fromItaca(array $source): self
    {
        $estades = $source['estades'] ?? null;
        if (!is_array($estades) || $estades === []) {
            throw new InvalidArgumentException("La FE d'ITACA ha de tindre almenys una estada.");
        }

        return new self(
            self::requiredText($source, 'nia'),
            self::requiredText($source, 'cicle'),
            self::normalizeDate($source, 'data_inici'),
            self::normalizeDate($source, 'data_fi'),
            self::requiredText($source, 'tipus'),
            self::requiresAuthorization($source),
            self::normalizeHours($source, 'hores_previstes'),
            self::optionalText($source, 'confirmacio'),
            self::optionalHours($source, 'hores_realitzades'),
            array_map(
                static fn (mixed $estada): ItacaFePlacement => ItacaFePlacement::fromItaca(
                    is_array($estada) ? $estada : []
                ),
                array_values($estades)
            ),
        );
    }

    /** Exportació explícita sense sessions, decisions de centre ni objectes serialitzats. */
    public function toDraft(): array
    {
        return [
            'nia' => $this->nia, 'cicle' => $this->cicle, 'data_inici' => $this->dataInici,
            'data_fi' => $this->dataFi, 'tipus' => $this->tipus, 'autoritzacio' => $this->autoritzacio,
            'hores_previstes' => $this->horesPrevistes, 'confirmacio' => $this->confirmacio,
            'hores_realitzades' => $this->horesRealitzades, 'local_cycle_id' => $this->localCycleId,
            'estades' => array_map(fn (ItacaFePlacement $placement) => $placement->toDraft(), $this->estades),
        ];
    }

    /** Reconstruïx el contracte normalitzat d'una lectura local versionada. */
    public static function fromDraft(array $source): self
    {
        if (!is_bool($source['autoritzacio'] ?? null)) {
            throw new InvalidArgumentException('Autorització d’esborrany no vàlida.');
        }
        $record = self::fromItaca(array_replace($source, [
            'autoritzacio' => $source['autoritzacio'] ? 'REQUERIDA' : 'NO REQUERIDA',
        ]));
        $record = $record->withPlacements(array_map(
            fn (array $placement) => ItacaFePlacement::fromDraft($placement), $source['estades']
        ));
        $cycle = $source['local_cycle_id'] ?? null;
        return $cycle === null ? $record : $record->withLocalCycle((string) $cycle);
    }

    /** Retorna una clau idempotent per a una estada concreta. */
    public function identityKey(ItacaFePlacement $estada): string
    {
        return 'itaca-fe:' . hash('sha256', implode("\x1F", [
            $this->nia,
            self::keyText($this->cicle),
            self::keyText($estada->cifEmpresa),
            self::keyText($estada->centreTreball),
            self::keyText($estada->nifInstructor),
            $estada->dataInici,
            $estada->dataFi,
            self::keyText($this->tipus),
            (string) $estada->hores,
        ]));
    }

    /** Incorpora fitxes ampliades mantenint les dades de la FE ja normalitzades. */
    public function withPlacements(array $estades): self
    {
        return new self(
            $this->nia, $this->cicle, $this->dataInici, $this->dataFi, $this->tipus,
            $this->autoritzacio, $this->horesPrevistes, $this->confirmacio,
            $this->horesRealitzades, $estades, $this->localCycleId,
        );
    }

    /** Fixa el destí local sense alterar l'origen ni la clau idempotent. */
    public function withLocalCycle(string $id): self
    {
        return new self(
            $this->nia, $this->cicle, $this->dataInici, $this->dataFi, $this->tipus,
            $this->autoritzacio, $this->horesPrevistes, $this->confirmacio,
            $this->horesRealitzades, $this->estades, $id,
        );
    }

    /** @param array<string, mixed> $source */
    private static function requiredText(array $source, string $field): string
    {
        $value = self::optionalText($source, $field);
        if ($value === null) {
            throw new InvalidArgumentException("Falta el camp obligatori d'ITACA: $field.");
        }

        return $value;
    }

    /** @param array<string, mixed> $source */
    private static function optionalText(array $source, string $field): ?string
    {
        $value = trim((string) ($source[$field] ?? ''));

        return $value === '' ? null : preg_replace('/\s+/u', ' ', $value);
    }

    /** @param array<string, mixed> $source */
    private static function normalizeDate(array $source, string $field): string
    {
        $value = self::requiredText($source, $field);
        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        throw new InvalidArgumentException("La data d'ITACA no és vàlida: $field.");
    }

    /** Indica si cal autorització, no si està aprovada en ITACA. */
    private static function requiresAuthorization(array $source): bool
    {
        return mb_strtolower(self::requiredText($source, 'autoritzacio'), 'UTF-8') !== 'no requerida';
    }

    /** @param array<string, mixed> $source */
    private static function normalizeHours(array $source, string $field): int
    {
        $value = self::requiredText($source, $field);
        $value = preg_replace('/[.]0+$/', '', $value) ?? $value;
        if (!ctype_digit($value) || (int) $value <= 0) {
            throw new InvalidArgumentException("Les hores d'ITACA no són vàlides: $field.");
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $source */
    private static function optionalHours(array $source, string $field): ?int
    {
        return self::optionalText($source, $field) === null ? null : self::normalizeHours($source, $field);
    }

    private static function keyText(string $value): string
    {
        return mb_strtolower(trim($value), 'UTF-8');
    }
}
