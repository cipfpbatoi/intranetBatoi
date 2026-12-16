<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Intranet\Entities\Ciclo;
use Intranet\Entities\ItacaCycleMapping;
use RuntimeException;

/** Resol cicles sense aproximar noms ni eliminar la normativa d'ITACA. */
final class ItacaFeCycleResolver
{
    /** Normalitza només majúscules i espais, conservant accents i normativa. */
    public static function key(string $name): string
    {
        return hash('sha256', Str::upper(preg_replace('/\s+/u', ' ', trim($name)) ?? $name));
    }

    /** Retorna el destí segur o el motiu pel qual cal una selecció explícita. */
    public function resolve(string $name): array
    {
        $matches = Ciclo::query()->where(function ($query) use ($name): void {
            $query->where('ciclo', $name)->orWhere('cliteral', $name)->orWhere('vliteral', $name);
        })->limit(2)->get();
        $mapping = Schema::hasTable('itaca_cycle_mappings')
            ? ItacaCycleMapping::where('source_key', self::key($name))->first() : null;
        $cycle = $mapping === null ? null : Ciclo::find($mapping->cycle_id);
        $reason = null;
        if ($mapping !== null) {
            if ($cycle === null) {
                $reason = 'El cicle de l’equivalència guardada ja no existix.';
            } elseif ($matches->isNotEmpty() && ($matches->count() !== 1 || (string) $matches->first()->id !== (string) $cycle->id)) {
                $reason = 'L’equivalència guardada contradiu la coincidència local.';
            }
        } elseif ($matches->count() === 1) {
            $cycle = $matches->first();
        } else {
            $reason = $matches->isEmpty()
                ? "No s'ha trobat el cicle d'ITACA {$name} per codi ni descripció en castellà o valencià."
                : "El cicle d'ITACA {$name} coincidix amb diversos cicles locals; cal revisar-lo.";
        }
        return ['cycle' => $reason === null ? $cycle : null, 'reason' => $reason, 'mapping' => $mapping,
            'unmatched' => $mapping === null && $matches->isEmpty()];
    }

    /** Deduïx només correspondències absents a partir de l'únic cicle del tutor destinatari. */
    public function resolveForTutor(string $name, array $allowed): array
    {
        $resolution = $this->resolve($name);
        $ids = array_values(array_unique(array_map('strval', $allowed)));
        if (!$resolution['unmatched'] || count($ids) !== 1 || Ciclo::find($ids[0]) === null) {
            return $resolution;
        }

        // La clau única evita substituir una equivalència creada per una altra execució.
        ItacaCycleMapping::query()->insertOrIgnore([
            'source_key' => self::key($name), 'source_name' => $name, 'cycle_id' => $ids[0],
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->resolve($name);
    }

    /** Guarda únicament una selecció confirmada i amb destí encara existent. */
    public function remember(string $name, string $id): void
    {
        if (Ciclo::find($id) === null) {
            throw new RuntimeException('El cicle seleccionat ja no existix.');
        }
        ItacaCycleMapping::updateOrCreate(['source_key' => self::key($name)], [
            'source_name' => $name, 'cycle_id' => $id,
        ]);
    }
}
