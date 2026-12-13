<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Microsoft: the steps and credentials of Microsoft 365 and Entra ID. Microsoft 365, through Microsoft Graph as the signed-in user (OAuth:
    CredentialMicrosoftOAuth2, CredentialMicrosoftGraph): Outlook Mail, Outlook Calendar, OneDrive / SharePoint, Excel, Teams (NodeAppMicrosoft their base), the Teams message
    trigger (polling; its conversations' channel `teams`: NodeTriggerTeams::reply), the mail credential for IMAP (provides `imap`: the core's Read email). Entra ID, as the
    tenant's app: Users, Groups, Access, API (NodeAppEntra their base), the change trigger (delta queries, or Graph's change notifications at /trigger/entra/<token>:
    triggers/entra.php). Hyper-V (since 0.99.1038; until then a product of the ITOps plugin): VMs, Checkpoints, Host, PowerShell (NodeAppHyperV their base; the core's
    util\WinRM: PowerShell over WinRM), the VM state trigger (polling). Microsoft Intune (since 0.99.1038, from ITOps too; Graph as the tenant's app, client credentials:
    util\Intune): Devices, Policies, Apps, Autopilot, API (NodeAppIntune their base), the device trigger (polling).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: entra, outlookMail, outlookCalendar, onedrive, excel, teams, hyperv, intune); its
    checks in the core's check suite (hook check:suites, outside the web: microsoft, entra, hyperV, intune; checks.php, tests/)
*/

namespace plugins\Microsoft;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialMicrosoftMail' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialMicrosoftMail',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMicrosoftOutlook' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialMicrosoftOutlook',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMicrosoftCalendar' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialMicrosoftCalendar',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMicrosoftFiles' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialMicrosoftFiles',
		'variant-of' => 'Credential',
	    ],
	    'CredentialMicrosoftTeams' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialMicrosoftTeams',
		'variant-of' => 'Credential',
	    ],
	    'CredentialEntra' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialEntra',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppOutlookMail' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppOutlookMail',
		'wfNode' => 'app::outlook-mail',
	    ],
	    'NodeAppOutlookCalendar' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppOutlookCalendar',
		'wfNode' => 'app::outlook-calendar',
	    ],
	    'NodeAppOneDrive' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppOneDrive',
		'wfNode' => 'app::onedrive',
	    ],
	    'NodeAppExcel' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppExcel',
		'wfNode' => 'app::excel',
	    ],
	    'NodeAppTeams' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppTeams',
		'wfNode' => 'app::teams',
	    ],
	    'NodeTriggerTeams' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerTeams',
		'wfNode' => 'trigger::teams',
		'channel' => 'teams',
	    ],
	    'NodeAppEntraUsers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppEntraUsers',
		'wfNode' => 'app::entra-users',
	    ],
	    'NodeAppEntraGroups' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppEntraGroups',
		'wfNode' => 'app::entra-groups',
	    ],
	    'NodeAppEntraAccess' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppEntraAccess',
		'wfNode' => 'app::entra-access',
	    ],
	    'NodeAppEntraApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppEntraApi',
		'wfNode' => 'app::entra-api',
	    ],
	    'NodeTriggerEntra' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerEntra',
		'wfNode' => 'trigger::entra',
		'endpoint' => 'entra',
	    ],
	    //CLD: 2026-12-13T12:00:00+02:00: Hyper-V (util\WinRM: PowerShell over WinRM; VM state trigger) (until 0.99.1038 a product of the ITOps plugin)
	    //a Hyper-V host (the Hyper-V steps and VM state trigger; PowerShell over WinRM)
	    'CredentialHyperV' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialHyperV',
		'variant-of' => 'Credential',
	    ],
	    //Hyper-V (one step per area, NodeAppHyperV their base; the VM state trigger, polling)
	    'NodeAppHyperVVms' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppHyperVVms',
		'wfNode' => 'app::hyperv-vms',
	    ],
	    'NodeAppHyperVCheckpoints' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppHyperVCheckpoints',
		'wfNode' => 'app::hyperv-checkpoints',
	    ],
	    'NodeAppHyperVHost' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppHyperVHost',
		'wfNode' => 'app::hyperv-host',
	    ],
	    'NodeAppHyperVPowerShell' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppHyperVPowerShell',
		'wfNode' => 'app::hyperv-powershell',
	    ],
	    'NodeTriggerHyperV' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerHyperV',
		'wfNode' => 'trigger::hyperv',
	    ],

	    //CLD: 2026-12-13T12:00:00+02:00: Microsoft Intune (util\Intune: Graph, client credentials; device trigger) (until 0.99.1038 a product of the ITOps plugin)
	    //a Microsoft Intune tenant's app (the Intune steps and device trigger)
	    'CredentialIntune' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialIntune',
		'variant-of' => 'Credential',
	    ],
	    //Microsoft Intune (one step per area, NodeAppIntune their base; the device trigger: devices read on a schedule)
	    'NodeAppIntuneDevices' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppIntuneDevices',
		'wfNode' => 'app::intune-devices',
	    ],
	    'NodeAppIntunePolicies' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppIntunePolicies',
		'wfNode' => 'app::intune-policies',
	    ],
	    'NodeAppIntuneApps' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppIntuneApps',
		'wfNode' => 'app::intune-apps',
	    ],
	    'NodeAppIntuneAutopilot' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppIntuneAutopilot',
		'wfNode' => 'app::intune-autopilot',
	    ],
	    'NodeAppIntuneApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppIntuneApi',
		'wfNode' => 'app::intune-api',
	    ],
	    'NodeTriggerIntune' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerIntune',
		'wfNode' => 'trigger::intune',
	    ],

	]);

	//its steps as the tools of AI steps (util\agent\Tools): the families entra, outlookMail, outlookCalendar, onedrive, excel, teams, hyperv, intune
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['entra'] = [ 'label' => 'Entra ID', 'prefix' => 'entra', 'capability' => 'entra', 'base' => models\node\NodeAppEntra::class ];
	    $families['outlookMail'] = [ 'label' => 'Outlook Mail', 'prefix' => 'outlook_mail', 'capability' => null, 'steps' => [ models\node\NodeAppOutlookMail::class ] ];
	    $families['outlookCalendar'] = [ 'label' => 'Outlook Calendar', 'prefix' => 'outlook_calendar', 'capability' => null, 'steps' => [ models\node\NodeAppOutlookCalendar::class ] ];
	    $families['onedrive'] = [ 'label' => 'OneDrive / SharePoint', 'prefix' => 'onedrive', 'capability' => null, 'steps' => [ models\node\NodeAppOneDrive::class ] ];
	    $families['excel'] = [ 'label' => 'Excel', 'prefix' => 'excel', 'capability' => null, 'steps' => [ models\node\NodeAppExcel::class ] ];
	    $families['teams'] = [ 'label' => 'Microsoft Teams', 'prefix' => 'teams', 'capability' => null, 'steps' => [ models\node\NodeAppTeams::class ] ];
	    $families['hyperv'] = [ 'label' => 'Hyper-V', 'prefix' => 'hyperv', 'capability' => 'hyperv', 'base' => models\node\NodeAppHyperV::class ];
	    $families['intune'] = [ 'label' => 'Microsoft Intune', 'prefix' => 'intune', 'capability' => 'intune', 'base' => models\node\NodeAppIntune::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: microsoft, entra, hyperV, intune; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
