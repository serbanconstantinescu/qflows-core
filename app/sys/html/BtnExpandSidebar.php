<?php

namespace sys\html;

/*
    <a href="#" class="btn-expand-sidebar d-none" title="Expand sidebar">
	<i class="bi bi-layout-sidebar-inset"></i>
    </a>
*/

class BtnExpandSidebar extends \sys\BaseObject {
    public function render() {
	return \V::app()->html->link(
	    '<i class="bi bi-layout-sidebar-inset"></i>',
	    '#',
	    //shown when the sidebar is kept collapsed (User prefs sidebar_collapsed)
	    [ 'class' => 'btn-expand-sidebar' . (empty(\V::app()->var('rt.prefs')['sidebar_collapsed']) ? ' d-none' : ''), 'title' => \V::t('Expand sidebar'), 'escape' => false ]
	);
    }
}