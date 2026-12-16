<?php

declare(strict_types=1);

namespace Intranet\Jobs;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Intranet\Application\AlumnoFct\ItacaFeCycleResolver;
use Intranet\Application\AlumnoFct\ItacaFeImportDraftService;
use Intranet\Application\AlumnoFct\ItacaFeWebImportService;
use Intranet\Entities\ItacaImportRun;
use Intranet\Entities\Profesor;
use Intranet\Sao\ItacaFeReader;
use Intranet\Services\Automation\ItacaSessionService;
use RuntimeException;
use Throwable;

/** Autentica el propietari i llig les formacions del tutor destinatari durant les decisions de cicle. */
class ReadItacaFeImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** No reexecuta una exploració parcial automàticament. */
    public int $tries = 1;
    /** Límit global, inferior a la reserva del job i del navegador. */
    public int $timeout = 1800;

    /** El payload de cua només conté l'identificador del procés. */
    public function __construct(public readonly string $runId)
    {
        $this->timeout = (int) config('itaca.web_timeout', 1800);
    }

    /** Llig sense escriure en ITACA i guarda només lectures completes. */
    public function handle(ItacaSessionService $sessions, ItacaFeWebImportService $web, ItacaFeImportDraftService $drafts): void
    {
        $run = ItacaImportRun::find($this->runId);
        if ($run === null || ItacaImportRun::whereKey($this->runId)->where('status', 'queued')
            ->update(['status' => 'login', 'stage' => 'authentication']) !== 1) {
            return;
        }
        $run->refresh();
        $reading = null;
        $accessDiagnostic = [];
        $password = null;
        $stage = 'credentials_expired';
        try {
            $this->active($run);
            $user = Profesor::findOrFail($run->teacher_id);
            $target = $web->targetForRun($user, $run);
            $allowed = $web->cycles($target);
            $password = $web->takePassword($run);
            if ($password === null) {
                throw new RuntimeException('Les credencials han caducat o ja no estan disponibles.');
            }
            $stage = 'authentication';
            $result = $sessions->diagnose((string) $user->dni, $password, null, false, 0,
                function (RemoteWebDriver $driver) use ($run, $user, $target, $web, $allowed, &$reading, &$stage, &$password): void {
                    $password = null;
                    $this->active($run);
                    $run->update(['status' => 'reading', 'stage' => 'reading']);
                    $reader = app()->make(ItacaFeReader::class, ['driver' => $driver]);
                    try {
                        $reading = $reader->read((string) $target->dni, (string) $target->getRawOriginal('apellido1'),
                            fn (string $name) => $this->resolveCycle($run, $name, $allowed));
                    } finally {
                        $stage = $reader->stage();
                    }
                });
            $password = null;
            $accessDiagnostic = $result['diagnostic'] ?? [];
            $this->active($run);
            if ($result['status'] !== 'ok' || $reading === null || $reading['warnings'] !== []) {
                $stage = $result['code'] ?? $stage;
                throw new RuntimeException('No s’ha completat l’accés o la lectura d’ITACA.');
            }
            $draft = $drafts->create((string) $user->dni, $reading['records'], (string) $target->dni);
            $run->update(['draft_id' => $draft->id, 'status' => 'ready', 'question' => null, 'response' => null]);
            if ((string) $target->dni === (string) $user->dni) {
                $web->prepare($user, $run);
            } else {
                $web->handoff($user, $run);
            }
        } catch (Throwable $exception) {
            $run->refresh();
            if ($run->status !== 'cancelled') {
                $web->fail($run, $exception, $stage, $accessDiagnostic);
            }
        } finally {
            $password = null;
            try {
                $web->forgetPassword($run->id);
            } finally {
                Cache::store(config('itaca.lock_store'))->restoreLock(ItacaFeWebImportService::BROWSER_LOCK, $run->lock_owner)->release();
            }
        }
    }

    /** Resol pel tutor destinatari o publica una pregunta si el cicle no és inequívoc. */
    private function resolveCycle(ItacaImportRun $run, string $name, array $allowed): ?string
    {
        $this->active($run);
        $web = app(ItacaFeWebImportService::class);
        $allowed = $web->cycles($web->targetForRun(Profesor::findOrFail($run->teacher_id), $run));
        $resolution = (new ItacaFeCycleResolver())->resolveForTutor($name, $allowed);
        if ($resolution['cycle'] !== null && in_array((string) $resolution['cycle']->id, $allowed, true)) {
            return (string) $resolution['cycle']->id;
        }
        $run->update(['status' => 'cycle', 'stage' => 'cycle_resolution',
            'question' => ['name' => $name, 'token' => (string) Str::uuid(), 'previous_cycle_id' => $resolution['mapping']?->cycle_id], 'response' => null]);
        $until = min($run->deadline->getTimestamp(), time() + (int) config('itaca.cycle_wait_seconds', 300));
        do {
            $this->active($run);
            if ($run->response !== null) {
                $id = $run->response['cycle_id'];
                // La tutoria es pot haver modificat mentre s'esperava la resposta.
                if ($id !== null && !in_array($id, app(ItacaFeWebImportService::class)->cycles(app(ItacaFeWebImportService::class)->targetForRun(Profesor::findOrFail($run->teacher_id), $run)), true)) {
                    throw new RuntimeException('La tutoria del cicle ha canviat.');
                }
                $review = $run->review ?? [];
                $review['cycle_choices'][ItacaFeCycleResolver::key($name)] = $id;
                $run->update(['status' => 'reading', 'stage' => 'reading', 'question' => null, 'response' => null, 'review' => $review]);
                return $id;
            }
            usleep(250000);
        } while (time() < $until);
        throw new RuntimeException('Temps de resposta del cicle esgotat.');
    }

    /** Requerix un procés vigent també després de qualsevol espera o lectura externa. */
    private function active(ItacaImportRun $run): void
    {
        $run->refresh();
        app(ItacaFeWebImportService::class)->targetForRun(Profesor::findOrFail($run->teacher_id), $run);
        if (in_array($run->status, ['cancelled', 'failed'], true) || $run->deadline->isPast()) {
            throw new RuntimeException('Procés aturat o caducat.');
        }
    }

    /** Allibera el bloqueig també quan el worker interromp el job per timeout. */
    public function failed(?Throwable $exception): void
    {
        $run = ItacaImportRun::find($this->runId);
        try {
            app(ItacaFeWebImportService::class)->forgetPassword($this->runId);
            if ($run !== null && !in_array($run->status, ['ready', 'cancelled'], true)) {
                app(ItacaFeWebImportService::class)->fail($run, $exception ?? new RuntimeException('Job interromput.'), 'worker');
            }
        } finally {
            if ($run !== null) {
                Cache::store(config('itaca.lock_store'))->restoreLock(ItacaFeWebImportService::BROWSER_LOCK, $run->lock_owner)->release();
            }
        }
    }
}
