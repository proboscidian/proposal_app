<?php
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_ui.php';

requireAuth();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_client') {
        $cid  = (int)($_POST['client_id'] ?? 0);
        $vals = [
            trim($_POST['name'] ?? ''), trim($_POST['company'] ?? ''), trim($_POST['email'] ?? ''),
            trim($_POST['phone'] ?? ''), trim($_POST['website'] ?? ''), trim($_POST['notes'] ?? ''),
        ];
        if (!$vals[0] && !$vals[1]) {
            $msg = 'err:Name or company is required.';
        } else {
            if ($cid) {
                q('UPDATE clients SET name=?,company=?,email=?,phone=?,website=?,notes=? WHERE id=?', [...$vals, $cid]);
            } else {
                q('INSERT INTO clients (name,company,email,phone,website,notes) VALUES (?,?,?,?,?,?)', $vals);
                $cid = insertId();
            }
            // Logo upload
            if (!empty($_FILES['logo']['tmp_name'])) {
                $mime = mime_content_type($_FILES['logo']['tmp_name']);
                $extMap = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/svg+xml'=>'svg'];
                if (isset($extMap[$mime])) {
                    $fn = 'client_' . $cid . '_' . time() . '.' . $extMap[$mime];
                    move_uploaded_file($_FILES['logo']['tmp_name'], UPLOADS_DIR . $fn);
                    @chmod(UPLOADS_DIR . $fn, 0644);
                    q('UPDATE clients SET logo_file=? WHERE id=?', [$fn, $cid]);
                }
            }
            $msg = 'ok:Client saved.';
        }
    }

    if ($action === 'delete_client') {
        q('DELETE FROM clients WHERE id=?', [(int)$_POST['client_id']]);
        $msg = 'ok:Client deleted.';
    }

    // ── CSV import ───────────────────────────────────────────────────────
    if ($action === 'import_csv' && !empty($_FILES['csv']['tmp_name'])) {
        $map = [
            'name'    => $_POST['col_name']    ?? '',
            'company' => $_POST['col_company'] ?? '',
            'email'   => $_POST['col_email']   ?? '',
            'phone'   => $_POST['col_phone']   ?? '',
            'website' => $_POST['col_website'] ?? '',
        ];
        $policy = $_POST['dup_policy'] ?? 'skip';
        $fh = fopen($_FILES['csv']['tmp_name'], 'r');
        $header = fgetcsv($fh);
        if (!$header) {
            $msg = 'err:Could not read CSV.';
        } else {
            $idx = [];
            foreach ($map as $field => $colName) {
                $i = $colName !== '' ? array_search($colName, $header) : false;
                $idx[$field] = $i === false ? null : $i;
            }
            $added = 0; $updated = 0; $skipped = 0;
            while (($rowData = fgetcsv($fh)) !== false) {
                $rec = [];
                foreach ($idx as $field => $i) $rec[$field] = $i !== null ? trim($rowData[$i] ?? '') : '';
                if (!$rec['name'] && !$rec['company'] && !$rec['email']) continue;
                $existing = $rec['email'] ? row('SELECT id FROM clients WHERE email=?', [$rec['email']]) : null;
                if ($existing) {
                    if ($policy === 'update') {
                        q('UPDATE clients SET name=?,company=?,phone=?,website=? WHERE id=?',
                          [$rec['name'], $rec['company'], $rec['phone'], $rec['website'], $existing['id']]);
                        $updated++;
                    } else $skipped++;
                } else {
                    q('INSERT INTO clients (name,company,email,phone,website) VALUES (?,?,?,?,?)',
                      [$rec['name'], $rec['company'], $rec['email'], $rec['phone'], $rec['website']]);
                    $added++;
                }
            }
            $msg = "ok:Import complete — $added added, $updated updated, $skipped skipped.";
        }
        fclose($fh);
    }
}

