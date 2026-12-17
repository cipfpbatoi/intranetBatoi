<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

use Illuminate\Support\Str;
use Intranet\Entities\ItacaImportDraft;
use RuntimeException;

/** Guarda lectures del propietari amb destinatari opcional; la BD definitiva mana en reprendre. */
final class ItacaFeImportDraftService
{
    /** Crea un esborrany del propietari, amb tutor destinatari opcional, abans de qualsevol alta. */
    public function create(string $teacherId, array $records, ?string $targetTeacherId = null): ItacaImportDraft
    {
        $states = [];
        foreach ($records as $record) {
            foreach ($record->estades as $placement) {
                $states[$record->identityKey($placement)] = 'pendent';
            }
        }
        return ItacaImportDraft::create([
            'id' => (string) Str::uuid(), 'teacher_id' => $teacherId,
            'payload' => ['version' => 1, 'records' => array_map(fn ($record) => $record->toDraft(), $records)],
            'states' => $states,
            ...($targetTeacherId === null ? [] : ['target_teacher_id' => $targetTeacherId]),
        ]);
    }

    /** Acota qualsevol consulta amb dades personals al professor identificat en consola. */
    public function owned(string $id, string $teacherId): ItacaImportDraft
    {
        $draft = ItacaImportDraft::whereKey($id)->where('teacher_id', $teacherId)->first();
        if ($draft === null) {
            throw new RuntimeException('Esborrany no disponible per a este professor.');
        }
        return $draft;
    }

    /** Accés web del tutor destinatari, sense ampliar l'accés de la consola per propietari. */
    public function forTutor(string $id, \Intranet\Entities\Profesor $user): ItacaImportDraft
    {
        $draft = ItacaImportDraft::findOrFail($id);
        \Illuminate\Support\Facades\Gate::forUser($user)->authorize('confirm', $draft);
        return $draft;
    }

    /** Envia una sola vegada l'avís database, també des del comando sense sessió web. */
    public function notifyTutor(ItacaImportDraft $draft): bool
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($draft): bool {
            $locked = ItacaImportDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            if ($locked->tutor_notified_at !== null) {
                return false;
            }
            $target = \Intranet\Entities\Profesor::findOrFail($locked->target_teacher_id ?: $locked->teacher_id);
            app(\Intranet\Services\Notifications\NotificationService::class)->send(
                (string) $target->dni,
                __('itaca.notification_ready', [], 'ca'),
                route('itaca.import.index', ['draft' => $locked->id]),
                'Importació ITACA'
            );
            $locked->update(['tutor_notified_at' => now()]);
            return true;
        });
    }

    /** Rebutja versions desconegudes i reconstruïx només el contracte explícit. */
    public function records(ItacaImportDraft $draft): array
    {
        $payload = $draft->payload;
        if (!is_array($payload) || ($payload['version'] ?? null) !== 1 || !is_array($payload['records'] ?? null)) {
            throw new RuntimeException('Format o versió d’esborrany no compatible.');
        }
        return array_map(fn (array $record) => ItacaFctImportRecord::fromDraft($record), $payload['records']);
    }

    /** Inicialitza els estats amb el pla actual, sense guardar snapshots de decisions. */
    public function prepared(ItacaImportDraft $draft, ItacaFeImportPlan $plan): void
    {
        $states = $draft->states;
        foreach ($plan->entries as $entry) {
            $states[$entry['key']] = $entry['detail']['estat'] === 'existent'
                && $entry['detail']['motiu'] !== 'Repetida en esta lectura' ? 'existent' : 'pendent';
        }
        $draft->states = $states;
        $draft->save();
    }

    /** Guarda l'estat després d'una decisió; mai l'usa com a autorització per importar. */
    public function progress(ItacaImportDraft $draft, string $key, string $state): void
    {
        if (!in_array($state, ['creada', 'existent', 'pendent', 'omesa', 'no_processada', 'desconeguda'], true)) {
            throw new RuntimeException('Estat d’esborrany no vàlid.');
        }
        $draft->states = array_replace($draft->states, [$key => $state]);
        $draft->save();
    }

    /** Sincronitza estats del pla web sense guardar decisions com a aprovacions. */
    public function reviewStates(ItacaImportDraft $draft, array $states): void
    {
        $draft->states = array_replace($draft->states, array_map(
            fn ($state) => in_array($state, ['creada', 'existent', 'omesa', 'desconeguda', 'no_processada'], true) ? $state : 'pendent', $states
        ));
        $draft->save();
    }

    /** Elimina també els plans web derivats, que contenen una còpia privada de la lectura. */
    public function delete(ItacaImportDraft $draft): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($draft): void {
            if (\Illuminate\Support\Facades\Schema::hasTable('itaca_import_runs')) {
                \Intranet\Entities\ItacaImportRun::where('draft_id', $draft->id)->delete();
            }
            $draft->delete();
        });
    }

    /** Llista només metadades i recomptes, sense carregar ni mostrar la lectura. */
    public function summaries(string $teacherId, bool $includeAssigned = false): array
    {
        return ItacaImportDraft::where(function ($query) use ($teacherId, $includeAssigned): void {
            $query->where('teacher_id', $teacherId);
            if ($includeAssigned) {
                $query->orWhere('target_teacher_id', $teacherId);
            }
        })->orderByDesc('created_at')
            ->get(['id', 'created_at', 'states'])->map(function ($draft): array {
                $counts = array_count_values($draft->states);
                return [$draft->id, $draft->created_at->format('d/m/Y H:i'), count($draft->states),
                    ($counts['creada'] ?? 0) + ($counts['existent'] ?? 0), $counts['omesa'] ?? 0,
                    count($draft->states) - ($counts['creada'] ?? 0) - ($counts['existent'] ?? 0) - ($counts['omesa'] ?? 0)];
            })->all();
    }
}
