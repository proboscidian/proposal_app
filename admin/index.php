<?php
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_render.php';
require_once dirname(__DIR__) . '/_ui.php';

requireAuth();

if (isset($_GET['logout'])) { logout(); header('Location: index.php'); exit; }

// ── Actions ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $title      = trim($_POST['title'] ?? 'Untitled Proposal');
        $templateId = (int)($_POST['template_id'] ?? 0);

        if ($templateId) {
            $newId = cloneProposal($templateId, $title, false, currentUserId());
            q('UPDATE proposals SET client_name=?, client_co=?, client_email=?, is_template=0 WHERE id=?',
              [trim($_POST['client_name'] ?? ''), trim($_POST['client_co'] ?? ''),
               trim($_POST['client_email'] ?? ''), $newId]);
        } else {
            $slug = makeSlug($title);
            q('INSERT INTO proposals (slug,title,client_name,client_co,client_email,theme,created_by)
               VALUES (?,?,?,?,?,?,?)',
              [$slug, $title, trim($_POST['client_name'] ?? ''), trim($_POST['client_co'] ?? ''),
               trim($_POST['client_email'] ?? ''), $_POST['theme'] ?? 'ocean', currentUserId()]);
            $newId = insertId();
            $defaults = [
                ['hero',     'Proposal Overview',  0],
                ['problem',  'The Challenge',      1],
                ['solution', 'Our Solution',       2],
                ['pricing',  'Investment Summary', 3],
                ['cta',      'Next Steps',         4],
            ];
            foreach ($defaults as [$type, $heading, $order]) {
                q('INSERT INTO sections (proposal_id,type,heading,sort_order) VALUES (?,?,?,?)',
                  [$newId, $type, $heading, $order]);
            }
        }
        header('Location: proposal.php?id=' . $newId);
        exit;
    }

    if ($action === 'delete') {
        q('DELETE FROM proposals WHERE id=?', [(int)$_POST['id']]);
        header('Location: index.php' . (isset($_POST['from_templates']) ? '?templates=1' : ''));
        exit;
    }
}

