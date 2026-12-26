<?php
// includes/header_ui.php
$pageTitle = $pageTitle ?? 'Jurnal Typeset';
$role      = $_SESSION['role'] ?? '';
$fullName  = $_SESSION['full_name'] ?? '';
$baseUrl   = '/jurnal-typeset';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/app.css">
	<link rel="shortcut icon" href="<?= $baseUrl ?>/assets/img/icon.png">
</head>
<body>
<nav style="display:flex;gap:12px;padding:12px;border-bottom:1px solid #ccc;margin-bottom:20px;">
    <strong>Jurnal Typeset</strong>
    <?php if ($role === 'admin'): ?>
        <a href="<?= $baseUrl ?>/admin/dashboard.php">Dashboard</a>
        <a href="<?= $baseUrl ?>/admin/editors.php">Editor</a>
        <a href="<?= $baseUrl ?>/admin/edisi.php">Edisi</a>
        <a href="<?= $baseUrl ?>/admin/template_jurnal.php">Template</a>
        <a href="<?= $baseUrl ?>/admin/penugasan.php">Penugasan</a>
    <?php elseif ($role === 'editor'): ?>
        <a href="<?= $baseUrl ?>/editor/dashboard.php">Artikel Saya</a>
        <a href="<?= $baseUrl ?>/editor/artikel_baru.php">Artikel Baru</a>
    <?php endif; ?>
    <span style="margin-left:auto;">
        <?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>) |
        <a href="<?= $baseUrl ?>/logout.php">Logout</a>
    </span>
</nav>
<main style="padding:0 16px 32px;">