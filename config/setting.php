<?php
// config/setting.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

define('BASE_PATH', dirname(__DIR__));
define('UPLOAD_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'uploads');
define('EXPORT_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'exports');
define('MAX_UPLOAD_BYTES', 5 * 1024 * 1024); // 5 MB