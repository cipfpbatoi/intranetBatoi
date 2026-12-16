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

    /**
     * Confirma cada estada i conserva el progrés exacte en aturades i errors tècnics.
     *
     * @param callable(array): string $confirm Decisió manual sobre l'estada revalidada.
     * @param callable(string, string): void|null $progress Estat orientatiu després de cada decisió.
     */
    public function import(string $teacherId, callable $confirm, ?callable $progress = null): ItacaFeImportResult
    {
        $result = new ItacaFeImportResult();
        $outcomes = [];
        foreach ($this->entries as $index => $entry) {
            $counts = [$result->creades, $result->existents, $result->pendents, $result->omeses, $result->desconegudes];
            (function () use ($teacherId, $confirm, $result, &$outcomes, $entry, $index): void {
                $detail = $entry['detail'];
                $key = $entry['key'];
                if ($detail['estat'] === 'pendent') {
                    $result->addPending($detail['motiu']);
                    return;
                }
                if ($detail['estat'] === 'existent') {
                    if (($outcomes[$key] ?? null) === 'omesa') {
                        $result->omeses++;
                    } elseif (($outcomes[$key] ?? null) === 'pendent') {
                        $result->addPending($result->detalls[$key]['motiu']);
                    } else {
                        $result->existents++;
                    }
                    return;
                }
                $stage = 'confirmacio_estada';
                $saved = null;
                $before = null;
                try {
                    // Revalida abans de preguntar, inclosos els canvis del mateix lot.
                    $stage = 'revalidar_estada';
                    $check = $this->imports->preview($entry['record'], [$key => $detail['decisio']]);
                    if ($check->pendents > 0) {
                        $result->addPending($check->detalls[$key]['motiu']);
                        $result->detalls[$key] = $check->detalls[$key];
                        $outcomes[$key] = 'pendent';
                        return;
                    }
                    if ($check->existents > 0) {
                        $result->existents++;
                        $outcomes[$key] = 'guardada';
                        return;
                    }
                    $detail = array_replace($check->detalls[$key], ['decisio' => $detail['decisio']]);
                    $stage = 'confirmacio_estada';
                    $choice = $confirm($detail);
                    if ($choice === 'aturar') {
                        $result->aturada = true;
                        $result->noProcessades = count($this->entries) - $index;
                        return;
                    }
                    if ($choice !== 'importar') {
                        $result->omeses++;
                        $outcomes[$key] = 'omesa';
                        return;
                    }
                    $stage = 'comprovar_estada';
                    $before = \Intranet\Entities\AlumnoFct::where('itacaImportKey', $key)->exists();
                    $stage = 'persistencia_estada';
                    $saved = $this->imports->import($entry['record'], $teacherId, [$key => $detail['decisio']]);
                    $result->creades += $saved->creades;
                    $result->existents += $saved->existents;
                    foreach ($saved->avisos() as $warning) {
                        $result->addPending($warning);
                    }
                    $result->detalls = array_replace($result->detalls, $saved->detalls);
                    $outcomes[$key] = $saved->pendents > 0 ? 'pendent' : 'guardada';
                    $stage = 'actualitzar_pla';
                    if ($saved->creades > 0) {
                        $this->advanceOwnChanges($detail['decisio'], $entry['record']->estades[0]->nifInstructor);
                    }
                } catch (\Throwable $exception) {
                    $result->error = $exception;
                    $result->errorStage = $stage === 'persistencia_estada' ? $this->imports->stage : $stage;
                    $result->noProcessades = count($this->entries) - $index - 1;
                    if ($saved === null) {
                        // Una excepció posterior al commit no implica que s'haja desfet l'estada.
                        try {
                            $exists = \Intranet\Entities\AlumnoFct::where('itacaImportKey', $key)->exists();
                            if ($exists && $before === false) {
                                $result->creades++;
                            } elseif ($exists) {
                                $result->existents++;
                            } else {
                                $result->addPending('Estada no guardada per un error tècnic.');
                            }
                        } catch (\Throwable) {
                            $result->desconegudes++;
                        }
                    }
                    return;
                }
            })();
            $state = match (true) {
                $result->creades > $counts[0] => 'creada',
                $result->existents > $counts[1] => 'existent',
                $result->pendents > $counts[2] => 'pendent',
                $result->omeses > $counts[3] => 'omesa',
                $result->desconegudes > $counts[4] => 'desconeguda',
                default => 'no_processada',
            };
            if ($progress !== null) {
                try {
                    $progress($entry['key'], $state);
                } catch (\Throwable $exception) {
                    if ($result->error === null) {
                        $result->error = $exception;
                        $result->errorStage = 'guardar_esborrany';
                        $result->noProcessades = count($this->entries) - $index - 1;
                    }
                }
            }
            if ($result->aturada || $result->error !== null) {
                break;
            }
        }
        return $result;
    }

    /** Exporta el pla privat sense serialització PHP per conservar el destí mostrat entre peticions. */
    public function toReview(): array
    {
        return array_map(function (array $entry): array {
            $detail = $entry['detail'];
            $decision = $detail['decisio'];
            $detail['decisio'] = $decision === null ? null : [
                'expected' => $decision->expected, 'company' => $decision->companyDocument,
                'name' => $decision->name, 'code' => $decision->code, 'reason' => $decision->reason,
                'links' => $decision->ownInstructorLinks,
            ];
            return ['record' => $entry['record']->toDraft(), 'key' => $entry['key'], 'detail' => $detail];
        }, $this->entries);
    }

    /** Restaura només un pla intern i compartix decisions coherents del mateix lot. */
    public function restoreReview(array $entries): void
    {
        $decisions = [];
        $this->entries = [];
        foreach ($entries as $entry) {
            $record = ItacaFctImportRecord::fromDraft($entry['record']);
            $detail = $entry['detail'];
            if ($detail['decisio'] !== null) {
                $data = $detail['decisio'];
                $identity = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
                if (!isset($decisions[$identity])) {
                    $decision = new ItacaFeCentreDecision($data['expected'], $data['company'], $data['name'], $data['code'], $data['reason']);
                    $decision->ownInstructorLinks = $data['links'];
                    $decisions[$identity] = $decision;
                }
                $detail['decisio'] = $decisions[$identity];
            }
            $this->entries[] = ['record' => $record, 'key' => $entry['key'], 'detail' => $detail];
        }
    }

    /** Una acció web autoritza una única estada i propaga només els canvis reeixits al lot. */
    public function decideOne(string $teacherId, string $key, string $choice): ItacaFeImportResult
    {
        $single = clone $this;
        $single->entries = array_values(array_filter($this->entries, fn ($entry) => $entry['key'] === $key));
        $single->entries = array_slice($single->entries, 0, 1);
        if ($single->entries === []) {
            throw new \RuntimeException('L’estada no pertany al pla mostrat.');
        }
        $result = $single->import($teacherId, fn () => $choice);
        if ($result->creades > 0 && $result->error === null) {
            $entry = $single->entries[0];
            $this->advanceOwnChanges($entry['detail']['decisio'], $entry['record']->estades[0]->nifInstructor);
        }
        return $result;
    }

    /** Actualitza el detall visible després dels canvis propis sense desviar decisions confirmades. */
    public function refreshReview(array $states): array
    {
        foreach ($this->entries as &$entry) {
            $key = $entry['key'];
            if (($states[$key] ?? null) !== 'per_confirmar') {
                continue;
            }
            $decision = $entry['detail']['decisio'];
            $check = $this->imports->preview($entry['record'], [$key => $decision]);
            $entry['detail'] = array_replace($check->detalls[$key], ['decisio' => $decision]);
            if ($check->pendents > 0) {
                $states[$key] = 'pendent';
            } elseif ($check->existents > 0) {
                $states[$key] = 'existent';
            }
        }
        unset($entry);
        return $states;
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
