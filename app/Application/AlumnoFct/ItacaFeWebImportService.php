<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intranet\Application\Grupo\GrupoService;
use Intranet\Entities\Ciclo;
use Intranet\Entities\ItacaImportDraft;
use Intranet\Entities\ItacaImportRun;
use Intranet\Entities\Profesor;
use Intranet\Jobs\ReadItacaFeImport;
use Throwable;

/** Coordina lectures pròpies o delegades i confirmacions sobre un pla privat revalidable. */
class ItacaFeWebImportService
{
    /** Bloqueig compartit entre les lectures ITACA de consola i web. */
    public const BROWSER_LOCK = 'itaca-fe-browser';

    /** Requerix el perfil tutor i retorna els seus cicles vigents. */
    public function cycles(Profesor $user): array
    {
        Gate::forUser($user)->authorize('viewAny', ItacaImportDraft::class);
        return app(GrupoService::class)->qTutor((string) $user->dni)->pluck('idCiclo')
            ->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    /** Resol el destinatari local i impedix delegacions sense el rol de cap. */
    public function target(Profesor $user, ?string $teacherId = null): Profesor
    {
        Gate::forUser($user)->authorize('viewAny', ItacaImportDraft::class);
        $teacherId = filled($teacherId) ? mb_strtoupper(trim($teacherId)) : (string) $user->dni;
        if ($teacherId !== (string) $user->dni) {
            abort_unless((new \Intranet\Policies\ItacaImportDraftPolicy())->canDelegate($user), 403);
        }
        $target = Profesor::find($teacherId);
        $this->check($target !== null, 'No existix cap professor amb eixe DNI.');
        $this->check(filled($target->getRawOriginal('apellido1')), 'Cal informar el primer cognom del professor destinatari.');
        $this->check(count($this->cycles($target)) > 0, 'El professor destinatari no té cicles de tutoria disponibles.');
        return $target;
    }

    /** Revalida el destinatari persistent sense acceptar canvis des del navegador. */
    public function targetForRun(Profesor $user, ItacaImportRun $run): Profesor
    {
        Gate::forUser($user)->authorize('view', $run);
        return $this->target($user, $run->target_teacher_id ?: $run->teacher_id);
    }

    /** Consulta un procés propi i marca les esperes caducades sense exposar-ne la lectura. */
    public function owned(Profesor $user, string $id): ItacaImportRun
    {
        $run = ItacaImportRun::findOrFail($id);
        $this->targetForRun($user, $run);
        if (in_array($run->status, ['queued', 'login', 'reading', 'cycle'], true)
            && $run->deadline !== null && $run->deadline->isPast()) {
            $queued = ItacaImportRun::whereKey($id)->where('status', 'queued')->update(['status' => 'failed', 'stage' => 'timeout']);
            if ($queued === 1) {
                Cache::store(config('itaca.lock_store'))->restoreLock(self::BROWSER_LOCK, $run->lock_owner)->release();
            } else {
                ItacaImportRun::whereKey($id)->whereIn('status', ['login', 'reading', 'cycle'])
                    ->update(['status' => 'failed', 'stage' => 'timeout']);
            }
            $run->refresh();
            $this->forgetPassword($run->id);
        }
        return $run;
    }

    /** Comprova l'entorn abans de reservar Firefox i publicar un job sense credencials. */
    public function start(Profesor $user, #[\SensitiveParameter] string $password, ?string $targetTeacherId = null): ItacaImportRun
    {
        $this->checkSchema();
        $this->check($password !== '', 'Cal indicar la contrasenya ITACA.');
        $this->check(filled($user->dni) && filled($user->getRawOriginal('apellido1')), 'Cal informar el DNI i el primer cognom en la fitxa del tutor.');
        $target = $this->target($user, $targetTeacherId);
        $connection = (string) config('itaca.web_connection');
        $queue = config('queue.connections.'.$connection);
        $timeout = (int) config('itaca.web_timeout', 1800);
        $this->check($timeout >= 60 && $timeout <= 3600, 'El temps màxim de lectura ha d’estar entre un minut i una hora.');
        $this->check(is_array($queue) && in_array($queue['driver'] ?? '', ['database', 'redis', 'beanstalkd', 'sqs'], true),
            'Cal configurar una cua asíncrona per a la lectura ITACA.');
        $this->check(!isset($queue['retry_after']) || (int) $queue['retry_after'] > $timeout,
            'El temps de reserva de la cua ha de superar el temps màxim de lectura ITACA.');
        $this->check(($queue['driver'] ?? '') !== 'database' || Schema::hasTable($queue['table'] ?? 'jobs'),
            'Falta la taula de treballs de la cua.');
        $this->check(filled(config('services.selenium.url')) && filter_var(config('itaca.url'), FILTER_VALIDATE_URL) !== false,
            'Cal configurar el servei de navegador i l’adreça d’ITACA.');
        $store = config('itaca.lock_store');
        $this->check(app()->runningUnitTests() || config('cache.stores.'.$store.'.driver') !== 'array',
            'Cal un magatzem compartit per reservar el navegador.');
        $lock = Cache::store($store)->lock(self::BROWSER_LOCK, $timeout + 120);
        $this->check($lock->get(), 'El navegador ITACA està ocupat. Torna-ho a provar més tard.');
        try {
            $run = ItacaImportRun::create([
                'id' => (string) Str::uuid(), 'teacher_id' => $user->dni, 'target_teacher_id' => $target->dni, 'status' => 'queued',
                'stage' => 'queued', 'lock_owner' => $lock->owner(), 'deadline' => now()->addSeconds($timeout),
            ]);
            $ttl = max(1, min(300, (int) config('itaca.secret_ttl', 300)));
            $packet = ['version' => 1, 'run_id' => $run->id, 'teacher_id' => (string) $user->dni,
                'expires_at' => now()->addSeconds($ttl)->getTimestamp(), 'password' => $password];
            $this->check($this->secretStore()->put($this->secretKey($run->id), Crypt::encryptString(json_encode($packet, JSON_THROW_ON_ERROR)), $ttl),
                'No s’han pogut preparar les credencials temporals.');
            unset($packet);
            $password = '';
            ReadItacaFeImport::dispatch($run->id)->onConnection($connection)->onQueue(config('itaca.web_queue', 'itaca'));
            return $run;
        } catch (Throwable $exception) {
            $lock->release();
            if (isset($run)) {
                $this->forgetPassword($run->id);
                $this->fail($run, $exception, 'publicar_lectura');
            }
            throw ValidationException::withMessages(['itaca' => 'No s’ha pogut posar en marxa la lectura ITACA.']);
        }
    }

    /** Consumix el paquet xifrat una sola vegada i valida la seua vinculació i vigència. */
    public function takePassword(ItacaImportRun $run): ?string
    {
        $store = $this->secretStore();
        $key = $this->secretKey($run->id);
        $lock = $store->lock($key.':consume', 10);
        if (!$lock->get()) {
            return null;
        }
        try {
            $encrypted = $store->pull($key);
            if (!is_string($encrypted)) {
                return null;
            }
            try {
                $packet = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return null;
            }
            if (!is_array($packet) || ($packet['version'] ?? null) !== 1
                || ($packet['run_id'] ?? null) !== $run->id || ($packet['teacher_id'] ?? null) !== (string) $run->teacher_id
                || !is_int($packet['expires_at'] ?? null) || $packet['expires_at'] <= now()->getTimestamp()
                || !is_string($packet['password'] ?? null) || $packet['password'] === '') {
                return null;
            }
            return $packet['password'];
        } finally {
            $lock->release();
        }
    }

    /** Esborra el secret disponible en cancel·lacions, errors i tancament del worker. */
    public function forgetPassword(string $runId): void
    {
        $this->secretStore()->forget($this->secretKey($runId));
    }

    /** Cache compartida entre web i worker, separable de la reserva de Firefox. */
    private function secretStore()
    {
        $name = config('itaca.secret_store') ?: config('itaca.lock_store');
        $this->check(app()->runningUnitTests() || config('cache.stores.'.$name.'.driver') !== 'array',
            'Cal un magatzem compartit per transmetre les credencials a ITACA.');
        return Cache::store($name);
    }

    /** Clau que només identifica un procés i no incorpora cap dada d'accés. */
    private function secretKey(string $runId): string
    {
        return 'itaca-fe-secret:'.$runId;
    }

    /** Obri un esborrany propi reconstruint les decisions amb la BD actual. */
    public function resume(Profesor $user, string $draftId): ItacaImportRun
    {
        $this->checkSchema();
        $draft = ItacaImportDraft::findOrFail($draftId);
        Gate::forUser($user)->authorize('confirm', $draft);
        $run = ItacaImportRun::create([
            'id' => (string) Str::uuid(), 'teacher_id' => $user->dni, 'target_teacher_id' => $draft->target_teacher_id ?: $draft->teacher_id, 'draft_id' => $draft->id,
            'status' => 'ready', 'stage' => 'review',
        ]);
        $this->prepare($user, $run);
        return $run->fresh();
    }

    /** Deixa la lectura al tutor i permet reintentar l'avís sense repetir ITACA. */
    public function handoff(Profesor $user, ItacaImportRun $run): void
    {
        $target = $this->targetForRun($user, $run);
        $this->check((string) $target->dni !== (string) $user->dni && $run->draft_id !== null,
            'No hi ha cap lectura delegada completa.');
        $this->check(in_array($run->status, ['ready', 'awaiting_tutor'], true), 'La lectura encara no està disponible.');
        $run->update(['status' => 'awaiting_tutor', 'stage' => 'awaiting_tutor', 'review' => null,
            'question' => null, 'response' => null]);
        try {
            DB::transaction(function () use ($run, $target): void {
                $draft = ItacaImportDraft::whereKey($run->draft_id)->lockForUpdate()->firstOrFail();
                if ($draft->tutor_notified_at !== null) {
                    return;
                }
                app(\Intranet\Services\Notifications\NotificationService::class)->send(
                    (string) $target->dni,
                    __('itaca.notification_ready', [], 'ca'),
                    route('itaca.import.index', ['draft' => $draft->id]),
                    'Importació ITACA'
                );
                $draft->update(['tutor_notified_at' => now()]);
            });
            $run->update(['error_reference' => null]);
        } catch (Throwable $exception) {
            $run->update(['stage' => 'notification_pending',
                'error_reference' => $this->diagnostic($exception, 'notificacio_tutor')]);
        }
    }

    /** Impedix decisions del cap sobre la revisió destinada a un altre tutor. */
    private function authorizeReview(Profesor $user, ItacaImportRun $run): void
    {
        abort_unless((string) $user->dni === (string) ($run->target_teacher_id ?: $run->teacher_id), 403);
        Gate::forUser($user)->authorize('confirm', ItacaImportDraft::findOrFail($run->draft_id));
    }

    /** Respon una pregunta de cicle exactament una vegada i només amb un destí autoritzat. */
    public function answerCycle(Profesor $user, string $id, string $token, ?string $cycleId, bool $remember): void
    {
        DB::transaction(function () use ($user, $id, $token, $cycleId, $remember): void {
            $this->owned($user, $id);
            $run = ItacaImportRun::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($cycleId !== null) {
                $this->check(in_array($cycleId, $this->cycles($this->targetForRun($user, $run)), true) && Ciclo::find($cycleId) !== null, 'Cicle fora de la teua tutoria.');
            }
            if ($run->status === 'cycle') {
                $this->check(hash_equals($run->question['token'] ?? '', $token) && $run->response === null, 'La pregunta ja no està vigent.');
                if ($remember && $cycleId !== null) {
                    (new ItacaFeCycleResolver())->remember($run->question['name'], $cycleId);
                }
                $run->response = ['cycle_id' => $cycleId];
                $run->save();
                return;
            }
            $this->authorizeReview($user, $run);
            $review = $this->reviewToken($run, $token);
            $question = $review['cycle_questions'][0] ?? null;
            $this->check($question !== null, 'No hi ha cap pregunta de cicle pendent.');
            if ($remember && $cycleId !== null) {
                (new ItacaFeCycleResolver())->remember($question['name'], $cycleId);
            }
            $review['cycle_choices'][$question['key']] = $cycleId;
            $run->review = $review;
            $this->prepare($user, $run);
        });
    }

    /** Tria només un candidat del pla visible i renova el pla abans de confirmar estades. */
    public function chooseCentre(Profesor $user, string $id, string $token, string $key, ?string $centreId): void
    {
        DB::transaction(function () use ($user, $id, $token, $key, $centreId): void {
            $this->owned($user, $id);
            $run = ItacaImportRun::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->authorizeReview($user, $run);
            $review = $this->reviewToken($run, $token);
            $entry = collect($review['entries'])->firstWhere('key', $key);
            $this->check($entry !== null && ($review['states'][$key] ?? null) === 'centre_pendent', 'Centre sense selecció pendent.');
            if ($centreId !== null) {
                $this->check(in_array($centreId, array_column($entry['detail']['candidats'], 'id'), true), 'Centre fora dels candidats mostrats.');
            }
            $detail = $entry['detail'];
            $source = $detail['cif'].'|'.($detail['codi'] ?? ItacaFeCentreResolver::text($detail['centre_itaca']));
            $review['centre_choices'][$source] = $centreId;
            $run->review = $review;
            $this->prepare($user, $run);
        });
    }

    /** Consumeix una confirmació web sense confiar en estats o decisions enviats pel navegador. */
    public function decide(Profesor $user, string $id, string $token, string $key, string $choice): void
    {
        $this->check(in_array($choice, ['importar', 'ometre', 'aturar'], true), 'Decisió no vàlida.');
        DB::transaction(function () use ($user, $id, $token, $key, $choice): void {
            $this->owned($user, $id);
            $run = ItacaImportRun::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->authorizeReview($user, $run);
            $review = $this->reviewToken($run, $token);
            $this->check(($review['cycle_questions'] ?? []) === [], 'Resol primer els cicles pendents.');
            $this->check(($review['states'][$key] ?? null) === 'per_confirmar', 'L’estada ja s’ha processat o està pendent de resoldre.');
            $plan = new ItacaFeImportPlan(new ItacaFeImportService());
            $plan->restoreReview($review['entries']);
            $entry = collect($plan->entries)->firstWhere('key', $key);
            $this->check($entry !== null && in_array($entry['record']->localCycleId, $this->cycles($this->targetForRun($user, $run)), true), 'Cicle fora de la teua tutoria.');
            if ($choice === 'aturar') {
                $run->status = 'stopped';
            } else {
                $result = $plan->decideOne((string) $this->targetForRun($user, $run)->dni, $key, $choice);
                $state = match (true) {
                    $result->creades > 0 => 'creada', $result->existents > 0 => 'existent',
                    $result->omeses > 0 => 'omesa', $result->desconegudes > 0 => 'desconeguda', default => 'pendent',
                };
                $review['states'][$key] = $state;
                if ($result->error === null) {
                    $review['states'] = $plan->refreshReview($review['states']);
                }
                $review['entries'] = $plan->toReview();
                if ($result->avisos() !== []) {
                    $review['messages'][$key] = $result->avisos()[0];
                }
                $draft = app(ItacaFeImportDraftService::class)->forTutor($run->draft_id, $user);
                app(ItacaFeImportDraftService::class)->progress($draft, $key, $state);
                if ($result->error !== null) {
                    $run->status = 'failed';
                    $run->stage = $result->errorStage;
                    $run->error_reference = $this->diagnostic($result->error, $result->errorStage);
                }
            }
            if (in_array($run->status, ['stopped', 'failed'], true)) {
                $review['states'] = array_map(fn ($state) => $state === 'per_confirmar' ? 'no_processada' : $state, $review['states']);
                $draft = app(ItacaFeImportDraftService::class)->forTutor($run->draft_id, $user);
                app(ItacaFeImportDraftService::class)->reviewStates($draft, $review['states']);
            }
            $review['token'] = (string) Str::uuid();
            $run->review = $review;
            $run->save();
        });
    }

    /** Atura una lectura pendent sense alliberar Firefox abans que el job el tanque. */
    public function cancel(Profesor $user, string $id): void
    {
        $run = $this->owned($user, $id);
        if (ItacaImportRun::whereKey($id)->where('status', 'queued')->update(['status' => 'cancelled']) === 1) {
            Cache::store(config('itaca.lock_store'))->restoreLock(self::BROWSER_LOCK, $run->lock_owner)->release();
        } else {
            ItacaImportRun::whereKey($id)->whereIn('status', ['login', 'reading', 'cycle'])->update(['status' => 'cancelled']);
        }
        $this->forgetPassword($run->id);
    }

    /** Elimina un esborrany propi; la confirmació explícita correspon a la interfície. */
    public function deleteDraft(Profesor $user, string $id): void
    {
        $draft = ItacaImportDraft::findOrFail($id);
        Gate::forUser($user)->authorize('delete', $draft);
        app(ItacaFeImportDraftService::class)->delete($draft);
    }

    /** Prepara el lot complet i conserva les decisions ja consumides del procés. */
    public function prepare(Profesor $user, ItacaImportRun $run): void
    {
        Gate::forUser($user)->authorize('view', $run);
        $this->authorizeReview($user, $run);
        $drafts = app(ItacaFeImportDraftService::class);
        $draft = $drafts->forTutor($run->draft_id, $user);
        $old = $run->review ?? [];
        if ($draft->target_teacher_id && (string) $draft->target_teacher_id !== (string) $draft->teacher_id) {
            $old['states'] = array_replace($draft->states ?? [], $old['states'] ?? []);
        }
        $choices = $old['cycle_choices'] ?? [];
        $centreChoices = $old['centre_choices'] ?? [];
        $allowed = $this->cycles($this->targetForRun($user, $run));
        $records = $questions = [];
        foreach ($drafts->records($draft) as $record) {
            $cycleKey = ItacaFeCycleResolver::key($record->cicle);
            $resolver = new ItacaFeCycleResolver();
            $resolution = !array_key_exists($cycleKey, $choices) && $record->localCycleId === null
                ? $resolver->resolveForTutor($record->cicle, $allowed)
                : $resolver->resolve($record->cicle);
            $current = $resolution['cycle'] === null ? null : (string) $resolution['cycle']->id;
            $proposed = $record->localCycleId;
            if (array_key_exists($cycleKey, $choices)) {
                $cycle = $choices[$cycleKey];
                if ($cycle === null) {
                    continue;
                }
            } elseif ($proposed !== null && Ciclo::find($proposed) !== null && ($current === null || $current === $proposed)
                && !($resolution['mapping'] !== null && $current === null)) {
                $cycle = $proposed;
            } else {
                $cycle = $proposed !== null && $current !== $proposed ? null : $current;
            }
            if ($cycle === null || !in_array($cycle, $allowed, true) || Ciclo::find($cycle) === null) {
                $questions[$cycleKey] = ['key' => $cycleKey, 'name' => $record->cicle,
                    'previous_cycle_id' => $resolution['mapping']?->cycle_id];
            } else {
                $records[] = $record->withLocalCycle($cycle);
            }
        }
        $plan = new ItacaFeImportPlan(new ItacaFeImportService());
        $plan->prepare($records, function (array $detail) use ($centreChoices): ?string {
            $source = $detail['cif'].'|'.($detail['codi'] ?? ItacaFeCentreResolver::text($detail['centre_itaca']));
            return $centreChoices[$source] ?? null;
        });
        $states = [];
        foreach ($plan->entries as $entry) {
            $key = $entry['key'];
            if (isset($states[$key])) {
                continue;
            }
            $detail = $entry['detail'];
            $source = $detail['cif'].'|'.($detail['codi'] ?? ItacaFeCentreResolver::text($detail['centre_itaca']));
            $states[$key] = match (true) {
                in_array($old['states'][$key] ?? null, ['creada', 'existent', 'omesa'], true) => $old['states'][$key],
                $detail['estat'] === 'importable' => 'per_confirmar',
                $detail['candidats'] !== [] && !array_key_exists($source, $centreChoices) => 'centre_pendent',
                default => $detail['estat'],
            };
        }
        $drafts->reviewStates($draft, $states);
        $run->review = ['version' => 1, 'token' => (string) Str::uuid(), 'entries' => $plan->toReview(),
            'states' => $states, 'cycle_questions' => array_values($questions), 'cycle_choices' => $choices,
            'centre_choices' => $centreChoices, 'messages' => $old['messages'] ?? []];
        $run->status = 'ready';
        $run->stage = 'review';
        $run->save();
    }

    /** Escriu diagnòstic sanejat, mai SQL, arguments ni missatges crus. */
    public function diagnostic(Throwable $exception, string $stage, array $authentication = []): string
    {
        $reference = (string) Str::uuid();
        $safe = [];
        foreach (['form_visible', 'authenticated_menu_visible', 'error_visible', 'challenge_visible'] as $key) {
            if (array_key_exists($key, $authentication) && (is_bool($authentication[$key]) || $authentication[$key] === null)) {
                $safe[$key] = $authentication[$key];
            }
        }
        if (isset($authentication['duration_ms']) && is_int($authentication['duration_ms'])) {
            $safe['duration_ms'] = max(0, min(3600000, $authentication['duration_ms']));
        }
        Log::error('Error tècnic en l’assistent ITACA', [
            'reference' => $reference, 'stage' => $stage, 'authentication' => $safe, 'class' => get_class($exception),
            'code' => $exception->getCode(), 'file' => $exception->getFile(), 'line' => $exception->getLine(),
            'trace' => array_map(fn ($frame) => array_intersect_key($frame, array_flip(['file', 'line', 'class', 'type', 'function'])), $exception->getTrace()),
        ]);
        return $reference;
    }

    /** Marca un procés fallit i conserva qualsevol esborrany complet. */
    public function fail(ItacaImportRun $run, Throwable $exception, string $stage, array $authentication = []): void
    {
        $run->status = 'failed';
        $run->stage = $stage;
        $run->error_reference = $this->diagnostic($exception, $stage, $authentication);
        $run->save();
    }

    /** Comprova totes les migracions abans de començar. */
    private function checkSchema(): void
    {
        foreach (['itaca_import_runs' => 'target_teacher_id', 'itaca_import_drafts' => 'tutor_notified_at',
            'itaca_cycle_mappings' => 'cycle_id', 'centros' => 'itacaCode', 'alumno_fcts' => 'itacaImportKey'] as $table => $column) {
            $this->check(Schema::hasColumn($table, $column), 'Falta l’esquema necessari per importar ITACA.');
        }
    }

    /** Rebutja confirmacions antigues o processos ja tancats. */
    private function reviewToken(ItacaImportRun $run, string $token): array
    {
        $review = $run->review ?? [];
        $this->check($run->status === 'ready' && isset($review['token']) && hash_equals($review['token'], $token),
            'El pla ha canviat o la resposta ja s’ha consumit. Actualitza la pantalla.');
        return $review;
    }

    /** Error de validació llegible sense dades tècniques ni personals. */
    private function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw ValidationException::withMessages(['itaca' => $message]);
        }
    }
}
