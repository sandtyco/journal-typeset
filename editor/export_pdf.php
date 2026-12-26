<?php
// editor/export_pdf.php
require_once __DIR__ . '/../includes/cek_login.php';
require_once __DIR__ . '/../config/conn.php';
require_once __DIR__ . '/../config/setting.php';
require_once __DIR__ . '/../inc/ieee_table_helper.php';

$userId = (int)$_SESSION['user_id'];
$role   = $_SESSION['role'] ?? 'editor';

$articleId = (int)($_GET['id'] ?? 0);
if ($articleId <= 0) {
    http_response_code(400);
    exit('ID artikel tidak valid.');
}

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
    exit('Anda tidak berhak mengekspor artikel ini.');
}

$settings     = $pdo->query('SELECT * FROM journal_settings WHERE id = 1 LIMIT 1')->fetch() ?: [];
$journalName  = $settings['journal_name'] ?? 'Nama Jurnal Internasional';
$issnPrint    = $settings['issn_print'] ?? '';
$issnOnline   = $settings['issn_online'] ?? '';
$logoPath     = $settings['logo_path'] ?? 'assets/img/logo_jurnal.png';
$titleFontPt  = (int)($settings['title_font_pt'] ?? 14);
$authorFontPt = (int)($settings['author_font_pt'] ?? 10);
$maxWords     = (int)($settings['abstract_max_words'] ?? 250);

if ((int)$article['abstract_word_count'] > $maxWords) {
    http_response_code(422);
    exit('Export dibatalkan: abstrak melebihi batas ' . $maxWords . ' kata.');
}

$stmtAuthors = $pdo->prepare(
    'SELECT full_name, affiliation, email, is_corresponding
     FROM article_authors
     WHERE article_id = :article_id
     ORDER BY author_order ASC'
);
$stmtAuthors->execute(['article_id' => $articleId]);
$authors = $stmtAuthors->fetchAll();

$stmtRefs = $pdo->prepare(
    'SELECT ref_number, ieee_citation, doi_url, doi_status, doi_http_code
     FROM article_references
     WHERE article_id = :article_id
     ORDER BY ref_number ASC'
);
$stmtRefs->execute(['article_id' => $articleId]);
$refs = $stmtRefs->fetchAll();

function sanitize_export_html(?string $html): string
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

function render_export_section_html(?string $html, int &$tableCounter, int &$figureCounter): string
{
    $clean = sanitize_export_html($html);
    if (trim($clean) === '') {
        return '';
    }

    $normalized = normalize_ieee_tables_with_offset($clean, $tableCounter);
    return normalize_ieee_figures_with_offset($normalized, $figureCounter);
}

function normalisasi_export_doi(?string $doi): string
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

if (!is_dir(EXPORT_PATH) && !mkdir(EXPORT_PATH, 0775, true) && !is_dir(EXPORT_PATH)) {
    http_response_code(500);
    exit('Gagal menyiapkan folder exports/.');
}

$timestamp = date('Ymd_His');
$fileName  = 'artikel_' . $articleId . '_' . $timestamp . '.html';
$fullPath  = EXPORT_PATH . DIRECTORY_SEPARATOR . $fileName;
$relPath   = 'exports/' . $fileName;

$articleDoiUrl = normalisasi_export_doi($article['doi'] ?? '');
$baseUrl       = '/jurnal-typeset';
$logoUrl       = $baseUrl . '/' . ltrim($logoPath, '/');
$ccLogoUrl     = $baseUrl . '/assets/img/cc.png';
$exportType    = ($article['status'] === 'approved') ? 'approved_snapshot' : 'draft_preview';

$pageRangeText = '';
if ($article['page_start'] !== null || $article['page_end'] !== null) {
    $pStart = ($article['page_start'] !== null && $article['page_start'] !== '') ? (int)$article['page_start'] : '?';
    $pEnd   = ($article['page_end'] !== null && $article['page_end'] !== '') ? (int)$article['page_end'] : '?';
    $pageRangeText = 'Hal. ' . $pStart . '-' . $pEnd;
}

