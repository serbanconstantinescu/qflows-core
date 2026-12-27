<?php

//Google Calendar (OAuth); the Google app needs the Google Calendar API enabled and the scope
//https://www.googleapis.com/auth/calendar (the calendars the account can open). Provides `gcalendar` (the Google Calendar step) and `http` (HTTP Request: a bearer token)

namespace plugins\Google\models\credential;

class CredentialGoogleCalendar extends \plugins\Google\models\credential\CredentialGoogleOAuth2 {
    public static $label = 'Google Calendar (OAuth)';
    public static $icon = 'bi-google';
    public static $provides = [ 'gcalendar', 'http' ];
    public static $appService = 'calendar';

    public static function serviceScope() {
	return 'https://www.googleapis.com/auth/calendar';
    }

    //the primary calendar, read from the Calendar API
    public function test() {
	$cal = static::getJson('https://www.googleapis.com/calendar/v3/calendars/primary', [ 'Authorization' => 'Bearer ' . $this->accessToken() ]);
	return 'Google Calendar of ' . ($cal['id'] ?? ($this->email ?: '?')) . (!empty($cal['timeZone']) ? " ({$cal['timeZone']})" : '');
    }
}
