<?php

//Google Sheets (OAuth); the Google app needs the Google Sheets API enabled and the scope
//https://www.googleapis.com/auth/spreadsheets (all the spreadsheets the account can open). Provides `gsheets` (the Google Sheets step) and `http` (HTTP Request: a bearer token).
//A Google Drive credential works for the Google Sheets step too (the Sheets API accepts the Drive scope)

namespace plugins\Google\models\credential;

class CredentialGoogleSheets extends \plugins\Google\models\credential\CredentialGoogleOAuth2 {
    public static $label = 'Google Sheets (OAuth)';
    public static $icon = 'bi-google';
    public static $provides = [ 'gsheets', 'http' ];
    public static $appService = 'sheets';

    public static function serviceScope() {
	return 'https://www.googleapis.com/auth/spreadsheets';
    }
}
