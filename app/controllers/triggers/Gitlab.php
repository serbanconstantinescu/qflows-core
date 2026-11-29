<?php

/*
    CLD: 2026-11-26T00:00:00+02:00: the GitLab event trigger receiving a webhook (/trigger/gitlab/<token>, NodeTriggerGitLab, Receive: a webhook): GitLab POSTs JSON with the step's
    secret token in X-Gitlab-Token, the kind in object_kind (and X-Gitlab-Event), the delivery's ID in X-Gitlab-Event-UUID (or Idempotency-Key). An event chosen (and its
    actions, branches, project): one run of the published version, each delivery once; others are answered 200 and start nothing (GitLab turns a webhook off after repeated
    failures)
*/

namespace controllers\triggers;

use \models\node\NodeTriggerGitLab;

trait Gitlab {

    protected function gitlabReceive($req, $resp, $type) {
	[ $entry, $wf, $live, $node, $cfg, $raw ] = $this->open($req, $type);
	if (($cfg['receive'] ?? 'webhook') !== 'webhook')
	    $this->refuse(409, 'The step does not receive a webhook (Receive: Check a project on a schedule)');
	if (!\util\vendor\GitLab::verify((string)($_SERVER['HTTP_X_GITLAB_TOKEN'] ?? ''), (string)($cfg['secret'] ?? '')))
	    $this->refuse(401, 'Unauthorized (the secret token is not the step\'s)');
	$data = $this->json($raw);
	$this->requireRunnable($wf, $live);
	$delivery = (string)($_SERVER['HTTP_X_GITLAB_EVENT_UUID'] ?? $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
	$value = NodeTriggerGitLab::valueOf($data, $delivery);
	if (!NodeTriggerGitLab::wanted($cfg, $value)) {
	    $resp->sendJSON([ 'state' => 'ignored', 'event' => mb_substr((string)($value['event'] ?? ''), 0, 100), 'action' => mb_substr((string)($value['action'] ?? ''), 0, 100) ]);
	    return;
	}
	if (NodeTriggerGitLab::seenDelivery($wf, $entry->node, $delivery)) {
	    $resp->sendJSON([ 'state' => 'duplicate' ]);
	    return;
	}
	$started = NodeTriggerGitLab::startRuns($live, $node, [ $value + [ 'data' => self::clean($data) ] ]);
	$resp->sendJSON([ 'execution' => (string)$started[0]->_id, 'state' => 'accepted' ]);
    }
}
