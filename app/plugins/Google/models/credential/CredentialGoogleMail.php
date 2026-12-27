<?php

//Gmail / Google Workspace mailbox over IMAP with OAuth (XOAUTH2); the Google app needs the Gmail API scope https://mail.google.com/
//a variant of models\Credential (base CredentialGoogleOAuth2);

namespace plugins\Google\models\credential;

class CredentialGoogleMail extends \plugins\Google\models\credential\CredentialGoogleOAuth2 {
    public static $label = 'Google Mail (OAuth)';
    public static $icon = 'bi-google';
    public static $group = 'Email';
    //gmail: the Gmail step, Gmail API (the scope https://mail.google.com/ covers it; the Google app needs the Gmail API enabled)
    public static $provides = [ 'imap', 'gmail' ];
    public static $appService = 'mail';

    public static function serviceScope() {
	return 'https://mail.google.com/';
    }

    public function openImap() {
	return \models\credential\ImapConnect::openXoauth2($this, 'imap.gmail.com');
    }

    public function test() {
	return \models\credential\ImapConnect::test($this);
    }
}
