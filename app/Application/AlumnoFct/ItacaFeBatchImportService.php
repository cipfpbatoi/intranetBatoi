<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intranet\Application\Grupo\GrupoService;
use Intranet\Entities\AlumnoFct;
use Intranet\Entities\Ciclo;
use Intranet\Entities\ItacaImportDraft;
use Intranet\Entities\ItacaImportRun;
use Intranet\Entities\Profesor;
use Intranet\Policies\ItacaImportDraftPolicy;
use Intranet\Sao\ItacaFeReader;
use Intranet\Services\Automation\ItacaSessionService;
use Throwable;

/** Prepara lectures completes per tutor; mai confirma ni crea dades definitives de FCT. */
class ItacaFeBatchImportService
{
    /** Límit de la passada; la reserva inclou marge per al tancament del navegador. */
    private const MAX_SECONDS = 21600;

    /** Reutilitza les fronteres d'accés, permisos i esborranys del flux web. */
    public function __construct(
        private readonly ItacaSessionService $sessions,
        private readonly ItacaFeWebImportService $web,
        private readonly ItacaFeImportDraftService $drafts,
        private readonly GrupoService $groups,
    ) {
    }

    /** Valida sense efectes o executa una única sessió de lectura seqüencial. */
    public function run(?string $onlyTutor = null, bool $checkOnly = false): array
    {
        $this->web->checkSchema();
        $this->require(Schema::hasTable('notifications'), 'Falta la taula de notificacions.');
        $this->require(filled(config('itaca.batch_dni')) && is_string(config('itaca.batch_password'))
            && config('itaca.batch_password') !== '', 'Cal configurar ITACA_BATCH_DNI i ITACA_BATCH_PASSWORD.');
        $this->require(filled(config('services.selenium.url')) && filter_var(config('itaca.url'), FILTER_VALIDATE_URL) !== false,
            'Cal configurar el navegador i l’adreça d’ITACA.');
        $store = config('itaca.lock_store');
        $this->require(app()->runningUnitTests() || config('cache.stores.'.$store.'.driver') !== 'array',
            'Cal un magatzem compartit per reservar el navegador.');
        $operator = $this->operator();
        $ids = $this->groups->tutoresDniList();
        if ($onlyTutor !== null) {
            $ids = array_values(array_filter($ids, fn ($id) => ItacaFeReader::document($id) === ItacaFeReader::document($onlyTutor)));
            $this->require(count($ids) === 1, 'El tutor indicat no té una assignació local única.');
        }
        $rows = [];
        foreach (array_unique($ids) as $id) {
            $row = ['tutor' => $id, 'new' => 0, 'existing' => 0, 'pending' => 0, 'omitted' => 0,
                'notified' => 0, 'reason' => '', 'error' => false, 'processed' => false];
            try {
                $target = $this->web->target($operator, $id);
                $cycles = $this->web->cycles($target);
                $this->require(Ciclo::whereIn('id', $cycles)->count() === count($cycles), 'Hi ha cicles locals inexistents.');
            } catch (Throwable) {
                $row['reason'] = 'Tutor sense dades, permisos o cicles locals vàlids.';
                $row['error'] = true;
            }
            $rows[] = $row;
        }
        $report = ['rows' => $rows, 'ok' => !in_array(true, array_column($rows, 'error'), true), 'reference' => null];
        if ($checkOnly || $rows === [] || count(array_filter($rows, fn ($row) => !$row['error'])) === 0) {
            return $report;
        }
        $lock = Cache::store($store)->lock(ItacaFeWebImportService::BROWSER_LOCK, self::MAX_SECONDS + 120);
        $this->require($lock->get(), 'El navegador ITACA està ocupat. Torna-ho a provar més tard.');
        $deadline = microtime(true) + self::MAX_SECONDS;
        try {
            $result = $this->sessions->diagnose((string) $operator->dni, (string) config('itaca.batch_password'), null, false, 0,
                function (RemoteWebDriver $driver) use ($operator, &$report, $deadline): void {
                    foreach ($report['rows'] as &$row) {
                        if ($row['error']) {
                            continue;
                        }
                        $this->require(microtime(true) < $deadline, 'S’ha esgotat el temps màxim del lot.');
                        try {
                            $target = $this->web->target($operator->fresh(), $row['tutor']);
                            $this->recoverNotifications($operator, $target, $row);
                        } catch (Throwable $exception) {
                            $row['error'] = true;
                            $row['reason'] = 'Tutor no disponible. Referència: '.$this->web->diagnostic($exception, 'lot_destinatari');
                            continue;
                        }
                        // Recupera l'entrada de gestió sense tornar a enviar les credencials.
                        $driver->get((string) config('itaca.url'));
                        foreach ($driver->findElements(WebDriverBy::id('form1:j_username')) as $form) {
                            $this->require(!$form->isDisplayed(), 'La sessió ITACA ha caducat durant el lot.');
                        }
                        try {
                            $allowed = $this->web->cycles($target);
                            $reader = app()->make(ItacaFeReader::class, ['driver' => $driver]);
                            $omittedCycles = [];
                            $reading = $reader->read((string) $target->dni, (string) $target->getRawOriginal('apellido1'),
                                function (string $name) use ($allowed, &$omittedCycles, $deadline): ?string {
                                    $this->require(microtime(true) < $deadline, 'S’ha esgotat el temps màxim del lot.');
                                    $resolution = (new ItacaFeCycleResolver())->resolveForTutor($name, $allowed);
                                    $id = $resolution['cycle'] === null ? null : (string) $resolution['cycle']->id;
                                    if ($id === null || !in_array($id, $allowed, true)) {
                                        $omittedCycles[] = $name;
                                        return null;
                                    }
                                    return $id;
                                }, true, fn () => $this->require(microtime(true) < $deadline, 'S’ha esgotat el temps màxim del lot.'));
                            $this->require(($reading['warnings'] ?? []) === [], 'Lectura incompleta del tutor.');
                            $this->require(microtime(true) < $deadline, 'S’ha esgotat el temps màxim del lot.');
                            $this->web->target($operator->fresh(), $target->dni);
                            $row['omitted'] = $reading['omitted'] ?? 0;
                            if ($omittedCycles !== []) {
                                $row['reason'] = 'Cicles omesos per correspondència ambigua o fora de tutoria: '.implode(', ', array_unique($omittedCycles));
                            }
                            $this->saveReading($operator, $target, $reading['records'], $row);
                        } catch (Throwable $exception) {
                            $row['error'] = true;
                            $row['reason'] = 'Lectura no publicada. Referència: '.$this->web->diagnostic($exception, 'lot_tutor');
                        }
                        $row['processed'] = true;
                    }
                    unset($row);
                });
            if ($result['status'] !== 'ok') {
                $report['ok'] = false;
                $report['reference'] = $this->web->diagnostic(new \RuntimeException('Lot ITACA interromput.'),
                    $result['code'] ?? 'lot', $result['diagnostic'] ?? []);
            }
        } catch (Throwable $exception) {
            $report['ok'] = false;
            $report['reference'] = $this->web->diagnostic($exception, 'lot_general');
        } finally {
            $lock->release();
        }
        $report['ok'] = $report['ok'] && !in_array(true, array_column($report['rows'], 'error'), true);
        if ($report['reference'] !== null) {
            foreach ($report['rows'] as &$row) {
                if (!$row['processed'] && !$row['error']) {
                    $row['reason'] = 'No processat: accés o sessió ITACA interromputs.';
                }
            }
            unset($row);
        }
        return $report;
    }

