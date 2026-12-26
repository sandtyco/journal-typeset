<?php
// editor/preview_artikel.php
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

// Ambil artikel + info edisi (jika ada)
$sqlArt = "SELECT a.*, i.volume, i.issue_number, i.publish_year
           FROM articles a
           LEFT JOIN issues i ON i.id = a.issue_id
           WHERE a.id = :article_id
           LIMIT 1";
$stmt = $pdo->prepare($sqlArt);
$stmt->execute(['article_id' => $articleId]);
$article = $stmt->fetch();

if (!$article) {
    http_response_code(404);
    exit('Artikel tidak ditemukan.');
}

$isOwner = ((int)$article['assigned_editor_id'] === $userId) || ((int)$article['created_by'] === $userId);
if ($role !== 'admin' && !$isOwner) {
    http_response_code(403);
    exit('Anda tidak berhak melihat preview artikel ini.');
}

// Pengaturan jurnal (baris 1)
$settings     = $pdo->query('SELECT * FROM journal_settings WHERE id = 1 LIMIT 1')->fetch() ?: [];
$journalName  = $settings['journal_name'] ?? 'Nama Jurnal Internasional';
$issnPrint    = $settings['issn_print'] ?? '';
$issnOnline   = $settings['issn_online'] ?? '';
$logoPath     = $settings['logo_path'] ?? 'assets/img/logo_jurnal.png';
$titleFontPt  = (int)($settings['title_font_pt'] ?? 14);
$authorFontPt = (int)($settings['author_font_pt'] ?? 10);
$maxWords     = (int)($settings['abstract_max_words'] ?? 250);

// Penyusun & afiliasi berurutan
$stmtAuthors = $pdo->prepare(
    'SELECT full_name, affiliation, email, is_corresponding
     FROM article_authors
     WHERE article_id = :article_id
     ORDER BY author_order ASC'
);
$stmtAuthors->execute(['article_id' => $articleId]);
$authors = $stmtAuthors->fetchAll();

// Daftar pustaka IEEE
$stmtRefs = $pdo->prepare(
    'SELECT ref_number, ieee_citation, doi_url, doi_status, doi_http_code
     FROM article_references
     WHERE article_id = :article_id
     ORDER BY ref_number ASC'
);
$stmtRefs->execute(['article_id' => $articleId]);
$refs = $stmtRefs->fetchAll();

// Pembersihan HTML hasil CKEditor (mempertahankan resize/perataan gambar & tabel aman)
function sanitize_rich_html(?string $html): string
{
    $html = (string)$html;
    $allowed = '<p><br><b><strong><i><em><u><sub><sup><span><ul><ol><li><table><caption><thead><tbody><tr><th><td><img><a><figure><figcaption>';
    $clean = strip_tags($html, $allowed);
    $clean = preg_replace('/\son[a-z]+\s*=\s*(["\']).*?\1/i', '', $clean);
    $clean = preg_replace('/href\s*=\s*(["\'])\s*javascript:.*?\1/i', 'href="#"', $clean);

    $clean = preg_replace_callback(
        '/<img\b([^>]*)>/i',
        static function (array $m): string {
            $attrs = $m[1];
            $out = [];
            foreach (['src', 'alt', 'width', 'height', 'class', 'style'] as $attr) {
                if (preg_match('/\b' . $attr . '\s*=\s*(["\'])(.*?)\1/i', $attrs, $am)) {
                    $val = $am[2];
                    if ($attr === 'src' && preg_match('#^\s*javascript:#i', $val)) {
                        continue;
                    }
                    if (in_array($attr, ['width', 'height'], true) && !preg_match('/^\d+(px|%)?$/i', trim($val))) {
                        continue;
                    }
                    $out[] = $attr . '="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '"';
                }
            }
            return '<img ' . implode(' ', $out) . '>';
        },
        $clean
    );

    $allowedProps = [
        'text-align', 'vertical-align', 'color', 'background-color',
        'font-size', 'font-family', 'width', 'max-width', 'height',
        'float', 'margin', 'padding', 'border', 'border-style',
        'border-color', 'border-width', 'border-collapse'
    ];
    $clean = preg_replace_callback(
        '/\sstyle=(["\'])(.*?)\1/i',
        static function (array $m) use ($allowedProps): string {
            $safe = [];
            foreach (explode(';', $m[2]) as $rule) {
                $rule = trim($rule);
                if ($rule === '' || strpos($rule, ':') === false) {
                    continue;
                }
                [$prop, $val] = array_map('trim', explode(':', $rule, 2));
                $propLc = strtolower($prop);
                if (
                    in_array($propLc, $allowedProps, true)
                    && !preg_match('/expression|javascript|vbscript|url\s*\(/i', $val)
                ) {
                    $safe[] = $propLc . ':' . $val;
                }
            }
            return $safe ? ' style="' . htmlspecialchars(implode(';', $safe), ENT_QUOTES, 'UTF-8') . '"' : '';
        },
        $clean
    );
    return $clean;
}

