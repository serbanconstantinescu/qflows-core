<?php

//the user's Change password page (UserController): the current password, then the new one twice (NewPasswordForm)

namespace models\user;

class ChangePasswordForm extends NewPasswordForm {

    public function _init() {
	parent::_init();

	\util\Validator::add('validCurrentPassword', function($value, $format, $options) {
	    $user = \V::app()->om->findById('User', \V::app()->user->_id);
	    return \V::app()->security->validatePasswordHash($value, $user->password);
	});
	$this->validates['crt_password'] = [
	    [ 'notEmpty', 'message' => 'Password is empty', ],
	    [ 'validCurrentPassword', 'message'=> 'Incorrect password', ],
	];
    }

    public function getSchema() {
	return array_merge([
	    //current password
	    [
		'key' => 'crt_password',
		'type' => 'password',
		'label' => 'Current Password',
	    ],
	], parent::getSchema());
    }
}
