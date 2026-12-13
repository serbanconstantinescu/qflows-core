<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Atlassian: the steps and credential of Atlassian's products. Jira, Cloud or Data Center: Issues, Projects, API (NodeAppJira their base); the
    issue trigger: a JQL search on a schedule.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its steps as the tools of AI steps (hook agent:families:
    jira); its checks in the core's check suite (hook check:suites, outside the web: jira; checks.php, tests/)
*/

namespace plugins\Atlassian;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialJira' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialJira',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppJiraIssues' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppJiraIssues',
		'wfNode' => 'app::jira-issues',
	    ],
	    'NodeAppJiraProjects' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppJiraProjects',
		'wfNode' => 'app::jira-projects',
	    ],
	    'NodeAppJiraApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppJiraApi',
		'wfNode' => 'app::jira-api',
	    ],
	    'NodeTriggerJira' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerJira',
		'wfNode' => 'trigger::jira',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family jira
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['jira'] = [ 'label' => 'Jira', 'prefix' => 'jira', 'capability' => 'jira', 'base' => models\node\NodeAppJira::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: jira; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
