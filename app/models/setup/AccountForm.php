<?php

//step 3 of the initial setup (SetupController::account) - the first account and its owner: username, email, names, the password twice
//. The password fields and their rules are NewPasswordForm's

namespace models\setup;

class AccountForm extends \models\user\NewPasswordForm {

    public function getSchema() {
	return array_merge([
	    [ 'key' => 'account_name', 'type' => 'text', 'label' => 'Company or team', 'required' => true,
		'validate' => [ [ 'lengthBetween', 'min' => 1, 'max' => 100, 'message' => 'At most 100 characters' ] ] ],
	    [ 'key' => 'username', 'type' => 'text', 'label' => 'Username', 'required' => true,
		'validate' => [ [ 'regex', 'pattern' => '^[A-Za-z0-9_.-]{2,40}$', 'message' => 'Letters, digits, dot, dash or underscore (2 to 40)' ] ] ],
	    [ 'key' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true, 'transform' => 'tolower' ],
	    [ 'key' => 'firstname', 'type' => 'text', 'label' => 'First name', 'required' => true ],
	    [ 'key' => 'lastname', 'type' => 'text', 'label' => 'Last name', 'required' => true ],
	], parent::getSchema());
    }
}
