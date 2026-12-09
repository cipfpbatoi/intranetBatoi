<?php

namespace Intranet\Console\Commands;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Console\Command;
use Intranet\Sao\ItacaFeReader;
use Intranet\Application\AlumnoFct\ItacaFeImportService;
use Intranet\Services\Automation\ItacaSessionService;

/** Previsualitza les FE del tutor autenticat sense persistir dades. */
class ItacaPreview extends Command
{
    protected $signature = 'itaca:preview {--manual : Completar el login en VNC}';
    protected $description = 'Llig les FE del tutor i mostra un resum sense importar-les';

    /** Demana la identitat i executa el lector dins de la sessió temporal. */
    public function handle(ItacaSessionService $sessions, ItacaFeImportService $imports): int
    {
        $dni = trim((string) $this->ask('DNI del professor que s’autentica'));
        $surname = trim((string) $this->ask('Cognom del tutor per cercar candidats'));
        if ($dni === '' || $surname === '') {
            $this->error('Cal indicar el DNI i el cognom.');
            return self::FAILURE;
        }
        $manual = (bool) $this->option('manual');
        $password = $manual ? '' : (string) $this->secret('Contrasenya ITACA');
        $this->info('Completa l’accés en '.config('itaca.vnc_url'));
        $preview = null;
        $readerStage = null;
        $browserLock = \Illuminate\Support\Facades\Cache::store(config('itaca.lock_store'))
            ->lock(\Intranet\Application\AlumnoFct\ItacaFeWebImportService::BROWSER_LOCK, 3600);
        if (!$browserLock->get()) {
            $this->error('El navegador ITACA està ocupat. Torna-ho a provar més tard.');
            return self::FAILURE;
        }
        try {
            $result = $sessions->diagnose($dni, $password, function (): void {
                $this->info('Esperant l’autenticació en Firefox.');
            }, $manual, 0, function (RemoteWebDriver $driver) use ($dni, $surname, &$preview, &$readerStage): void {
                $this->info('Llegint les formacions. No es guardarà cap registre.');
                $reader = new ItacaFeReader($driver);
                try {
                    $preview = $reader->read($dni, $surname);
                } finally {
                    $readerStage = $reader->stage();
                }
            });
        } finally {
            $browserLock->release();
        }
        if ($result['status'] !== 'ok' || $preview === null) {
            $this->error('No s’ha completat la lectura: '.($result['code'] ?? 'reading_failed'));
            if ($readerStage !== null) {
                $this->error('Pas del lector: '.$readerStage);
            }
            return self::FAILURE;
        }
        $placements = array_sum(array_map(fn ($record) => count($record->estades), $preview['records']));
        $this->info('FE vàlides: '.count($preview['records']).'. Estades: '.$placements.'.');
        foreach ($preview['warnings'] as $warning) {
            $this->warn($warning);
        }
        if ($preview['warnings'] !== []) {
            $this->error('Lectura incompleta. No s’ha importat cap dada.');
            return self::FAILURE;
        }
        $ready = $existing = $pending = 0;
        $warnings = [];
        $new = $reused = $codes = [];
        foreach ($preview['records'] as $record) {
            $check = $imports->preview($record);
            $ready += $check->importables;
            $existing += $check->existents;
            $pending += $check->pendents;
            $warnings = array_merge($warnings, $check->avisos());
            foreach ($check->altes as $type => $identities) {
                $new[$type] = ($new[$type] ?? []) + $identities;
            }
            foreach ($check->reutilitzacions as $type => $identities) {
                $reused[$type] = ($reused[$type] ?? []) + $identities;
            }
            $codes += $check->codisCentres;
        }
        $this->info("Estades importables: {$ready}. Existents: {$existing}. Pendents: {$pending}.");
        foreach (['empresa' => 'Empreses', 'centre' => 'Centres', 'instructor' => 'Instructors', 'colaboracio' => 'Col·laboracions'] as $type => $label) {
            $this->info($label.': '.count($new[$type] ?? []).' altes previstes, '.count($reused[$type] ?? []).' fitxes reutilitzades.');
        }
        $this->info('Centres locals amb codi ITACA pendent de vincular: '.count($codes).'.');
        foreach (array_unique($warnings) as $warning) {
            $this->warn($warning);
        }
        $this->info('Comprovació local completada. No s’ha importat cap dada.');
        return self::SUCCESS;
    }
}