// Sanitasi + normalisasi caption tabel & gambar IEEE lintas bagian
function render_ieee_section_html(?string $html, int &$tableCounter, int &$figureCounter): string
{
    $clean = sanitize_rich_html($html);
    if (trim($clean) === '') {
        return '';
    }

    $normalized = normalize_ieee_tables_with_offset($clean, $tableCounter);
    return normalize_ieee_figures_with_offset($normalized, $figureCounter);
}

// Normalisasi DOI: terima "10.xxxx/..." maupun "https://doi.org/10.xxxx/..."
function normalisasi_doi_link(?string $doi): string
{
    $val = trim((string)$doi);
    if ($val === '') {
        return '';
    }
    if (preg_match('#^10\.\d{4,9}/[-._;()/:A-Za-z0-9]+$#', $val)) {
        return 'https://doi.org/' . $val;
    }
    $val = preg_replace('#^https?://(dx\.)?doi\.org/#i', 'https://doi.org/', $val);
    return preg_match('#^https://doi\.org/10\.\d{4,9}/[-._;()/:A-Za-z0-9]+$#', $val) ? $val : '';
}

$articleDoiUrl  = normalisasi_doi_link($article['doi'] ?? '');
$baseUrl        = '/jurnal-typeset';
$logoUrl        = $baseUrl . '/' . ltrim($logoPath, '/');
$wordCount      = (int)$article['abstract_word_count'];
$isOverAbstract = $wordCount > $maxWords;

$pageRangeText = '';
if ($article['page_start'] !== null || $article['page_end'] !== null) {
    $pStart = ($article['page_start'] !== null && $article['page_start'] !== '') ? (int)$article['page_start'] : '?';
    $pEnd   = ($article['page_end'] !== null && $article['page_end'] !== '') ? (int)$article['page_end'] : '?';
    $pageRangeText = 'Hal. ' . $pStart . '-' . $pEnd;
}

$tableCounter  = 0;
$figureCounter = 0;

$pageTitle = 'Preview Artikel #' . $articleId . ' - Jurnal Typeset';
require_once __DIR__ . '/../includes/header_ui.php';
?>
<link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/pdf_jurnal.css">
<style>
.preview-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    background: var(--bg-surface);
    border: 1px solid var(--border-color);
    border-radius: var(--radius);
    padding: 12px 16px;
    margin-bottom: 20px;
    box-shadow: var(--shadow);
}

