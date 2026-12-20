<?php
//create / update a data table column (modal): the form rendered with app.smartform (util\SmartForm; the choices shown and required
//when type == select), server errors on the fields; submitted as a regular form through app.pjax's submit handler
$isEdit = !empty($field);
if ($isEdit) {
    $t_ok = \V::t('Update');
    $t_title = \V::t('Update column');
    $actionUrl = \V::app()->createUrl('', [ 'id' => $dt->_id, 'key' => $field->key ]);
} else {
    $t_ok = \V::t('Create');
    $t_title = \V::t('Add column');
    $actionUrl = \V::app()->createUrl('', [ 'id' => $dt->_id ]);
}

$containerId = 'column-form-' . uniqid();
//the <form> SmartForm renders; the modal's submit button targets it with form="..."
$formId = $containerId . '-form';

//the fields come from the form model (models\datatable\FieldForm: labels, help, choices, rules -> required / requiredIf, ui settings) through
//util\SmartForm::modelFields; key, type and target are not editable once the column exists (their perm:update)
$schema = [
    'id' => $formId,
    'action' => $actionUrl,
    'method' => 'post',
    'fields' => \util\SmartForm::modelFields($form),
];

//current values (the posted ones when the server rejected them)
$values = $form->data();

//server-side errors: first message per field
$errors = [];
foreach((array)$form->errors() as $key => $messages)
    $errors[$key] = is_array($messages) ? (string)reset($messages) : (string)$messages;

//util\JSON::encode (same flags, shared)
$js = [
    'schema' => \util\JSON::encode($schema),
    'values' => \util\JSON::encode($values),
    'errors' => \util\JSON::encode((object)$errors),
];

$body = "<div id='{$containerId}'></div>";

$footer = "
<button type='button' class='btn btn-secondary' data-bs-dismiss='modal'>Cancel</button>
<button type='submit' form='{$formId}' class='btn btn-primary'>{$t_ok}</button>
";

$modal = new \sys\html\Modal([
    'title' => $t_title,
    'body' => $body,
    'footer' => $footer,
]);
echo $modal->render();

\V::app()->cs->addPageScript("
+function() {
    const container = document.getElementById('{$containerId}');
    if (!container)
	return;

    const form = new app.smartform(container, {$js['schema']});
    form.render();
    form.setData({$js['values']});

    //errors returned by the server
    const errors = {$js['errors']};
    Object.keys(errors).forEach((key) => {
	const field = form.fields.find((f) => f.key === key);
	if (field)
	    field.setInvalid(errors[key]);
    });
}();
");
