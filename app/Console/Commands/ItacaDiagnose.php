<?php

namespace Intranet\Console\Commands;

use Illuminate\Console\Command;
use Intranet\Services\Automation\ItacaSessionService;

/** Diagnòstic interactiu d'accés a ITACA, sense importar dades. */
class ItacaDiagnose extends Command
{
    protected $signature = 'itaca:diagnose {--manual : Introduir les credencials en el navegador VNC} {--inspect=0 : Segons de sessió oberta després del login (màxim 1800)}';
    protected $description = 'Comprova l’accés a ITACA amb Selenium i Firefox';

    /** Executa el login amb entrada privada o intervenció en VNC. */
    public function handle(ItacaSessionService $service): int
    {
        $manual = (bool) $this->option('manual');
        $this->info('Obri '.config('itaca.vnc_url').' per completar l’accés.');
        $username = $manual ? 'manual' : (string) $this->ask('Usuari ITACA');
        $password = $manual ? 'manual' : (string) $this->secret('Contrasenya ITACA');
        $browserLock = \Illuminate\Support\Facades\Cache::store(config('itaca.lock_store'))
            ->lock(\Intranet\Application\AlumnoFct\ItacaFeWebImportService::BROWSER_LOCK, 3600);
        if (!$browserLock->get()) {
            $this->error('El navegador ITACA està ocupat. Torna-ho a provar més tard.');
            return self::FAILURE;
        }
        try {
            $result = $service->diagnose($username, $password, function (string $status): void {
                $this->info($status === 'authenticated_inspection'
                    ? 'Accés verificat. Firefox es manté obert per a inspecció en lectura.'
                    : 'Esperant l’autenticació en la finestra VNC.');
            }, $manual, max(0, (int) $this->option('inspect')));
        } finally {
            $browserLock->release();
        }
        if ($result['status'] === 'ok') {
            $this->info('Accés a ITACA verificat.');
            return self::SUCCESS;
        }
        $this->error('No s’ha pogut verificar l’accés: '.$result['code']);
        return self::FAILURE;
    }
}
