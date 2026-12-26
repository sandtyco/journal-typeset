<?php
// includes/cek_login.php
require_once __DIR__ . '/../config/setting.php';

if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
    header('Location: /jurnal-typeset/login.php');
    exit;
}