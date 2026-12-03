<?php
require_once __DIR__ . '/_db.php';
require_once __DIR__ . '/_config.php';
require_once __DIR__ . '/_mailer.php';

$token = trim($_GET['t'] ?? '');
if (!$token) { http_response_code(400); die('<h1>Invalid link</h1>'); }

$sig = row('SELECT * FROM signatures WHERE token=?', [$token]);

if ($sig && $sig['status'] === 'confirmed') {
    $p = row('SELECT * FROM proposals WHERE id=?', [$sig['proposal_id']]);
    showPage('already', $sig, $p);
    exit;
}
if (!$sig || $sig['status'] !== 'pending') {
    showPage('invalid', null);
    exit;
}

$p = row('SELECT * FROM proposals WHERE id=?', [$sig['proposal_id']]);

// ── Confirm the signature ─────────────────────────────────────────────────
$ip = clientIp();
q('UPDATE signatures SET status="confirmed", confirmed_at=datetime("now"), confirmed_ip=? WHERE id=?', [$ip, $sig['id']]);
if (in_array($p['status'] ?? '', ['draft','sent','viewed'])) {
    q('UPDATE proposals SET status="signed", updated_at=datetime("now") WHERE id=?', [$p['id']]);
}

$agencyName = $p['iww_name'] ?: config_get('agency_name', 'Industrial Web Works');
$onceTotal  = (float)$sig['final_once_total'];
$recurTotal = (float)$sig['final_recur_total'];

// ── Receipt to signer ─────────────────────────────────────────────────────
$receiptHtml = '<p>Hi ' . htmlspecialchars($sig['name']) . ',</p>'
    . '<p>Your digital signature has been confirmed. Details:</p>'
    . '<table style="font-size:14px;line-height:1.9">'
    . '<tr><td style="color:#64748b;padding-right:14px">Proposal</td><td><strong>' . htmlspecialchars($p['title']) . '</strong></td></tr>'
    . '<tr><td style="color:#64748b">Signed by</td><td>' . htmlspecialchars($sig['name']) . ' (' . htmlspecialchars($sig['email']) . ')</td></tr>'
    . ($sig['company'] ? '<tr><td style="color:#64748b">Company</td><td>' . htmlspecialchars($sig['company']) . '</td></tr>' : '')
    . ($onceTotal > 0 ? '<tr><td style="color:#64748b">Investment</td><td>$' . number_format($onceTotal, 0)
        . ($recurTotal > 0 ? ' + $' . number_format($recurTotal, 0) . '/yr' : '') . '</td></tr>' : '')
    . '<tr><td style="color:#64748b">Date</td><td>' . date('F j, Y g:i a T') . '</td></tr>'
    . '<tr><td style="color:#64748b">IP</td><td>' . htmlspecialchars($ip) . '</td></tr>'
    . '</table>'
    . '<p style="margin-top:14px">Thank you! ' . htmlspecialchars($agencyName) . ' will be in touch within 1–2 business days to get started.</p>';
sendMail($sig['email'], 'Signature confirmed — ' . $p['title'],
    emailTemplate('Signature Confirmed ✓', $receiptHtml,
        $p['payment_url'] ? 'Proceed to Deposit / Payment →' : '', $p['payment_url'] ?: ''),
    "Your signature for \"{$p['title']}\" is confirmed. " . ($p['payment_url'] ? "Payment: {$p['payment_url']}" : ''));

// ── Notify creator ────────────────────────────────────────────────────────
$creator  = $p['created_by'] ? row('SELECT * FROM users WHERE id=?', [$p['created_by']]) : null;
$notifyTo = $creator['email'] ?? $p['iww_email'];
$notifyHtml = '<p>🎉 Great news — a signature has been <strong>confirmed</strong>.</p>'
    . '<table style="font-size:14px;line-height:1.9">'
    . '<tr><td style="color:#64748b;padding-right:14px">Proposal</td><td><strong>' . htmlspecialchars($p['title']) . '</strong></td></tr>'
    . '<tr><td style="color:#64748b">Name</td><td>' . htmlspecialchars($sig['name']) . '</td></tr>'
    . '<tr><td style="color:#64748b">Email</td><td>' . htmlspecialchars($sig['email']) . '</td></tr>'
    . ($sig['company'] ? '<tr><td style="color:#64748b">Company</td><td>' . htmlspecialchars($sig['company']) . '</td></tr>' : '')
    . ($onceTotal > 0 ? '<tr><td style="color:#64748b">Locked total</td><td>$' . number_format($onceTotal, 0)
        . ($recurTotal > 0 ? ' + $' . number_format($recurTotal, 0) . '/yr' : '') . '</td></tr>' : '')
    . '<tr><td style="color:#64748b">Confirmed IP</td><td>' . htmlspecialchars($ip) . '</td></tr>'
    . '</table>';
