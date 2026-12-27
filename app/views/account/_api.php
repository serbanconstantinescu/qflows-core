<?php
/*
    CLD: 2026-12-26T23:30:00+02:00: the REST API tab of the account's settings (AccountController::settings), for who may change the account: the projects whose REST API is on
    (Account::apiEnabled)
*/
$setting = 'api_projects';
$label = \V::t('REST API');
$intro = \V::t('Other programs can work with a project through its REST API: start and follow its workflows, read and change its data tables and files, with a token and the rights of the user who made it. When it is on, the project\'s menu shows <strong>REST API</strong>, where its members make their tokens. When it is off, the project\'s tokens stop working.');
require(dirname(__FILE__) . '/_project_switches.php');
