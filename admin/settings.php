<?php
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_config.php';
require_once dirname(__DIR__) . '/_llm.php';
require_once dirname(__DIR__) . '/_ui.php';

requireAdmin();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'delete_provider') {
        q('DELETE FROM llm_providers WHERE id=?', [(int)$_POST['provider_id']]);
        $msg = 'ok:Provider removed.';
    } elseif ($action === 'save_provider') {
        $pid = (int)($_POST['provider_id'] ?? 0);
        $vals = [
            trim($_POST['provider'] ?? 'anthropic'),
            trim($_POST['label'] ?? ''),
            trim($_POST['api_key'] ?? ''),
            trim($_POST['base_url'] ?? ''),
            trim($_POST['default_model'] ?? ''),
            isset($_POST['active']) ? 1 : 0,
        ];
        if ($pid) {
            q('UPDATE llm_providers SET provider=?,label=?,api_key=?,base_url=?,default_model=?,active=? WHERE id=?',
              [...$vals, $pid]);
        } else {
            q('INSERT INTO llm_providers (provider,label,api_key,base_url,default_model,active) VALUES (?,?,?,?,?,?)', $vals);
            $pid = insertId();
        }
        if (isset($_POST['is_default'])) {
            q('UPDATE llm_providers SET is_default=0');
            q('UPDATE llm_providers SET is_default=1 WHERE id=?', [$pid]);
        }
        $msg = 'ok:Provider saved.';
    }

    if ($action === 'save_smtp') {
        foreach (['smtp_host','smtp_port','smtp_encryption','smtp_user','smtp_pass','smtp_from_email','smtp_from_name'] as $k) {
            config_set($k, trim($_POST[$k] ?? ''));
        }
        $msg = 'ok:SMTP settings saved.';
    }

    if ($action === 'save_general') {
        foreach (['agency_name','agency_email','agency_phone'] as $k) {
            config_set($k, trim($_POST[$k] ?? ''));
        }
        if (!empty($_FILES['agency_logo']['tmp_name'])) {
            $type = mime_content_type($_FILES['agency_logo']['tmp_name']);
            $extMap = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/svg+xml'=>'svg'];
            if (isset($extMap[$type])) {
                $fn = 'agency_logo_' . time() . '.' . $extMap[$type];
                move_uploaded_file($_FILES['agency_logo']['tmp_name'], UPLOADS_DIR . $fn);
                @chmod(UPLOADS_DIR . $fn, 0644);
                config_set('agency_logo', $fn);
            }
        }
        $msg = 'ok:General settings saved.';
    }
}

$providers = rows('SELECT * FROM llm_providers ORDER BY id');
$known     = llm_known_models();
$smtp = [];
foreach (['smtp_host','smtp_port','smtp_encryption','smtp_user','smtp_pass','smtp_from_email','smtp_from_name'] as $k) {
    $smtp[$k] = config_get($k);
}
$agencyName  = config_get('agency_name', 'Industrial Web Works');
$agencyEmail = config_get('agency_email', 'sites@industrialwebworks.net');
$agencyPhone = config_get('agency_phone', '727-631-0249');
$agencyLogo  = config_get('agency_logo');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Settings — IWW Proposals</title>
  <?= adminStyles() ?>
</head>
<body>
<?= adminNav('settings') ?>

