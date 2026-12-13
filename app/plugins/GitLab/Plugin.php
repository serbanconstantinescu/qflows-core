<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: GitLab: the steps and credential of GitLab, gitlab.com or self-managed: Issues, Merge Requests, Repository, Pipelines, API (NodeAppGitLab
    their base); the event trigger: a webhook at /trigger/gitlab/<token> (triggers/gitlab.php), or polling.
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: gitlab); its checks in the core's check suite (hook check:suites, outside the web:
    gitlab; checks.php, tests/)
*/

namespace plugins\GitLab;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialGitLab' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialGitLab',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppGitLabIssues' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitLabIssues',
		'wfNode' => 'app::gitlab-issues',
	    ],
	    'NodeAppGitLabMergeRequests' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitLabMergeRequests',
		'wfNode' => 'app::gitlab-merge-requests',
	    ],
	    'NodeAppGitLabRepository' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitLabRepository',
		'wfNode' => 'app::gitlab-repository',
	    ],
	    'NodeAppGitLabPipelines' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitLabPipelines',
		'wfNode' => 'app::gitlab-pipelines',
	    ],
	    'NodeAppGitLabApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppGitLabApi',
		'wfNode' => 'app::gitlab-api',
	    ],
	    'NodeTriggerGitLab' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerGitLab',
		'wfNode' => 'trigger::gitlab',
		'endpoint' => 'gitlab',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family gitlab
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['gitlab'] = [ 'label' => 'GitLab', 'prefix' => 'gitlab', 'capability' => 'gitlab', 'base' => models\node\NodeAppGitLab::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: gitlab; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
