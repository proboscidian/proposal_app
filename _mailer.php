<?php
/**
 * IWW Proposals — SMTP mailer via PHPMailer with mail() fallback.
 *
 *   sendMail('to@x.com', 'Subject', '<p>HTML body</p>', 'Plain text alt');
 */
require_once __DIR__ . '/_db.php';
require_once __DIR__ . '/_config.php';
require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

/**
 * Send an email. Returns ['ok'=>bool, 'error'=>string].
 * If $html is true-ish HTML, a plain-text alt is auto-derived unless provided.
 */
function sendMail(string $to, string $subject, string $body, string $altBody = '', bool $isHtml = true): array {
    $host = config_get('smtp_host');

    $fromEmail = config_get('smtp_from_email', config_get('agency_email', 'proposals@industrialwebworks.net'));
    $fromName  = config_get('smtp_from_name',  config_get('agency_name',  'Industrial Web Works'));

    if (!$host) {
        // Fallback to PHP mail()
        $headers = "From: $fromName <$fromEmail>\r\nX-Mailer: IWW-Proposals";
        if ($isHtml) {
            $headers .= "\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8";
        }
        $ok = @mail($to, $subject, $body, $headers);
        return ['ok' => $ok, 'error' => $ok ? '' : 'PHP mail() failed'];
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $host;
        $mail->Port       = (int)(config_get('smtp_port', '587'));
        $mail->SMTPAuth   = (bool)config_get('smtp_user');
        $mail->Username   = config_get('smtp_user');
        $mail->Password   = config_get('smtp_pass');
        $enc = config_get('smtp_encryption', 'tls');
        if ($enc === 'ssl')      $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        elseif ($enc === 'tls')  $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        else                     $mail->SMTPSecure = '';
        $mail->Timeout    = 15;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($to);
        $mail->Subject = $subject;
        if ($isHtml) {
            $mail->isHTML(true);
            $mail->Body    = $body;
            $mail->AltBody = $altBody ?: strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $body));
        } else {
            $mail->Body = $body;
        }
        $mail->send();
        return ['ok' => true, 'error' => ''];
    } catch (MailException $e) {
        return ['ok' => false, 'error' => $mail->ErrorInfo ?: $e->getMessage()];
    }
}

/**
 * Simple branded HTML email wrapper.
 */
function emailTemplate(string $title, string $bodyHtml, string $ctaLabel = '', string $ctaUrl = ''): string {
    $agency = htmlspecialchars(config_get('agency_name', 'Industrial Web Works'));
    $cta = '';
    if ($ctaLabel && $ctaUrl) {
        $cta = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:28px auto"><tr><td style="border-radius:8px;background:#3b82f6">
                <a href="' . htmlspecialchars($ctaUrl) . '" style="display:inline-block;padding:13px 32px;color:#ffffff;text-decoration:none;font-weight:bold;font-family:Segoe UI,Arial,sans-serif;font-size:15px">' . htmlspecialchars($ctaLabel) . '</a>
                </td></tr></table>';
    }
    return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f1f5f9">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:32px 16px">
      <tr><td align="center">
        <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden">
          <tr><td style="background:#0a0d14;padding:20px 32px;font-family:Segoe UI,Arial,sans-serif">
            <span style="color:#3b82f6;font-weight:bold;font-size:14px;letter-spacing:2px;text-transform:uppercase">' . $agency . '</span>
          </td></tr>
          <tr><td style="padding:32px;font-family:Segoe UI,Arial,sans-serif;color:#1e293b">
            <h1 style="margin:0 0 16px;font-size:20px;color:#0f172a">' . htmlspecialchars($title) . '</h1>
            <div style="font-size:15px;line-height:1.65;color:#334155">' . $bodyHtml . '</div>
            ' . $cta . '
          </td></tr>
          <tr><td style="padding:18px 32px;background:#f8fafc;border-top:1px solid #e2e8f0;font-family:Segoe UI,Arial,sans-serif;font-size:12px;color:#94a3b8">
            ' . $agency . ' · ' . htmlspecialchars(config_get('agency_phone', '')) . ' · ' . htmlspecialchars(config_get('agency_email', '')) . '
          </td></tr>
        </table>
      </td></tr>
    </table></body></html>';
}