<div class="wrap" style="max-width:820px">
  <h1 style="font-size:1.3rem;margin-bottom:.3rem">Settings</h1>
  <p style="color:var(--gray);font-size:.84rem;margin-bottom:1.6rem">LLM providers, email delivery, and agency branding.</p>

  <?php if ($msg): [$kind,$text] = explode(':', $msg, 2); ?>
    <div class="flash flash-<?= $kind ?>"><?= htmlspecialchars($text) ?></div>
  <?php endif; ?>

  <!-- LLM Providers -->
  <div class="card" style="margin-bottom:1.5rem">
    <div style="font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.11em;color:var(--teal);margin-bottom:1.1rem">✨ AI / LLM Providers</div>

    <?php foreach ($providers as $prov): ?>
      <form method="POST" style="border:1px solid var(--border);border-radius:9px;padding:1.1rem;margin-bottom:1rem">
        <input type="hidden" name="action" value="save_provider">
        <input type="hidden" name="provider_id" value="<?= $prov['id'] ?>">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem 1.1rem">
          <div class="field" style="margin:0">
            <label>Provider</label>
            <select name="provider">
              <option value="anthropic" <?= $prov['provider']==='anthropic'?'selected':'' ?>>Anthropic (Claude)</option>
              <option value="openai"    <?= $prov['provider']==='openai'?'selected':'' ?>>OpenAI (GPT)</option>
              <option value="gemini"    <?= $prov['provider']==='gemini'?'selected':'' ?>>Google (Gemini)</option>
              <option value="custom"    <?= $prov['provider']==='custom'?'selected':'' ?>>Custom (OpenAI-compatible)</option>
            </select>
          </div>
          <div class="field" style="margin:0">
            <label>Label</label>
            <input type="text" name="label" value="<?= htmlspecialchars($prov['label']) ?>" placeholder="e.g. Claude main">
          </div>
          <div class="field" style="margin:0">
            <label>API Key</label>
            <input type="password" name="api_key" value="<?= htmlspecialchars($prov['api_key']) ?>">
          </div>
          <div class="field" style="margin:0">
            <label>Default Model</label>
            <input type="text" name="default_model" value="<?= htmlspecialchars($prov['default_model']) ?>"
                   list="models-<?= $prov['id'] ?>" placeholder="e.g. claude-haiku-4-5">
            <datalist id="models-<?= $prov['id'] ?>">
              <?php foreach (($known[$prov['provider']] ?? []) as $m => $lbl): ?>
                <option value="<?= $m ?>"><?= $lbl ?></option>
              <?php endforeach; ?>
            </datalist>
          </div>
          <div class="field" style="margin:0;grid-column:1/-1">
            <label>Base URL (optional — for custom/proxy endpoints)</label>
            <input type="text" name="base_url" value="<?= htmlspecialchars($prov['base_url']) ?>" placeholder="leave blank for official API">
          </div>
        </div>
        <div style="display:flex;gap:1.1rem;align-items:center;margin-top:.9rem;flex-wrap:wrap">
          <label style="display:flex;align-items:center;gap:.4rem;font-size:.8rem;cursor:pointer">
            <input type="checkbox" name="is_default" <?= $prov['is_default']?'checked':'' ?> style="accent-color:var(--teal)"> Default provider
          </label>
          <label style="display:flex;align-items:center;gap:.4rem;font-size:.8rem;cursor:pointer">
            <input type="checkbox" name="active" <?= $prov['active']?'checked':'' ?> style="accent-color:var(--blue)"> Active
          </label>
          <span style="flex:1"></span>
          <button type="button" class="btn btn-ghost btn-sm" onclick="testProvider(this)">Test</button>
          <button type="submit" class="btn btn-primary btn-sm">Save</button>
          <button type="submit" name="action" value="delete_provider" class="btn btn-danger btn-sm"
                  onclick="return confirm('Remove this provider?')">Remove</button>
        </div>
        <div class="test-out" style="display:none;margin-top:.7rem;font-size:.8rem;padding:.55rem .8rem;border-radius:6px"></div>
      </form>
    <?php endforeach; ?>

    <!-- Add provider -->
    <form method="POST" style="border:1px dashed var(--border);border-radius:9px;padding:1.1rem">
      <input type="hidden" name="action" value="save_provider">
      <input type="hidden" name="provider_id" value="0">
      <div style="font-size:.78rem;color:var(--gray);margin-bottom:.9rem">+ Add a provider</div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem 1.1rem">
        <div class="field" style="margin:0">
          <label>Provider</label>
          <select name="provider">
            <option value="anthropic">Anthropic (Claude)</option>
            <option value="openai">OpenAI (GPT)</option>
            <option value="gemini">Google (Gemini)</option>
            <option value="custom">Custom (OpenAI-compatible)</option>
          </select>
        </div>
        <div class="field" style="margin:0"><label>Label</label><input type="text" name="label" placeholder="e.g. Claude main"></div>
        <div class="field" style="margin:0"><label>API Key</label><input type="password" name="api_key"></div>
        <div class="field" style="margin:0"><label>Default Model</label><input type="text" name="default_model" placeholder="claude-haiku-4-5"></div>
        <div class="field" style="margin:0;grid-column:1/-1"><label>Base URL (optional)</label><input type="text" name="base_url"></div>
      </div>
      <div style="display:flex;gap:1.1rem;align-items:center;margin-top:.9rem">
        <label style="display:flex;align-items:center;gap:.4rem;font-size:.8rem;cursor:pointer">
          <input type="checkbox" name="is_default" style="accent-color:var(--teal)"> Default provider
        </label>
        <input type="hidden" name="active" value="1">
        <span style="flex:1"></span>
        <button type="submit" class="btn btn-primary btn-sm">Add Provider</button>
      </div>
    </form>
  </div>

  <!-- SMTP -->
  <div class="card" style="margin-bottom:1.5rem">
    <div style="font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.11em;color:var(--teal);margin-bottom:1.1rem">📧 SMTP Email Delivery</div>
    <form method="POST">
      <input type="hidden" name="action" value="save_smtp">
      <div style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:.8rem 1.1rem">
        <div class="field" style="margin:0"><label>SMTP Host</label>
          <input type="text" name="smtp_host" value="<?= htmlspecialchars($smtp['smtp_host']) ?>" placeholder="smtp.example.com"></div>
        <div class="field" style="margin:0"><label>Port</label>
          <input type="number" name="smtp_port" value="<?= htmlspecialchars($smtp['smtp_port'] ?: '587') ?>"></div>
        <div class="field" style="margin:0"><label>Encryption</label>
          <select name="smtp_encryption">
            <option value="tls" <?= $smtp['smtp_encryption']!=='ssl' && $smtp['smtp_encryption']!=='none'?'selected':'' ?>>TLS (587)</option>
            <option value="ssl" <?= $smtp['smtp_encryption']==='ssl'?'selected':'' ?>>SSL (465)</option>
            <option value="none" <?= $smtp['smtp_encryption']==='none'?'selected':'' ?>>None</option>
          </select></div>
      </div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem 1.1rem;margin-top:.8rem">
        <div class="field" style="margin:0"><label>Username</label>
          <input type="text" name="smtp_user" value="<?= htmlspecialchars($smtp['smtp_user']) ?>"></div>
        <div class="field" style="margin:0"><label>Password</label>
          <input type="password" name="smtp_pass" value="<?= htmlspecialchars($smtp['smtp_pass']) ?>"></div>
        <div class="field" style="margin:0"><label>From Email</label>
          <input type="email" name="smtp_from_email" value="<?= htmlspecialchars($smtp['smtp_from_email']) ?>" placeholder="proposals@industrialwebworks.net"></div>
        <div class="field" style="margin:0"><label>From Name</label>
          <input type="text" name="smtp_from_name" value="<?= htmlspecialchars($smtp['smtp_from_name']) ?>" placeholder="Industrial Web Works"></div>
      </div>
      <div style="display:flex;gap:.8rem;margin-top:1.1rem;align-items:center">
        <button type="submit" class="btn btn-primary btn-sm">Save SMTP</button>
        <button type="button" class="btn btn-ghost btn-sm" onclick="testSmtp()">Send Test Email</button>
        <span id="smtp-test-out" style="font-size:.8rem"></span>
      </div>
      <div class="field-hint" style="margin-top:.6rem">If SMTP is not configured, the system falls back to PHP mail().</div>
    </form>
  </div>

  <!-- General / Branding -->
  <div class="card">
    <div style="font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.11em;color:var(--teal);margin-bottom:1.1rem">🏢 Agency Branding</div>
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="action" value="save_general">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:.8rem 1.1rem">
        <div class="field" style="margin:0"><label>Agency Name</label>
          <input type="text" name="agency_name" value="<?= htmlspecialchars($agencyName) ?>"></div>
        <div class="field" style="margin:0"><label>Email</label>
          <input type="email" name="agency_email" value="<?= htmlspecialchars($agencyEmail) ?>"></div>
        <div class="field" style="margin:0"><label>Phone</label>
          <input type="text" name="agency_phone" value="<?= htmlspecialchars($agencyPhone) ?>"></div>
        <div class="field" style="margin:0"><label>Logo (PNG/JPG/WEBP/SVG)</label>
          <input type="file" name="agency_logo" accept="image/*"></div>
      </div>
      <?php if ($agencyLogo): ?>
        <div style="margin-top:.9rem">
          <img src="<?= UPLOADS_URL . htmlspecialchars($agencyLogo) ?>" alt="Agency logo" style="max-height:48px;border-radius:6px;background:rgba(255,255,255,.08);padding:.4rem .7rem">
        </div>
      <?php endif; ?>
      <div style="margin-top:1.1rem">
        <button type="submit" class="btn btn-primary btn-sm">Save Branding</button>
      </div>
    </form>
  </div>
