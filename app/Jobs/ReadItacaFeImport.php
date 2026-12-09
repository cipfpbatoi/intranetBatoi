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

/** Manté Firefox en memòria mentre el tutor completa el login i les decisions de cicle. */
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
        $stage = 'authentication';
        try {
            $this->active($run);
            $user = Profesor::findOrFail($run->teacher_id);
            $allowed = $web->cycles($user);
            $result = $sessions->diagnose((string) $user->dni, '', null, true, 0,
                function (RemoteWebDriver $driver) use ($run, $user, $web, $allowed, &$reading, &$stage): void {
                    $this->active($run);
                    $run->update(['status' => 'reading', 'stage' => 'reading']);
                    $reader = app()->make(ItacaFeReader::class, ['driver' => $driver]);
                    try {
                        $reading = $reader->read((string) $user->dni, (string) $user->getRawOriginal('apellido1'),
                            fn (string $name) => $this->resolveCycle($run, $name, $allowed));
                    } finally {
                        $stage = $reader->stage();
                    }
                });
            $this->active($run);
            if ($result['status'] !== 'ok' || $reading === null || $reading['warnings'] !== []) {
                throw new RuntimeException('Lectura incompleta.');
            }
            $draft = $drafts->create((string) $user->dni, $reading['records']);
            $run->update(['draft_id' => $draft->id, 'status' => 'ready', 'question' => null, 'response' => null]);
            $web->prepare($user, $run);
        } catch (Throwable $exception) {
            $run->refresh();
            if ($run->status !== 'cancelled') {
                $web->fail($run, $exception, $stage);
            }
        } finally {
            Cache::store(config('itaca.lock_store'))->restoreLock(ItacaFeWebImportService::BROWSER_LOCK, $run->lock_owner)->release();
        }
    }

    /** Publica una pregunta i espera la resposta sense emmagatzemar la sessió WebDriver. */
    private function resolveCycle(ItacaImportRun $run, string $name, array $allowed): ?string
    {
        $this->active($run);
        $resolution = (new ItacaFeCycleResolver())->resolve($name);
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
                if ($id !== null && !in_array($id, app(ItacaFeWebImportService::class)->cycles(Profesor::findOrFail($run->teacher_id)), true)) {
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
        if (in_array($run->status, ['cancelled', 'failed'], true) || $run->deadline->isPast()) {
            throw new RuntimeException('Procés aturat o caducat.');
        }
    }

    /** Allibera el bloqueig també quan el worker interromp el job per timeout. */
    public function failed(?Throwable $exception): void
    {
        $run = ItacaImportRun::find($this->runId);
        if ($run === null) {
            return;
        }
        if (!in_array($run->status, ['ready', 'cancelled'], true)) {
            app(ItacaFeWebImportService::class)->fail($run, $exception ?? new RuntimeException('Job interromput.'), 'worker');
        }
        Cache::store(config('itaca.lock_store'))->restoreLock(ItacaFeWebImportService::BROWSER_LOCK, $run->lock_owner)->release();
    }
}