.preview-toolbar .spacer {
    margin-left: auto;
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.status-pill {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    background: #e2e8f0;
    color: var(--text-main);
}

.status-pill.draft    { background: var(--warn-bg); color: var(--warn-text); }
.status-pill.ready    { background: #dbeafe; color: #1d4ed8; }
.status-pill.approved { background: var(--ok-bg); color: var(--ok-text); }

.warn-pill {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    background: var(--err-bg);
    color: var(--err-text);
}

.corr-star {
    color: #dc2626;
    font-weight: 700;
    margin-left: 1px;
}

.mail-icon-link {
    display: inline-flex;
    align-items: center;
    vertical-align: middle;
    margin-left: 4px;
    color: #1e3a5f;
    text-decoration: none;
}

.mail-icon-link:hover {
    color: #dc2626;
}

.meta-line {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    margin-top: 4px;
}

.meta-line .meta-ico {
    flex: 0 0 13px;
    margin-top: 2px;
    color: #475569;
}

.meta-col .logo-box {
    padding: 6px;
}

.meta-col .logo-box img {
    display: block;
    width: 100%;
    max-width: 100%;
    height: auto;
    max-height: 310px;
    object-fit: contain;
}

.sheet-footer-note {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 12px;
    margin-top: 22px;
    padding-top: 8px;
    border-top: 1px solid #cbd5e1;
    font-size: 8.5pt;
    color: #475569;
}

.sheet-footer-title {
    font-weight: 600;
    color: #0f172a;
    max-width: 68%;
}
</style>

<div class="preview-toolbar no-print">
    <a class="btn" href="<?= $baseUrl ?>/editor/artikel_edit.php?id=<?= (int)$articleId ?>">&larr; Kembali ke Editor</a>
    <a class="btn" href="<?= $baseUrl ?>/editor/export_pdf.php?id=<?= (int)$articleId ?>" style="background:var(--accent);border-color:var(--accent);">Export PDF</a>
    <button type="button" onclick="window.print()">Cetak (Browser)</button>
    <div class="spacer">
        <span class="status-pill <?= htmlspecialchars(preg_replace('/[^a-z]/', '', (string)$article['status']), ENT_QUOTES, 'UTF-8') ?>">
            <?= htmlspecialchars((string)$article['status'], ENT_QUOTES, 'UTF-8') ?>
        </span>
        <?php if ($isOverAbstract): ?>
            <span class="warn-pill">Abstrak <?= $wordCount ?>/<?= $maxWords ?> kata</span>
        <?php endif; ?>
    </div>
</div>

<article class="journal-sheet" style="--title-pt:<?= $titleFontPt ?>pt;--author-pt:<?= $authorFontPt ?>pt;">
    <!-- HALAMAN PERTAMA -->
    <section class="page-block page-first">
        <div class="journal-topbar">
            <strong><?= htmlspecialchars($journalName, ENT_QUOTES, 'UTF-8') ?></strong>
            <?php if (!empty($article['volume'])): ?>
                <span>
                    Vol. <?= htmlspecialchars($article['volume'], ENT_QUOTES, 'UTF-8') ?>,
                    No. <?= htmlspecialchars($article['issue_number'], ENT_QUOTES, 'UTF-8') ?>
                    (<?= (int)$article['publish_year'] ?>)
                </span>
            <?php endif; ?>
        </div>

        <h1 class="article-title">
            <?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?>
        </h1>

        <?php if (!empty($authors)): ?>
            <div class="article-authors">
                <?php
                $names = [];
                foreach ($authors as $idx => $au) {
                    $sup  = $idx + 1;
                    $star = !empty($au['is_corresponding']) ? '<sup class="corr-star">*</sup>' : '';
                    $names[] = htmlspecialchars($au['full_name'], ENT_QUOTES, 'UTF-8') . '<sup>' . $sup . '</sup>' . $star;
                }
                echo implode(', ', $names);
                ?>
            </div>
            <div class="article-affiliations">
                <?php foreach ($authors as $idx => $au): ?>
                    <?php $emailSafe = trim((string)($au['email'] ?? '')); ?>
                    <div>
                        <sup><?= $idx + 1 ?></sup>
                        <?= htmlspecialchars($au['affiliation'], ENT_QUOTES, 'UTF-8') ?>
                        <?php if ($emailSafe !== '' && filter_var($emailSafe, FILTER_VALIDATE_EMAIL)): ?>
                            <a class="mail-icon-link" href="mailto:<?= htmlspecialchars($emailSafe, ENT_QUOTES, 'UTF-8') ?>" title="Email <?= htmlspecialchars($au['full_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($emailSafe, ENT_QUOTES, 'UTF-8') ?>)" aria-label="Email <?= htmlspecialchars($au['full_name'], ENT_QUOTES, 'UTF-8') ?>">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect x="2" y="4" width="20" height="16" rx="2"></rect>
                                    <path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"></path>
                                </svg>
                            </a>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="first-page-grid">
            <aside class="meta-col">
                <div class="logo-box">
                    <img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Cover / Logo Jurnal">
                </div>
                <div class="meta-box">
                    <p><strong>Submitted:</strong> <?= htmlspecialchars($article['submitted_date'] ?? '-', ENT_QUOTES, 'UTF-8') ?></p>
                    <p><strong>Reviewed:</strong> <?= htmlspecialchars($article['reviewed_date'] ?? '-', ENT_QUOTES, 'UTF-8') ?></p>
                    <p><strong>Accepted:</strong> <?= htmlspecialchars($article['accepted_date'] ?? '-', ENT_QUOTES, 'UTF-8') ?></p>
                    <p><strong>DOI:</strong>
                        <?php if ($articleDoiUrl !== ''): ?>
                            <a href="<?= htmlspecialchars($articleDoiUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                                <?= htmlspecialchars($articleDoiUrl, ENT_QUOTES, 'UTF-8') ?>
                            </a>
                        <?php else: ?>
                            <span>-</span>
                        <?php endif; ?>
                    </p>
                    <div class="corr-block">
                        <strong>Correspondence:</strong>
                        <div class="meta-line">
                            <span class="meta-ico" aria-hidden="true">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                    <circle cx="12" cy="7" r="4"></circle>
                                </svg>
                            </span>
                            <span><?= htmlspecialchars($article['correspondence_name'] ?? '-', ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <?php if (!empty($article['correspondence_affiliation'])): ?>
                            <div class="meta-line">
                                <span class="meta-ico" aria-hidden="true">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 21h18"></path>
                                        <path d="M5 21V7l7-4 7 4v14"></path>
                                        <path d="M9 10h1"></path>
                                        <path d="M14 10h1"></path>
                                        <path d="M9 14h1"></path>
                                        <path d="M14 14h1"></path>
                                    </svg>
                                </span>
                                <span><?= htmlspecialchars($article['correspondence_affiliation'], ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($article['correspondence_address'])): ?>
                            <div class="meta-line">
                                <span class="meta-ico" aria-hidden="true">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"></path>
                                        <circle cx="12" cy="10" r="3"></circle>
                                    </svg>
                                </span>
                                <span><?= nl2br(htmlspecialchars($article['correspondence_address'], ENT_QUOTES, 'UTF-8')) ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($article['correspondence_email'])): ?>
                            <div class="meta-line">
                                <span class="meta-ico" aria-hidden="true">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="2" y="4" width="20" height="16" rx="2"></rect>
                                        <path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"></path>
                                    </svg>
                                </span>
                                <a href="mailto:<?= htmlspecialchars($article['correspondence_email'], ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($article['correspondence_email'], ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if ($issnPrint !== '' || $issnOnline !== ''): ?>
                        <p class="issn-note">
                            <?= $issnPrint !== '' ? 'p-ISSN: ' . htmlspecialchars($issnPrint, ENT_QUOTES, 'UTF-8') . '<br>' : '' ?>
                            <?= $issnOnline !== '' ? 'e-ISSN: ' . htmlspecialchars($issnOnline, ENT_QUOTES, 'UTF-8') : '' ?>
                        </p>
                    <?php endif; ?>
                </div>
            </aside>

            <div class="abstract-col">
                <h2>Abstract</h2>
                <div class="abstract-body">
                    <?= sanitize_rich_html($article['abstract_html']) ?>
                </div>
                <?php if (!empty($article['keywords'])): ?>
                    <p class="keywords-line">
                        <strong>Keywords:</strong> <?= htmlspecialchars($article['keywords'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- HALAMAN KONTEN (5 BAGIAN UTAMA) -->
    <section class="page-block page-content">
        <h2>Introduction</h2>
        <div class="section-body"><?= render_ieee_section_html($article['intro_html'], $tableCounter, $figureCounter) ?></div>

        <h2>Literature Review</h2>
        <div class="section-body"><?= render_ieee_section_html($article['review_html'], $tableCounter, $figureCounter) ?></div>

        <h2>Methodology</h2>
        <div class="section-body"><?= render_ieee_section_html($article['methodology_html'], $tableCounter, $figureCounter) ?></div>

        <h2>Results and Discussion</h2>
        <div class="section-body"><?= render_ieee_section_html($article['results_discussion_html'], $tableCounter, $figureCounter) ?></div>

        <h2>Conclusion</h2>
        <div class="section-body"><?= render_ieee_section_html($article['conclusion_html'], $tableCounter, $figureCounter) ?></div>
    </section>

    <!-- HALAMAN AKHIR & DAFTAR PUSTAKA IEEE -->
    <section class="page-block page-backmatter">
        <h2>Acknowledgement</h2>
        <div class="section-body"><?= render_ieee_section_html($article['acknowledgement_html'], $tableCounter, $figureCounter) ?></div>

        <h2>Author Contributions</h2>
        <div class="section-body"><?= render_ieee_section_html($article['author_contributions_html'], $tableCounter, $figureCounter) ?></div>

        <h2>Funding</h2>
        <div class="section-body"><?= render_ieee_section_html($article['funding_html'], $tableCounter, $figureCounter) ?></div>

        <h2>References</h2>
        <?php if (empty($refs)): ?>
            <p>Belum ada daftar pustaka.</p>
        <?php else: ?>
            <ol class="ieee-list">
                <?php foreach ($refs as $ref): ?>
                    <?php
                    $refNum    = (int)($ref['ref_number'] ?? 1);
                    $refDoiUrl = normalisasi_doi_link($ref['doi_url'] ?? '');
                    ?>
                    <li data-ref="<?= $refNum ?>">
                        <span><?= htmlspecialchars($ref['ieee_citation'], ENT_QUOTES, 'UTF-8') ?></span>
                        <?php if ($refDoiUrl !== ''): ?>
                            <a href="<?= htmlspecialchars($refDoiUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                                <?= htmlspecialchars($refDoiUrl, ENT_QUOTES, 'UTF-8') ?>
                            </a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>

        <div class="sheet-footer-note">
            <span class="sheet-footer-title"><?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?></span>
            <span>
                <?= $pageRangeText !== '' ? htmlspecialchars($pageRangeText, ENT_QUOTES, 'UTF-8') . ' &bull; ' : '' ?>
                Artikel #<?= (int)$articleId ?>
            </span>
        </div>
    </section>
</article>

<?php require_once __DIR__ . '/../includes/footer_ui.php'; ?>