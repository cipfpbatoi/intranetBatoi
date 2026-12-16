<?php

declare(strict_types=1);

namespace Intranet\Livewire;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Intranet\Application\AlumnoFct\ItacaFeImportDraftService;
use Intranet\Application\AlumnoFct\ItacaFeWebImportService;
use Intranet\Entities\Ciclo;
use Intranet\Entities\ItacaImportDraft;
use Intranet\Entities\Profesor;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/** Interfície de decisions; les lectures llargues s'executen exclusivament en cua. */
class ItacaImportAssistant extends Component
{
    /** Procés propi, immutable des de propietats enviades pel navegador. */
    #[Locked]
    public string $runId = '';
    /** Versió exacta del pla o pregunta mostrada al tutor. */
    #[Locked]
    public string $token = '';
    /** Esborrany pendent de confirmació explícita d'eliminació. */
    #[Locked]
    public string $deleteId = '';
    /** Selecció de cicle sense cap destí predeterminat. */
    public string $cycleId = '';
    /** Guardat d'equivalència explícit i independent de la importació. */
    public bool $remember = false;
    /** Selecció de centre limitada als candidats del servidor. */
    public string $centreId = '';

    /** DNI destinatari per a la previsualització; el POST el revalida. */
    public string $targetTeacherId = '';

    /** Comprova l'accés també en la càrrega inicial. */
    public function mount(): void
    {
        $user = $this->teacher();
        Gate::forUser($user)->authorize('viewAny', ItacaImportDraft::class);
        if (request()->filled('draft')) {
            $this->resume((string) request()->query('draft'));
            return;
        }
        if (Schema::hasTable('itaca_import_runs')) {
            $this->runId = \Intranet\Entities\ItacaImportRun::where('teacher_id', $user->dni)
                ->whereIn('status', ['queued', 'login', 'reading', 'cycle', 'awaiting_tutor'])->latest('created_at')->value('id') ?? '';
        }
    }

    /** Reconstruïx la revisió d'un esborrany propi sense obrir Firefox. */
    public function resume(string $id): void
    {
        $this->perform(function () use ($id): void {
            $this->runId = app(ItacaFeWebImportService::class)->resume($this->teacher(), $id)->id;
        });
    }

    /** Respon una pregunta pendent i neteja la selecció per a la següent. */
    public function answerCycle(): void
    {
        $this->perform(function (): void {
            app(ItacaFeWebImportService::class)->answerCycle($this->teacher(), $this->runId, $this->token,
                $this->cycleId === '' ? null : $this->cycleId, $this->remember);
            $this->cycleId = '';
            $this->remember = false;
        });
    }

    /** Aplica només un candidat del pla visible o deixa el centre pendent. */
    public function chooseCentre(string $key): void
    {
        $this->perform(function () use ($key): void {
            app(ItacaFeWebImportService::class)->chooseCentre($this->teacher(), $this->runId, $this->token,
                $key, $this->centreId === '' ? null : $this->centreId);
            $this->centreId = '';
        });
    }

    /** Una pulsació explícita confirma, omet o atura una única estada. */
    public function decide(string $key, string $choice): void
    {
        $this->perform(fn () => app(ItacaFeWebImportService::class)->decide($this->teacher(), $this->runId, $this->token, $key, $choice));
    }

    /** Cancel·la la lectura; el job tanca el navegador i allibera el bloqueig. */
    public function cancel(): void
    {
        $this->perform(fn () => app(ItacaFeWebImportService::class)->cancel($this->teacher(), $this->runId));
    }

    /** Reintenta només la notificació de la lectura ja completada. */
    public function notifyTutor(): void
    {
        $this->perform(function (): void {
            $web = app(ItacaFeWebImportService::class);
            $web->handoff($this->teacher(), $web->owned($this->teacher(), $this->runId));
        });
    }

    /** Demana una confirmació en pantalla després de validar la propietat. */
    public function askDelete(string $id): void
    {
        Gate::forUser($this->teacher())->authorize('delete', ItacaImportDraft::findOrFail($id));
        $this->deleteId = $id;
    }