$tableCounter  = 0;
$figureCounter = 0;

ob_start();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Export A4 Artikel #<?= (int)$articleId ?> - <?= htmlspecialchars($journalName, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="<?= $baseUrl ?>/assets/css/pdf_jurnal.css">
    <link rel="shortcut icon" href="<?= $baseUrl ?>/assets/img/icon.png">
    <style>
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            background: #e2e8f0;
            color: #111111;
            font-family: "Times New Roman", Georgia, serif;
        }
        .export-bar {
            position: sticky;
            top: 0;
            z-index: 20;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            padding: 12px 20px;
            background: #1e3a5f;
            color: #ffffff;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 13px;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.18);
        }
        .export-bar button,
        .export-bar a {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 6px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .export-bar button {
            background: #0f766e;
            color: #ffffff;
            border: 1px solid #0f766e;
        }
        .export-bar a {
            background: rgba(255, 255, 255, 0.14);
            color: #ffffff;
            border: 1px solid rgba(255, 255, 255, 0.25);
        }
        .export-meta {
            margin-left: auto;
            color: #e2e8f0;
            font-size: 12px;
        }
        .export-wrap {
            padding: 22px 16px 42px;
        }
        .journal-sheet.a4-sheet {
            width: 210mm;
            max-width: 210mm;
            min-height: 297mm;
            margin: 0 auto;
            padding: 1.5cm 2cm 1.5cm 2cm;
            border-radius: 2px;
            box-shadow: 0 8px 28px rgba(15, 23, 42, 0.16);
        }
        .journal-sheet.a4-sheet .page-first {
            display: flex;
            flex-direction: column;
            min-height: calc(297mm - 3cm);
        }
        .journal-sheet.a4-sheet .page-first .first-page-grid {
            flex: 1 0 auto;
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
            padding: 4px;
        }
        .meta-col .logo-box img {
            display: block;
            width: 100% !important;
            max-width: 100% !important;
            height: auto !important;
            max-height: 310px !important;
            object-fit: contain;
        }
        .section-body figure.image {
            max-width: 100%;
            height: auto;
        }
        .section-body figure.image img {
            display: block;
            width: 100% !important;
            max-width: 100% !important;
            height: auto !important;
        }
        .section-body figure.image.image-style-align-left {
            float: left;
            margin: 4px 14px 8px 0;
        }
        .section-body figure.image.image-style-align-right {
            float: right;
            margin: 4px 0 8px 14px;
        }
        .section-body img[width],
        .section-body img[style*="width"] {
            max-width: 100% !important;
            height: auto !important;
        }
        .section-body figure.table {
            margin: 10px 0 14px;
            break-inside: avoid;
            page-break-inside: avoid;
        }
        .section-body figcaption.media-caption {
            font-family: "Times New Roman", Georgia, serif;
            font-size: 8.5pt;
            line-height: 1.3;
            color: #0f172a;
            text-align: center;
        }
        .section-body figcaption.media-caption .media-caption-label {
            font-weight: 700;
        }
        .section-body figcaption.media-caption .media-caption-title {
            font-weight: 400;
        }
        .section-body figcaption.ieee-table-caption {
            margin: 0 0 5px;
            padding: 0;
            break-after: avoid;
            page-break-after: avoid;
        }
        .section-body figure.image figcaption.ieee-figure-caption {
            margin: 5px 0 0;
            color: #334155;
            break-before: avoid;
            page-break-before: avoid;
        }
        .meta-box,
        .logo-box,
        .ieee-list li,
        .section-body table {
            break-inside: avoid;
            page-break-inside: avoid;
        }
        .export-footer-note {
            display: flex;
            align-items: center;
            justify-content: flex-start;
            gap: 10px;
            margin-top: auto;
            padding-top: 10px;
            border-top: 1px solid #cbd5e1;
            font-size: 8.2pt;
            line-height: 1.35;
            color: #334155;
            break-inside: avoid;
            page-break-inside: avoid;
        }
        .export-footer-badge {
            flex: 0 0 auto;
            display: flex;
            align-items: center;
        }
        .export-footer-badge img {
            display: block;
            height: 26px;
            width: auto;
        }
        .export-footer-text {
            flex: 1 1 auto;
            min-width: 0;
        }
        .export-footer-text p {
            margin: 0;
        }
        .export-footer-text a {
            color: #1e3a5f;
            text-decoration: underline;
        }
        @media print {
            @page {
                size: A4 portrait;
                margin: 1.5cm 2cm 1.5cm 2cm;
                @bottom-left {
                    content: <?= json_encode($article['title'], JSON_UNESCAPED_UNICODE) ?>;
                    font-size: 8pt;
                    color: #475569;
                }
                @bottom-right {
                    content: "Hal. " counter(page) " / " counter(pages);
                    font-size: 8pt;
                    color: #475569;
                }
            }
            html, body {
                width: auto !important;
                margin: 0 !important;
                padding: 0 !important;
                background: #ffffff !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .export-bar {
                display: none !important;
            }
            .export-wrap {
                padding: 0 !important;
                margin: 0 !important;
            }
            .journal-sheet,
            .journal-sheet.a4-sheet {
                width: 100% !important;
                max-width: 100% !important;
                min-height: 0 !important;
                margin: 0 !important;
                padding: 0 !important;
                border: none !important;
                box-shadow: none !important;
            }
            .journal-sheet.a4-sheet .page-first {
                display: flex !important;
                flex-direction: column !important;
                min-height: calc(297mm - 3cm) !important;
            }
            .first-page-grid {
                display: table !important;
                width: 100% !important;
                table-layout: fixed !important;
                border-collapse: separate !important;
                border-spacing: 14px 0 !important;
                margin-top: 10px !important;
                flex: 1 0 auto !important;
            }
            .first-page-grid > .meta-col {
                display: table-cell !important;
                width: 62mm !important;
                vertical-align: top !important;
            }
            .first-page-grid > .abstract-col {
                display: table-cell !important;
                width: auto !important;
                vertical-align: top !important;
                text-align: justify !important;
            }
            .meta-col .logo-box {
                padding: 0;
                border: none;
                background: transparent;
                margin-bottom: 8px;
            }
            .meta-col .logo-box img {
                display: block;
                width: 100% !important;
                max-width: 100% !important;
                height: auto !important;
                max-height: 310px !important;
                object-fit: contain;
            }
            .section-body figure.image {
                max-width: 100% !important;
                height: auto !important;
            }
            .section-body figure.image img {
                display: block;
                width: 100% !important;
                max-width: 100% !important;
                height: auto !important;
            }
            .section-body figure.image.image-style-align-left {
                float: left;
                margin: 4px 14px 8px 0;
            }
            .section-body figure.image.image-style-align-right {
                float: right;
                margin: 4px 0 8px 14px;
            }
            .meta-col,
            .meta-box {
                break-inside: auto !important;
                page-break-inside: auto !important;
            }
            .ieee-list li,
            .section-body table,
            .section-body figure.table,
            .logo-box {
                break-inside: avoid;
                page-break-inside: avoid;
            }
            .section-body figcaption.ieee-table-caption {
                break-after: avoid;
                page-break-after: avoid;
            }
            .section-body figure.image figcaption.ieee-figure-caption {
                break-before: avoid;
                page-break-before: avoid;
            }
            .export-footer-note {
                display: table !important;
                width: 100% !important;
                table-layout: auto !important;
                margin-top: auto !important;
                white-space: normal;
            }
            .export-footer-badge {
                display: table-cell !important;
                width: 1%;
                padding-right: 10px;
                vertical-align: middle;
                white-space: nowrap;
            }
            .export-footer-text {
                display: table-cell !important;
                vertical-align: middle;
            }
            .page-block + .page-block {
                page-break-before: always;
                break-before: page;
                border-top: none;
                margin-top: 0;
                padding-top: 0;
            }
            .section-body figure.table > table {
                caption-side: top !important;
            }
            .section-body table > caption {
                caption-side: top !important;
                text-align: center;
                font-family: "Times New Roman", Georgia, serif;
                font-size: 8.5pt;
                font-weight: 700;
                color: #0f172a;
                margin: 0 0 5px;
                padding: 0;
                break-after: avoid;
                page-break-after: avoid;
            }
        }
    </style>
</head>
<body>
    <div class="export-bar">
        <button type="button" onclick="window.print()">Simpan / Cetak PDF (A4)</button>
        <a href="<?= $baseUrl ?>/editor/preview_artikel.php?id=<?= (int)$articleId ?>">Preview Layout</a>
        <a href="<?= $baseUrl ?>/editor/artikel_edit.php?id=<?= (int)$articleId ?>">Kembali ke Editor</a>
        <span class="export-meta">
            Format: <strong>A4</strong> (1,5 / 2 cm) &bull; Snapshot: <code><?= htmlspecialchars($relPath, ENT_QUOTES, 'UTF-8') ?></code>
            &bull; Status: <strong><?= htmlspecialchars($exportType, ENT_QUOTES, 'UTF-8') ?></strong>
        </span>
    </div>

    <div class="export-wrap">
        <article class="journal-sheet a4-sheet" style="--title-pt:<?= $titleFontPt ?>pt;--author-pt:<?= $authorFontPt ?>pt;">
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

                <h1 class="article-title"><?= htmlspecialchars($article['title'], ENT_QUOTES, 'UTF-8') ?></h1>

                <?php if (!empty($authors)): ?>
                    <div class="article-authors">
                        <?php
                        $names = [];
                        foreach ($authors as $idx => $au) {
                            $star = !empty($au['is_corresponding']) ? '<sup class="corr-star">*</sup>' : '';
                            $names[] = htmlspecialchars($au['full_name'], ENT_QUOTES, 'UTF-8') . '<sup>' . ($idx + 1) . '</sup>' . $star;
                        }
                        echo implode(', ', $names);
                        ?>
                    </div>
                    <div class="article-affiliations">
                        <?php foreach ($authors as $idx => $au): ?>
                            <?php $emailSafe = trim((string)($au['email'] ?? '')); ?>
                            <div>
                                <sup><?= $idx + 1 ?></sup> <?= htmlspecialchars($au['affiliation'], ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($emailSafe !== '' && filter_var($emailSafe, FILTER_VALIDATE_EMAIL)): ?>
                                    <a class="mail-icon-link" href="mailto:<?= htmlspecialchars($emailSafe, ENT_QUOTES, 'UTF-8') ?>" title="Email <?= htmlspecialchars($au['full_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($emailSafe, ENT_QUOTES, 'UTF-8') ?>)">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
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
                        <div class="logo-box"><img src="<?= htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Cover / Logo Jurnal"></div>
                        <div class="meta-box">
                            <p><strong>Submitted:</strong> <?= htmlspecialchars($article['submitted_date'] ?? '-', ENT_QUOTES, 'UTF-8') ?></p>
                            <p><strong>Reviewed:</strong> <?= htmlspecialchars($article['reviewed_date'] ?? '-', ENT_QUOTES, 'UTF-8') ?></p>
                            <p><strong>Accepted:</strong> <?= htmlspecialchars($article['accepted_date'] ?? '-', ENT_QUOTES, 'UTF-8') ?></p>
                            <p><strong>DOI:</strong>
                                <?php if ($articleDoiUrl !== ''): ?>
                                    <a href="<?= htmlspecialchars($articleDoiUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($articleDoiUrl, ENT_QUOTES, 'UTF-8') ?></a>
                                <?php else: ?>
                                    <span>-</span>
                                <?php endif; ?>
                            </p>
                            <div class="corr-block">
                                <strong>Correspondence:</strong>
                                <div class="meta-line">
                                    <span class="meta-ico" aria-hidden="true">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                            <circle cx="12" cy="7" r="4"></circle>
                                        </svg>
                                    </span>
                                    <span><?= htmlspecialchars($article['correspondence_name'] ?? '-', ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <?php if (!empty($article['correspondence_affiliation'])): ?>
                                    <div class="meta-line">
                                        <span class="meta-ico" aria-hidden="true">
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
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
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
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
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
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
                        <div class="abstract-body"><?= sanitize_export_html($article['abstract_html']) ?></div>
                        <?php if (!empty($article['keywords'])): ?>
                            <p class="keywords-line"><strong>Keywords:</strong> <?= htmlspecialchars($article['keywords'], ENT_QUOTES, 'UTF-8') ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="export-footer-note">
                    <span class="export-footer-badge">
                        <img src="<?= htmlspecialchars($ccLogoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="CC BY-NC-SA 4.0">
                    </span>
                    <span class="export-footer-text">
                        <p align="right">Copyright &copy; <?= (int)date('Y') ?> by Author. The copyright of this article belongs entirely to the Author.
                        <br>This work is licensed under a <a href="https://creativecommons.org/licenses/by-nc-sa/4.0/" target="_blank" rel="noopener">Creative Commons Attribution-NonCommercial-ShareAlike 4.0</a> International License.</p>
                    </span>
                </div>
            </section>

            <section class="page-block page-content">
                <h2>Introduction</h2>
                <div class="section-body"><?= render_export_section_html($article['intro_html'], $tableCounter, $figureCounter) ?></div>

                <h2>Literature Review</h2>
                <div class="section-body"><?= render_export_section_html($article['review_html'], $tableCounter, $figureCounter) ?></div>

                <h2>Methodology</h2>
                <div class="section-body"><?= render_export_section_html($article['methodology_html'], $tableCounter, $figureCounter) ?></div>

                <h2>Results and Discussion</h2>
                <div class="section-body"><?= render_export_section_html($article['results_discussion_html'], $tableCounter, $figureCounter) ?></div>

                <h2>Conclusion</h2>
                <div class="section-body"><?= render_export_section_html($article['conclusion_html'], $tableCounter, $figureCounter) ?></div>
            </section>

            <section class="page-block page-backmatter">
                <h2>Acknowledgement</h2>
                <div class="section-body"><?= render_export_section_html($article['acknowledgement_html'], $tableCounter, $figureCounter) ?></div>

                <h2>Author Contributions</h2>
                <div class="section-body"><?= render_export_section_html($article['author_contributions_html'], $tableCounter, $figureCounter) ?></div>

                <h2>Funding</h2>
                <div class="section-body"><?= render_export_section_html($article['funding_html'], $tableCounter, $figureCounter) ?></div>

                <h2>References</h2>
                <ol class="ieee-list">
                    <?php foreach ($refs as $ref): ?>
                        <?php
                        $refNum = (int)($ref['ref_number'] ?? 1);
                        $refDoi = normalisasi_export_doi($ref['doi_url'] ?? '');
                        ?>
                        <li data-ref="<?= $refNum ?>">
                            <?= htmlspecialchars($ref['ieee_citation'], ENT_QUOTES, 'UTF-8') ?>
                            <?php if ($refDoi !== ''): ?>
                                <a href="<?= htmlspecialchars($refDoi, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($refDoi, ENT_QUOTES, 'UTF-8') ?></a>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </section>
        </article>
    </div>
</body>
</html>
<?php
$renderedHtml = ob_get_clean();
file_put_contents($fullPath, $renderedHtml);

$insExport = $pdo->prepare(
    'INSERT INTO article_exports (article_id, exported_by, file_path, file_size_bytes, export_status)
     VALUES (:article_id, :exported_by, :file_path, :file_size_bytes, :export_status)'
);
$insExport->execute([
    'article_id'      => $articleId,
    'exported_by'     => $userId,
    'file_path'       => $relPath,
    'file_size_bytes' => (int)filesize($fullPath),
    'export_status'   => $exportType,
]);

echo $renderedHtml;