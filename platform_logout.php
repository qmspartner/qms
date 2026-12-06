<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/platform.php';

unset($_SESSION['platform_admin']);
header('Location: platform_login.php');
exit;
