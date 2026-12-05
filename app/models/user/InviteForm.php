<?php

/*
    the page of a project invitation (SiteController::invite) - the user's name, the password (twice). The password fields and
    their rules are NewPasswordForm's
*/

namespace models\user;

class InviteForm extends NewPasswordForm {

    //the names are required (the schema's `required` is not checked by form models)
    public function _init() {
	parent::_init();
	$this->validates['firstname'] = [ [ 'notEmpty', 'message' => 'Enter your first name' ] ];
	$this->validates['lastname'] = [ [ 'notEmpty', 'message' => 'Enter your last name' ] ];
    }

    public function getSchema() {
	return array_merge([
	    [ 'key' => 'firstname', 'type' => 'text', 'label' => 'First name', 'required' => true ],
	    [ 'key' => 'lastname', 'type' => 'text', 'label' => 'Last name', 'required' => true ],
	], parent::getSchema());
    }
}
