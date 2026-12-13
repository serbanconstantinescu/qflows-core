<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Google: the steps and credentials of Google Workspace and Google accounts, through Google's APIs as the signed-in user (OAuth:
    CredentialGoogleOAuth2): Gmail, Google Drive, Google Sheets, Google Calendar, Google Docs (NodeAppGoogle their base), the Gmail credential for IMAP (provides `imap`: the
    core's Read email); no trigger.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    gmail, googleDrive, googleSheets, googleCalendar, googleDocs); its checks in the core's check suite (hook check:suites, outside the web: gdrive, gsheets, gmail, gcalendar,
    gdocs; checks.php)
*/

namespace plugins\Google;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialGoogleMail' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGoogleMail',
		'variant-of' => 'Credential',
	    ],
	    'CredentialGoogleDrive' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGoogleDrive',
		'variant-of' => 'Credential',
	    ],
	    'CredentialGoogleSheets' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGoogleSheets',
		'variant-of' => 'Credential',
	    ],
	    'CredentialGoogleCalendar' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGoogleCalendar',
		'variant-of' => 'Credential',
	    ],
	    'CredentialGoogleDocs' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGoogleDocs',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppGoogleDrive' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGoogleDrive',
		'wfNode' => 'app::google-drive',
	    ],
	    'NodeAppGoogleSheets' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGoogleSheets',
		'wfNode' => 'app::google-sheets',
	    ],
	    'NodeAppGmail' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGmail',
		'wfNode' => 'app::gmail',
	    ],
	    'NodeAppGoogleCalendar' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGoogleCalendar',
		'wfNode' => 'app::google-calendar',
	    ],
	    'NodeAppGoogleDocs' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGoogleDocs',
		'wfNode' => 'app::google-docs',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the families gmail, googleDrive, googleSheets, googleCalendar, googleDocs
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['gmail'] = [ 'label' => 'Gmail', 'prefix' => 'gmail', 'capability' => null, 'steps' => [ models\node\NodeAppGmail::class ] ];
	    $families['googleDrive'] = [ 'label' => 'Google Drive', 'prefix' => 'gdrive', 'capability' => null, 'steps' => [ models\node\NodeAppGoogleDrive::class ] ];
	    $families['googleSheets'] = [ 'label' => 'Google Sheets', 'prefix' => 'gsheets', 'capability' => null, 'steps' => [ models\node\NodeAppGoogleSheets::class ] ];
	    $families['googleCalendar'] = [ 'label' => 'Google Calendar', 'prefix' => 'gcalendar', 'capability' => null, 'steps' => [ models\node\NodeAppGoogleCalendar::class ] ];
	    $families['googleDocs'] = [ 'label' => 'Google Docs', 'prefix' => 'gdocs', 'capability' => null, 'steps' => [ models\node\NodeAppGoogleDocs::class ] ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: gdrive, gsheets, gmail, gcalendar, gdocs; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