sendMail($notifyTo, '✅ Signature CONFIRMED: ' . $p['title'],
    emailTemplate('Signature Confirmed', $notifyHtml),
    "Confirmed signature for {$p['title']}: {$sig['name']} <{$sig['email']}>");

// ── Fire webhook if configured ────────────────────────────────────────────
if ($p['webhook_url'] && filter_var($p['webhook_url'], FILTER_VALIDATE_URL)) {
    $payload = json_encode([
        'event'       => 'signature.confirmed',
        'proposal'    => ['id'=>$p['id'], 'slug'=>$p['slug'], 'title'=>$p['title']],
        'signer'      => ['name'=>$sig['name'], 'email'=>$sig['email'], 'company'=>$sig['company']],
        'totals'      => ['once'=>$onceTotal, 'recurring'=>$recurTotal],
        'selected_items' => json_decode($sig['selected_items_json'] ?: '[]', true),
        'confirmed_at'=> date('c'),
        'confirmed_ip'=> $ip,
    ]);
    $ch = curl_init($p['webhook_url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'X-IWW-Event: signature.confirmed'],
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_CONNECTTIMEOUT => 4,
    ]);
    if (curl_exec($ch) === false) {
        error_log('IWW Proposals webhook failed for proposal ' . $p['id'] . ': ' . curl_error($ch));
    }
    curl_close($ch);
}

showPage('confirmed', $sig, $p);

// ── Page renderer ─────────────────────────────────────────────────────────
function showPage(string $type, ?array $sig, ?array $p = null): void {
    $msgs = [
        'confirmed' => ['icon'=>'✅', 'color'=>'#22c55e', 'title'=>'Signature Confirmed!',
                        'sub'=>'Your digital signature is on record. A receipt has been sent to your email.'],
        'already'   => ['icon'=>'✓',  'color'=>'#06c4b0', 'title'=>'Already Confirmed',
                        'sub'=>'This signature was already confirmed. No action needed.'],
        'invalid'   => ['icon'=>'⚠', 'color'=>'#f97316', 'title'=>'Invalid or Expired Link',
                        'sub'=>'This confirmation link is no longer valid. Please contact us.'],
    ];
    $m      = $msgs[$type];
    $name   = htmlspecialchars($sig['name'] ?? '');
    $email  = htmlspecialchars($sig['email'] ?? '');
    $ptitle = htmlspecialchars($p['title'] ?? '');
    $payBtn = '';
    if ($type === 'confirmed' && !empty($p['payment_url'])) {
        $payUrl = htmlspecialchars($p['payment_url']);
        $payBtn = "<a href='$payUrl' style='display:inline-block;margin-top:1rem;padding:.8rem 1.8rem;background:#22c55e;color:#06130a;font-weight:800;border-radius:9px;text-decoration:none'>Proceed to Deposit / Payment →</a>";
    }
    echo <<<HTML
    <!DOCTYPE html><html lang="en"><head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>{$m['title']} — IWW Proposals</title>
    <style>
    *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
    body{background:#0a0d14;color:#fff;font-family:'Segoe UI',system-ui,sans-serif;
         display:flex;align-items:center;justify-content:center;min-height:100vh}
    .card{background:#111827;border:1px solid #1e293b;border-radius:16px;
          padding:3rem 2.5rem;max-width:480px;text-align:center}
    .icon{font-size:3rem;margin-bottom:1rem}
    h1{font-size:1.5rem;margin-bottom:.5rem}
    p{color:#9ca3af;margin-bottom:.75rem;line-height:1.6}
    .detail{background:rgba(255,255,255,.04);border-radius:8px;padding:1rem;
            font-size:.83rem;color:#e2e8f0;text-align:left;margin:1.5rem 0;line-height:1.7}
    a{color:{$m['color']};text-decoration:none}
    </style></head>
    <body><div class="card">
    <div class="icon">{$m['icon']}</div>
    <h1 style="color:{$m['color']}">{$m['title']}</h1>
    <p>{$m['sub']}</p>
    HTML;
    if ($sig && $p) {
        $tot = '';
        if ((float)($sig['final_once_total'] ?? 0) > 0) {
            $tot = '<br><strong>Investment:</strong> $' . number_format((float)$sig['final_once_total'], 0);
            if ((float)($sig['final_recur_total'] ?? 0) > 0) $tot .= ' + $' . number_format((float)$sig['final_recur_total'], 0) . '/yr';
        }
        echo "<div class='detail'>
          <strong>Proposal:</strong> $ptitle<br>
          <strong>Signed by:</strong> $name<br>
          <strong>Email:</strong> $email$tot<br>
          <strong>Date:</strong> " . date('F j, Y g:i a T') . "
          </div>";
    }
    echo $payBtn;
    echo "<p style='margin-top:1rem'><a href='" . PROPOSALS_URL . "/view.php?slug=" . urlencode($p['slug'] ?? '') . "'>← Back to proposal</a></p>";
    echo "</div></body></html>";
    exit;
}
