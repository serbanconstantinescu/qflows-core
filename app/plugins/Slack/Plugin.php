<?php

/*
    CLD: 2026-12-13T12:00:00+02:00: Slack: the steps and credential of Slack, as a workspace's app (a bot token): Messages, Channels, Users, Files, API (NodeAppSlack their
    base); the message trigger for agents (Slack's events at /trigger/slack/<token>: triggers/slack.php, or polling; its conversations' channel `slack`:
    NodeTriggerSlack::reply).
    Kept in the core's repository (util\Setup::PLUGINS), listed in plugins.json by default ("enabled": false turns it off; plugins.json.example: its entry as shipped).
    Its steps and credential registered here (\V::app()->om->registerObjects), as the core's are in data\SysObjects; its webhook in triggers/ (run by the core's
    controllers\TriggerController); its steps as the tools of AI steps (hook agent:families: slack); its checks in the core's check suite (hook check:suites, outside the web:
    slack; checks.php, tests/)
*/

namespace plugins\Slack;

class Plugin {
    public function __construct() {
	\V::app()->om->registerObjects([
	    'CredentialSlack' => [
		'class' => __NAMESPACE__ . '\\models\\credential\\CredentialSlack',
		'variant-of' => 'Credential',
	    ],
	    'NodeAppSlackMessages' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSlackMessages',
		'wfNode' => 'app::slack-messages',
	    ],
	    'NodeAppSlackChannels' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSlackChannels',
		'wfNode' => 'app::slack-channels',
	    ],
	    'NodeAppSlackUsers' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSlackUsers',
		'wfNode' => 'app::slack-users',
	    ],
	    'NodeAppSlackFiles' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSlackFiles',
		'wfNode' => 'app::slack-files',
	    ],
	    'NodeAppSlackApi' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeAppSlackApi',
		'wfNode' => 'app::slack-api',
	    ],
	    'NodeTriggerSlack' => [
		'class' => __NAMESPACE__ . '\\models\\node\\NodeTriggerSlack',
		'wfNode' => 'trigger::slack',
		'endpoint' => 'slack',
		'channel' => 'slack',
	    ],
	]);

	//its steps as the tools of AI steps (util\agent\Tools): the family slack
	\V::app()->hooks->addHook('agent:families', function(\ArrayObject $families) {
	    $families['slack'] = [ 'label' => 'Slack', 'prefix' => 'slack', 'capability' => 'slack', 'base' => models\node\NodeAppSlack::class ];
	});

	//this plugin's checks in the core's check suite (commands\CheckCommand, hook check:suites: slack; checks.php)
	if (\V::app()->config('app.mode') != 'web')
	    \V::app()->hooks->addHook('check:suites', function(\ArrayObject $suites) {
		foreach(require(__DIR__ . '/checks.php') as $name => $fn)
		    $suites[$name] = $fn;
	    });
    }
}
