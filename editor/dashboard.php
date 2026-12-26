<?php
// editor/dashboard.php
require_once __DIR__ . '/../includes/cek_login.php';
require_once __DIR__ . '/../config/conn.php';

if (($_SESSION['role'] ?? '') !== 'editor') {
    header('Location: /jurnal-typeset/admin/dashboard.php');
    exit;
}

$editorId = (int)$_SESSION['user_id'];
$baseUrl  = '/jurnal-typeset';

// Deteksi kolom waktu ekspor pada tabel article_exports agar aman lintas skema
$exportTimeCol = null;
try {
    $cols = $pdo->query('SHOW COLUMNS FROM article_exports')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['exported_at', 'created_at', 'export_date', 'exported_on'] as $candidate) {
        if (in_array($candidate, $cols, true)) {
            $exportTimeCol = $candidate;
            break;
        }
    }
} catch (Throwable $e) {
    $exportTimeCol = null;
}

$lastExportExpr = $exportTimeCol !== null
    ? "(SELECT MAX(e.`{$exportTimeCol}`) FROM article_exports e WHERE e.article_id = a.id)"
    : "(SELECT CONCAT('#', MAX(e.id)) FROM article_exports e WHERE e.article_id = a.id)";

// Hitung statistik artikel milik editor (parameter unik untuk native prepare)
$counts = ['draft' => 0, 'ready' => 0, 'approved' => 0];
$stmtStat = $pdo->prepare(
    "SELECT status, COUNT(*) AS total
     FROM articles
     WHERE assigned_editor_id = :assigned_stat_id OR created_by = :created_stat_id
     GROUP BY status"
);
$stmtStat->execute([
    'assigned_stat_id' => $editorId,
    'created_stat_id'  => $editorId,
]);
foreach ($stmtStat->fetchAll() as $row) {
    $counts[$row['status']] = (int)$row['total'];
}

$stmtDoi = $pdo->prepare(
    "SELECT
        SUM(CASE WHEN r.doi_status = 'active' THEN 1 ELSE 0 END) AS doi_active,
        COUNT(r.id) AS doi_total
     FROM article_references r
     JOIN articles a ON a.id = r.article_id
     WHERE a.assigned_editor_id = :assigned_doi_id OR a.created_by = :created_doi_id"
);
$stmtDoi->execute([
    'assigned_doi_id' => $editorId,
    'created_doi_id'  => $editorId,
]);
$doiStat   = $stmtDoi->fetch() ?: ['doi_active' => 0, 'doi_total' => 0];
$doiActive = (int)($doiStat['doi_active'] ?? 0);
$doiTotal  = (int)($doiStat['doi_total'] ?? 0);

$filterStatus  = $_GET['status'] ?? 'all';
$allowedFilter = ['all', 'draft', 'ready', 'approved'];
if (!in_array($filterStatus, $allowedFilter, true)) {
    $filterStatus = 'all';
}

$sql = "SELECT a.id, a.title, a.status, a.abstract_word_count, a.page_start, a.page_end, a.updated_at,
               i.volume, i.issue_number, i.publish_year,
               (SELECT COUNT(*) FROM article_references r WHERE r.article_id = a.id AND r.doi_status = 'active') AS ref_active,
               (SELECT COUNT(*) FROM article_references r WHERE r.article_id = a.id) AS ref_total,
               {$lastExportExpr} AS last_export
        FROM articles a
        LEFT JOIN issues i ON i.id = a.issue_id
        WHERE (a.assigned_editor_id = :assigned_id OR a.created_by = :created_id)";

$params = [
    'assigned_id' => $editorId,
    'created_id'  => $editorId,
];

if ($filterStatus !== 'all') {
    $sql .= " AND a.status = :status_filter";
    $params['status_filter'] = $filterStatus;
}
$sql .= " ORDER BY a.updated_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$articles = $stmt->fetchAll();

$pageTitle = 'Dashboard Editor - Jurnal Typeset';
require_once __DIR__ . '/../includes/header_ui.php';
?>
<style>
.dashboard-head {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 12px;
}

.action-bar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.btn-secondary {
    background: #ffffff;
    color: var(--primary);
    border: 1px solid var(--border-color);
}

.btn-secondary:hover {
    background: var(--bg-subtle);
}

.filter-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: 18px 0 12px;
}

.filter-pill {
    padding: 5px 12px;
    border-radius: 999px;
    font-size: 12.5px;
    font-weight: 600;
    border: 1px solid var(--border-color);
    background: #ffffff;
    color: var(--text-muted);
}

.filter-pill.active,
.filter-pill:hover {
    background: var(--primary);
    border-color: var(--primary);
    color: #ffffff;
    text-decoration: none;
}

.status-badge {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
}

.status-draft {
    background: var(--warn-bg);
    color: var(--warn-text);
}

.status-ready {
    background: #dbeafe;
    color: #1d4ed8;
}

