<?php

declare(strict_types=1);

namespace Intranet\Console\Commands;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Intranet\Application\AlumnoFct\ItacaFeImportService;
use Intranet\Application\AlumnoFct\ItacaFeImportPlan;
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
        $plan = new ItacaFeImportPlan($imports);
        $plan->prepare($reading['records'], fn (array $detail) => $this->chooseCentre($detail));
        $totals = $plan->totals();
        $ready = $totals['importable'];
        $existing = $totals['existent'];
        $pending = $totals['pendent'];
        $this->showPlan($plan);
        $warnings = array_values(array_unique(array_filter(array_map(
            fn ($entry) => $entry['detail']['estat'] === 'pendent' ? $entry['detail']['motiu'] : null,
            $plan->entries
        ))));
        $this->info("Estades importables: {$ready}. Existents: {$existing}. Pendents: {$pending}.");
        foreach ($warnings as $warning) {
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
        try {
            $result = $plan->import($teacherId);
            $created = $result->creades;
            $existing = $result->existents;
            $pending = $result->pendents;
            $warnings = $result->avisos();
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

    /** Mostra candidats de la mateixa empresa; deixar pendent és l'opció predeterminada. */
    private function chooseCentre(array $detail): ?string
    {
        $this->info('Centre d’ITACA: '.$detail['centre_itaca'].' — '.$detail['empresa'].' ('.$detail['cif'].')');
        $this->table(['ID', 'Centre existent', 'Adreça', 'Localitat', 'Criteri'], array_map(
            fn ($candidate) => [$candidate['id'], $candidate['nom'], $candidate['adreca'], $candidate['localitat'], $candidate['motiu']],
            $detail['candidats']
        ));
        $options = ['Deixar pendent'];
        $ids = [];
        foreach ($detail['candidats'] as $candidate) {
            $label = '#'.$candidate['id'].' '.$candidate['nom'];
            $options[] = $label;
            $ids[$label] = $candidate['id'];
        }
        $choice = $this->choice('Quin centre existent correspon al centre d’ITACA?', $options, 0);
        return $ids[$choice] ?? null;
    }

    /** Presenta totes les estades i les altes/canvis de nom abans de la confirmació global. */
    private function showPlan(ItacaFeImportPlan $plan): void
    {
        $rows = $new = $reused = $renames = [];
        foreach ($plan->entries as $entry) {
            $detail = $entry['detail'];
            $destination = $detail['id_centre'] === null ? $detail['centre'] : '#'.$detail['id_centre'].' '.$detail['centre'];
            $rows[] = [$detail['alumnat'], $detail['nia'], $detail['empresa'].' ('.$detail['cif'].')',
                $destination, $detail['inici'], $detail['fi'], $detail['hores'],
                $detail['estat'].($detail['motiu'] === '' ? '' : ': '.$detail['motiu'])];
            if ($detail['estat'] !== 'importable') {
                continue;
            }
            $identity = $detail['cif'].'|'.($detail['codi'] ?? $detail['centre_itaca']);
            if ($detail['id_centre'] === null) {
                $new[$identity] = [$detail['empresa'], $detail['cif'], $detail['centre_itaca'],
                    $detail['codi'], $detail['adreca'], $detail['localitat']];
            } else {
                $reused[$detail['id_centre']] = [$detail['id_centre'], $detail['centre'], $detail['criteri']];
                if ($detail['nom_anterior'] !== null) {
                    $renames[$detail['id_centre']] = [$detail['id_centre'], $detail['nom_anterior'],
                        $detail['centre_itaca'], $detail['criteri']];
                }
            }
        }
        $this->info('Estades previstes');
        $this->table(['Alumnat', 'NIA', 'Empresa / CIF', 'Centre de destí', 'Inici', 'Fi', 'Hores', 'Resultat'], $rows);
        $this->info('Centres nous: '.count($new));
        if ($new !== []) {
            $this->table(['Empresa', 'CIF', 'Centre nou', 'Codi ITACA', 'Adreça', 'Localitat'], array_values($new));
        }
        if ($reused !== []) {
            $this->info('Centres reutilitzats');
            $this->table(['ID', 'Nom actual', 'Criteri'], array_values($reused));
        }
        if ($renames !== []) {
            $this->info('Canvis de nom que s’aplicaran en confirmar');
            $this->table(['ID', 'Nom anterior', 'Nom d’ITACA', 'Criteri'], array_values($renames));
        }
    }

}