// ── CSV preview step (upload without import) ──────────────────────────────
$csvPreview = null;
if (!empty($_FILES['csv_preview']['tmp_name'])) {
    $fh = fopen($_FILES['csv_preview']['tmp_name'], 'r');
    $header = fgetcsv($fh);
    $sample = [];
    for ($i = 0; $i < 3 && ($r = fgetcsv($fh)) !== false; $i++) $sample[] = $r;
    fclose($fh);
    if ($header) {
        // Persist file for the import step
        $tmpName = 'csv_import_' . session_id() . '.csv';
        move_uploaded_file($_FILES['csv_preview']['tmp_name'], sys_get_temp_dir() . '/' . $tmpName);
        $csvPreview = ['header' => $header, 'sample' => $sample, 'tmp' => $tmpName];
    }
}
// Handle import from previewed temp file
if (($_POST['action'] ?? '') === 'import_csv_tmp') {
    $tmpPath = sys_get_temp_dir() . '/csv_import_' . session_id() . '.csv';
    if (file_exists($tmpPath)) {
        $_FILES['csv'] = ['tmp_name' => $tmpPath];
        $map = [
            'name'    => $_POST['col_name']    ?? '',
            'company' => $_POST['col_company'] ?? '',
            'email'   => $_POST['col_email']   ?? '',
            'phone'   => $_POST['col_phone']   ?? '',
            'website' => $_POST['col_website'] ?? '',
        ];
        $policy = $_POST['dup_policy'] ?? 'skip';
        $fh = fopen($tmpPath, 'r');
        $header = fgetcsv($fh);
        $idx = [];
        foreach ($map as $field => $colName) {
            $i = $colName !== '' ? array_search($colName, $header) : false;
            $idx[$field] = $i === false ? null : $i;
        }
        $added = 0; $updated = 0; $skipped = 0;
        while (($rowData = fgetcsv($fh)) !== false) {
            $rec = [];
            foreach ($idx as $field => $i) $rec[$field] = $i !== null ? trim($rowData[$i] ?? '') : '';
            if (!$rec['name'] && !$rec['company'] && !$rec['email']) continue;
            $existing = $rec['email'] ? row('SELECT id FROM clients WHERE email=?', [$rec['email']]) : null;
            if ($existing) {
                if ($policy === 'update') {
                    q('UPDATE clients SET name=?,company=?,phone=?,website=? WHERE id=?',
                      [$rec['name'], $rec['company'], $rec['phone'], $rec['website'], $existing['id']]);
                    $updated++;
                } else $skipped++;
            } else {
                q('INSERT INTO clients (name,company,email,phone,website) VALUES (?,?,?,?,?)',
                  [$rec['name'], $rec['company'], $rec['email'], $rec['phone'], $rec['website']]);
                $added++;
            }
        }
        fclose($fh);
        @unlink($tmpPath);
        $msg = "ok:Import complete — $added added, $updated updated, $skipped skipped.";
    } else {
        $msg = 'err:Upload expired — please choose the CSV file again.';
    }
}

$search  = trim($_GET['q'] ?? '');
$sql     = 'SELECT c.*, (SELECT COUNT(*) FROM proposals p WHERE p.client_id=c.id) AS proposal_count FROM clients c';
$params  = [];
if ($search) {
    $sql .= ' WHERE c.name LIKE ? OR c.company LIKE ? OR c.email LIKE ?';
    $like = "%$search%";
    $params = [$like, $like, $like];
}
$sql    .= ' ORDER BY c.company, c.name';
$clients = rows($sql, $params);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Clients — IWW Proposals</title>
  <?= adminStyles() ?>
</head>
<body>
<?= adminNav('clients') ?>