.status-approved {
    background: var(--ok-bg);
    color: var(--ok-text);
}

.meta-sub {
    display: block;
    font-size: 12px;
    color: var(--text-muted);
    margin-top: 3px;
}

.table-actions {
    white-space: nowrap;
}

.table-actions a {
    margin-right: 6px;
    font-size: 12.5px;
    font-weight: 600;
}
</style>

<div class="dashboard-head">
    <h1 style="margin:0;border:none;padding:0;">Dashboard Editor</h1>
    <div class="action-bar">
        <a class="btn" href="<?= $baseUrl ?>/editor/artikel_baru.php">+ Buat Artikel Baru</a>
    </div>
</div>

<div class="kpi-grid">
    <div class="kpi-card">
        <div class="label">Draft</div>
        <div class="value"><?= $counts['draft'] ?></div>
    </div>
    <div class="kpi-card" style="border-left-color:#2563eb;">
        <div class="label">Siap Dicek (Ready)</div>
        <div class="value"><?= $counts['ready'] ?></div>
    </div>
    <div class="kpi-card" style="border-left-color:var(--accent);">
        <div class="label">Disetujui (Approved)</div>
        <div class="value"><?= $counts['approved'] ?></div>
    </div>
    <div class="kpi-card" style="border-left-color:#0f766e;">
        <div class="label">DOI Referensi Aktif</div>
        <div class="value"><?= $doiActive ?> / <?= $doiTotal ?></div>
    </div>
</div>

<div class="filter-pills">
    <?php
    $labels = [
        'all'      => 'Semua',
        'draft'    => 'Draft',
        'ready'    => 'Ready',
        'approved' => 'Approved',
    ];
    foreach ($labels as $key => $text):
        $activeClass = ($filterStatus === $key) ? 'active' : '';
    ?>
        <a class="filter-pill <?= $activeClass ?>" href="?status=<?= urlencode($key) ?>">
            <?= htmlspecialchars($text, ENT_QUOTES, 'UTF-8') ?>
        </a>
    <?php endforeach; ?>
</div>

<h2>Artikel Saya</h2>
<table>
    <thead>
        <tr>
            <th>Judul &amp; Edisi</th>
            <th>Abstrak</th>
            <th>DOI IEEE</th>
            <th>Status</th>
            <th>Update / Export</th>
            <th>Aksi</th>
        </tr>
    </thead>
    <tbody>
    <?php if (empty($articles)): ?>
        <tr><td colspan="6">Belum ada artikel untuk filter ini. Klik <strong>Buat Artikel Baru</strong> untuk memulai.</td></tr>
    <?php else: ?>
        <?php foreach ($articles as $art): ?>
            <?php
            $st         = $art['status'];
            $badgeClass = 'status-' . preg_replace('/[^a-z]/', '', $st);
            $words      = (int)$art['abstract_word_count'];
            ?>
            <tr>
                <td>
                    <strong><?= htmlspecialchars($art['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                    <span class="meta-sub">
                        #<?= (int)$art['id'] ?>
                        <?php if (!empty($art['volume'])): ?>
                            &bull; Vol. <?= htmlspecialchars($art['volume'], ENT_QUOTES, 'UTF-8') ?>
                            No. <?= htmlspecialchars($art['issue_number'], ENT_QUOTES, 'UTF-8') ?>
                            (<?= (int)$art['publish_year'] ?>)
                        <?php endif; ?>
                        <?php if ($art['page_start'] !== null || $art['page_end'] !== null): ?>
                            &bull; Hal. <?= htmlspecialchars((string)($art['page_start'] ?? '?'), ENT_QUOTES, 'UTF-8') ?>-<?= htmlspecialchars((string)($art['page_end'] ?? '?'), ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </span>
                </td>
                <td>
                    <span style="color:<?= $words > 250 ? 'var(--err-text)' : 'inherit' ?>;font-weight:600;">
                        <?= $words ?>/250
                    </span>
                </td>
                <td><?= (int)$art['ref_active'] ?>/<?= (int)$art['ref_total'] ?> aktif</td>
                <td>
                    <span class="status-badge <?= htmlspecialchars($badgeClass, ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </td>
                <td>
                    <?= htmlspecialchars($art['updated_at'], ENT_QUOTES, 'UTF-8') ?>
                    <?php if (!empty($art['last_export'])): ?>
                        <span class="meta-sub">Export: <?= htmlspecialchars((string)$art['last_export'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                </td>
                <td class="table-actions">
                    <a href="<?= $baseUrl ?>/editor/artikel_edit.php?id=<?= (int)$art['id'] ?>">Edit</a>
                    <a href="<?= $baseUrl ?>/editor/preview_artikel.php?id=<?= (int)$art['id'] ?>">Preview</a>
                    <a href="<?= $baseUrl ?>/editor/export_pdf.php?id=<?= (int)$art['id'] ?>">PDF</a>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
</table>
<?php require_once __DIR__ . '/../includes/footer_ui.php'; ?>