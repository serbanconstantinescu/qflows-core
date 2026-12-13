<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: GitHub: the steps and credential of GitHub, github.com or Enterprise Server: Issues, Pull Requests, Repository, Actions, API (NodeAppGitHub
    their base); the event trigger: a webhook at /trigger/github/<token> (triggers/github.php), or polling.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: github); its checks in the core's check suite (hook check:suites, outside the web:
    github; checks.php, tests/)
*/

namespace plugins\GitHub;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialGitHub' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGitHub',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppGitHubIssues' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitHubIssues',
		'wfNode' => 'app::github-issues',
	    ],
	    'NodeAppGitHubPulls' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitHubPulls',
		'wfNode' => 'app::github-pulls',
	    ],
	    'NodeAppGitHubRepository' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitHubRepository',
		'wfNode' => 'app::github-repository',
	    ],
	    'NodeAppGitHubActions' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitHubActions',
		'wfNode' => 'app::github-actions',
	    ],
	    'NodeAppGitHubApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitHubApi',
		'wfNode' => 'app::github-api',
	    ],
	    'NodeTriggerGitHub' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerGitHub',
		'wfNode' => 'trigger::github',
		'endpoint' => 'github',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family github
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['github'] = [ 'label' => 'GitHub', 'prefix' => 'github', 'capability' => 'github', 'base' => models\node\NodeAppGitHub::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: github; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
