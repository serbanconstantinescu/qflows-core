<?php

/*
    this installation's own code as a web server for the check suite (CheckCommand::startServer, appClient), run by PHP's built-in server:
    php -S 127.0.0.1:<port> AppTestServer.php
    The site at BASE_URL may be another installation (its code is not what is checked). It sends no email: the constant defined here comes before app.env's
*/

$_SERVER['HTTPS'] = 'on';
define('SMTP_HOST', '');
//app.env's SMTP_HOST is ignored without a warning (sys\V sets its own handler later)
set_error_handler(fn($no, $message) => str_contains($message, 'SMTP_HOST already defined'));
require(dirname(__DIR__, 3) . '/public_html/index.php');
