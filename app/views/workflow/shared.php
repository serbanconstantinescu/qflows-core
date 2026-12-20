<?php
//what a shared workflow offers (WorkflowController::shared): $wf, $live (its published version, null: not published now), $contract, $steps
$body = \util\VString::insert('<p class="small text-muted">From project <strong>{:project}</strong>. It runs there, with that project\'s credentials and tables.</p>', [ 'project' => \V::app()->html->escape((string)\V::app()->om->findById('Project', $wf->project)) ]);

if (!$live || $contract === null) {
    $body .= '<div class="alert alert-warning small py-2 mb-0"><i class="bi bi-exclamation-triangle me-2"></i>' . \V::t('It is not published now: calling it fails until its project publishes it again.') . '</div>';
} else {
    if ($contract['description'] !== '')
	$body .= \util\VString::insert('<p>{:text}</p>', [ 'text' => \V::app()->html->escape($contract['description']) ]);

    $types = \models\node\NodeTriggerCall::TYPES;
    $rows = '';
    foreach($contract['inputs'] as $i)
	$rows .= \util\VString::insert('<tr><td><code>{:name}</code></td><td>{:type}</td><td>{:required}</td><td>{:default}</td></tr>', [
	    'name' => \V::app()->html->escape((string)($i['name'] ?? '')),
	    'type' => \V::app()->html->escape($types[$i['type'] ?? 'text'] ?? \V::t('Any')),
	    'required' => !empty($i['required']) ? \V::t('Yes') : \V::t('No'),
	    'default' => \V::app()->html->escape((string)($i['default'] ?? '')),
	]);
    $body .= '<h6>' . \V::t('Inputs') . '</h6>' . ($rows !== ''
	? '<div class="table-responsive mb-3"><table class="table table-sm mb-0"><thead><tr><th>' . \V::t('Name') . '</th><th>' . \V::t('Type') . '</th><th>' . \V::t('Required') . '</th><th>' . \V::t('Default') . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
	: '<p class="small text-muted">' . \V::t('None') . '</p>');

    $body .= '<h6>' . \V::t('Outputs') . '</h6>' . ($contract['outputs']
	? '<p>' . implode(' ', array_map(fn($o) => \util\VString::insert('<code class="me-2">{:name}</code>', [ 'name' => \V::app()->html->escape($o) ]), $contract['outputs'])) . '</p>'
	: '<p class="small text-muted">' . \V::t('None') . '</p>');

    $items = '';
    foreach($steps as $s)
	$items .= \util\VString::insert('<li>{:title} <span class="text-muted small">{:type}</span></li>', [ 'title' => \V::app()->html->escape($s['title']), 'type' => \V::app()->html->escape($s['type']) ]);
    $body .= '<h6>' . \V::t('Steps') . '</h6><ol class="mb-0">' . $items . '</ol>';
}

$modal = new \sys\html\Modal([
    'title' => \V::app()->html->escape((string)$wf->name),
    'body' => $body,
    'footer' => "<button type='button' class='btn btn-secondary' data-bs-dismiss='modal'>" . \V::t('Close') . "</button>",
]);
echo $modal->render();
