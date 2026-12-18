<?php

namespace Intranet\Services\Calendar;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;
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
            $assistents = $actividad->profesores()->select('email')->get()->toArray();

            $calendar->addEvent(
                $actividad->name,
                $actividad->descripcion,
                $actividad->desde,
                $actividad->hasta,
                $assistents
            );
            $ids = $calendar->saveEvents();
            if (!empty($ids[$actividad->name])) {
                $actividad->google_calendar_event_id = $ids[$actividad->name];
                $actividad->save();
            }
        } catch (\Throwable $e) {
            Log::error('No s\'ha pogut sincronitzar l\'activitat amb el calendari de Google.', [
                'idActividad' => $actividad->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Consulta Google sense modificar l'activitat ni els esdeveniments. */
    public function comprovar(Actividad $actividad): array
    {
        $credentialsPath = (string) config('services.calendar.calendarCredentialsPath');
        if ($credentialsPath === '' || !file_exists(storage_path($credentialsPath))) {
            return ['estat' => 'error', 'enllacos' => []];
        }

        try {
            $events = app(GoogleCalendarService::class)->getCalendar()->events;
            $calendarId = config('services.calendar.calendarId');
            if ($actividad->google_calendar_event_id) {
                try {
                    $event = $events->get($calendarId, $actividad->google_calendar_event_id);
                } catch (\Google\Service\Exception $e) {
                    if (in_array($e->getCode(), [404, 410], true)) {
                        return ['estat' => 'absent', 'enllacos' => []];
                    }
                    throw $e;
                }
                return ['estat' => $event->getStatus() === 'cancelled' ? 'absent' : 'publicada', 'enllacos' => []];
            }

            $inici = Carbon::parse($actividad->getRawOriginal('desde'));
            $fi = Carbon::parse($actividad->getRawOriginal('hasta'));
            $options = ['timeMin' => $inici->copy()->subSecond()->toRfc3339String(),
                'timeMax' => $fi->copy()->addSecond()->toRfc3339String(), 'singleEvents' => true];
            $enllacos = [];
            $coincidencies = 0;
            do {
                $result = $events->listEvents($calendarId, $options);
                foreach ($result->getItems() as $event) {
                    $start = $event->getStart()?->getDateTime();
                    $end = $event->getEnd()?->getDateTime();
                    if ($event->getStatus() === 'cancelled' || !$start || !$end
                        || $event->getSummary() !== $actividad->name
                        || !Carbon::parse($start)->equalTo($inici) || !Carbon::parse($end)->equalTo($fi)) {
                        continue;
                    }
                    $coincidencies++;
                    $url = $event->getHtmlLink();
                    if ($url && parse_url($url, PHP_URL_SCHEME) === 'https'
                        && parse_url($url, PHP_URL_HOST) === 'www.google.com') {
                        $enllacos[] = $url;
                    } elseif ($url && parse_url($url, PHP_URL_SCHEME) === 'https'
                        && parse_url($url, PHP_URL_HOST) === 'calendar.google.com') {
                        $enllacos[] = $url;
                    }
                }
                $token = $result->getNextPageToken();
                if ($token) {
                    $options['pageToken'] = $token;
                }
            } while ($token);

            return ['estat' => $coincidencies ? 'possible' : 'sense_coincidencies', 'enllacos' => $enllacos];
        } catch (\Throwable $e) {
            Log::error('No s\'ha pogut comprovar el calendari de l\'activitat.', [
                'idActividad' => $actividad->id, 'error' => $e->getMessage(),
            ]);
            return ['estat' => 'error', 'enllacos' => []];
        }
    }
}
