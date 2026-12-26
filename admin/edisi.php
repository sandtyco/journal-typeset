<?php
// admin/edisi.php
require_once __DIR__ . '/../includes/cek_admin.php';
require_once __DIR__ . '/../config/conn.php';

$message = '';
$error   = '';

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

        if ($action === 'create') {
            $volume      = trim($_POST['volume'] ?? '');
            $issueNumber = trim($_POST['issue_number'] ?? '');
            $publishYear = (int)($_POST['publish_year'] ?? date('Y'));
            $title       = trim($_POST['title'] ?? '');

            if ($volume === '' || $issueNumber === '' || $publishYear < 1900 || $publishYear > 2100) {
                $error = 'Volume, nomor edisi, dan tahun terbit wajib diisi dengan benar.';
            } else {
                try {
                    $stmt = $pdo->prepare(
                        "INSERT INTO issues (volume, issue_number, publish_year, title, is_published)
                         VALUES (:volume, :issue_number, :publish_year, :title, 0)"
                    );
                    $stmt->execute([
                        'volume'       => $volume,
                        'issue_number' => $issueNumber,
                        'publish_year' => $publishYear,
                        'title'        => $title !== '' ? $title : null,
                    ]);
                    $message = 'Edisi baru berhasil ditambahkan.';
                } catch (PDOException $e) {
                    if ((int)$e->getCode() === 23000) {
                        $error = 'Kombinasi Volume, Nomor, dan Tahun tersebut sudah ada.';
                    } else {
                        $error = 'Gagal menyimpan edisi.';
                    }
                }
            }
        }

        if ($action === 'toggle_publish') {
            $issueId   = (int)($_POST['issue_id'] ?? 0);
            $nextState = ((int)($_POST['is_published'] ?? 0) === 1) ? 0 : 1;

            if ($issueId > 0) {
                $stmt = $pdo->prepare("UPDATE issues SET is_published = :pub WHERE id = :id");
                $stmt->execute([
                    'pub' => $nextState,
                    'id'  => $issueId,
                ]);
                $message = $nextState === 1 ? 'Edisi ditandai sebagai terbit.' : 'Edisi dikembalikan ke draf.';
            }
        }
    }
}

$sql = "SELECT i.*, COUNT(a.id) AS total_articles
        FROM issues i
        LEFT JOIN articles a ON a.issue_id = i.id
        GROUP BY i.id
        ORDER BY i.publish_year DESC, i.volume DESC, i.issue_number DESC";
$issues = $pdo->query($sql)->fetchAll();

$pageTitle = 'Kelola Edisi - Jurnal Typeset';
require_once __DIR__ . '/../includes/header_ui.php';
?>
<h1>Kelola Edisi Terbitan</h1>

<?php if ($message !== ''): ?>
    <p style="color:green;"><strong><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <p style="color:red;"><strong><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>

<h2>Tambah Edisi Baru</h2>
<form method="post" style="margin-bottom:24px;">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="create">

    <label>Volume</label><br>
    <input type="text" name="volume" placeholder="contoh: 5" required><br><br>

    <label>Nomor Edisi</label><br>
    <input type="text" name="issue_number" placeholder="contoh: 1" required><br><br>

    <label>Tahun Terbit</label><br>
    <input type="number" name="publish_year" value="<?= (int)date('Y') ?>" min="1900" max="2100" required><br><br>

    <label>Judul Khusus Edisi (opsional)</label><br>
    <input type="text" name="title" placeholder="contoh: Special Issue on Applied Computing"><br><br>

    <button type="submit">Simpan Edisi</button>
</form>

<h2>Daftar Edisi</h2>
<table border="1" cellpadding="8" cellspacing="0" width="100%">
    <thead>
        <tr>
            <th>Volume</th>
            <th>Nomor</th>
            <th>Tahun</th>
            <th>Judul Edisi</th>
            <th>Jumlah Artikel</th>
            <th>Status</th>
            <th>Aksi</th>
        </tr>
    </thead>
    <tbody>
    <?php if (empty($issues)): ?>
        <tr><td colspan="7">Belum ada edisi terbitan.</td></tr>
    <?php else: ?>
        <?php foreach ($issues as $iss): ?>
            <tr>
                <td><?= htmlspecialchars($iss['volume'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($iss['issue_number'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= (int)$iss['publish_year'] ?></td>
                <td><?= htmlspecialchars($iss['title'] ?? '-', ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= (int)$iss['total_articles'] ?></td>
                <td><?= ((int)$iss['is_published'] === 1) ? 'Terbit' : 'Draf' ?></td>
                <td>
                    <form method="post" style="display:inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="toggle_publish">
                        <input type="hidden" name="issue_id" value="<?= (int)$iss['id'] ?>">
                        <input type="hidden" name="is_published" value="<?= (int)$iss['is_published'] ?>">
                        <button type="submit">
                            <?= ((int)$iss['is_published'] === 1) ? 'Jadikan Draf' : 'Tandai Terbit' ?>
                        </button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer_ui.php'; ?>