<div class="wrap">
  <div style="display:flex;align-items:center;gap:1rem;margin-bottom:.4rem;flex-wrap:wrap">
    <h1 style="font-size:1.3rem;flex:1">Clients</h1>
    <button class="btn btn-ghost" onclick="document.getElementById('import-modal').classList.add('open')">⬆ Import CSV</button>
    <button class="btn btn-primary" onclick="editClient(null)">+ Add Client</button>
  </div>
  <p style="color:var(--gray);font-size:.84rem;margin-bottom:1.6rem">Client records can be linked to proposals to auto-fill contact details.</p>

  <?php if ($msg): [$kind,$text] = explode(':', $msg, 2); ?>
    <div class="flash flash-<?= $kind ?>"><?= htmlspecialchars($text) ?></div>
  <?php endif; ?>

  <?php if ($csvPreview): ?>
    <!-- CSV mapping step -->
    <div class="card" style="margin-bottom:1.6rem;border-color:var(--blue)">
      <div style="font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.11em;color:var(--blue);margin-bottom:1rem">Map CSV Columns</div>
      <form method="POST">
        <input type="hidden" name="action" value="import_csv_tmp">
        <div style="display:grid;grid-template-columns:repeat(5,1fr);gap:.8rem">
          <?php foreach (['name'=>'Name','company'=>'Company','email'=>'Email','phone'=>'Phone','website'=>'Website'] as $field => $label): ?>
            <div class="field" style="margin:0">
              <label><?= $label ?></label>
              <select name="col_<?= $field ?>">
                <option value="">— skip —</option>
                <?php foreach ($csvPreview['header'] as $col): ?>
                  <option value="<?= htmlspecialchars($col) ?>"
                    <?= stripos($col, $field) !== false || ($field==='company' && stripos($col,'organization') !== false) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($col) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          <?php endforeach; ?>
        </div>
        <div style="margin:1rem 0;font-size:.78rem;color:var(--gray)">
          Sample rows:
          <?php foreach ($csvPreview['sample'] as $r): ?>
            <div style="font-family:monospace;font-size:.72rem;color:var(--light)"><?= htmlspecialchars(implode(' | ', array_slice($r, 0, 6))) ?></div>
          <?php endforeach; ?>
        </div>
        <div style="display:flex;gap:1rem;align-items:center">
          <select name="dup_policy" style="padding:.5rem .8rem;background:var(--bg);border:1px solid var(--border);border-radius:7px;color:var(--white);font-size:.84rem">
            <option value="skip">Skip duplicates (by email)</option>
            <option value="update">Update duplicates (by email)</option>
          </select>
          <button type="submit" class="btn btn-primary">Import Now →</button>
          <a href="clients.php" class="btn btn-ghost">Cancel</a>
        </div>
      </form>
    </div>
  <?php endif; ?>

  <form method="GET" style="display:flex;gap:.7rem;margin-bottom:1.4rem">
    <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search clients…"
           style="flex:1;max-width:380px;padding:.6rem .95rem;background:var(--card);border:1px solid var(--border);border-radius:8px;color:var(--white);font-size:.9rem">
    <button type="submit" class="btn btn-primary">Search</button>
    <?php if ($search): ?><a href="clients.php" class="btn btn-ghost">Clear</a><?php endif; ?>
  </form>

  <?php if (empty($clients)): ?>
    <div style="text-align:center;padding:4rem;color:var(--gray)">No clients yet. Add one manually or import a CSV.</div>
  <?php else: ?>
    <div class="card" style="padding:0;overflow-x:auto">
      <table class="data">
        <thead><tr><th></th><th>Name</th><th>Company</th><th>Email</th><th>Phone</th><th>Website</th><th>Proposals</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($clients as $c): ?>
            <tr>
              <td style="width:46px">
                <?php if ($c['logo_file']): ?>
                  <img src="<?= UPLOADS_URL . htmlspecialchars($c['logo_file']) ?>" style="height:26px;border-radius:4px">
                <?php endif; ?>
              </td>
              <td><?= htmlspecialchars($c['name']) ?></td>
              <td style="font-weight:600"><?= htmlspecialchars($c['company']) ?></td>
              <td style="color:var(--teal)"><?= htmlspecialchars($c['email']) ?></td>
              <td><?= htmlspecialchars($c['phone']) ?></td>
              <td><?php if ($c['website']): ?><a href="<?= htmlspecialchars($c['website']) ?>" target="_blank" style="color:var(--blue);text-decoration:none"><?= htmlspecialchars(preg_replace('#^https?://#','',$c['website'])) ?></a><?php endif; ?></td>
              <td style="text-align:center"><?= $c['proposal_count'] ?></td>
              <td style="white-space:nowrap">
                <button class="btn btn-ghost btn-sm" onclick='editClient(<?= json_encode([
                    'id'=>$c['id'],'name'=>$c['name'],'company'=>$c['company'],'email'=>$c['email'],
                    'phone'=>$c['phone'],'website'=>$c['website'],'notes'=>$c['notes']
                ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                <form method="POST" style="display:inline" onsubmit="return confirm('Delete client?')">
                  <input type="hidden" name="action" value="delete_client">
                  <input type="hidden" name="client_id" value="<?= $c['id'] ?>">
                  <button type="submit" class="btn btn-danger btn-sm">Del</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<!-- Edit client modal -->
