<?php
require_once __DIR__ . '/_db.php';
require_once __DIR__ . '/_config.php';
require_once __DIR__ . '/_mailer.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['ok'=>false]); exit; }

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$slug  = trim($input['slug'] ?? '');
$p     = $slug ? row('SELECT * FROM proposals WHERE slug=?', [$slug]) : null;
if (!$p) { echo json_encode(['ok'=>false,'error'=>'proposal not found']); exit; }

$ua       = $_SERVER['HTTP_USER_AGENT'] ?? '';
$ip       = clientIp();
$device   = detectDevice($ua);
$internal = !empty($input['internal']);

q('INSERT INTO views (proposal_id,ip,device,ua,internal) VALUES (?,?,?,?,?)',
  [$p['id'], $ip, $device, $ua, $internal ? 1 : 0]);

if (!$internal) {
    // Auto-advance status: sent → viewed
    if ($p['status'] === 'sent') {
        q('UPDATE proposals SET status="viewed", updated_at=datetime("now") WHERE id=?', [$p['id']]);
    }

    // Notify the proposal creator on first external view from this IP today
    $today    = date('Y-m-d');
    $existing = row('SELECT id FROM views WHERE proposal_id=? AND ip=? AND date(viewed_at)<? AND internal=0',
                    [$p['id'], $ip, $today]);
    if (!$existing) {
        $creator  = $p['created_by'] ? row('SELECT * FROM users WHERE id=?', [$p['created_by']]) : null;
        $notifyTo = $creator['email'] ?? $p['iww_email'];
        $url      = PROPOSALS_URL . '/view.php?slug=' . $p['slug'];
        $html = '<p>Someone just opened your proposal.</p>'
              . '<table style="font-size:14px;line-height:1.9">'
              . '<tr><td style="color:#64748b;padding-right:14px">Proposal</td><td><strong>' . htmlspecialchars($p['title']) . '</strong></td></tr>'
              . '<tr><td style="color:#64748b">Client</td><td>' . htmlspecialchars(trim($p['client_name'] . ' / ' . $p['client_co'], ' /')) . '</td></tr>'
              . '<tr><td style="color:#64748b">IP</td><td>' . htmlspecialchars($ip) . '</td></tr>'
              . '<tr><td style="color:#64748b">Device</td><td>' . htmlspecialchars($device) . '</td></tr>'
              . '<tr><td style="color:#64748b">Time</td><td>' . date('D M j, Y g:i a T') . '</td></tr>'
              . '</table>';
        sendMail($notifyTo, '👁 Proposal viewed: ' . $p['title'],
            emailTemplate('Your Proposal Was Opened', $html, 'Open Proposal', $url),
            "Proposal \"{$p['title']}\" was opened by $ip ($device).");
    }
}

echo json_encode(['ok' => true]);
