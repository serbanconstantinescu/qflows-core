<?php
/*
    CLD: 2026-12-27T12:00:00+02:00: the Guest links tab of the account's settings (AccountController::settings), for who may change the account: the projects whose Human tasks may be sent
    to people without a user (Account::guestsEnabled)
*/
$setting = 'guest_projects';
$label = \V::t('Guest links');
$intro = \V::t('A Human task can be sent by email to people without a user, such as customers or suppliers. Each gets a link to the task\'s form, which works for one answer. Whoever has the link can answer. When it is off, the project\'s links stop working.');
require(dirname(__FILE__) . '/_project_switches.php');
