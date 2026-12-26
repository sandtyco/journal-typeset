<?php
// editor/artikel_edit.php
require_once __DIR__ . '/../includes/cek_login.php';
require_once __DIR__ . '/../config/conn.php';
require_once __DIR__ . '/../inc/ieee_table_helper.php';

$userId = (int)$_SESSION['user_id'];
$role   = $_SESSION['role'] ?? 'editor';

$articleId = (int)($_GET['id'] ?? 0);
if ($articleId <= 0) {
    http_response_code(400);
    exit('ID artikel tidak valid.');
}

// Ambil data artikel & cek hak akses (admin boleh semua, editor hanya miliknya)
$stmt = $pdo->prepare('SELECT * FROM articles WHERE id = :article_id LIMIT 1');
$stmt->execute(['article_id' => $articleId]);
$article = $stmt->fetch();

if (!$article) {
    http_response_code(404);
    exit('Artikel tidak ditemukan.');
}

$isOwner = ((int)$article['assigned_editor_id'] === $userId) || ((int)$article['created_by'] === $userId);
if ($role !== 'admin' && !$isOwner) {
    http_response_code(403);
    exit('Anda tidak berhak mengedit artikel ini.');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$message = '';
$error   = '';

// Deteksi apakah kolom korespondensi tambahan sudah tersedia di tabel articles
$hasCorrAffiliation = array_key_exists('correspondence_affiliation', $article);
$hasCorrAddress     = array_key_exists('correspondence_address', $article);

// Fungsi hitung kata dari HTML (untuk batas abstrak 250 kata)
function hitung_kata_html(string $html): int
{
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if ($text === '') {
        return 0;
    }
    $parts = preg_split('/\s+/u', $text);
    return is_array($parts) ? count($parts) : 0;
}

// Helper normalisasi tanggal YYYY-MM-DD
function normalisasi_tanggal(?string $val): ?string
{
    $val = trim((string)$val);
    if ($val === '') {
        return null;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $val);
    return ($dt && $dt->format('Y-m-d') === $val) ? $val : null;
}

// Normalisasi DOI: terima "10.xxxx/..." maupun "https://doi.org/10.xxxx/..."
function normalisasi_doi_url(string $input): string
{
    $val = trim($input);
    if ($val === '') {
        return '';
    }
    if (preg_match('#^10\.\d{4,9}/[-._;()/:A-Za-z0-9]+$#', $val)) {
        return 'https://doi.org/' . $val;
    }
    $val = preg_replace('#^https?://(dx\.)?doi\.org/#i', 'https://doi.org/', $val);
    return $val;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrfToken, $postedToken)) {
        $error = 'Token keamanan tidak valid. Silakan muat ulang halaman.';
    } else {
        $title           = trim($_POST['title'] ?? '');
        $issueId         = (int)($_POST['issue_id'] ?? 0);
        $submittedDate   = normalisasi_tanggal($_POST['submitted_date'] ?? '');
        $reviewedDate    = normalisasi_tanggal($_POST['reviewed_date'] ?? '');
        $acceptedDate    = normalisasi_tanggal($_POST['accepted_date'] ?? '');
        $doiInput        = trim($_POST['doi'] ?? '');
        $doiNormalized   = normalisasi_doi_url($doiInput);
        $corrName        = trim($_POST['correspondence_name'] ?? '');
        $corrEmail       = trim($_POST['correspondence_email'] ?? '');
        $corrAffiliation = trim($_POST['correspondence_affiliation'] ?? '');
        $corrAddress     = trim($_POST['correspondence_address'] ?? '');
        $keywords        = trim($_POST['keywords'] ?? '');

        // Bersihkan inline style tabel/sel CKEditor agar draft di DB tetap rapi
        $abstractHtml    = jurnal_strip_ckeditor_table_styles(trim($_POST['abstract_html'] ?? ''));
        $introHtml       = jurnal_strip_ckeditor_table_styles(trim($_POST['intro_html'] ?? ''));
        $reviewHtml      = jurnal_strip_ckeditor_table_styles(trim($_POST['review_html'] ?? ''));
        $methodologyHtml = jurnal_strip_ckeditor_table_styles(trim($_POST['methodology_html'] ?? ''));
        $resultsHtml     = jurnal_strip_ckeditor_table_styles(trim($_POST['results_discussion_html'] ?? ''));
        $conclusionHtml  = jurnal_strip_ckeditor_table_styles(trim($_POST['conclusion_html'] ?? ''));

        $ackHtml         = jurnal_strip_ckeditor_table_styles(trim($_POST['acknowledgement_html'] ?? ''));
        $contribHtml     = jurnal_strip_ckeditor_table_styles(trim($_POST['author_contributions_html'] ?? ''));
        $fundingHtml     = jurnal_strip_ckeditor_table_styles(trim($_POST['funding_html'] ?? ''));

        $statusInput     = $_POST['status'] ?? 'draft';
        $allowedStatus   = ($role === 'admin') ? ['draft', 'ready', 'approved'] : ['draft', 'ready'];
        $nextStatus      = in_array($statusInput, $allowedStatus, true) ? $statusInput : $article['status'];

        $wordCount       = hitung_kata_html($abstractHtml);

        // Penyusun & afiliasi + penanda korespondensi
        $authorNames     = $_POST['author_name'] ?? [];
        $authorAffils    = $_POST['author_affiliation'] ?? [];
        $authorEmails    = $_POST['author_email'] ?? [];
        $authorCorrRaw   = $_POST['author_corr'] ?? [];
        $corrIndices     = array_map('intval', is_array($authorCorrRaw) ? $authorCorrRaw : []);
        $authorRows      = [];

        for ($i = 0; $i < count($authorNames); $i++) {
            $n = trim((string)($authorNames[$i] ?? ''));
            $a = trim((string)($authorAffils[$i] ?? ''));
            $e = trim((string)($authorEmails[$i] ?? ''));
            if ($n !== '' && $a !== '') {
                $authorRows[] = [
                    'order'            => count($authorRows) + 1,
                    'name'             => $n,
                    'affiliation'      => $a,
                    'email'            => $e !== '' ? $e : null,
                    'is_corresponding' => in_array($i, $corrIndices, true) ? 1 : 0,
                ];
            }
        }

        // Jika tidak ada checkbox yang dicentang tetapi ada penyusun, jadikan penulis pertama sebagai koresponden
        if (!empty($authorRows)) {
            $hasAnyCorr = false;
            foreach ($authorRows as $r) {
                if ($r['is_corresponding'] === 1) {
                    $hasAnyCorr = true;
                    break;
                }
            }
            if (!$hasAnyCorr) {
                $authorRows[0]['is_corresponding'] = 1;
            }
        }

        // Daftar pustaka IEEE + DOI aktif
        $refCitations    = $_POST['ref_citation'] ?? [];
        $refDois         = $_POST['ref_doi'] ?? [];
        $refRows         = [];
        $doiInvalidFound = false;

        for ($i = 0; $i < count($refCitations); $i++) {
            $cit  = trim((string)($refCitations[$i] ?? ''));
            $dUrl = normalisasi_doi_url((string)($refDois[$i] ?? ''));
            if ($cit !== '' || $dUrl !== '') {
                $validDoi = (bool)preg_match('#^https://doi\.org/10\.\d{4,9}/[-._;()/:A-Za-z0-9]+$#', $dUrl);
                if (!$validDoi) {
                    $doiInvalidFound = true;
                }
                $refRows[] = [
                    'num'      => count($refRows) + 1,
                    'citation' => $cit,
                    'doi_url'  => $dUrl,
                    'status'   => $validDoi ? 'unchecked' : 'invalid',
                ];
            }
        }

        if ($title === '') {
            $error = 'Judul artikel wajib diisi.';
        } elseif ($wordCount > 250) {
            $error = "Abstrak melebihi batas 250 kata (saat ini {$wordCount} kata). Kurangi dulu sebelum menyimpan.";
        } elseif ($nextStatus === 'ready' && (empty($authorRows) || empty($refRows) || $doiInvalidFound)) {
            $error = 'Untuk mengubah status menjadi READY, pastikan minimal ada 1 penyusun, 1 referensi IEEE, dan semua DOI valid (10.xxxx/... atau https://doi.org/...).';
        } else {
            try {
                $pdo->beginTransaction();

                $extraSets = [];
                $params = [
                    'issue_id'         => $issueId > 0 ? $issueId : null,
                    'title'            => $title,
                    'submitted_date'   => $submittedDate,
                    'reviewed_date'    => $reviewedDate,
                    'accepted_date'    => $acceptedDate,
                    'doi'              => $doiNormalized !== '' ? $doiNormalized : null,
                    'corr_name'        => $corrName !== '' ? $corrName : null,
                    'corr_email'       => $corrEmail !== '' ? $corrEmail : null,
                    'abstract_html'    => $abstractHtml,
                    'word_count'       => $wordCount,
                    'keywords'         => $keywords !== '' ? $keywords : null,
                    'intro_html'       => $introHtml,
                    'review_html'      => $reviewHtml,
                    'methodology_html' => $methodologyHtml,
                    'results_html'     => $resultsHtml,
                    'conclusion_html'  => $conclusionHtml,
                    'ack_html'         => $ackHtml,
                    'contrib_html'     => $contribHtml,
                    'funding_html'     => $fundingHtml,
                    'status'           => $nextStatus,
                    'article_id'       => $articleId,
                ];

                if ($hasCorrAffiliation) {
                    $extraSets[] = 'correspondence_affiliation = :corr_affiliation';
                    $params['corr_affiliation'] = $corrAffiliation !== '' ? $corrAffiliation : null;
                }
                if ($hasCorrAddress) {
                    $extraSets[] = 'correspondence_address = :corr_address';
                    $params['corr_address'] = $corrAddress !== '' ? $corrAddress : null;
                }

                $extraSql = $extraSets ? ', ' . implode(', ', $extraSets) : '';

                $sqlUpdate = "UPDATE articles SET
                    issue_id = :issue_id,
                    title = :title,
                    submitted_date = :submitted_date,
                    reviewed_date = :reviewed_date,
                    accepted_date = :accepted_date,
                    doi = :doi,
                    correspondence_name = :corr_name,
                    correspondence_email = :corr_email{$extraSql},
                    abstract_html = :abstract_html,
                    abstract_word_count = :word_count,
                    keywords = :keywords,
                    intro_html = :intro_html,
                    review_html = :review_html,
                    methodology_html = :methodology_html,
                    results_discussion_html = :results_html,
                    conclusion_html = :conclusion_html,
                    acknowledgement_html = :ack_html,
                    author_contributions_html = :contrib_html,
                    funding_html = :funding_html,
                    status = :status
                    WHERE id = :article_id";

                $stmtUpd = $pdo->prepare($sqlUpdate);
                $stmtUpd->execute($params);

                // Simpan ulang penyusun
                $pdo->prepare('DELETE FROM article_authors WHERE article_id = :article_id')->execute(['article_id' => $articleId]);
                if (!empty($authorRows)) {
                    $insAuthor = $pdo->prepare(
                        'INSERT INTO article_authors (article_id, author_order, full_name, affiliation, email, is_corresponding)
                         VALUES (:article_id, :ord, :name, :aff, :email, :corr)'
                    );
                    foreach ($authorRows as $row) {
                        $insAuthor->execute([
                            'article_id' => $articleId,
                            'ord'        => $row['order'],
                            'name'       => $row['name'],
                            'aff'        => $row['affiliation'],
                            'email'      => $row['email'],
                            'corr'       => $row['is_corresponding'],
                        ]);
                    }
                }

                // Simpan ulang daftar pustaka IEEE
                $pdo->prepare('DELETE FROM article_references WHERE article_id = :article_id')->execute(['article_id' => $articleId]);
                if (!empty($refRows)) {
                    $insRef = $pdo->prepare(
                        'INSERT INTO article_references (article_id, ref_number, ieee_citation, doi_url, doi_status)
                         VALUES (:article_id, :num, :cit, :doi_url, :doi_status)'
                    );
                    foreach ($refRows as $row) {
                        $insRef->execute([
                            'article_id' => $articleId,
                            'num'        => $row['num'],
                            'cit'        => $row['citation'],
                            'doi_url'    => $row['doi_url'],
                            'doi_status' => $row['status'],
                        ]);
                    }
                }

                $pdo->commit();
                $message = $doiInvalidFound
                    ? 'Artikel tersimpan, namun ada format DOI yang belum valid (tandai invalid di daftar pustaka).'
                    : 'Artikel berhasil disimpan.';

                $stmt->execute(['article_id' => $articleId]);
                $article = $stmt->fetch();
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Gagal menyimpan artikel: ' . $e->getMessage();
            }
        }
    }
}

