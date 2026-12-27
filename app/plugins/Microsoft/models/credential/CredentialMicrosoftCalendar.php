<?php

//Outlook Calendar over Microsoft Graph (OAuth); delegated permission Calendars.ReadWrite (+ Calendars.Read.Shared: the free / busy times of
//others). Provides `mscalendar` (the Outlook Calendar step) and `http`

namespace plugins\Microsoft\models\credential;

class CredentialMicrosoftCalendar extends \plugins\Microsoft\models\credential\CredentialMicrosoftGraph {
    public static $label = 'Outlook Calendar (Microsoft Graph)';
    public static $permissions = [ 'Calendars.ReadWrite', 'Calendars.Read.Shared' ];
    public static $provides = [ 'mscalendar', 'http' ];
    public static $appService = 'calendar';
}
