<?php

//the embeddable chat page (ChatController::open): the page is the chat, nothing around it

$this->pageTitle = $title;
$id = 'agent-chat-' . bin2hex(random_bytes(4));
echo \util\VString::insert('<div id="{:id}" class="d-flex flex-column" style="height: 100vh"></div>', [ 'id' => $id ]);
//CLD: 2026-12-21T10:00:00+02:00: with the app's commons (app.utils: escapeHtml, t / tn; layouts/_scripts.php is not on this page) and the translations of the visitor's language
$tr = \V::app()->translate;
if ($tr->lang !== \sys\Translate::DEFAULT)
    \V::app()->cs->addPageScriptFile(\V::app()->createUrl('/lang/js', [ 'l' => $tr->lang, 'v' => $tr->jsVersion($tr->lang) ]), []);
foreach([ 'app.utils.js', 'app.js', 'app.agentchat.js' ] as $asset)
    \V::app()->cs->addPageScriptFile('/js/' . $asset . '?' . @filemtime(BASE . '/public_html/js/' . $asset), []);
\V::app()->cs->addPageScript('AgentChat.start(' . \util\JSON::encode([ 'root' => $id, 'embed' => $token, 'greeting' => $greeting, 'title' => $title ]) . ');');
