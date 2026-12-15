<?php
//A real session, started before PHPUnit prints anything, so Pooch's CSRF helpers work
define('ROOT', __DIR__.'/fixtures');
$sessions = sys_get_temp_dir().'/pooch_signin_test_sessions';
if (!is_dir($sessions)) {
	mkdir($sessions, 0700, true);
}
ini_set('session.save_path', $sessions);
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
require dirname(__DIR__).'/vendor/autoload.php';
session_start();
