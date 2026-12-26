<?php
// admin/template_jurnal.php
require_once __DIR__ . '/../includes/cek_admin.php';
require_once __DIR__ . '/../config/conn.php';
require_once __DIR__ . '/../config/setting.php';

$adminId = (int)$_SESSION['user_id'];
$message = '';
$error   = '';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$stmt = $pdo->query('SELECT * FROM journal_settings WHERE id = 1 LIMIT 1');
$settings = $stmt->fetch();
if (!$settings) {
    $pdo->exec(
        "INSERT INTO journal_settings (id, journal_name, short_name, logo_path, abstract_max_words, title_font_pt, author_font_pt)
         VALUES (1, 'Nama Jurnal Internasional', 'JURNAL', 'assets/img/logo_jurnal.png', 250, 14, 10)"
    );
    $settings = $pdo->query('SELECT * FROM journal_settings WHERE id = 1 LIMIT 1')->fetch();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrfToken, $postedToken)) {
        $error = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
    } else {
        $journalName      = trim($_POST['journal_name'] ?? '');
        $shortName        = trim($_POST['short_name'] ?? '');
        $issnPrint        = trim($_POST['issn_print'] ?? '');
        $issnOnline       = trim($_POST['issn_online'] ?? '');
        $publisherName    = trim($_POST['publisher_name'] ?? '');
        $doiPrefix        = trim($_POST['doi_prefix'] ?? '');
        $requireActiveDoi = isset($_POST['require_active_doi']) ? 1 : 0;
        $abstractMaxWords = (int)($_POST['abstract_max_words'] ?? 250);
        $titleFontPt      = (int)($_POST['title_font_pt'] ?? 14);
        $authorFontPt     = (int)($_POST['author_font_pt'] ?? 10);
        $logoPath         = $settings['logo_path'] ?: 'assets/img/logo_jurnal.png';

        if ($journalName === '' || $shortName === '') {
            $error = 'Nama jurnal dan nama singkat wajib diisi.';
        } elseif ($abstractMaxWords < 50 || $abstractMaxWords > 1000) {
            $error = 'Batas kata abstrak harus di antara 50 sampai 1000 kata.';
        } elseif ($titleFontPt < 10 || $titleFontPt > 24 || $authorFontPt < 8 || $authorFontPt > 16) {
            $error = 'Ukuran font judul (10-24 pt) atau penyusun (8-16 pt) di luar rentang wajar.';
        } else {
            // Proses upload logo baru jika dipilih
            if (!empty($_FILES['logo_file']['name']) && (int)$_FILES['logo_file']['error'] !== UPLOAD_ERR_NO_FILE) {
                $errCode = (int)$_FILES['logo_file']['error'];
                $tmpName = $_FILES['logo_file']['tmp_name'] ?? '';
                $size    = (int)($_FILES['logo_file']['size'] ?? 0);

                if ($errCode !== UPLOAD_ERR_OK || !is_uploaded_file($tmpName)) {
                    $error = 'Upload logo gagal (kode error: ' . $errCode . ').';
                } elseif ($size <= 0 || $size > MAX_UPLOAD_BYTES) {
                    $error = 'Ukuran logo melebihi batas maksimal (' . round(MAX_UPLOAD_BYTES / 1048576, 1) . ' MB).';
                } else {
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime  = (string)$finfo->file($tmpName);
                    $imgInfo = @getimagesize($tmpName);

                    $mimeToExt = [
                        'image/png'  => 'png',
                        'image/jpeg' => 'jpg',
                        'image/webp' => 'webp',
                    ];

                    if (!isset($mimeToExt[$mime]) || $imgInfo === false) {
                        $error = 'Logo harus berupa file gambar valid (PNG, JPG, atau WEBP).';
                    } else {
                        $imgDir = BASE_PATH . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'img';
                        if (!is_dir($imgDir)) {
                            mkdir($imgDir, 0775, true);
                        }

                        $ext = $mimeToExt[$mime];
                        $newName = 'logo_jurnal_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                        $destFull = $imgDir . DIRECTORY_SEPARATOR . $newName;

                        if (!move_uploaded_file($tmpName, $destFull)) {
                            $error = 'Gagal memindahkan file logo ke folder assets/img/.';
                        } else {
                            $logoPath = 'assets/img/' . $newName;
                        }
                    }
                }
            }

            if ($error === '') {
                $sqlUpd = "UPDATE journal_settings SET
                    journal_name = :journal_name,
                    short_name = :short_name,
                    issn_print = :issn_print,
                    issn_online = :issn_online,
                    publisher_name = :publisher_name,
                    logo_path = :logo_path,
                    doi_prefix = :doi_prefix,
                    require_active_doi = :require_active_doi,
                    abstract_max_words = :abstract_max_words,
                    title_font_pt = :title_font_pt,
                    author_font_pt = :author_font_pt,
                    updated_by = :updated_by
                    WHERE id = 1";

                $stmtUpd = $pdo->prepare($sqlUpd);
                $stmtUpd->execute([
                    'journal_name'       => $journalName,
                    'short_name'         => $shortName,
                    'issn_print'         => $issnPrint !== '' ? $issnPrint : null,
                    'issn_online'        => $issnOnline !== '' ? $issnOnline : null,
                    'publisher_name'     => $publisherName !== '' ? $publisherName : null,
                    'logo_path'          => $logoPath,
                    'doi_prefix'         => $doiPrefix !== '' ? $doiPrefix : null,
                    'require_active_doi' => $requireActiveDoi,
                    'abstract_max_words' => $abstractMaxWords,
                    'title_font_pt'      => $titleFontPt,
                    'author_font_pt'     => $authorFontPt,
                    'updated_by'         => $adminId,
                ]);

                $settings = $pdo->query('SELECT * FROM journal_settings WHERE id = 1 LIMIT 1')->fetch();
                $message = 'Pengaturan template & identitas jurnal berhasil disimpan.';
            }
        }
    }
}

