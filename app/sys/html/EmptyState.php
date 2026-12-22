<?php

namespace sys\html;

/*
    CLD: 2026-12-23T00:00:00Z: what a list shows while it has nothing: what it is for and how to start (also app.GridView's `emptyLayout`)

    new EmptyState([ 'icon' => 'bi-table', 'text' => \V::t('...'), 'buttons' => [ [ 'label' => \V::t('...'), 'icon' => 'bi-plus', 'href' => '/...' ], ... ] ])
	icon      Bootstrap icon
	text      one or two sentences (plain text)
	buttons   those this user may use (none: the text only): label, icon, and
		    href (post => true: a POST), or
		    click: the selector of a control of the grid clicked instead (app.GridView: data-empty-click), e.g. its Create menu
*/

class EmptyState extends \sys\BaseObject {
    public function __construct($config = []) {
	$defaults = [
	    'icon' => 'bi-inbox',
	    'text' => '',
	    'buttons' => [],
	];
	$config = \util\Set::merge($defaults, $config);
	parent::__construct($config);
    }

    public function render() {
	$html = \V::app()->html;
	$buttons = '';
	foreach($this->_config['buttons'] as $b) {
	    $isLink = isset($b['href']);
	    $buttons .= \util\VString::insert('<{:tag} {:attrs} class="btn btn-outline-primary btn-sm"><i class="bi {:icon} me-1"></i>{:label}</{:tag}>', [
		'tag' => $isLink ? 'a' : 'button',
		'attrs' => $isLink ? 'href="' . $html->escape($b['href']) . '"' . (empty($b['post']) ? '' : ' data-method="post"') : 'type="button" data-empty-click="' . $html->escape($b['click']) . '"',
		'icon' => $b['icon'],
		'label' => $html->escape($b['label']),
	    ]);
	}
	return \util\VString::insert('<div class="p-4 text-center text-body-secondary"><i class="bi {:icon} fs-2"></i><div class="mx-auto mt-2" style="max-width: 34rem">{:text}</div>{:buttons}</div>', [
	    'icon' => $this->_config['icon'],
	    'text' => $html->escape($this->_config['text']),
	    'buttons' => $buttons === '' ? '' : '<div class="d-flex flex-wrap justify-content-center gap-2 mt-3">' . $buttons . '</div>',
	]);
    }
}
