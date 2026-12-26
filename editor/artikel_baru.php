<?php
// editor/artikel_baru.php
require_once __DIR__ . '/../includes/cek_login.php';
require_once __DIR__ . '/../config/conn.php';

if ($_SESSION['role'] !== 'editor') {
    header('Location: /jurnal-typeset/admin/dashboard.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$error = '';

// Ambil daftar edisi untuk pilihan dropdown
$issues = $pdo->query(
    "SELECT id, volume, issue_number, publish_year, title
     FROM issues
     ORDER BY publish_year DESC, volume DESC, issue_number DESC"
)->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrfToken, $postedToken)) {
        $error = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
    } else {
        $title   = trim($_POST['title'] ?? '');
        $issueId = (int)($_POST['issue_id'] ?? 0);

        if ($title === '') {
            $error = 'Judul artikel wajib diisi.';
        } else {
            $editorId = (int)$_SESSION['user_id'];
            $issueParam = $issueId > 0 ? $issueId : null;

            $stmt = $pdo->prepare(
                "INSERT INTO articles (
                    issue_id, assigned_editor_id, created_by,
                    title, abstract_html, abstract_word_count, status
                 ) VALUES (
                    :issue_id, :assigned_editor_id, :created_by,
                    :title, '', 0, 'draft'
                 )"
            );
            $stmt->execute([
                'issue_id'           => $issueParam,
                'assigned_editor_id' => $editorId,
                'created_by'         => $editorId,
                'title'              => $title,
            ]);

            $newId = (int)$pdo->lastInsertId();
            header('Location: artikel_edit.php?id=' . $newId);
            exit;
        }
    }
}

$pageTitle = 'Buat Artikel Baru - Jurnal Typeset';
require_once __DIR__ . '/../includes/header_ui.php';
?>
<h1>Buat Artikel Baru</h1>
<p><a href="/jurnal-typeset/editor/dashboard.php">&larr; Kembali ke Dashboard Editor</a></p>

<?php if ($error !== ''): ?>
    <p style="color:red;"><strong><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>

<form method="post">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <label>Edisi Terbitan (opsional, bisa diatur nanti)</label><br>
    <select name="issue_id">
        <option value="0">-- Belum ditentukan --</option>
        <?php foreach ($issues as $iss): ?>
            <option value="<?= (int)$iss['id'] ?>">
                Vol. <?= htmlspecialchars($iss['volume'], ENT_QUOTES, 'UTF-8') ?>
                No. <?= htmlspecialchars($iss['issue_number'], ENT_QUOTES, 'UTF-8') ?>
                (<?= (int)$iss['publish_year'] ?>)
                <?= !empty($iss['title']) ? ' - ' . htmlspecialchars($iss['title'], ENT_QUOTES, 'UTF-8') : '' ?>
            </option>
        <?php endforeach; ?>
    </select><br><br>

    <label>Judul Artikel (nanti tampil 14pt di Halaman Pertama)</label><br>
    <textarea name="title" rows="3" cols="70" required placeholder="Masukkan judul artikel..."></textarea><br><br>

    <button type="submit">Buat Draf &amp; Lanjut Menyusun</button>
</form>

<?php require_once __DIR__ . '/../includes/footer_ui.php'; ?>