$baseUrl = '/jurnal-typeset';
$currentLogo = $baseUrl . '/' . ltrim($settings['logo_path'] ?? 'assets/img/logo_jurnal.png', '/');

$pageTitle = 'Template Jurnal - Jurnal Typeset';
require_once __DIR__ . '/../includes/header_ui.php';
?>
<h1>Pengaturan Template &amp; Identitas Jurnal</h1>

<?php if ($message !== ''): ?>
    <p style="color:green;"><strong><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <p style="color:red;"><strong><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>

<form method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <fieldset style="margin-bottom:20px;padding:14px;">
        <legend><strong>Identitas &amp; Logo</strong></legend>

        <label>Nama Jurnal</label><br>
        <input type="text" name="journal_name" value="<?= htmlspecialchars($settings['journal_name'], ENT_QUOTES, 'UTF-8') ?>" style="width:65%;" required><br><br>

        <label>Nama Singkat</label><br>
        <input type="text" name="short_name" value="<?= htmlspecialchars($settings['short_name'], ENT_QUOTES, 'UTF-8') ?>" style="width:30%;" required><br><br>

        <label>Penerbit</label><br>
        <input type="text" name="publisher_name" value="<?= htmlspecialchars($settings['publisher_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="width:55%;"><br><br>

        <label>p-ISSN</label>
        <input type="text" name="issn_print" value="<?= htmlspecialchars($settings['issn_print'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="1234-5678">
        <label style="margin-left:16px;">e-ISSN</label>
        <input type="text" name="issn_online" value="<?= htmlspecialchars($settings['issn_online'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="8765-4321"><br><br>

        <label>Logo Saat Ini</label><br>
        <img src="<?= htmlspecialchars($currentLogo, ENT_QUOTES, 'UTF-8') ?>" alt="Logo Jurnal" style="max-height:80px;border:1px solid #ccc;padding:4px;margin:6px 0 10px;"><br>

        <label>Upload Logo Baru (PNG, JPG, WEBP — maks. <?= round(MAX_UPLOAD_BYTES / 1048576, 1) ?> MB)</label><br>
        <input type="file" name="logo_file" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp">
    </fieldset>

    <fieldset style="margin-bottom:20px;padding:14px;">
        <legend><strong>Aturan DOI, Abstrak &amp; Tipografi</strong></legend>

        <label>Prefix DOI Jurnal (opsional)</label><br>
        <input type="text" name="doi_prefix" value="<?= htmlspecialchars($settings['doi_prefix'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="10.55123" style="width:25%;"><br><br>

        <label>
            <input type="checkbox" name="require_active_doi" value="1" <?= ((int)$settings['require_active_doi'] === 1) ? 'checked' : '' ?>>
            Wajibkan validasi DOI aktif untuk referensi IEEE
        </label><br><br>

        <label>Batas Maksimal Kata Abstrak</label><br>
        <input type="number" name="abstract_max_words" value="<?= (int)$settings['abstract_max_words'] ?>" min="50" max="1000" required><br><br>

        <label>Ukuran Font Judul (pt)</label>
        <input type="number" name="title_font_pt" value="<?= (int)$settings['title_font_pt'] ?>" min="10" max="24" required>
        <label style="margin-left:16px;">Ukuran Font Penyusun (pt)</label>
        <input type="number" name="author_font_pt" value="<?= (int)$settings['author_font_pt'] ?>" min="8" max="16" required>
    </fieldset>

    <button type="submit" style="padding:8px 18px;">Simpan Template</button>
</form>

<?php require_once __DIR__ . '/../includes/footer_ui.php'; ?>