    /** Elimina només l'esborrany que el tutor ha confirmat en pantalla. */
    public function deleteDraft(): void
    {
        $this->perform(function (): void {
            abort_if($this->deleteId === '', 422);
            $clearRun = $this->runId !== '' && \Intranet\Entities\ItacaImportRun::whereKey($this->runId)
                ->where('teacher_id', $this->teacher()->dni)->where('draft_id', $this->deleteId)->exists();
            app(ItacaFeWebImportService::class)->deleteDraft($this->teacher(), $this->deleteId);
            $this->deleteId = '';
            if ($clearRun) {
                $this->runId = '';
            }
        });
    }

    /** Rebutja l'eliminació sense modificar dades. */
    public function keepDraft(): void
    {
        $this->deleteId = '';
    }

    /** Només consulta progrés; no inicia lectures ni consumix decisions. */
    public function refreshStatus(): void
    {
        $this->teacher();
    }

    /** Publica únicament les dades del procés i de les estades que cal mostrar. */
    public function render()
    {
        $user = $this->teacher();
        $web = app(ItacaFeWebImportService::class);
        $run = $this->runId === '' ? null : $web->owned($user, $this->runId);
        $review = $run?->review ?? [];
        $this->token = $run?->status === 'cycle' ? ($run->question['token'] ?? '') : ($review['token'] ?? '');
        $entries = [];
        foreach ($review['entries'] ?? [] as $entry) {
            if (isset($entries[$entry['key']])) {
                continue;
            }
            $detail = $entry['detail'];
            unset($detail['decisio']);
            $entries[$entry['key']] = $detail;
        }
        $target = $run === null ? null : $web->targetForRun($user, $run);
        $canDelegate = (new \Intranet\Policies\ItacaImportDraftPolicy())->canDelegate($user);
        $previewTarget = null;
        if ($canDelegate && trim($this->targetTeacherId) !== '') {
            try {
                $previewTarget = $web->target($user, $this->targetTeacherId);
            } catch (ValidationException | AuthorizationException $exception) {
                // La validació definitiva del POST mostra el motiu abans d'encuar.
            }
        }
        $cycleOptions = Ciclo::whereIn('id', $target === null ? [] : $web->cycles($target))->orderBy('ciclo')->get();
        $drafts = Schema::hasTable('itaca_import_drafts') ? app(ItacaFeImportDraftService::class)->summaries((string) $user->dni, true) : [];
        $columns = ['id', 'teacher_id'];
        if (Schema::hasColumn('itaca_import_drafts', 'target_teacher_id')) {
            $columns[] = 'target_teacher_id';
        }
        $metadata = $drafts === [] ? collect() : ItacaImportDraft::whereIn('id', array_column($drafts, 0))->get($columns)->keyBy('id');
        $drafts = array_values(array_filter($drafts, fn ($summary) => isset($metadata[$summary[0]]) && $user->can('view', $metadata[$summary[0]])));
        foreach ($drafts as &$summary) {
            $draft = $metadata[$summary[0]];
            $recipient = Profesor::find($draft->target_teacher_id ?: $draft->teacher_id);
            $summary[] = $recipient?->fullName ?: ($draft->target_teacher_id ?: $draft->teacher_id);
        }
        unset($summary);
        $question = $run?->status === 'cycle' && $run->response === null ? $run->question : ($review['cycle_questions'][0] ?? null);
        $canReview = $run !== null && (string) $user->dni === (string) ($run->target_teacher_id ?: $run->teacher_id);
        return view('livewire.itaca-import-assistant', compact('run', 'review', 'entries', 'cycleOptions', 'drafts', 'question', 'target', 'canDelegate', 'previewTarget', 'canReview', 'metadata'));
    }

    /** La identitat sempre prové de la sessió, mai d'un camp del formulari. */
    private function teacher(): Profesor
    {
        $user = auth('profesor')->user();
        abort_unless($user instanceof Profesor, 403);
        Gate::forUser($user)->authorize('viewAny', ItacaImportDraft::class);
        return $user;
    }

    /** Els errors tècnics es mostren amb referència, sense SQL ni lectures en les respostes. */
    private function perform(callable $action): void
    {
        $this->resetErrorBag();
        try {
            $action();
        } catch (AuthorizationException | ModelNotFoundException | ValidationException $exception) {
            throw $exception;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $reference = app(ItacaFeWebImportService::class)->diagnostic($exception, 'accio_web');
            $this->addError('itaca', 'No s’ha pogut completar l’acció. Referència: '.$reference);
        }
    }
}
