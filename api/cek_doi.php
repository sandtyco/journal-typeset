<?php
// api/cek_doi.php
require_once __DIR__ . '/../includes/cek_login.php';
require_once __DIR__ . '/../config/conn.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Metode harus POST.']);
    exit;
}

$sessionToken = $_SESSION['csrf_token'] ?? '';
$postedToken  = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, $postedToken)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Token CSRF tidak valid.']);
    exit;
}

$userId    = (int)$_SESSION['user_id'];
$role      = $_SESSION['role'] ?? 'editor';
$refId     = (int)($_POST['ref_id'] ?? 0);
$articleId = (int)($_POST['article_id'] ?? 0);

if ($refId <= 0 && $articleId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Sertakan ref_id atau article_id.']);
    exit;
}

function normalisasi_doi_api(?string $raw): string
{
    $val = trim((string)$raw);
    if ($val === '') {
        return '';
    }
    if (preg_match('#^10\.\d{4,9}/[-._;()/:A-Za-z0-9]+$#', $val)) {
        return 'https://doi.org/' . $val;
    }
    $val = preg_replace('#^https?://(dx\.)?doi\.org/#i', 'https://doi.org/', $val);
    return $val;
}

function cek_status_doi_curl(string $doiUrl): array
{
    if (!preg_match('#^https://doi\.org/10\.\d{4,9}/[-._;()/:A-Za-z0-9]+$#', $doiUrl)) {
        return [
            'status'    => 'invalid',
            'http_code' => null,
            'error'     => 'Format DOI tidak valid.',
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'status'    => 'unreachable',
            'http_code' => null,
            'error'     => 'Ekstensi PHP cURL belum aktif di WampServer.',
        ];
    }

    $jalankan = static function (string $url, bool $headOnly): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY         => $headOnly,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 6,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT      => 'JurnalTypeset-DOI-Checker/1.0 (mailto:admin@example.org)',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $execOk = curl_exec($ch);
        $errno  = curl_errno($ch);
        $errMsg = curl_error($ch);
        $code   = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [
            'ok'        => ($execOk !== false && $errno === 0),
            'http_code' => $code > 0 ? $code : null,
            'error'     => $errno !== 0 ? $errMsg : null,
        ];
    };

    $res = $jalankan($doiUrl, true);
    if (!$res['ok'] || $res['http_code'] === 405 || $res['http_code'] === 403) {
        $res = $jalankan($doiUrl, false);
    }

    $code = $res['http_code'];
    if ($code !== null && $code >= 200 && $code < 400) {
        return ['status' => 'active', 'http_code' => $code, 'error' => null];
    }
    if ($code === 404 || $code === 410) {
        return ['status' => 'invalid', 'http_code' => $code, 'error' => 'DOI tidak ditemukan di resolver.'];
    }

    return [
        'status'    => 'unreachable',
        'http_code' => $code,
        'error'     => $res['error'] ?? 'Resolver DOI tidak merespons.',
    ];
}

// Ambil baris referensi yang akan dicek + verifikasi kepemilikan artikel
if ($refId > 0) {
    $sql = "SELECT r.id, r.article_id, r.doi_url, a.assigned_editor_id, a.created_by
            FROM article_references r
            JOIN articles a ON a.id = r.article_id
            WHERE r.id = :ref_id
            LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['ref_id' => $refId]);
    $rows = $stmt->fetchAll();
} else {
    $sql = "SELECT r.id, r.article_id, r.doi_url, a.assigned_editor_id, a.created_by
            FROM article_references r
            JOIN articles a ON a.id = r.article_id
            WHERE r.article_id = :article_id
            ORDER BY r.ref_number ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['article_id' => $articleId]);
    $rows = $stmt->fetchAll();
}

if (empty($rows)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'Referensi tidak ditemukan.']);
    exit;
}

foreach ($rows as $row) {
    $isOwner = ((int)$row['assigned_editor_id'] === $userId) || ((int)$row['created_by'] === $userId);
    if ($role !== 'admin' && !$isOwner) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Tidak berhak mengecek DOI artikel ini.']);
        exit;
    }
}

$upd = $pdo->prepare(
    "UPDATE article_references
     SET doi_url = :doi_url,
         doi_status = :doi_status,
         doi_http_code = :doi_http_code,
         doi_checked_at = NOW()
     WHERE id = :ref_id"
);

$results = [];
foreach ($rows as $row) {
    $normalizedUrl = normalisasi_doi_api($row['doi_url'] ?? '');
    $check = cek_status_doi_curl($normalizedUrl);

    $upd->execute([
        'doi_url'       => $normalizedUrl !== '' ? $normalizedUrl : (string)$row['doi_url'],
        'doi_status'    => $check['status'],
        'doi_http_code' => $check['http_code'],
        'ref_id'        => (int)$row['id'],
    ]);

    $results[] = [
        'ref_id'        => (int)$row['id'],
        'article_id'    => (int)$row['article_id'],
        'doi_url'       => $normalizedUrl,
        'doi_status'    => $check['status'],
        'doi_http_code' => $check['http_code'],
        'error'         => $check['error'],
    ];
}

echo json_encode([
    'ok'      => true,
    'checked' => count($results),
    'results' => $results,
]);