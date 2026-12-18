<?php

namespace Intranet\Services\Calendar;

use DateTime;
use Google_Client;
use Google_Service_Calendar;
use Illuminate\Support\Facades\Log;
use Intranet\Services\UI\AppAlert as Alert;

/** Gestiona la publicació d'esdeveniments en el calendari de Google. */
class GoogleCalendarService
{
    protected $client;
    protected $events;

    public function __construct()
    {
        $this->client = new Google_Client();
        $this->client->setAuthConfig(storage_path(config('services.calendar.calendarCredentialsPath')));
        $this->client->setScopes(Google_Service_Calendar::CALENDAR);
        $this->client->setApplicationName(config('services.calendar.calendarApplicationName'));
        $this->client->setSubject(config('services.calendar.calendarSubject'));
        if ($this->client->isAccessTokenExpired()) {
            $this->client->refreshTokenWithAssertion();
        }
        $this->client->getAccessToken();
    }

    public function getClient()
    {
        return $this->client;
    }

    public function getCalendar()
    {
        return new Google_Service_Calendar($this->client);
    }

    public function addEvent($title, $description, $start, $end,$attendees = [])
    {
        $this->events[$title] = new \Google_Service_Calendar_Event([
            'summary' => $title,
            'description' => $description,
            'start' => [
                'dateTime' => self::dateToGoogle($start),
                'timeZone' => 'Europe/Madrid',
            ],
            'end' => [
                'dateTime' => self::dateToGoogle($end),
                'timeZone' => 'Europe/Madrid',
            ],
            'attendees' => $attendees,
            "creator"=> array(
                "email" => config('services.calendar.calendarSubject'),
                "displayName" => "CIPFP BATOI",
                "self"=> true
            ),
            "guestsCanInviteOthers" => false,
            "guestsCanModify" => false,
            "guestsCanSeeOtherGuests" => false,
        ]);
    }

    private static function dateToGoogle($dataHoraOriginal)
    {
        $dataHoraObjecte = DateTime::createFromFormat("d-m-Y H:i", $dataHoraOriginal);
        return  $dataHoraObjecte->format(DateTime::ATOM);
    }

    /** Publica els esdeveniments i retorna els identificadors obtinguts per títol. */
    public function saveEvents()
    {
        $calendar = $this->getCalendar();
        $ids = [];
        foreach ($this->events as $key => $event) {
            try {
                $created = $calendar->events->insert(config('services.calendar.calendarId'), $event);
                $ids[$key] = $created->getId();
                Alert::info("S'ha guardat l'esdeveniment($key) en el calendari");
            } catch (\Exception $e) {
                Log::error('No s\'ha pogut guardar l\'esdeveniment en el calendari de Google.', [
                    'event' => $key,
                    'error' => $e->getMessage(),
                ]);
                Alert::danger("No s'ha pogut guardar l'esdeveniment($key) en el calendari:". $e->getMessage());
            }
        }
        return $ids;
    }

}
