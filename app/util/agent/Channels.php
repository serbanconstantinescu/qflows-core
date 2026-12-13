<?php

/*
    where an agent's answers go when the conversation is not on a chat page: an email (threaded: In-Reply-To, References, its address to reply to), or
    (CLD: 2026-12-13T12:00:00+02:00) the channel of the trigger that started it, by its reply(): Teams, Slack (their plugins' NodeTriggerTeams, NodeTriggerSlack).
    The chat pages read the messages themselves (models\agent\AgentConversation).
    Channels::$sink: the check suite takes what would be sent (fn(kind, data) => what the call answers), so nothing leaves and no job reaches a running daemon;
    the triggers' reply() and the Microsoft plugin's NodeTriggerTeams::graph use it too
*/

namespace util\agent;

use util\Markdown;

class Channels {
    public static $sink = null;
    //the check suite: what Graph answers, by path
    public static $fake = [];

    public static function fakeAnswer(array $data) {
	return self::$fake[$data['path'] ?? ''] ?? [];
    }

    //CLD: 2026-12-13T12:00:00+02:00: answer $text (as $format, with $buttons) of $conv sent on its channel: email here; the chat pages' (app, embed) read it themselves;
    //another (teams, slack) by the trigger whose registry entry names it (`channel`; its class's reply(), as deliver). \RuntimeException when it cannot be sent
    public static function deliver(array $conv, $exec, $text, $format, array $buttons) {
	$channel = (string)$conv['channel'];
	if ($channel === 'email') {
	    self::email($conv, $exec, $text, $format, $buttons);
	    return;
	}
	if (in_array($channel, [ 'app', 'embed' ], true))
	    return;
	foreach(\V::app()->om->registry as $objDef) {
	    if (($objDef['channel'] ?? null) === $channel) {
		$objDef['class']::reply($conv, $exec, $text, $format, $buttons);
		return;
	    }
	}
	throw new \RuntimeException("the conversation's channel ({$channel}) is not on this server: its plugin is off or not installed");
    }

    //the buttons as lines of text, for a channel without buttons: the person answers with one of them
    public static function buttonsText(array $buttons) {
	return $buttons ? "\n\nReply with one of: " . implode(' / ', array_map(fn($b) => (string)$b['label'], $buttons)) : '';
    }

    //Re: <subject>, once
    public static function replySubject($subject) {
	$subject = trim((string)$subject);
	return preg_match('/^re:/i', $subject) ? $subject : 'Re: ' . $subject;
    }

    //the reply by email: to the sender, from the app's address, replies come back to the trigger's own address; its Message-ID kept, so the sender's answer finds this conversation
    private static function email(array $conv, $exec, $text, $format, array $buttons) {
	$mail = (array)($conv['mail'] ?? []);
	if (empty($mail['to']))
	    throw new \RuntimeException('the conversation has no address to answer to');
	$refs = array_values(array_map('strval', (array)($conv['refs'] ?? [])));
	$from = (string)\V::app()->config('mail.from');
	$domain = substr((string)strrchr($from, '@'), 1) ?: 'localhost';
	$id = bin2hex(random_bytes(12)) . '@' . $domain;
	$extra = self::buttonsText($buttons);
	$plain = ($format === 'markdown' ? Markdown::toText($text) : (string)$text) . $extra;
	$html = ($format === 'markdown' ? Markdown::toHtml($text) : nl2br(\V::app()->html->escape((string)$text), false)) . ($extra !== '' ? '<p>' . nl2br(\V::app()->html->escape(trim($extra)), false) . '</p>' : '');
	$data = [ 'aid' => (string)$exec->aid, 'to' => [ (string)$mail['to'] ], 'cc' => [], 'bcc' => [], 'reply_to' => (string)($mail['reply_to'] ?? ''), 'subject' => mb_substr(self::replySubject($mail['subject'] ?? ''), 0, 300),
	    'html' => $html, 'text' => $plain, 'images' => [], 'message_id' => $id, 'in_reply_to' => $refs ? end($refs) : '', 'references' => array_slice($refs, -20), 'auto_submitted' => true ];
	if (self::$sink)
	    (self::$sink)('email', $data);
	else
	    \models\Job::submit('\util\EmailSend::deliver', $data, [ 'aid' => $exec->aid, 'project' => $exec->project, 'delete_on_done' => true ]);
	\V::app()->om->updateOne('AgentConversation', [ '_id' => $conv['_id'], 'aid' => $conv['aid'] ], [ '$push' => [ 'refs' => [ '$each' => [ $id ], '$slice' => -\models\agent\AgentConversation::MAX_REFS ] ] ]);
    }
}
