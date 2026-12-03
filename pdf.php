<?php
/**
 * IWW Proposals — PDF export via headless Chrome
 * /proposals/pdf.php?slug=my-proposal
 */
require_once __DIR__ . '/_db.php';

const CHROME = '/usr/bin/google-chrome';

$slug = trim($_GET['slug'] ?? '');
$p    = $slug ? row('SELECT * FROM proposals WHERE slug=?', [$slug]) : null;
if (!$p) { http_response_code(404); die('Proposal not found'); }

// Password-protected proposals require the viewer to have unlocked the session first
if ($p['password']) {
    session_start();
    if (empty($_SESSION['prop_pw_' . $p['id']])) {
        header('Location: view.php?slug=' . urlencode($slug));
        exit;
    }
}

$cacheDir = __DIR__ . '/data/cache';
if (!is_dir($cacheDir)) { mkdir($cacheDir, 0775, true); }

$cacheKey  = $p['id'] . '-' . preg_replace('/[^0-9]/', '', $p['updated_at']);
$cacheFile = "$cacheDir/proposal-$cacheKey.pdf";

if (!file_exists($cacheFile)) {
    // Clean older cached PDFs for this proposal
    foreach (glob("$cacheDir/proposal-{$p['id']}-*.pdf") as $old) @unlink($old);

    $url = PROPOSALS_URL . '/view.php?slug=' . urlencode($slug) . '&print=1';
    $cmd = sprintf(
        '%s --headless --disable-gpu --no-sandbox --hide-scrollbars ' .
        '--run-all-compositor-stages-before-draw --virtual-time-budget=10000 ' .
        '--no-pdf-header-footer --print-to-pdf=%s %s 2>&1',
        escapeshellcmd(CHROME),
        escapeshellarg($cacheFile),
        escapeshellarg($url)
    );
    exec($cmd, $output, $rc);

    if ($rc !== 0 || !file_exists($cacheFile) || filesize($cacheFile) < 1000) {
        @unlink($cacheFile);
        http_response_code(500);
        die('PDF generation failed. Please try again or contact support.');
    }
}

$filename = preg_replace('/[^a-z0-9\-]+/i', '-', $p['title']) . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($cacheFile));
readfile($cacheFile);
