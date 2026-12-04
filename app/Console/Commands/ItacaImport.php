<?php

declare(strict_types=1);

namespace Intranet\Console\Commands;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Intranet\Application\AlumnoFct\ItacaFeImportService;
use Intranet\Entities\Profesor;
use Intranet\Sao\ItacaFeReader;
use Intranet\Services\Automation\ItacaSessionService;
use Throwable;

/** Importa localment les FE després d'una lectura completa i confirmada. */
class ItacaImport extends Command
{
    /** Ordre amb autenticació manual per Firefox VNC. */
    protected $signature = 'itaca:import {--manual : Completar el login en VNC}';

    /** Descripció visible en l'ajuda d'Artisan. */
    protected $description = 'Importa les estades FE d’ITACA amb comprovació i confirmació prèvies';

    /** Valida l'entorn i la identitat abans de llegir i persistir les estades. */
    public function handle(ItacaSessionService $sessions, ItacaFeImportService $imports): int
    {
        if (!$this->option('manual')) {
            $this->error('Usa itaca:import --manual i completa l’accés en Firefox.');
            return self::FAILURE;
        }
        foreach (['centros' => 'itacaCode', 'alumno_fcts' => 'itacaImportKey'] as $table => $column) {
            if (!Schema::hasColumn($table, $column)) {
                $this->error('Falta l’esquema necessari: '.$table.'.'.$column.'. Aplica la migració corresponent abans d’importar.');
                return self::FAILURE;
            }
        }
        $dni = trim((string) $this->ask('DNI del professor que s’autentica'));
        $surname = trim((string) $this->ask('Cognom del tutor per cercar candidats'));
        if ($dni === '' || $surname === '') {
            $this->error('Cal indicar el DNI i el cognom.');
            return self::FAILURE;
        }
        // Es conserva la clau local encara que ITACA afija farciment al DNI.
        $teachers = Profesor::query()->select('dni')->get()->filter(
            fn (Profesor $teacher) => ItacaFeReader::document((string) $teacher->dni) === ItacaFeReader::document($dni)
        );
        if ($teachers->count() !== 1) {
            $this->error('El DNI no identifica un únic professor local. No s’ha importat cap dada.');
            return self::FAILURE;
        }
        $teacherId = (string) $teachers->first()->getKey();
        $this->info('Completa l’accés en '.config('itaca.vnc_url'));
        $reading = null;
        $stage = null;
        $session = $sessions->diagnose($dni, '', function (): void {
            $this->info('Esperant l’autenticació en Firefox.');
        }, true, 0, function (RemoteWebDriver $driver) use ($dni, $surname, &$reading, &$stage): void {
            $reader = app()->make(ItacaFeReader::class, ['driver' => $driver]);
            try {
                $reading = $reader->read($dni, $surname);
            } finally {
                $stage = $reader->stage();
            }
        });
        if ($session['status'] !== 'ok' || $reading === null || $reading['warnings'] !== []) {
            foreach ($reading['warnings'] ?? [] as $warning) {
                $this->warn($warning);
            }
            $this->error('Lectura incompleta. No s’ha importat cap dada. Pas: '.($stage ?? ($session['code'] ?? 'reading_failed')));
            return self::FAILURE;
        }
        $ready = $existing = $pending = 0;
        $warnings = [];
        $new = [];
        $seenImportable = [];
        foreach ($reading['records'] as $record) {
            foreach ($record->estades as $placement) {
                $key = $record->identityKey($placement);
                if (isset($seenImportable[$key])) {
                    $existing++;
                    continue;
                }
                $check = $imports->preview($record->withPlacements([$placement]));
                if ($check->importables > 0) {
                    $seenImportable[$key] = true;
                }
                $ready += $check->importables;
                $existing += $check->existents;
                $pending += $check->pendents;
                $warnings = array_merge($warnings, $check->avisos());
                foreach ($check->altes as $type => $identities) {
                    $new[$type] = ($new[$type] ?? []) + $identities;
                }
            }
        }
        $this->info("Estades importables: {$ready}. Existents: {$existing}. Pendents: {$pending}.");
        foreach (['empresa' => 'Empreses', 'centre' => 'Centres', 'instructor' => 'Instructors', 'colaboracio' => 'Col·laboracions'] as $type => $label) {
            $this->info($label.': '.count($new[$type] ?? []).' altes previstes.');
        }
        foreach (array_unique($warnings) as $warning) {
            $this->warn($warning);
        }
        if ($ready === 0) {
            $this->info('No hi ha estades noves importables. No s’ha importat cap dada.');
            return self::SUCCESS;
        }
        if (!$this->confirm('Vols importar les estades vàlides en la intranet?', false)) {
            $this->info('Importació cancel·lada. No s’ha importat cap dada.');
            return self::SUCCESS;
        }
        $shownWarnings = $warnings;
        $created = $existing = $pending = 0;
        $warnings = [];
        try {
            foreach ($reading['records'] as $record) {
                $result = $imports->import($record, $teacherId);
                $created += $result->creades;
                $existing += $result->existents;
                $pending += $result->pendents;
                $warnings = array_merge($warnings, $result->avisos());
            }
        } catch (Throwable) {
            $this->error('Importació interrompuda per un error tècnic. Pot haver-hi estades ja guardades; repetir la importació no les duplicarà.');
            return self::FAILURE;
        }
        foreach (array_unique(array_diff($warnings, $shownWarnings)) as $warning) {
            $this->warn($warning);
        }
        $this->info("Estades creades: {$created}. Existents: {$existing}. Pendents: {$pending}.");
        return self::SUCCESS;
    }
}