$issues = $pdo->query(
    'SELECT id, volume, issue_number, publish_year FROM issues ORDER BY publish_year DESC, volume DESC, issue_number DESC'
)->fetchAll();

$stmtAuthors = $pdo->prepare('SELECT * FROM article_authors WHERE article_id = :article_id ORDER BY author_order ASC');
$stmtAuthors->execute(['article_id' => $articleId]);
$authors = $stmtAuthors->fetchAll();
if (empty($authors)) {
    $authors = [['full_name' => '', 'affiliation' => '', 'email' => '', 'is_corresponding' => 1]];
}

$stmtRefs = $pdo->prepare('SELECT * FROM article_references WHERE article_id = :article_id ORDER BY ref_number ASC');
$stmtRefs->execute(['article_id' => $articleId]);
$refs = $stmtRefs->fetchAll();
if (empty($refs)) {
    $refs = [['id' => 0, 'ieee_citation' => '', 'doi_url' => '', 'doi_status' => 'unchecked', 'doi_http_code' => null]];
}

$pageTitle = 'Edit Artikel #' . $articleId . ' - Jurnal Typeset';
require_once __DIR__ . '/../includes/header_ui.php';
?>
<h1>Penyusunan Artikel #<?= (int)$articleId ?></h1>
<p>
    <a href="/jurnal-typeset/editor/dashboard.php">&larr; Kembali</a> |
    <a href="/jurnal-typeset/editor/preview_artikel.php?id=<?= (int)$articleId ?>">Preview Layout</a> |
    <a href="/jurnal-typeset/editor/export_pdf.php?id=<?= (int)$articleId ?>">Export PDF</a>