// ── Data ──────────────────────────────────────────────────────────────────
$showTemplates = isset($_GET['templates']);
$proposals = rows('SELECT p.*,
    (SELECT COUNT(*) FROM views v WHERE v.proposal_id=p.id AND v.internal=0) AS view_count,
    (SELECT COUNT(*) FROM views v WHERE v.proposal_id=p.id AND v.internal=0 AND date(v.viewed_at)=date("now")) AS views_today,
    (SELECT COUNT(*) FROM signatures s WHERE s.proposal_id=p.id AND s.status="confirmed") AS confirmed,
    (SELECT COUNT(*) FROM signatures s WHERE s.proposal_id=p.id AND s.status="pending") AS pending_sigs,
    (SELECT name FROM users u WHERE u.id=p.created_by) AS creator_name
    FROM proposals p WHERE p.is_template=' . ($showTemplates ? '1' : '0') . ' ORDER BY p.updated_at DESC');

$templates = rows('SELECT id, title FROM proposals WHERE is_template=1 ORDER BY title');

$totalSigs  = (int)(row('SELECT COUNT(*) c FROM signatures WHERE status="confirmed"')['c'] ?? 0);
$totalViews = (int)(row('SELECT COUNT(*) c FROM views WHERE internal=0')['c'] ?? 0);
$totalSent  = (int)(row('SELECT COUNT(*) c FROM proposals WHERE status!="draft" AND is_template=0')['c'] ?? 0);
$totalAll   = (int)(row('SELECT COUNT(*) c FROM proposals WHERE is_template=0')['c'] ?? 0);

$statusColor = ['draft'=>'#6b7280','sent'=>'#3b82f6','viewed'=>'#f5c842','signed'=>'#22c55e','confirmed'=>'#06c4b0'];
$statusLabel = ['draft'=>'Draft','sent'=>'Sent','viewed'=>'Viewed','signed'=>'Signed','confirmed'=>'Confirmed'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Proposals — Industrial Web Works</title>
  <?= adminStyles() ?>
  <style>
    .stats{display:grid;grid-template-columns:repeat(4,1fr);gap:1rem;margin-bottom:2rem}
    @media(max-width:700px){.stats{grid-template-columns:repeat(2,1fr)}}
    .stat-n{font-size:2rem;font-weight:800;color:var(--blue);line-height:1}
    .stat-l{font-size:.72rem;color:var(--gray);text-transform:uppercase;letter-spacing:.1em;margin-top:.3rem}
    .proposals{display:grid;grid-template-columns:repeat(auto-fill,minmax(330px,1fr));gap:1.2rem}
    .p-card{background:var(--card);border:1px solid var(--border);border-radius:12px;overflow:hidden;transition:border-color .2s}
    .p-card:hover{border-color:var(--blue)}
    .p-badge{display:inline-block;padding:.2rem .65rem;border-radius:20px;font-size:.65rem;font-weight:700;
             text-transform:uppercase;letter-spacing:.08em;margin:0 .3rem .6rem 0;border:1px solid}
    .p-stat-n{font-size:1.1rem;font-weight:700;color:var(--teal)}
    .p-stat-l{font-size:.65rem;color:var(--gray);text-transform:uppercase;letter-spacing:.07em}
  </style>
</head>
<body>
<?= adminNav('dashboard') ?>

<div class="wrap">
  <div style="display:flex;align-items:center;gap:1rem;margin-bottom:1.6rem;flex-wrap:wrap">
    <h1 style="font-size:1.3rem;flex:1"><?= $showTemplates ? 'Templates' : 'Proposals' ?></h1>
    <a href="index.php" class="btn <?= !$showTemplates?'btn-primary':'btn-ghost' ?> btn-sm">Proposals</a>
    <a href="index.php?templates=1" class="btn <?= $showTemplates?'btn-primary':'btn-ghost' ?> btn-sm">Templates (<?= count($templates) ?>)</a>
    <button class="btn btn-primary" onclick="document.getElementById('new-modal').classList.add('open')">+ New Proposal</button>
  </div>

  <?php if (!$showTemplates): ?>
  <div class="stats">
    <div class="card"><div class="stat-n"><?= $totalAll ?></div><div class="stat-l">Total Proposals</div></div>
    <div class="card"><div class="stat-n" style="color:var(--amber)"><?= $totalSent ?></div><div class="stat-l">Active / Sent</div></div>
    <div class="card"><div class="stat-n"><?= $totalViews ?></div><div class="stat-l">Prospect Views</div></div>
    <div class="card"><div class="stat-n" style="color:var(--green)"><?= $totalSigs ?></div><div class="stat-l">Confirmed Signatures</div></div>
  </div>
  <?php endif; ?>

  <?php if (empty($proposals)): ?>
    <div style="text-align:center;padding:5rem 2rem;color:var(--gray)">
      <h2 style="font-size:1.3rem;color:var(--light);margin-bottom:.8rem"><?= $showTemplates ? 'No templates yet' : 'No proposals yet' ?></h2>
      <p><?= $showTemplates ? 'Open a proposal and click "Save as Template".' : 'Click <strong>+ New Proposal</strong> to create your first one.' ?></p>
    </div>
  <?php else: ?>
    <div class="proposals">
      <?php foreach ($proposals as $pp):
        $sc = $statusColor[$pp['status']] ?? '#6b7280';
        $sl = $statusLabel[$pp['status']] ?? ucfirst($pp['status']);
      ?>
        <div class="p-card">
          <div style="padding:1.3rem 1.3rem .9rem;border-bottom:1px solid var(--border)">
            <div>
              <?php if ($showTemplates): ?>
                <span class="p-badge" style="color:#a78bfa;border-color:#a78bfa33;background:#a78bfa18">Template</span>
              <?php else: ?>
                <span class="p-badge" style="color:<?= $sc ?>;border-color:<?= $sc ?>33;background:<?= $sc ?>18"><?= $sl ?></span>
                <?php if ($pp['confirmed'] > 0): ?>
                  <span class="p-badge" style="color:#22c55e;border-color:#22c55e33;background:#22c55e18">✓ Signed</span>
                <?php endif; ?>
              <?php endif; ?>
            </div>
            <div style="font-size:1.02rem;font-weight:700;margin-bottom:.2rem"><?= htmlspecialchars($pp['title']) ?></div>
            <div style="font-size:.78rem;color:var(--gray)">
              <?php
                $who = array_filter([$pp['client_name'], $pp['client_co']]);
                echo $who ? htmlspecialchars(implode(' · ', $who)) : '<em style="color:#374151">No client set</em>';
                if ($pp['creator_name']) echo ' <span style="color:#374151">· by ' . htmlspecialchars($pp['creator_name']) . '</span>';
              ?>
            </div>
          </div>
          <?php if (!$showTemplates): ?>
          <div style="padding:.7rem 1.3rem;display:flex;gap:1.3rem;border-bottom:1px solid var(--border);align-items:center">
            <div style="text-align:center"><div class="p-stat-n"><?= $pp['view_count'] ?></div><div class="p-stat-l">Views</div></div>
            <div style="text-align:center"><div class="p-stat-n"><?= $pp['views_today'] ?></div><div class="p-stat-l">Today</div></div>
            <div style="text-align:center"><div class="p-stat-n" style="color:<?= $pp['confirmed']?'#22c55e':'var(--gray)' ?>"><?= $pp['confirmed'] ?></div><div class="p-stat-l">Signed</div></div>
            <?php if ($pp['pending_sigs']): ?>
              <div style="text-align:center"><div class="p-stat-n" style="color:var(--amber)"><?= $pp['pending_sigs'] ?></div><div class="p-stat-l">Pending</div></div>
            <?php endif; ?>
            <span style="font-size:.7rem;color:var(--gray);margin-left:auto"><?= date('M j, Y', strtotime($pp['updated_at'])) ?></span>
          </div>
          <?php endif; ?>
          <div style="padding:.8rem 1.3rem;display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
            <a href="proposal.php?id=<?= $pp['id'] ?>" class="btn btn-primary btn-sm">Edit</a>
            <?php if (!$showTemplates): ?>
              <a href="../view.php?slug=<?= urlencode($pp['slug']) ?>" target="_blank" class="btn btn-ghost btn-sm">Preview ↗</a>
              <button class="btn btn-ghost btn-sm" onclick="copyLink(this, '<?= PROPOSALS_URL ?>/view.php?slug=<?= $pp['slug'] ?>')">Copy Link</button>
            <?php else: ?>
              <button class="btn btn-ghost btn-sm" onclick="useTemplate(<?= $pp['id'] ?>, '<?= htmlspecialchars($pp['title'], ENT_QUOTES) ?>')">Use Template</button>
            <?php endif; ?>
            <button class="btn btn-ghost btn-sm" onclick="duplicate(<?= $pp['id'] ?>)">Duplicate</button>
            <form method="POST" style="margin-left:auto" onsubmit="return confirm('Delete this <?= $showTemplates?'template':'proposal' ?>?')">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $pp['id'] ?>">
              <?php if ($showTemplates): ?><input type="hidden" name="from_templates" value="1"><?php endif; ?>
              <button type="submit" class="btn btn-danger btn-sm">Delete</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<!-- New Proposal Modal -->
<div class="modal-bg" id="new-modal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal">
    <h2 style="font-size:1.15rem;margin-bottom:1.4rem">New Proposal</h2>
    <form method="POST">
      <input type="hidden" name="action" value="create">
      <div class="field">
        <label>Start From</label>
        <select name="template_id" id="template-select">
          <option value="0">Blank proposal (default sections)</option>
          <?php foreach ($templates as $t): ?>
            <option value="<?= $t['id'] ?>">Template: <?= htmlspecialchars($t['title']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label>Proposal Title</label>
        <input type="text" name="title" placeholder="Sunbeach Properties — Website Redesign" required autofocus>
      </div>
      <div class="field"><label>Client Name</label><input type="text" name="client_name"></div>
      <div class="field"><label>Client Company</label><input type="text" name="client_co"></div>
      <div class="field"><label>Client Email</label><input type="email" name="client_email"></div>
      <div class="field">
        <label>Color Theme</label>
        <select name="theme">
          <?php foreach (themes() as $key => $t): ?>
            <option value="<?= $key ?>"><?= $t['label'] ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="display:flex;gap:.75rem;justify-content:flex-end;margin-top:1.4rem">
        <button type="button" class="btn btn-ghost" onclick="document.getElementById('new-modal').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary">Create Proposal →</button>
      </div>
    </form>
  </div>
</div>

<script>
function copyLink(btn, url) {
  navigator.clipboard.writeText(url).then(() => {
    btn.textContent = 'Copied!';
    setTimeout(() => btn.textContent = 'Copy Link', 1600);
  });
}
async function duplicate(id) {
  const res = await fetch('api.php?action=duplicate', {
    method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ proposal_id: id })
  });
  const d = await res.json();
  if (d.ok) location.href = 'proposal.php?id=' + d.id; else alert(d.error);
}
function useTemplate(id, title) {
  document.getElementById('new-modal').classList.add('open');
  document.getElementById('template-select').value = id;
  document.querySelector('#new-modal [name=title]').value = title.replace(' (Template)', '');
}
</script>
</body></html>
