<?php

/*
    CLD: 2026-12-05T16:00:00+02:00: a new password, twice (new_password, cfm_password): complex, the two equal, not the signed-in user's current one. The forms that
    set a password extend it with their own fields (InviteForm, setup\AccountForm, MultiTenant RegisterForm) or use it as it is (the "forgot" link, SiteController::reset);
    ChangePasswordForm adds the current password
*/

namespace models\user;

class NewPasswordForm extends \sys\BaseModel {

    public function _init() {
	parent::_init();
	$this->_config['global'] = true;

	\util\Validator::add('matchConfirm', function($value, $format, $options) {
	    return ($value == @$options['values']['new_password']);
	});
	\util\Validator::add('isComplex', function($value) {
	    if ( !preg_match('/[a-z]/', $value) || !preg_match('/[A-Z]/', $value) ||
		 !preg_match('/[0-9]/', $value) || !preg_match('/[^\w]/', $value) || strlen($value) < 8)
		return false;
	    return true;
	});
	\util\Validator::add('notCurrentPassword', function($value, $format, $options) {
	    $user = \V::app()->om->findById('User', \V::app()->user->_id);
	    return !\V::app()->security->validatePasswordHash($value, $user->password);
	});

	//added to the rules of the schema (parent::_init: `required`, `validate` of the fields), not replacing them: the forms built on this one
	//check their own fields' rules too
	$this->validates['new_password'][] = [ 'isComplex', 'message' => 'Password should contain: letter, capitals, digits and special chars' ];
	$this->validates['cfm_password'][] = [ 'matchConfirm', 'message'=> 'Passwords dont match', ];

	if (!\V::app()->user->isGuest)
	    $this->validates['new_password'][] = [ 'notCurrentPassword', 'message' => 'New password cannot be the same as last one' ];
    }

    public function getSchema() {
	return [
	    //new password
	    [
		'key' => 'new_password',
		'type' => 'password',
		'label' => 'New Password',
		'required' => true,
	    ],
	    //confirm password
	    [
		'key' => 'cfm_password',
		'type' => 'password',
		'label' => 'Confirm Password',
		'required' => true,
	    ],
	];
    }
}
