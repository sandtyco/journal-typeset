<?php
// admin/editors.php
require_once __DIR__ . '/../includes/cek_admin.php';
require_once __DIR__ . '/../config/conn.php';

$message = '';
$error   = '';

// CSRF token sederhana untuk keamanan form POST di PHP 7.4
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrfToken, $postedToken)) {
        $error = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
    } else {
        $action = $_POST['action'] ?? '';

        // 1. Tambah editor baru
        if ($action === 'create') {
            $fullName = trim($_POST['full_name'] ?? '');
            $email    = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';

            if ($fullName === '' || $email === '' || $password === '') {
                $error = 'Nama lengkap, email, dan password wajib diisi.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Format email tidak valid.';
            } elseif (strlen($password) < 8) {
                $error = 'Password minimal 8 karakter.';
            } else {
                $cek = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
                $cek->execute(['email' => $email]);
                if ($cek->fetch()) {
                    $error = 'Email tersebut sudah terdaftar.';
                } else {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare(
                        "INSERT INTO users (full_name, email, password_hash, role, is_active)
                         VALUES (:full_name, :email, :password_hash, 'editor', 1)"
                    );
                    $stmt->execute([
                        'full_name'     => $fullName,
                        'email'         => $email,
                        'password_hash' => $hash,
                    ]);
                    $message = 'Akun editor baru berhasil ditambahkan.';
                }
            }
        }

        // 2. Aktifkan / nonaktifkan editor
        if ($action === 'toggle_active') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $nextActive = ((int)($_POST['is_active'] ?? 1) === 1) ? 0 : 1;

            if ($userId <= 0) {
                $error = 'ID pengguna tidak valid.';
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE users SET is_active = :active
                     WHERE id = :id AND role = 'editor'"
                );
                $stmt->execute([
                    'active' => $nextActive,
                    'id'     => $userId,
                ]);
                if ($stmt->rowCount() > 0) {
                    $message = $nextActive === 1 ? 'Akun editor diaktifkan.' : 'Akun editor dinonaktifkan.';
                } else {
                    $error = 'Akun editor tidak ditemukan atau bukan role editor.';
                }
            }
        }

        // 3. Reset password editor
        if ($action === 'reset_password') {
            $userId      = (int)($_POST['user_id'] ?? 0);
            $newPassword = $_POST['new_password'] ?? '';

            if ($userId <= 0 || strlen($newPassword) < 8) {
                $error = 'Password baru minimal 8 karakter.';
            } else {
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare(
                    "UPDATE users SET password_hash = :hash
                     WHERE id = :id AND role = 'editor'"
                );
                $stmt->execute([
                    'hash' => $hash,
                    'id'   => $userId,
                ]);
                if ($stmt->rowCount() > 0) {
                    $message = 'Password editor berhasil direset.';
                } else {
                    $error = 'Gagal mereset password editor.';
                }
            }
        }
    }
}

// Ambil daftar editor beserta jumlah artikel yang ditugaskan
$sql = "SELECT u.id, u.full_name, u.email, u.is_active, u.created_at,
               COUNT(a.id) AS total_articles
        FROM users u
        LEFT JOIN articles a ON a.assigned_editor_id = u.id
        WHERE u.role = 'editor'
        GROUP BY u.id, u.full_name, u.email, u.is_active, u.created_at
        ORDER BY u.full_name ASC";
$editors = $pdo->query($sql)->fetchAll();

$pageTitle = 'Kelola Editor - Jurnal Typeset';
require_once __DIR__ . '/../includes/header_ui.php';
?>
<h1>Kelola Akun Editor</h1>

<?php if ($message !== ''): ?>
    <p style="color:green;"><strong><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <p style="color:red;"><strong><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>

<h2>Tambah Editor Baru</h2>
<form method="post" style="margin-bottom:24px;">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="create">

    <label>Nama Lengkap</label><br>
    <input type="text" name="full_name" required><br><br>

    <label>Email</label><br>
    <input type="email" name="email" required><br><br>

    <label>Password Awal (min. 8 karakter)</label><br>
    <input type="password" name="password" minlength="8" required><br><br>

    <button type="submit">Simpan Editor</button>
</form>

<h2>Daftar Editor</h2>
<table border="1" cellpadding="8" cellspacing="0" width="100%">
    <thead>
        <tr>
            <th>Nama</th>
            <th>Email</th>
            <th>Jumlah Artikel</th>
            <th>Status</th>
            <th>Terdaftar</th>
            <th>Aksi</th>
        </tr>
    </thead>
    <tbody>
    <?php if (empty($editors)): ?>
        <tr><td colspan="6">Belum ada akun editor.</td></tr>
    <?php else: ?>
        <?php foreach ($editors as $ed): ?>
            <tr>
                <td><?= htmlspecialchars($ed['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($ed['email'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= (int)$ed['total_articles'] ?></td>
                <td><?= ((int)$ed['is_active'] === 1) ? 'Aktif' : 'Nonaktif' ?></td>
                <td><?= htmlspecialchars($ed['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                <td>
                    <form method="post" style="display:inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="toggle_active">
                        <input type="hidden" name="user_id" value="<?= (int)$ed['id'] ?>">
                        <input type="hidden" name="is_active" value="<?= (int)$ed['is_active'] ?>">
                        <button type="submit">
                            <?= ((int)$ed['is_active'] === 1) ? 'Nonaktifkan' : 'Aktifkan' ?>
                        </button>
                    </form>

                    <form method="post" style="display:inline;margin-left:8px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="user_id" value="<?= (int)$ed['id'] ?>">
                        <input type="password" name="new_password" placeholder="Password baru" minlength="8" required>
                        <button type="submit">Reset Password</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer_ui.php'; ?>