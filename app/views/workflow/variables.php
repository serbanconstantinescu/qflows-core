<?php
$actionUrl = \V::app()->createUrl('', [ 'id' => $wf->_id ]);
$form_begin = \V::app()->form->create($wf, [ 'action' => $actionUrl ]);

$id = 'f-' . uniqid();

$body = "<div id='{$id}'></div>";

$form_end = \V::app()->form->end();

$footer = "
<button type='button' class='btn btn-secondary' data-bs-dismiss='modal'>" . \V::t('Cancel') . "</button>
<button type='submit' class='btn btn-primary'>" . \V::t('Update') . "</button>
";

$modal = new \sys\html\Modal([
    'title' => \V::t('Variables'),
    'body' => $body,
    'footer' => $footer,
    'beforeContent' => $form_begin,
    'afterContent' => $form_end,
    'size' => 'small',
]);
echo $modal->render();

$schema = [
    'fields' => [
	[
	    'type' => 'title',
	    'label' => 'ttttt',
	    'level' => 'h4',
	],
	[
	    'type' => 'editgrid',
	    'key' => 'contacts',
	    'label' => \V::t('Emergency contacts'),
	    'addLabel' => '+ Add contact',
	    'minRows' => 0,
	    'maxRows' => 5,
	    'allowDeleteReadOnlyRows' => false,
	    'default' => [
		[ 'name' => 'Grace Hopper', 'relation' => 'Colleague', 'phone' => '555-0101', '__readOnly' => true ],
	    ],
	    'components' => [
		[
		    'type' => 'text',
		    'key' => 'name',
		    'label' => \V::t('Name'),
		    'width' => 5,
		    'required' => true
		],
		[
		    'type' => 'select',
		    'key' => 'relation',
		    'label' => \V::t('Relation'),
		    'width' => 4,
		    'choices' =>  [
        		[ 'value' => 'us', 'label' => \V::t('United States') ],
        		[ 'value' => 'ro', 'label' => \V::t('Romania') ],
        		[ 'value' => 'de', 'label' => \V::t('Germany') ],
        		[ 'value' => 'fr', 'label' => \V::t('France') ],
    		    ]
		],
		[
		    'type' => 'text',
		    'key' => 'phone',
		    'label' => \V::t('Phone'),
		    'width' => 3
		]
	    ]
	],
    ],
];
$schema = \util\JSON::encode($schema);
$script = "
+function() {
    const container = document.getElementById('{$id}');
    let f = app.smartform.mount(container, $schema);
    f.render();
}()";
\V::app()->cs->addPageScript($script);
