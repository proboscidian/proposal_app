<?php
require_once __DIR__ . '/_db.php';
require_once __DIR__ . '/_config.php';
require_once __DIR__ . '/_mailer.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['ok'=>false]); exit; }

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$slug  = trim($input['slug'] ?? '');
$p     = $slug ? row('SELECT * FROM proposals WHERE slug=?', [$slug]) : null;
if (!$p) { echo json_encode(['ok'=>false,'error'=>'Proposal not found']); exit; }

$name    = trim($input['name']    ?? '');
$email   = trim($input['email']   ?? '');
$title   = trim($input['title']   ?? '');
$company = trim($input['company'] ?? '');

if (!$name || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['ok'=>false,'error'=>'Name and valid email are required']); exit;
}

// Prevent duplicate pending
$dup = row('SELECT id FROM signatures WHERE proposal_id=? AND email=? AND status="pending"', [$p['id'], $email]);
if ($dup) {
    echo json_encode(['ok'=>true,'email'=>$email,'note'=>'already_pending']); exit;
}

$token = bin2hex(random_bytes(20));
$ip    = clientIp();
$ua    = $_SERVER['HTTP_USER_AGENT'] ?? '';

// Selected optional items + locked totals from the client's browser
$selectedItems = json_encode($input['selected_items'] ?? []);
$onceTotal     = (float)($input['final_once_total']  ?? 0);
$recurTotal    = (float)($input['final_recur_total'] ?? 0);

q('INSERT INTO signatures (proposal_id,name,email,title,company,token,ip,ua,selected_items_json,final_once_total,final_recur_total)
   VALUES (?,?,?,?,?,?,?,?,?,?,?)',
  [$p['id'], $name, $email, $title, $company, $token, $ip, $ua, $selectedItems, $onceTotal, $recurTotal]);

$agencyName = $p['iww_name'] ?: config_get('agency_name', 'Industrial Web Works');
$confirmUrl = PROPOSALS_URL . '/confirm.php?t=' . $token;

// Confirmation email to signer
$bodyHtml = '<p>Hi ' . htmlspecialchars($name) . ',</p>'
          . '<p>You requested to sign the following proposal from ' . htmlspecialchars($agencyName) . ':</p>'
          . '<p style="font-weight:bold;font-size:16px">' . htmlspecialchars($p['title']) . '</p>'
          . ($onceTotal > 0 ? '<p>Agreed investment: <strong>$' . number_format($onceTotal, 0) . '</strong>'
             . ($recurTotal > 0 ? ' plus $' . number_format($recurTotal, 0) . '/yr recurring' : '') . '</p>' : '')
          . '<p>Please click the button below to confirm your digital signature. This link expires in 48 hours. '
          . 'If you did not request this, you can ignore this email.</p>';
sendMail($email, 'Please confirm your signature — ' . $p['title'],
    emailTemplate('Confirm Your Signature', $bodyHtml, 'Confirm My Signature →', $confirmUrl),
    "Hi $name,\n\nConfirm your signature for \"{$p['title']}\" here:\n$confirmUrl\n\nThis link expires in 48 hours.");

// Notify the proposal creator (fall back to proposal sender address)
$creator   = $p['created_by'] ? row('SELECT * FROM users WHERE id=?', [$p['created_by']]) : null;
$notifyTo  = $creator['email'] ?? $p['iww_email'];
$notifyHtml = '<p>A signature was just submitted (pending email confirmation).</p>'
            . '<table style="font-size:14px;line-height:1.9">'
            . '<tr><td style="color:#64748b;padding-right:14px">Proposal</td><td><strong>' . htmlspecialchars($p['title']) . '</strong></td></tr>'
            . '<tr><td style="color:#64748b">Name</td><td>' . htmlspecialchars($name) . '</td></tr>'
            . '<tr><td style="color:#64748b">Email</td><td>' . htmlspecialchars($email) . '</td></tr>'
            . ($company ? '<tr><td style="color:#64748b">Company</td><td>' . htmlspecialchars($company) . '</td></tr>' : '')
            . ($onceTotal > 0 ? '<tr><td style="color:#64748b">Locked total</td><td>$' . number_format($onceTotal, 0)
               . ($recurTotal > 0 ? ' + $' . number_format($recurTotal, 0) . '/yr' : '') . '</td></tr>' : '')
            . '<tr><td style="color:#64748b">IP</td><td>' . htmlspecialchars($ip) . '</td></tr>'
            . '</table>';
sendMail($notifyTo, '✍ New signature pending: ' . $p['title'],
    emailTemplate('Signature Pending Confirmation', $notifyHtml),
    "Signature pending for {$p['title']}: $name <$email>");

echo json_encode(['ok'=>true,'email'=>$email]);