    /** Resol el compte local una sola vegada, sense inferir permisos del compte extern. */
    private function operator(): Profesor
    {
        $key = ItacaFeReader::document((string) config('itaca.batch_dni'));
        $matches = Profesor::query()->get(['dni', 'apellido1', 'rol'])
            ->filter(fn ($user) => ItacaFeReader::document((string) $user->dni) === $key);
        $this->require($matches->count() === 1, 'El compte ITACA del lot no correspon a un únic professor local.');
        $operator = $matches->first();
        $this->require((new ItacaImportDraftPolicy())->canDelegate($operator), 'El compte del lot ha de ser cap de pràctiques.');
        return $operator;
    }

    /** Filtra per claus vigents i guarda només estades noves sense tocar esborranys previs. */
    private function saveReading(Profesor $operator, Profesor $target, array $records, array &$row): void
    {
        $allowed = $this->web->cycles($target);
        foreach ($records as $record) {
            $this->require($record->localCycleId !== null && in_array($record->localCycleId, $allowed, true),
                'La tutoria del cicle ha canviat durant la lectura.');
        }
        $prior = [];
        foreach ($this->assignedDrafts($target)->get(['states']) as $draft) {
            foreach (array_keys($draft->states) as $key) {
                $prior[$key] = true;
            }
        }
        $keys = [];
        foreach ($records as $record) {
            foreach ($record->estades as $placement) {
                $keys[] = $record->identityKey($placement);
            }
        }
        $existing = [];
        foreach (array_chunk(array_unique($keys), 500) as $chunk) {
            foreach (AlumnoFct::whereIn('itacaImportKey', $chunk)->pluck('itacaImportKey') as $key) {
                $existing[$key] = true;
            }
        }
        $new = [];
        $newCount = 0;
        foreach ($records as $record) {
            $placements = [];
            foreach ($record->estades as $placement) {
                $key = $record->identityKey($placement);
                if (isset($existing[$key])) {
                    $row['existing']++;
                } elseif (isset($prior[$key])) {
                    $row['pending']++;
                } else {
                    $placements[] = $placement;
                    $prior[$key] = true;
                    $newCount++;
                }
            }
            if ($placements !== []) {
                $new[] = $record->withPlacements($placements);
            }
        }
        if ($new === []) {
            return;
        }
        $run = DB::transaction(function () use ($operator, $target, $new): ItacaImportRun {
            $draft = $this->drafts->create((string) $operator->dni, $new, (string) $target->dni);
            return ItacaImportRun::create(['id' => (string) Str::uuid(), 'teacher_id' => $operator->dni,
                'target_teacher_id' => $target->dni, 'draft_id' => $draft->id,
                'status' => 'awaiting_tutor', 'stage' => 'awaiting_tutor']);
        });
        $row['new'] = $newCount;
        $this->notify($run, $row);
    }

