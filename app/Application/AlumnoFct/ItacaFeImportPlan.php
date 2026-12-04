<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

/** Pla del lot: destins visibles, decisions compartides i conflictes abans de confirmar. */
final class ItacaFeImportPlan
{
    /** @var list<array{record: ItacaFctImportRecord, key: string, detail: array<string, mixed>}> */
    public array $entries = [];

    /** Usa el mateix servei per comprovar i persistir cada estada. */
    public function __construct(private ItacaFeImportService $imports)
    {
    }

    /** Construeix el pla en memòria i consulta els candidats sense guardar cap dada. */
    public function prepare(array $records, callable $choose): void
    {
        $this->entries = [];
        $seen = $choices = [];
        foreach ($records as $record) {
            foreach ($record->estades as $placement) {
                $single = $record->withPlacements([$placement]);
                $key = $record->identityKey($placement);
                if (isset($seen[$key])) {
                    $detail = $this->entries[$seen[$key]]['detail'];
                    $detail['estat'] = 'existent';
                    $detail['motiu'] = 'Repetida en esta lectura';
                    $detail['decisio'] = null;
                } else {
                    $check = $this->imports->preview($single);
                    $detail = $check->detalls[$key];
                    if ($detail['candidats'] !== []) {
                        $source = $placement->companyDocument().'|'.($placement->codiCentre
                            ?? ItacaFeCentreResolver::text($placement->centreTreball));
                        if (!array_key_exists($source, $choices)) {
                            $choices[$source] = $choose($detail);
                        }
                        if ($choices[$source] !== null) {
                            $check = $this->imports->preview($single, [$key => (string) $choices[$source]]);
                            $detail = $check->detalls[$key];
                        } else {
                            $detail['motiu'] = 'Centre pendent de selecció; estada omesa.';
                        }
                    }
                    if ($detail['estat'] === 'importable') {
                        $seen[$key] = count($this->entries);
                    }
                }
                $this->entries[] = ['record' => $single, 'key' => $key, 'detail' => $detail];
            }
        }
        $this->reconcile();
    }

    /** Compartix decisions coherents i deixa pendents tots els destins contradictoris. */
    private function reconcile(): void
    {
        $groups = [];
        foreach ($this->entries as $index => $entry) {
            $detail = $entry['detail'];
            if ($detail['estat'] !== 'importable') {
                continue;
            }
            $target = $detail['id_centre'] === null
                ? 'nou|'.$detail['cif'].'|'.($detail['codi'] ?? ItacaFeCentreResolver::text($detail['centre_itaca']))
                : 'local|'.$detail['id_centre'];
            $groups[$target][] = $index;
            if ($detail['codi'] !== null) {
                $groups['origen|'.$detail['cif'].'|'.$detail['codi']][] = $index;
            }
        }
        $conflicts = [];
        foreach ($groups as $indexes) {
            $decision = $this->entries[$indexes[0]]['detail']['decisio'];
            $conflict = false;
            foreach ($indexes as $index) {
                $other = $this->entries[$index]['detail']['decisio'];
                if ($other->name !== $decision->name || $other->code !== $decision->code
                    || $other->expected !== $decision->expected) {
                    $conflict = true;
                }
            }
            if ($conflict) {
                foreach ($indexes as $index) {
                    $conflicts[$index] = true;
                }
            } else {
                foreach ($indexes as $index) {
                    $this->entries[$index]['detail']['decisio'] = $decision;
                }
            }
        }
        do {
            $before = count($conflicts);
            foreach ($groups as $indexes) {
                if (array_intersect($indexes, array_keys($conflicts)) !== []) {
                    foreach ($indexes as $index) {
                        $conflicts[$index] = true;
                    }
                }
            }
        } while (count($conflicts) !== $before);
        foreach (array_keys($conflicts) as $index) {
            $this->entries[$index]['detail']['estat'] = 'pendent';
            $this->entries[$index]['detail']['motiu'] = 'Decisions contradictòries sobre el mateix centre o codi ITACA; cal revisar-les.';
            $this->entries[$index]['detail']['decisio'] = null;
        }
        $first = [];
        foreach ($this->entries as &$entry) {
            if (isset($first[$entry['key']]) && $entry['detail']['motiu'] === 'Repetida en esta lectura'
                && $first[$entry['key']]['estat'] === 'pendent') {
                $entry['detail']['estat'] = 'pendent';
                $entry['detail']['motiu'] = $first[$entry['key']]['motiu'];
            }
            $first[$entry['key']] ??= $entry['detail'];
        }
        unset($entry);
    }

    /** @return array{importable: int, existent: int, pendent: int} */
    public function totals(): array
    {
        $totals = ['importable' => 0, 'existent' => 0, 'pendent' => 0];
        foreach ($this->entries as $entry) {
            $totals[$entry['detail']['estat']]++;
        }
        return $totals;
    }

    /** Persistix únicament estades confirmades; manté les omeses sense tornar a resoldre-les. */
    public function import(string $teacherId): ItacaFeImportResult
    {
        $result = new ItacaFeImportResult();
        foreach ($this->entries as $entry) {
            $detail = $entry['detail'];
            if ($detail['estat'] === 'pendent') {
                $result->addPending($detail['motiu']);
                continue;
            }
            if ($detail['estat'] === 'existent') {
                $source = $result->detalls[$entry['key']] ?? null;
                if ($detail['motiu'] === 'Repetida en esta lectura' && $source !== null && $source['estat'] === 'pendent') {
                    $result->addPending($source['motiu']);
                } else {
                    $result->existents++;
                }
                continue;
            }
            $saved = $this->imports->import($entry['record'], $teacherId, [$entry['key'] => $detail['decisio']]);
            if ($saved->creades > 0) {
                $this->advanceOwnChanges($detail['decisio'], $entry['record']->estades[0]->nifInstructor);
            }
            $result->creades += $saved->creades;
            $result->existents += $saved->existents;
            foreach ($saved->avisos() as $warning) {
                $result->addPending($warning);
            }
            $result->detalls = array_replace($result->detalls, $saved->detalls);
        }
        return $result;
    }

    /** Actualitza només l'estat que ha canviat per transaccions reeixides del mateix lot. */
    private function advanceOwnChanges(ItacaFeCentreDecision $saved, string $instructor): void
    {
        foreach ($this->entries as $entry) {
            $decision = $entry['detail']['decisio'];
            if (!$decision instanceof ItacaFeCentreDecision || $decision->companyDocument !== $saved->companyDocument) {
                continue;
            }
            if ($decision->expected['id'] === null && $decision->expected['idEmpresa'] === null) {
                $decision->expected['idEmpresa'] = $saved->expected['idEmpresa'];
            }
            $document = ItacaFePlacement::document($instructor);
            $decision->ownInstructorLinks[$document] = array_values(array_unique([
                ...($decision->ownInstructorLinks[$document] ?? []), $saved->expected['id'],
            ]));
        }
    }
}
