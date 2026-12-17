<?php

declare(strict_types=1);

namespace Intranet\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Intranet\Application\AlumnoFct\ItacaFeBatchImportService;
use Intranet\Application\AlumnoFct\ItacaFeWebImportService;
use Throwable;

/** Prepara esborranys per a tots els tutors amb un compte configurat, sense confirmar estades. */
class ItacaPrepareAll extends Command
{
    /** Les credencials mai són arguments ni opcions de consola. */
    protected $signature = 'itaca:prepare-all
        {--tutor= : Limitar la passada al DNI d’un tutor}
        {--check : Validar configuració i tutors sense connectar a ITACA ni guardar dades}';

    /** Descripció publicada en l'ajuda d'Artisan. */
    protected $description = 'Prepara les FE noves d’ITACA i avisa cada tutor perquè les confirme';

    /** Publica un resum per tutor i només referències sanejades en cas de fallada. */
    public function handle(ItacaFeBatchImportService $batch, ItacaFeWebImportService $web): int
    {
        try {
            $report = $batch->run($this->option('tutor'), (bool) $this->option('check'));
        } catch (ValidationException $exception) {
            foreach ($exception->errors()['itaca'] ?? ['Configuració ITACA no vàlida.'] as $message) {
                $this->error($message);
            }
            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('No s’ha pogut completar el lot. Referència: '.$web->diagnostic($exception, 'comando_lot'));
            return self::FAILURE;
        }
        $this->table(['Tutor', 'Noves', 'Importades', 'En esborranys', 'Omeses', 'Avisos', 'Observacions'],
            array_map(fn ($row) => [$row['tutor'], $row['new'], $row['existing'], $row['pending'],
                $row['omitted'], $row['notified'], $row['reason']], $report['rows']));
        if ($report['reference'] !== null) {
            $this->error('Accés o sessió ITACA interromputs. Referència: '.$report['reference']);
        }
        $this->info($this->option('check') ? 'Comprovació local completada; no s’ha connectat a ITACA.'
            : 'Passada finalitzada. Les estades noves queden pendents de confirmació dels tutors.');
        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