    /** Consulta també esborranys propis llegats amb destinatari nul. */
    private function assignedDrafts(Profesor $target)
    {
        return ItacaImportDraft::where(function ($query) use ($target): void {
            $query->where('target_teacher_id', $target->dni)->orWhere(function ($own) use ($target): void {
                $own->whereNull('target_teacher_id')->where('teacher_id', $target->dni);
            });
        });
    }

    /** Recupera només avisos de lectures completes, mai esborranys interactius en revisió. */
    private function recoverNotifications(Profesor $operator, Profesor $target, array &$row): void
    {
        $ids = $this->assignedDrafts($target)->whereNull('tutor_notified_at')->pluck('id');
        $runs = ItacaImportRun::where('teacher_id', $operator->dni)->where('target_teacher_id', $target->dni)
            ->where('status', 'awaiting_tutor')->whereIn('draft_id', $ids)->get();
        foreach ($runs->unique('draft_id') as $run) {
            $this->notify($run, $row);
        }
    }

    /** La fallada d'avís no desfà una lectura completa i es pot recuperar en la passada següent. */
    private function notify(ItacaImportRun $run, array &$row): void
    {
        try {
            if ($this->drafts->notifyTutor(ItacaImportDraft::findOrFail($run->draft_id))) {
                $row['notified']++;
            }
            $run->update(['stage' => 'awaiting_tutor', 'error_reference' => null]);
        } catch (Throwable $exception) {
            $reference = $this->web->diagnostic($exception, 'notificacio_tutor_lot');
            $run->update(['stage' => 'notification_pending', 'error_reference' => $reference]);
            $row['error'] = true;
            $row['reason'] = 'Lectura guardada; avís pendent. Referència: '.$reference;
        }
    }

    /** Mostra només errors locals controlats, sense arguments ni contrasenyes. */
    private function require(bool $condition, string $message): void
    {
        if (!$condition) {
            throw ValidationException::withMessages(['itaca' => $message]);
        }
    }
}
