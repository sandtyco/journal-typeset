<?php
// admin/penugasan.php
require_once __DIR__ . '/../includes/cek_admin.php';
require_once __DIR__ . '/../config/conn.php';

$adminId = (int)$_SESSION['user_id'];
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
        $articleId = (int)($_POST['article_id'] ?? 0);
        $editorId  = (int)($_POST['assigned_editor_id'] ?? 0);
        $issueId   = (int)($_POST['issue_id'] ?? 0);
        $pageStart = trim($_POST['page_start'] ?? '');
        $pageEnd   = trim($_POST['page_end'] ?? '');
        $status    = $_POST['status'] ?? 'draft';

        $allowedStatus = ['draft', 'ready', 'approved'];
        if ($articleId <= 0 || $editorId <= 0 || !in_array($status, $allowedStatus, true)) {
            $error = 'Data penugasan tidak valid.';
        } else {
            // Pastikan editor tujuan aktif & ber-role editor
            $chkEditor = $pdo->prepare("SELECT id FROM users WHERE id = :editor_id AND role = 'editor' AND is_active = 1 LIMIT 1");
            $chkEditor->execute(['editor_id' => $editorId]);
            if (!$chkEditor->fetch()) {
                $error = 'Editor yang dipilih tidak aktif atau tidak ditemukan.';
            } else {
                $pStart = ($pageStart !== '' && ctype_digit($pageStart)) ? (int)$pageStart : null;
                $pEnd   = ($pageEnd !== '' && ctype_digit($pageEnd)) ? (int)$pageEnd : null;

                if ($pStart !== null && $pEnd !== null && $pEnd < $pStart) {
                    $error = 'Halaman akhir tidak boleh lebih kecil dari halaman awal.';
                } else {
                    $approvedBy = ($status === 'approved') ? $adminId : null;
                    $sqlUpd = "UPDATE articles SET
                        assigned_editor_id = :editor_id,
                        issue_id = :issue_id,
                        page_start = :page_start,
                        page_end = :page_end,
                        status = :status,
                        approved_by = :approved_by,
                        approved_at = CASE WHEN :status_chk = 'approved' THEN COALESCE(approved_at, NOW()) ELSE NULL END
                        WHERE id = :article_id";
                    $stmtUpd = $pdo->prepare($sqlUpd);
                    $stmtUpd->execute([
                        'editor_id'  => $editorId,
                        'issue_id'   => $issueId > 0 ? $issueId : null,
                        'page_start' => $pStart,
                        'page_end'   => $pEnd,
                        'status'     => $status,
                        'approved_by'=> $approvedBy,
                        'status_chk' => $status,
                        'article_id' => $articleId,
                    ]);
                    $message = "Penugasan & status artikel #{$articleId} berhasil diperbarui.";
                }
            }
        }
    }
}

$editors = $pdo->query("SELECT id, full_name FROM users WHERE role = 'editor' AND is_active = 1 ORDER BY full_name ASC")->fetchAll();
$issues  = $pdo->query("SELECT id, volume, issue_number, publish_year FROM issues ORDER BY publish_year DESC, volume DESC, issue_number DESC")->fetchAll();

$sqlArticles = "SELECT a.id, a.title, a.status, a.assigned_editor_id, a.issue_id, a.page_start, a.page_end,
                       a.abstract_word_count, a.updated_at,
                       (SELECT COUNT(*) FROM article_references r WHERE r.article_id = a.id AND r.doi_status = 'active') AS doi_active_cnt,
                       (SELECT COUNT(*) FROM article_references r WHERE r.article_id = a.id) AS doi_total_cnt
                FROM articles a
                ORDER BY a.updated_at DESC";
$articles = $pdo->query($sqlArticles)->fetchAll();

$pageTitle = 'Penugasan & Approval Artikel - Jurnal Typeset';
require_once __DIR__ . '/../includes/header_ui.php';
?>
<h1>Penugasan &amp; Approval Artikel</h1>

<?php if ($message !== ''): ?>
    <p style="color:green;"><strong><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <p style="color:red;"><strong><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>

<table border="1" cellpadding="8" cellspacing="0" width="100%">
    <thead>
        <tr>
            <th>ID &amp; Judul</th>
            <th>Abstrak</th>
            <th>DOI Aktif</th>
            <th>Editor</th>
            <th>Edisi</th>
            <th>Hal.</th>
            <th>Status</th>
            <th>Simpan</th>
        </tr>
    </thead>
    <tbody>
    <?php if (empty($articles)): ?>
        <tr><td colspan="8">Belum ada artikel.</td></tr>
    <?php else: ?>
        <?php foreach ($articles as $art): ?>
            <tr>
                <form method="post">
                    <td>
                        #<?= (int)$art['id'] ?> —
                        <a href="/jurnal-typeset/editor/preview_artikel.php?id=<?= (int)$art['id'] ?>">
                            <?= htmlspecialchars(mb_strimwidth($art['title'], 0, 70, '...'), ENT_QUOTES, 'UTF-8') ?>
                        </a>
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="article_id" value="<?= (int)$art['id'] ?>">
                    </td>
                    <td><?= (int)$art['abstract_word_count'] ?>/250</td>
                    <td><?= (int)$art['doi_active_cnt'] ?>/<?= (int)$art['doi_total_cnt'] ?></td>
                    <td>
                        <select name="assigned_editor_id">
                            <?php foreach ($editors as $ed): ?>
                                <option value="<?= (int)$ed['id'] ?>" <?= ((int)$art['assigned_editor_id'] === (int)$ed['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ed['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td>
                        <select name="issue_id">
                            <option value="0">-</option>
                            <?php foreach ($issues as $iss): ?>
                                <option value="<?= (int)$iss['id'] ?>" <?= ((int)$art['issue_id'] === (int)$iss['id']) ? 'selected' : '' ?>>
                                    V<?= htmlspecialchars($iss['volume'], ENT_QUOTES, 'UTF-8') ?> N<?= htmlspecialchars($iss['issue_number'], ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td>
                        <input type="number" name="page_start" value="<?= htmlspecialchars((string)($art['page_start'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="width:55px;" placeholder="Awal">
                        -
                        <input type="number" name="page_end" value="<?= htmlspecialchars((string)($art['page_end'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="width:55px;" placeholder="Akhir">
                    </td>
                    <td>
                        <select name="status">
                            <?php foreach (['draft', 'ready', 'approved'] as $st): ?>
                                <option value="<?= $st ?>" <?= $art['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td><button type="submit">Update</button></td>
                </form>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer_ui.php'; ?>