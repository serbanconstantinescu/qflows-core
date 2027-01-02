<?php

//the documentation's pages (controllers\DocsController, views/docs; linked from other pages)

namespace util;

class Docs {
    //the URL of a page ($child: a child page, or null); each as in docs.json, or its id
    public static function pageUrl($section, $page = null, $child = null) {
	$params = [ 's' => is_array($section) ? $section['id'] : $section ];
	if ($page !== null)
	    $params['p'] = is_array($page) ? $page['id'] : $page;
	if ($child !== null)
	    $params['c'] = is_array($child) ? $child['id'] : $child;
	return \V::app()->createUrl('/docs/index', $params);
    }
}