</div>

<script>
async function testProvider(btn) {
  const form = btn.closest('form');
  const out  = form.querySelector('.test-out');
  out.style.display = 'block';
  out.style.background = 'rgba(255,255,255,.05)'; out.style.color = '#9ca3af';
  out.textContent = 'Testing…';
  try {
    const res = await fetch('ai.php', {
      method: 'POST', headers: {'Content-Type':'application/json'},
      body: JSON.stringify({
        action:   'test_provider',
        provider: form.querySelector('[name=provider]').value,
        api_key:  form.querySelector('[name=api_key]').value,
        model:    form.querySelector('[name=default_model]').value,
        base_url: form.querySelector('[name=base_url]').value
      })
    });
    const d = await res.json();
    if (d.ok) { out.style.background='rgba(34,197,94,.12)'; out.style.color='#22c55e'; out.textContent = '✓ Connected — model replied: ' + d.reply; }
    else      { out.style.background='rgba(239,68,68,.12)'; out.style.color='#ef4444'; out.textContent = '✗ ' + d.error; }
  } catch(e) {
    out.style.background='rgba(239,68,68,.12)'; out.style.color='#ef4444';
    out.textContent = '✗ Request failed';
  }
}

async function testSmtp() {
  const out = document.getElementById('smtp-test-out');
  out.style.color = '#9ca3af'; out.textContent = 'Sending…';
  try {
    const res = await fetch('api.php?action=test_smtp', { method:'POST' });
    const d = await res.json();
    out.style.color = d.ok ? '#22c55e' : '#ef4444';
    out.textContent = d.ok ? '✓ Test email sent to ' + d.to : '✗ ' + d.error;
  } catch(e) { out.style.color='#ef4444'; out.textContent='✗ Request failed'; }
}
</script>
</body></html>
