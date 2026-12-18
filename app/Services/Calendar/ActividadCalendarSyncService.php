<?php

namespace Intranet\Services\Calendar;

use Illuminate\Support\Facades\Log;
use Intranet\Entities\Actividad;

/**
 * Sincronitza activitats amb el calendari extern de Google.
 *
 * Publica l'activitat al calendari configurat quan existixen credencials.
 * Les fallades es registran en el log i no impedisquen la transició
 * d'estat del flux que les crida.
 */
class ActividadCalendarSyncService
{
    /**
     * Publica l'activitat en el calendari de Google si hi ha credencials.
     *
     * Omet la publicació en silenci quan el fitxer de credencials no
     * existix (comportament llegat). Qualsevol fallada es captura i es
     * registra amb Log::error, ja que les alertes de sessió es perden en
     * fluxos com el panell Livewire. La data d'inici i fi es passa en el
     * format d'accessor de l'entitat (`d-m-Y H:i`), el que espera
     * GoogleCalendarService::dateToGoogle().
     */
    public function sync(Actividad $actividad): void
    {
        $credentialsPath = (string) config('services.calendar.calendarCredentialsPath');

        if ($credentialsPath === '' || !file_exists(storage_path($credentialsPath))) {
            return;
        }

        try {
            $calendar = app(GoogleCalendarService::class);
            $assistents = $activitat->profesores()->select('email')->get()->toArray();

            $calendar->addEvent(
                $activitat->name,
                $activitat->descripcion,
                $activitat->desde,
                $activitat->hasta,
                $assistents
            );
            $calendar->saveEvents();
        } catch (\Throwable $e) {
            Log::error('No s\'ha pogut sincronitzar l\'activitat amb el calendari de Google.', [
                'idActividad' => $activitat->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}