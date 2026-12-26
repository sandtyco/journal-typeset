<?php
// login.php
require_once __DIR__ . '/config/conn.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$baseUrl = '/jurnal-typeset';

// Jika sudah login, arahkan sesuai role
if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    $dest = ($_SESSION['role'] === 'admin')
        ? $baseUrl . '/admin/dashboard.php'
        : $baseUrl . '/editor/dashboard.php';
    header('Location: ' . $dest);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$error = '';
$emailInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    $emailInput  = trim($_POST['email'] ?? '');
    $password    = (string)($_POST['password'] ?? '');

    if (!hash_equals($csrfToken, $postedToken)) {
        $error = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
    } elseif ($emailInput === '' || $password === '') {
        $error = 'Email dan kata sandi wajib diisi.';
    } else {
        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, password_hash, role, is_active
             FROM users
             WHERE email = :email_login
             LIMIT 1'
        );
        $stmt->execute(['email_login' => $emailInput]);
        $user = $stmt->fetch();

        if (!$user || (int)$user['is_active'] !== 1 || !password_verify($password, (string)$user['password_hash'])) {
            $error = 'Email atau kata sandi tidak sesuai, atau akun belum aktif.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id']   = (int)$user['id'];
            $_SESSION['full_name'] = (string)$user['full_name'];
            $_SESSION['email']     = (string)$user['email'];
            $_SESSION['role']      = (string)$user['role'];

            $dest = ($user['role'] === 'admin')
                ? $baseUrl . '/admin/dashboard.php'
                : $baseUrl . '/editor/dashboard.php';
            header('Location: ' . $dest);
            exit;
        }
    }
}

$settings = $pdo->query('SELECT journal_name, short_name, logo_path FROM journal_settings WHERE id = 1 LIMIT 1')->fetch() ?: [];
$journalName = $settings['journal_name'] ?? 'Jurnal Typeset';
$logoUrl     = $baseUrl . '/' . ltrim($settings['logo_path'] ?? 'assets/img/logo_jurnal.png', '/');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk - <?= htmlspecialchars($journalName, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/app.css">
    <link rel="shortcut icon" href="<?= $baseUrl ?>/assets/img/icon.png">
    <style>
        .login-wrap {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }

        .login-card {
            width: 100%;
            max-width: 420px;
            background: var(--bg-surface);
            border: 1px solid var(--border-color);
            border-top: 4px solid var(--primary);
            border-radius: var(--radius);
            padding: 28px 26px;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.1);
        }

        .login-brand {
            text-align: center;
            margin-bottom: 20px;
        }

        .login-brand img {
            max-height: 100px;
            width: auto;
            margin-bottom: 10px;
        }

        .login-brand h1 {
            margin: 0;
            border: none;
            padding: 0;
            font-size: 20px;
            color: var(--primary);
        }

        .login-brand p {
            margin: 4px 0 0;
            font-size: 13px;
            color: var(--text-muted);
        }

        .login-card form {
            background: transparent;
            border: none;
            padding: 0;
            box-shadow: none;
        }

        .field-group {
            margin-bottom: 14px;
        }

        .field-group label {
            display: block;
            margin-bottom: 5px;
        }

        .field-group input {
            width: 100%;
        }

        .btn-login {
            width: 100%;
            padding: 10px 16px;
            font-size: 14px;
            margin-top: 4px;
        }

        .login-footer {
            margin-top: 18px;
            padding-top: 14px;
            border-top: 1px solid #e2e8f0;
            text-align: center;
            font-size: 12px;
            color: var(--text-muted);
        }
    </style>
</head>
<body>
    <div class="login-wrap">
        <div class="login-card">
            <div class="login-brand">
                <img src="assets/img/logo.jpg" width="200" alt="Logo Jurnal">
                <h1><?= htmlspecialchars($journalName, ENT_QUOTES, 'UTF-8') ?></h1>
                <p>Masuk ke panel Admin &amp; Editor</p>
            </div>

            <?php if ($error !== ''): ?>
                <p style="color:red;"><strong><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></strong></p>
            <?php endif; ?>

            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

                <div class="field-group">
                    <label for="email">Email</label>
                    <input id="email" type="email" name="email" value="<?= htmlspecialchars($emailInput, ENT_QUOTES, 'UTF-8') ?>" required autofocus>
                </div>

                <div class="field-group">
                    <label for="password">Kata Sandi</label>
                    <input id="password" type="password" name="password" required>
                </div>

                <button type="submit" class="btn-login">Masuk</button>
            </form>

            <div class="login-footer">
                PHP 7.4 Native &bull; WampServer Local Typesetting
            </div>
        </div>
    </div>
</body>
</html>