</p>

<?php if ($message !== ''): ?>
    <p style="color:green;"><strong><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <p style="color:red;"><strong><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php endif; ?>
<?php if (!$hasCorrAffiliation || !$hasCorrAddress): ?>
    <p style="color:#92400e;background:#fef3c7;padding:8px 12px;border-radius:4px;">
        <strong>Catatan skema:</strong> Jalankan <code>ALTER TABLE articles</code> untuk kolom <code>correspondence_affiliation</code> dan <code>correspondence_address</code> agar afiliasi &amp; alamat korespondensi tersimpan ke database.
    </p>
<?php endif; ?>
<div id="doi-feedback" style="margin-bottom:14px;font-weight:bold;"></div>

<form id="artikel-form" method="post">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

    <fieldset style="margin-bottom:20px;padding:14px;">
        <legend><strong>1. Halaman Pertama (Judul 14pt, Penyusun 10pt, 2 Kolom &amp; Abstrak maks. 250 kata)</strong></legend>

        <label>Edisi Terbitan</label><br>
        <select name="issue_id">
            <option value="0">-- Belum ditentukan --</option>
            <?php foreach ($issues as $iss): ?>
                <option value="<?= (int)$iss['id'] ?>" <?= ((int)$article['issue_id'] === (int)$iss['id']) ? 'selected' : '' ?>>
                    Vol. <?= htmlspecialchars($iss['volume'], ENT_QUOTES, 'UTF-8') ?> No. <?= htmlspecialchars($iss['issue_number'], ENT_QUOTES, 'UTF-8') ?> (<?= (int)$iss['publish_year'] ?>)
                </option>
            <?php endforeach; ?>
        </select><br><br>

        <label>Judul Artikel</label><br>
        <textarea name="title" rows="2" style="width:100%;" required><?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?></textarea><br><br>

        <div id="authors-box">
            <strong>Penyusun &amp; Afiliasi (berurutan)</strong> <small style="color:#475569;">— centang <strong>Koresponden</strong> untuk tanda <span style="color:#dc2626;font-weight:700;">*</span></small><br><br>
            <?php foreach ($authors as $idx => $au): ?>
                <div class="author-row" style="margin-bottom:8px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                    <input type="text" name="author_name[]" placeholder="Nama penyusun" value="<?= htmlspecialchars($au['full_name'], ENT_QUOTES, 'UTF-8') ?>" style="width:24%;">
                    <input type="text" name="author_affiliation[]" placeholder="Afiliasi / Institusi" value="<?= htmlspecialchars($au['affiliation'], ENT_QUOTES, 'UTF-8') ?>" style="width:34%;">
                    <input type="email" name="author_email[]" placeholder="Email (opsional)" value="<?= htmlspecialchars($au['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="width:20%;">
                    <label class="corr-check-label" style="display:inline-flex;align-items:center;gap:4px;font-size:13px;cursor:pointer;">
                        <input type="checkbox" class="author-corr-cb" name="author_corr[]" value="<?= $idx ?>" <?= !empty($au['is_corresponding']) ? 'checked' : '' ?>>
                        Koresponden
                    </label>
                    <button type="button" onclick="hapusBaris(this)">Hapus</button>
                </div>
            <?php endforeach; ?>
        </div>
        <button type="button" onclick="tambahPenyusun()">+ Tambah Penyusun</button><br><br>

        <label>Tanggal Submit</label> <input type="date" name="submitted_date" value="<?= htmlspecialchars($article['submitted_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <label style="margin-left:12px;">Tanggal Review</label> <input type="date" name="reviewed_date" value="<?= htmlspecialchars($article['reviewed_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <label style="margin-left:12px;">Tanggal Accepted</label> <input type="date" name="accepted_date" value="<?= htmlspecialchars($article['accepted_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>"><br><br>

        <label>DOI Artikel (boleh 10.xxxx/... atau https://doi.org/10.xxxx/...)</label><br>
        <input type="text" name="doi" placeholder="10.55123/sosmaniora.v2i4.2997 atau https://doi.org/..." value="<?= htmlspecialchars($article['doi'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="width:60%;"><br><br>

        <label>Nama Korespondensi</label><br>
        <input type="text" name="correspondence_name" value="<?= htmlspecialchars($article['correspondence_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="width:45%;"><br><br>

        <label>Email Korespondensi</label><br>
        <input type="email" name="correspondence_email" value="<?= htmlspecialchars($article['correspondence_email'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="width:45%;"><br><br>

        <label>Afiliasi Korespondensi</label><br>
        <input type="text" name="correspondence_affiliation" placeholder="Fakultas / Program Studi / Universitas" value="<?= htmlspecialchars($article['correspondence_affiliation'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="width:60%;"><br><br>

        <label>Alamat Korespondensi</label><br>
        <textarea name="correspondence_address" rows="2" placeholder="Jalan, kota, kode pos, negara" style="width:60%;"><?= htmlspecialchars($article['correspondence_address'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea><br><br>

        <label>Kata Kunci (Keywords)</label><br>
        <input type="text" name="keywords" value="<?= htmlspecialchars($article['keywords'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="width:70%;"><br><br>

        <label>Abstrak (Maksimal 250 kata) — Jumlah kata: <span id="abstract-counter"><?= (int)$article['abstract_word_count'] ?></span>/250</label><br>
        <textarea id="abstract_html" name="abstract_html" class="editor-ck" rows="6"><?= htmlspecialchars($article['abstract_html'], ENT_QUOTES, 'UTF-8') ?></textarea>
    </fieldset>

    <fieldset style="margin-bottom:20px;padding:14px;">
        <legend><strong>2. Halaman Konten (5 Bagian Utama)</strong></legend>

        <label>Konten 1 — Pendahuluan</label>
        <textarea name="intro_html" class="editor-ck"><?= htmlspecialchars($article['intro_html'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea><br>

        <label>Konten 2 — Tinjauan</label>
        <textarea name="review_html" class="editor-ck"><?= htmlspecialchars($article['review_html'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea><br>

        <label>Konten 3 — Metodologi</label>
        <textarea name="methodology_html" class="editor-ck"><?= htmlspecialchars($article['methodology_html'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea><br>

        <label>Konten 4 — Hasil &amp; Pembahasan</label>
        <textarea name="results_discussion_html" class="editor-ck"><?= htmlspecialchars($article['results_discussion_html'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea><br>

        <label>Konten 5 — Kesimpulan</label>
        <textarea name="conclusion_html" class="editor-ck"><?= htmlspecialchars($article['conclusion_html'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
    </fieldset>

    <fieldset style="margin-bottom:20px;padding:14px;">
        <legend><strong>3. Halaman Akhir &amp; Daftar Pustaka IEEE (Wajib DOI Aktif)</strong></legend>

        <label>Acknowledgement</label>
        <textarea name="acknowledgement_html" class="editor-ck"><?= htmlspecialchars($article['acknowledgement_html'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea><br>

        <label>Author Contributions</label>
        <textarea name="author_contributions_html" class="editor-ck"><?= htmlspecialchars($article['author_contributions_html'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea><br>

        <label>Funding</label>
        <textarea name="funding_html" class="editor-ck"><?= htmlspecialchars($article['funding_html'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea><br>

        <div id="refs-box">
            <strong>Daftar Pustaka (Format IEEE [1] + DOI: boleh 10.xxxx/... atau https://doi.org/...)</strong><br><br>
            <?php foreach ($refs as $ref): ?>
                <?php $refId = (int)($ref['id'] ?? 0); ?>
                <div class="ref-row" data-ref-id="<?= $refId ?>" style="margin-bottom:8px;">
                    <input type="text" name="ref_citation[]" placeholder="Penulis, Judul, Jurnal, vol., no., pp., tahun." value="<?= htmlspecialchars($ref['ieee_citation'], ENT_QUOTES, 'UTF-8') ?>" style="width:52%;">
                    <input type="text" name="ref_doi[]" placeholder="10.55123/... atau https://doi.org/..." value="<?= htmlspecialchars($ref['doi_url'], ENT_QUOTES, 'UTF-8') ?>" style="width:26%;">
                    <small class="doi-badge">(<?= htmlspecialchars($ref['doi_status'], ENT_QUOTES, 'UTF-8') ?><?= !empty($ref['doi_http_code']) ? ' / HTTP ' . (int)$ref['doi_http_code'] : '' ?>)</small>
                    <?php if ($refId > 0): ?>
                        <button type="button" onclick="cekDoiSatuan(<?= $refId ?>)">Cek DOI</button>
                    <?php endif; ?>
                    <button type="button" onclick="hapusBaris(this)">Hapus</button>
                </div>
            <?php endforeach; ?>
        </div>
        <button type="button" onclick="tambahRef()">+ Tambah Referensi IEEE</button>
        <button type="button" id="btn-cek-semua-doi" onclick="cekSemuaDoi()" style="margin-left:8px;">Cek Semua DOI</button>
    </fieldset>

    <label>Status Artikel</label>
    <select name="status">
        <option value="draft" <?= $article['status'] === 'draft' ? 'selected' : '' ?>>draft</option>
        <option value="ready" <?= $article['status'] === 'ready' ? 'selected' : '' ?>>ready</option>
        <?php if ($role === 'admin'): ?>
            <option value="approved" <?= $article['status'] === 'approved' ? 'selected' : '' ?>>approved</option>
        <?php endif; ?>
    </select>
    <button type="submit" style="margin-left:12px;padding:8px 18px;">Simpan Artikel</button>
</form>

<script src="https://cdn.ckeditor.com/ckeditor5/41.4.2/super-build/ckeditor.js"></script>
<script>
const ARTICLE_ID = <?= (int)$articleId ?>;
const CSRF_TOKEN = <?= json_encode($csrfToken, JSON_UNESCAPED_SLASHES) ?>;
const editors = {};

(function initWordLikeEditors() {
    const SuperEditor = window.CKEDITOR && window.CKEDITOR.ClassicEditor;
    const nodes = Array.from(document.querySelectorAll('.editor-ck'));

    if (!SuperEditor) {
        nodes.forEach((el) => {
            el.style.minHeight = '160px';
            el.style.width = '100%';
        });
        return;
    }

    const removedPlugins = [
        'AIAssistant', 'CKBox', 'CKFinder', 'EasyImage', 'RealTimeCollaborativeComments',
        'RealTimeCollaborativeTrackChanges', 'RealTimeCollaborativeRevisionHistory',
        'PresenceList', 'Comments', 'TrackChanges', 'TrackChangesData', 'RevisionHistory',
        'Pagination', 'WProofreader', 'MathType', 'SlashCommand', 'Template', 'DocumentOutline',
        'FormatPainter', 'TableOfContents', 'PasteFromOfficeEnhanced', 'CaseChange',
        'ExportPdf', 'ExportWord', 'ImportWord', 'MultiLevelList'
    ];

    const toolbarItems = [
        'undo', 'redo', '|',
        'heading', '|',
        'fontFamily', 'fontSize', '|',
        'bold', 'italic', 'underline', 'strikethrough', 'subscript', 'superscript', '|',
        'fontColor', 'fontBackgroundColor', 'highlight', '|',
        'alignment', '|',
        'bulletedList', 'numberedList', 'outdent', 'indent', '|',
        'link', 'insertTable', 'blockQuote', 'codeBlock', '|',
        'removeFormat', 'sourceEditing'
    ];

    nodes.forEach((el) => {
        SuperEditor.create(el, {
            toolbar: {
                items: toolbarItems,
                shouldNotGroupWhenFull: true
            },
            alignment: {
                options: ['left', 'center', 'right', 'justify']
            },
            fontFamily: {
                supportAllValues: true,
                options: [
                    'default',
                    'Times New Roman, Times, serif',
                    'Georgia, serif',
                    'Arial, Helvetica, sans-serif',
                    'Calibri, sans-serif',
                    'Courier New, Courier, monospace'
                ]
            },
            fontSize: {
                options: [8, 9, 10, 11, 12, 14, 16, 18, 20],
                supportAllValues: true
            },
            image: {
                toolbar: [
                    'imageStyle:inline', 'imageStyle:block', 'imageStyle:side',
                    '|', 'toggleImageCaption', 'imageTextAlternative'
                ],
                resizeOptions: [
                    { name: 'resizeImage:original', value: null, label: 'Asli' },
                    { name: 'resizeImage:25', value: '25', label: '25%' },
                    { name: 'resizeImage:50', value: '50', label: '50%' },
                    { name: 'resizeImage:75', value: '75', label: '75%' }
                ],
                resizeUnit: '%'
            },
            table: {
                contentToolbar: [
                    'tableColumn',
                    'tableRow',
                    'mergeTableCells',
                    'tableProperties',
                    'tableCellProperties',
                    'toggleTableCaption'
                ],
                tableToolbar: [
                    'bold', 'italic', 'alignment'
                ]
            },
            removePlugins: removedPlugins
        }).then((editor) => {
            editors[el.name] = editor;

            if (el.id === 'abstract_html') {
                const updateCount = () => {
                    const plain = editor.getData().replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                    const count = plain ? plain.split(' ').length : 0;
                    const counter = document.getElementById('abstract-counter');
                    counter.textContent = count;
                    counter.style.color = count > 250 ? 'red' : 'green';
                };
                editor.model.document.on('change:data', updateCount);
                updateCount();
            }
        }).catch((err) => console.error(err));
    });
})();

function sinkronkanIndeksKoresponden() {
    document.querySelectorAll('#authors-box .author-row').forEach((row, idx) => {
        const cb = row.querySelector('.author-corr-cb');
        if (cb) cb.value = String(idx);
    });
}

document.getElementById('artikel-form').addEventListener('submit', () => {
    sinkronkanIndeksKoresponden();
    document.querySelectorAll('.editor-ck').forEach((el) => {
        if (editors[el.name]) {
            el.value = editors[el.name].getData();
        }
    });
});

function tambahPenyusun() {
    const box = document.getElementById('authors-box');
    const idx = box.querySelectorAll('.author-row').length;
    const div = document.createElement('div');
    div.className = 'author-row';
    div.style.cssText = 'margin-bottom:8px;display:flex;flex-wrap:wrap;gap:6px;align-items:center;';
    div.innerHTML = `
        <input type="text" name="author_name[]" placeholder="Nama penyusun" style="width:24%;">
        <input type="text" name="author_affiliation[]" placeholder="Afiliasi / Institusi" style="width:34%;">
        <input type="email" name="author_email[]" placeholder="Email (opsional)" style="width:20%;">
        <label class="corr-check-label" style="display:inline-flex;align-items:center;gap:4px;font-size:13px;cursor:pointer;">
            <input type="checkbox" class="author-corr-cb" name="author_corr[]" value="${idx}">
            Koresponden
        </label>
        <button type="button" onclick="hapusBaris(this)">Hapus</button>
    `;
    box.appendChild(div);
    sinkronkanIndeksKoresponden();
}

function tambahRef() {
    const box = document.getElementById('refs-box');
    const div = document.createElement('div');
    div.className = 'ref-row';
    div.dataset.refId = '0';
    div.style.marginBottom = '8px';
    div.innerHTML = `
        <input type="text" name="ref_citation[]" placeholder="Penulis, Judul, Jurnal, vol., no., pp., tahun." style="width:52%;">
        <input type="text" name="ref_doi[]" placeholder="10.55123/... atau https://doi.org/..." style="width:26%;">
        <small class="doi-badge">(unchecked)</small>
        <button type="button" onclick="hapusBaris(this)">Hapus</button>
    `;
    box.appendChild(div);
}

function hapusBaris(btn) {
    const row = btn.parentElement;
    const parent = row.parentElement;
    const isAuthor = row.classList.contains('author-row');
    const selector = isAuthor ? '.author-row' : '.ref-row';
    if (parent.querySelectorAll(selector).length > 1) {
        row.remove();
        if (isAuthor) sinkronkanIndeksKoresponden();
    }
}

function terapkanHasilDoi(item) {
    const row = document.querySelector(`.ref-row[data-ref-id="${item.ref_id}"]`);
    if (!row) return;
    const doiInput = row.querySelector('input[name="ref_doi[]"]');
    const badge    = row.querySelector('.doi-badge');
    if (doiInput && item.doi_url) {
        doiInput.value = item.doi_url;
    }
    if (badge) {
        const httpText = item.doi_http_code ? ` / HTTP ${item.doi_http_code}` : '';
        badge.textContent = `(${item.doi_status}${httpText})`;
        badge.style.color = item.doi_status === 'active' ? 'green' : 'red';
    }
}

async function panggilCekDoi(payload) {
    const feedback = document.getElementById('doi-feedback');
    const btnAll   = document.getElementById('btn-cek-semua-doi');
    feedback.style.color = '#333';
    feedback.textContent = 'Sedang mengecek DOI ke resolver...';
    if (btnAll) btnAll.disabled = true;

    try {
        const res = await fetch('/jurnal-typeset/api/cek_doi.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(Object.assign({ csrf_token: CSRF_TOKEN }, payload))
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
            feedback.style.color = 'red';
            feedback.textContent = data.message || 'Gagal mengecek DOI.';
            return;
        }
        (data.results || []).forEach(terapkanHasilDoi);
        feedback.style.color = 'green';
        feedback.textContent = `Selesai mengecek ${data.checked} referensi DOI.`;
    } catch (err) {
        feedback.style.color = 'red';
        feedback.textContent = 'Terjadi kesalahan jaringan saat menghubungi api/cek_doi.php.';
    } finally {
        if (btnAll) btnAll.disabled = false;
    }
}

function cekDoiSatuan(refId) {
    panggilCekDoi({ ref_id: String(refId) });
}

function cekSemuaDoi() {
    const hasSavedRef = document.querySelector('.ref-row[data-ref-id]:not([data-ref-id="0"])');
    if (!hasSavedRef) {
        const feedback = document.getElementById('doi-feedback');
        feedback.style.color = 'red';
        feedback.textContent = 'Simpan artikel terlebih dahulu agar referensi memiliki ID di database sebelum dicek.';
        return;
    }
    panggilCekDoi({ article_id: String(ARTICLE_ID) });
}
</script>
<?php require_once __DIR__ . '/../includes/footer_ui.php'; ?>