<div class="modal-bg" id="edit-modal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal">
    <h2 style="font-size:1.1rem;margin-bottom:1.2rem" id="edit-title">Add Client</h2>
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="action" value="save_client">
      <input type="hidden" name="client_id" id="c-id" value="0">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 1rem">
        <div class="field"><label>Contact Name</label><input type="text" name="name" id="c-name"></div>
        <div class="field"><label>Company</label><input type="text" name="company" id="c-company"></div>
        <div class="field"><label>Email</label><input type="email" name="email" id="c-email"></div>
        <div class="field"><label>Phone</label><input type="text" name="phone" id="c-phone"></div>
      </div>
      <div class="field"><label>Website</label><input type="url" name="website" id="c-website" placeholder="https://"></div>
      <div class="field"><label>Logo</label><input type="file" name="logo" accept="image/*"></div>
      <div class="field"><label>Notes</label><textarea name="notes" id="c-notes" rows="3"></textarea></div>
      <div style="display:flex;gap:.75rem;justify-content:flex-end">
        <button type="button" class="btn btn-ghost" onclick="document.getElementById('edit-modal').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Client</button>
      </div>
    </form>
  </div>
</div>

<!-- Import CSV modal -->
<div class="modal-bg" id="import-modal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal">
    <h2 style="font-size:1.1rem;margin-bottom:.5rem">Import Clients from CSV</h2>
    <p style="font-size:.82rem;color:var(--gray);margin-bottom:1.2rem">
      Upload a CSV with a header row. You'll map columns to fields in the next step.
    </p>
    <form method="POST" enctype="multipart/form-data">
      <div class="field">
        <label>CSV File</label>
        <input type="file" name="csv_preview" accept=".csv,text/csv" required>
      </div>
      <div style="display:flex;gap:.75rem;justify-content:flex-end">
        <button type="button" class="btn btn-ghost" onclick="document.getElementById('import-modal').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary">Upload &amp; Map Columns →</button>
      </div>
    </form>
  </div>
</div>

<script>
function editClient(c) {
  document.getElementById('edit-title').textContent = c ? 'Edit Client' : 'Add Client';
  document.getElementById('c-id').value      = c ? c.id : 0;
  document.getElementById('c-name').value    = c ? c.name : '';
  document.getElementById('c-company').value = c ? c.company : '';
  document.getElementById('c-email').value   = c ? c.email : '';
  document.getElementById('c-phone').value   = c ? c.phone : '';
  document.getElementById('c-website').value = c ? c.website : '';
  document.getElementById('c-notes').value   = c ? c.notes : '';
  document.getElementById('edit-modal').classList.add('open');
}
</script>
</body></html>
