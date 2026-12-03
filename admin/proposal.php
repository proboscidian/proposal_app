<?php
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_config.php';
require_once dirname(__DIR__) . '/_render.php';
require_once dirname(__DIR__) . '/_ui.php';

requireAuth();

$id = (int)($_GET['id'] ?? 0);
$p  = $id ? row('SELECT * FROM proposals WHERE id=?', [$id]) : null;
if (!$p) { header('Location: index.php'); exit; }

// ── Handle saves ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';

    if ($act === 'save_proposal') {
        $clientId = (int)($_POST['client_id'] ?? 0) ?: null;
        // Auto-fill from client record when selected
        if ($clientId && empty($_POST['client_name'])) {
            $c = row('SELECT * FROM clients WHERE id=?', [$clientId]);
            if ($c) {
                $_POST['client_name']  = $c['name'];
                $_POST['client_co']    = $c['company'];
                $_POST['client_email'] = $c['email'];
            }
        }
        q('UPDATE proposals SET title=?,subtitle=?,client_name=?,client_co=?,client_email=?,client_id=?,
             status=?,theme=?,password=?,iww_name=?,iww_email=?,iww_phone=?,payment_url=?,webhook_url=?,
             updated_at=datetime("now") WHERE id=?',
          [trim($_POST['title'] ?? $p['title']),
           trim($_POST['subtitle'] ?? ''),
           trim($_POST['client_name'] ?? ''),
           trim($_POST['client_co'] ?? ''),
           trim($_POST['client_email'] ?? ''),
           $clientId,
           $_POST['status'] ?? $p['status'],
           $_POST['theme'] ?? $p['theme'],
           trim($_POST['password'] ?? ''),
           trim($_POST['iww_name'] ?? 'Industrial Web Works'),
           trim($_POST['iww_email'] ?? 'sites@industrialwebworks.net'),
           trim($_POST['iww_phone'] ?? '727-631-0249'),
           trim($_POST['payment_url'] ?? ''),
           trim($_POST['webhook_url'] ?? ''),
           $id]);
        // Client logo upload
        if (!empty($_FILES['client_logo']['tmp_name'])) {
            $type = mime_content_type($_FILES['client_logo']['tmp_name']);
            $extMap = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/svg+xml'=>'svg'];
            if (isset($extMap[$type])) {
                $fn = 'client_logo_' . $id . '_' . time() . '.' . $extMap[$type];
                move_uploaded_file($_FILES['client_logo']['tmp_name'], UPLOADS_DIR . $fn);
                @chmod(UPLOADS_DIR . $fn, 0644);
                q('UPDATE proposals SET client_logo=? WHERE id=?', [$fn, $id]);
            }
        }
        header('Location: proposal.php?id=' . $id . '&tab=settings'); exit;
    }

    if ($act === 'save_section') {
        $sid      = (int)$_POST['section_id'];
        $existing = row('SELECT data FROM sections WHERE id=? AND proposal_id=?', [$sid, $id]);
        $dataArr  = json_decode($existing['data'] ?? '{}', true) ?: [];
        if (isset($_POST['data']) && is_array($_POST['data'])) {
            foreach ($_POST['data'] as $k => $v) $dataArr[$k] = $v;
        }
        q('UPDATE sections SET heading=?,body=?,data=? WHERE id=? AND proposal_id=?',
          [trim($_POST['heading'] ?? ''), trim($_POST['body'] ?? ''), json_encode($dataArr), $sid, $id]);
        q('UPDATE proposals SET updated_at=datetime("now") WHERE id=?', [$id]);
        header('Location: proposal.php?id=' . $id . '&sec=' . $sid); exit;
    }

    if ($act === 'add_section') {
        $type   = $_POST['type'] ?? 'text';
        $maxOrd = row('SELECT MAX(sort_order) m FROM sections WHERE proposal_id=?', [$id])['m'] ?? 0;
        $defaults = [
            'hero'              => ['Proposal Overview', ''],
            'toc'               => ['Table of Contents', ''],
            'executive_summary' => ['Executive Summary', ''],
            'problem'           => ['The Challenge', ''],
            'solution'          => ['Our Solution', ''],
            'solution_page'     => ['New Solution Page', ''],
            'pricing'           => ['Investment Summary', ''],
            'text'              => ['Section Heading', 'Enter your content here.'],
            'image'             => ['', ''],
            'callout'           => ['', 'Key insight or highlighted statement goes here.'],
            'cta'               => ['Ready to Move Forward?', ''],
        ];
        [$h, $b] = $defaults[$type] ?? ['New Section', ''];
        $parentId = null;
        if ($type === 'solution_page') {
            $sol = row('SELECT id FROM sections WHERE proposal_id=? AND type="solution" ORDER BY sort_order LIMIT 1', [$id]);
            if (!$sol) {
                q('INSERT INTO sections (proposal_id,type,heading,sort_order) VALUES (?,?,?,?)',
                  [$id, 'solution', 'Our Solution', ++$maxOrd]);
                $parentId = insertId();
            } else {
                $parentId = (int)$sol['id'];
            }
        }
        q('INSERT INTO sections (proposal_id,type,parent_id,heading,body,sort_order) VALUES (?,?,?,?,?,?)',
          [$id, $type, $parentId, $h, $b, $maxOrd + 1]);
        header('Location: proposal.php?id=' . $id . '&sec=' . insertId()); exit;
    }

    if ($act === 'delete_section') {
        $sid = (int)$_POST['section_id'];
        q('DELETE FROM sections WHERE (id=? OR parent_id=?) AND proposal_id=?', [$sid, $sid, $id]);
        header('Location: proposal.php?id=' . $id); exit;
    }

    if ($act === 'save_pricing') {
        q('DELETE FROM pricing_items WHERE proposal_id=?', [$id]);
        $names  = $_POST['pname']  ?? [];
        foreach ($names as $i => $name) {
            if (!trim($name)) continue;
            q('INSERT INTO pricing_items (proposal_id,name,description,qty,unit_price,unit_label,recur,is_optional,is_selected_default,catalog_item_id,sort_order)
               VALUES (?,?,?,?,?,?,?,?,?,?,?)',
              [$id, trim($name),
               trim($_POST['pdesc'][$i] ?? ''),
               (float)($_POST['pqty'][$i] ?? 1),
               (float)($_POST['pprice'][$i] ?? 0),
               trim($_POST['punit'][$i] ?? 'flat'),
               $_POST['precur'][$i] ?? 'once',
               ($_POST['popt'][$i] ?? '0') === '1' ? 1 : 0,
               ($_POST['psel'][$i] ?? '1') === '1' ? 1 : 0,
               (int)($_POST['pcat'][$i] ?? 0) ?: null,
               $i]);
        }
        q('UPDATE proposals SET updated_at=datetime("now") WHERE id=?', [$id]);
        header('Location: proposal.php?id=' . $id . '&tab=pricing'); exit;
    }
}

// ── Load data ─────────────────────────────────────────────────────────────
$allSections = rows('SELECT * FROM sections WHERE proposal_id=? ORDER BY sort_order', [$id]);
// Order: top-level sections in sort order; solution_page children follow their parent
$sections = [];
$children = [];
foreach ($allSections as $s) {
    if ($s['parent_id']) $children[$s['parent_id']][] = $s;
}
foreach ($allSections as $s) {
    if ($s['parent_id']) continue;
    $sections[] = $s;
    foreach ($children[$s['id']] ?? [] as $c) $sections[] = $c;
}

$pricing  = rows('SELECT * FROM pricing_items WHERE proposal_id=? ORDER BY sort_order', [$id]);
$images   = rows('SELECT * FROM images WHERE proposal_id=? ORDER BY created_at DESC', [$id]);
$views    = rows('SELECT * FROM views WHERE proposal_id=? AND internal=0 ORDER BY viewed_at DESC LIMIT 20', [$id]);
$sigs     = rows('SELECT * FROM signatures WHERE proposal_id=? ORDER BY submitted_at DESC', [$id]);
$sends    = rows('SELECT * FROM proposal_sends WHERE proposal_id=? ORDER BY sent_at DESC LIMIT 10', [$id]);
$clients  = rows('SELECT * FROM clients ORDER BY company, name');
$deck     = row('SELECT * FROM proposal_decks WHERE proposal_id=?', [$id]);
$deckSlides = $deck ? (json_decode($deck['slides_json'], true) ?: []) : [];
$themeList = themes();
$hasLLM   = (bool)row('SELECT id FROM llm_providers WHERE active=1 AND api_key != "" LIMIT 1');
// Model picker options: every active provider's default model + known models for built-in providers
$aiChoices = [];
if ($hasLLM) {
    require_once dirname(__DIR__) . '/_llm.php';
    $known = llm_known_models();
    foreach (rows('SELECT * FROM llm_providers WHERE active=1 AND api_key != "" ORDER BY is_default DESC, id') as $lp) {
        $models = [];
        if ($lp['default_model']) $models[$lp['default_model']] = $lp['default_model'];
        foreach (($known[$lp['provider']] ?? []) as $mid => $mlabel) $models[$mid] = $mlabel;
        foreach ($models as $mid => $mlabel) {
            $aiChoices[] = ['value'=>$lp['id'].'|'.$mid, 'label'=>$lp['label'].' · '.$mlabel,
                            'default'=>($lp['is_default'] && $mid === $lp['default_model'])];
        }
    }
}

$oneTotal = 0; $recTotal = 0;
foreach ($pricing as $it) {
    $line = (float)$it['unit_price'] * (float)($it['qty'] ?: 1);
    if ($it['recur'] === 'once') $oneTotal += $line; else $recTotal += $line;
}

$sectionTypes = [
    'hero'              => '🏠 Hero / Title',
    'toc'               => '📑 Table of Contents',
    'executive_summary' => '📋 Executive Summary',
    'problem'           => '⚠️ Challenge',
    'solution'          => '✅ Solution Overview',
    'solution_page'     => '📄 Solution Page',
    'pricing'           => '💰 Pricing',
    'text'              => '📝 Text Block',
    'image'             => '🖼 Image',
    'callout'           => '💬 Callout',
    'cta'               => '📞 CTA / Contact',
];
$activeSec = (int)($_GET['sec'] ?? 0);
$activeTab = $_GET['tab'] ?? 'sections';
$defaultCover = "Hi {{client_name}},\n\nThank you for the opportunity to put this together for {{client_company}}. The full proposal is ready for your review at the link below.\n\nIt covers everything we discussed — the challenges we identified, our recommended approach, and a complete breakdown of the investment.\n\nIf anything is unclear or you'd like to talk it through, just reply to this email or call {{creator_phone}}.\n\nBest,\n{{creator_name}}";
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Edit: <?= htmlspecialchars($p['title']) ?> — IWW Proposals</title>
  <?= adminStyles() ?>
  <style>
    .layout{display:grid;grid-template-columns:300px 1fr;min-height:calc(100vh - 54px)}
    .sidebar{background:var(--card);border-right:1px solid var(--border);
             display:flex;flex-direction:column;overflow-y:auto;max-height:calc(100vh - 54px);
             position:sticky;top:54px}
    .main{overflow-y:auto;padding:1.8rem 2rem}
    .sb-head{padding:.65rem 1rem .45rem;font-size:.67rem;font-weight:700;
             text-transform:uppercase;letter-spacing:.12em;color:var(--gray);
             border-bottom:1px solid var(--border)}
    .sb-item{padding:.6rem .8rem;border-bottom:1px solid rgba(30,41,59,.6);
             display:flex;align-items:center;gap:.5rem;cursor:pointer;
             transition:background .15s;color:var(--white);background:var(--card)}
    .sb-item:hover{background:var(--card2)}
    .sb-item.active{background:rgba(59,130,246,.1);box-shadow:inset 3px 0 0 var(--blue)}
    .sb-item.child{padding-left:2rem;background:rgba(15,23,42,.35)}
    .sb-item .drag{cursor:grab;color:var(--gray);font-size:.95rem;user-select:none}
    .sb-icon{font-size:.85rem;width:18px;text-align:center;flex-shrink:0}
    .sb-label{font-size:.8rem;flex:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .sb-type{font-size:.62rem;color:var(--gray);text-transform:uppercase;letter-spacing:.06em}
    .sb-del{background:none;border:none;color:var(--gray);cursor:pointer;font-size:.85rem;
            padding:.15rem .3rem;opacity:0;transition:opacity .15s}
    .sb-item:hover .sb-del{opacity:1}
    .sb-del:hover{color:#ef4444}
    .sortable-ghost{opacity:.35}
    .tabs{display:flex;gap:0;border-bottom:1px solid var(--border);margin-bottom:1.6rem;flex-wrap:wrap}
    .tab{padding:.55rem 1.05rem;font-size:.82rem;cursor:pointer;color:var(--gray);
         border-bottom:2px solid transparent;text-decoration:none;font-weight:600}
    .tab.active,.tab:hover{color:var(--white)}
    .tab.active{border-bottom-color:var(--blue);color:var(--blue)}
    .panel{display:none}.panel.active{display:block}
    .sec-editor{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:1.5rem;display:none}
    .sec-editor-head{display:flex;align-items:center;gap:.7rem;margin-bottom:1.2rem}
    .sec-type-badge{font-size:.68rem;padding:.2rem .6rem;border-radius:20px;
                    background:rgba(59,130,246,.15);color:var(--blue);font-weight:700;white-space:nowrap}
    .ai-btn{background:linear-gradient(135deg,#7c3aed,#3b82f6);color:#fff;border:none;
            padding:.42rem .9rem;border-radius:7px;font-size:.78rem;font-weight:700;cursor:pointer;
            display:inline-flex;align-items:center;gap:.4rem}
    .ai-btn:hover{opacity:.9}
    .ai-btn:disabled{opacity:.45;cursor:wait}
    .ai-out{display:none;margin-top:.7rem;font-size:.8rem;padding:.55rem .8rem;border-radius:6px}
    .pricing-table{width:100%;border-collapse:collapse;margin-bottom:1rem}
    .pricing-table th{text-align:left;padding:.45rem .45rem;font-size:.66rem;font-weight:700;
                      text-transform:uppercase;letter-spacing:.07em;color:var(--gray);
                      border-bottom:1px solid var(--border)}
    .pricing-table td{padding:.35rem .3rem;border-bottom:1px solid rgba(30,41,59,.5);vertical-align:middle}
    .pricing-table input,.pricing-table select{width:100%;background:var(--card2);border:1px solid var(--border);
                         border-radius:5px;padding:.35rem .5rem;color:var(--white);font-size:.8rem}
    .img-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(118px,1fr));gap:.7rem;margin-bottom:1rem}
    .img-thumb{position:relative;border-radius:8px;overflow:hidden;border:1px solid var(--border);aspect-ratio:4/3;cursor:pointer}
    .img-thumb img{width:100%;height:100%;object-fit:cover}
    .img-thumb-del{position:absolute;top:4px;right:4px;background:rgba(0,0,0,.7);color:#fff;border:none;
                   border-radius:4px;cursor:pointer;font-size:.7rem;padding:.15rem .35rem;opacity:0;transition:opacity .15s}
    .img-thumb:hover .img-thumb-del{opacity:1}
    .drop-zone{border:2px dashed var(--border);border-radius:10px;padding:2rem;text-align:center;
               color:var(--gray);cursor:pointer;transition:border-color .2s}
    .drop-zone:hover{border-color:var(--blue);color:var(--light)}
    .drop-zone input{display:none}
    .slide-card{background:var(--card2);border:1px solid var(--border);border-radius:9px;padding:1rem;margin-bottom:.8rem}
    .slide-card input,.slide-card textarea{width:100%;background:var(--bg);border:1px solid var(--border);
            border-radius:6px;padding:.45rem .7rem;color:var(--white);font-size:.84rem;margin-bottom:.5rem;font-family:var(--font)}
    .merge-help{font-size:.7rem;color:var(--gray);background:rgba(255,255,255,.03);
                border-radius:6px;padding:.5rem .8rem;margin-top:.5rem;line-height:1.8}
    .merge-help code{color:var(--teal);background:rgba(6,196,176,.08);padding:.05rem .3rem;border-radius:3px}
  </style>
</head>
<body>

<nav class="admin-nav">
  <a href="index.php" class="nav-tab" style="padding-left:0">← All Proposals</a>
  <span style="font-weight:700;flex:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= htmlspecialchars($p['title']) ?></span>
  <?php if ($hasLLM): ?>
    <select id="ai-model" title="AI model used for all ✨ actions" style="background:#1a2234;color:#e5e7eb;border:1px solid #2d3748;border-radius:6px;padding:.3rem .5rem;font-size:.75rem;max-width:210px">
      <?php foreach ($aiChoices as $c): ?>
        <option value="<?= htmlspecialchars($c['value']) ?>" <?= $c['default'] ? 'data-default="1"' : '' ?>><?= htmlspecialchars($c['label']) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="ai-btn" onclick="openModal('url-modal')">✨ Analyze Website</button>
    <button class="ai-btn" style="background:linear-gradient(135deg,#0891b2,#06c4b0)" onclick="generateIntro(this)">✨ TOC + Exec Summary</button>
  <?php endif; ?>
  <button class="btn btn-teal btn-sm" onclick="openModal('send-modal')">📧 Send</button>
  <a href="../view.php?slug=<?= urlencode($p['slug']) ?>" target="_blank" class="btn btn-ghost btn-sm">Preview ↗</a>
  <a href="../pdf.php?slug=<?= urlencode($p['slug']) ?>" class="btn btn-ghost btn-sm">PDF ↓</a>
  <button class="btn btn-ghost btn-sm" onclick="copyText('<?= PROPOSALS_URL ?>/view.php?slug=<?= $p['slug'] ?>', this)">Copy Link</button>
</nav>

<div class="layout">

  <!-- Sidebar -->
  <div class="sidebar">
    <div class="sb-head">Sections — drag to reorder</div>
    <div id="section-list">
      <?php foreach ($sections as $s): ?>
        <div class="sb-item <?= $s['parent_id'] ? 'child' : '' ?> <?= $activeSec === (int)$s['id'] ? 'active' : '' ?>"
             data-id="<?= $s['id'] ?>" data-parent="<?= $s['parent_id'] ?: '' ?>"
             onclick="showSection(<?= $s['id'] ?>)" id="sb-<?= $s['id'] ?>">
          <span class="drag">⠿</span>
          <span class="sb-icon"><?= explode(' ', $sectionTypes[$s['type']] ?? '📄')[0] ?></span>
          <div style="flex:1;min-width:0">
            <div class="sb-label"><?= htmlspecialchars($s['heading'] ?: ucfirst($s['type'])) ?></div>
            <div class="sb-type"><?= htmlspecialchars(str_replace('_',' ',$s['type'])) ?></div>
          </div>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete section<?= $s['type']==='solution' ? ' and its sub-pages' : '' ?>?')">
            <input type="hidden" name="action" value="delete_section">
            <input type="hidden" name="section_id" value="<?= $s['id'] ?>">
            <button type="submit" class="sb-del" onclick="event.stopPropagation()">×</button>
          </form>
        </div>
      <?php endforeach; ?>
    </div>
    <div style="padding:.8rem 1rem;margin-top:auto;border-top:1px solid var(--border)">
      <form method="POST" style="display:flex;gap:.5rem">
        <input type="hidden" name="action" value="add_section">
        <select name="type" style="flex:1;padding:.45rem .6rem;background:var(--bg);border:1px solid var(--border);border-radius:6px;color:var(--white);font-size:.78rem">
          <?php foreach ($sectionTypes as $key => $label): ?>
            <option value="<?= $key ?>"><?= $label ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-primary btn-sm">+ Add</button>
      </form>
    </div>
  </div>

  <!-- Main -->
  <div class="main">
    <div class="tabs">
      <a class="tab <?= $activeTab==='sections'?'active':'' ?>" onclick="showTab('sections',this);return false" href="#">Sections</a>
      <a class="tab <?= $activeTab==='settings'?'active':'' ?>" onclick="showTab('settings',this);return false" href="#">Settings</a>
      <a class="tab <?= $activeTab==='pricing'?'active':'' ?>" onclick="showTab('pricing',this);return false" href="#">Pricing Table</a>
      <a class="tab" onclick="showTab('images',this);return false" href="#">Images</a>
      <a class="tab" onclick="showTab('deck',this);return false" href="#">Slide Deck</a>
      <a class="tab" onclick="showTab('activity',this);return false" href="#">Activity</a>
    </div>

    <!-- ███ SECTIONS panel ███ -->
    <div class="panel <?= $activeTab==='sections'||$activeTab===''?'active':'' ?>" id="panel-sections">
      <?php foreach ($sections as $s):
        $data = json_decode($s['data'] ?? '{}', true) ?: [];
      ?>
      <div class="sec-editor" id="sec-<?= $s['id'] ?>">
        <div class="sec-editor-head">
          <span class="sec-type-badge"><?= $sectionTypes[$s['type']] ?? $s['type'] ?></span>
          <h3 style="font-size:.95rem;flex:1"><?= htmlspecialchars($s['heading'] ?: ucfirst($s['type'])) ?></h3>
          <?php if ($hasLLM && !in_array($s['type'], ['image','toc'])): ?>
            <button type="button" class="ai-btn" onclick="aiSuggest(<?= $s['id'] ?>,'<?= $s['type'] ?>')">✨ AI Suggest</button>
          <?php endif; ?>
          <?php if (in_array($s['type'], ['text','callout','executive_summary'])): ?>
            <button type="button" class="btn btn-ghost btn-sm" onclick="saveToLibrary(<?= $s['id'] ?>)">💾 Library</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="openLibrary(<?= $s['id'] ?>)">📚 Insert</button>
          <?php endif; ?>
        </div>
        <div class="ai-out" id="ai-out-<?= $s['id'] ?>"></div>

        <form method="POST" id="form-<?= $s['id'] ?>">
          <input type="hidden" name="action" value="save_section">
          <input type="hidden" name="section_id" value="<?= $s['id'] ?>">

          <?php if ($s['type'] !== 'image' && $s['type'] !== 'toc'): ?>
          <div class="field">
            <label>Heading</label>
            <input type="text" name="heading" value="<?= htmlspecialchars($s['heading']) ?>">
          </div>
          <?php endif; ?>

          <?php if ($s['type'] === 'hero'): ?>
            <div class="field">
              <label>Subtitle / Tagline</label>
              <input type="text" name="data[subtitle]" value="<?= htmlspecialchars($data['subtitle'] ?? '') ?>">
            </div>
            <div class="field">
              <label>Intro Paragraph</label>
              <textarea name="body" rows="4"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>

          <?php elseif ($s['type'] === 'toc'): ?>
            <div class="field">
              <label>Heading</label>
              <input type="text" name="heading" value="<?= htmlspecialchars($s['heading'] ?: 'Table of Contents') ?>">
            </div>
            <p style="color:var(--gray);font-size:.82rem">The table of contents is generated automatically from your section headings when the proposal is viewed. No content needed here.</p>

          <?php elseif ($s['type'] === 'executive_summary'): ?>
            <div class="field">
              <label>Summary (paragraphs separated by blank lines)</label>
              <textarea name="body" rows="9"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>

          <?php elseif ($s['type'] === 'problem'): ?>
            <div class="field">
              <label>Problem Overview</label>
              <textarea name="body" rows="3"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>
            <div class="field">
              <label>Problem Points (one per line: Title | one-sentence detail)</label>
              <textarea name="data[points]" rows="6" placeholder="No online booking | Visitors can't check availability without calling."><?= htmlspecialchars($data['points'] ?? '') ?></textarea>
            </div>

          <?php elseif ($s['type'] === 'solution'): ?>
            <div class="field">
              <label>Solution Overview</label>
              <textarea name="body" rows="3"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>
            <div class="field">
              <label>Feature Cards (one per line: emoji | Title | benefit)</label>
              <textarea name="data[cards]" rows="5" placeholder="🔍 | Smart Search | Date picker and filters right on the homepage."><?= htmlspecialchars($data['cards'] ?? '') ?></textarea>
            </div>
            <p style="color:var(--gray);font-size:.78rem">Add <strong>Solution Page</strong> sections from the sidebar to break the solution into separate pages — they nest under this section automatically.</p>

          <?php elseif ($s['type'] === 'solution_page'): ?>
            <div class="field">
              <label>Intro</label>
              <textarea name="body" rows="3"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>
            <div class="field">
              <label>Feature Cards (one per line: emoji | Title | benefit)</label>
              <textarea name="data[cards]" rows="5"><?= htmlspecialchars($data['cards'] ?? '') ?></textarea>
            </div>
            <div class="field">
              <label>Page Image (optional)</label>
              <?php if (!empty($images)): ?>
                <div class="img-grid" style="margin-bottom:.5rem">
                  <?php foreach ($images as $img): ?>
                    <div class="img-thumb" onclick="pickImage(<?= $s['id'] ?>,'<?= htmlspecialchars($img['filename']) ?>',this)"
                         style="<?= ($data['filename'] ?? '')===$img['filename'] ? 'outline:2px solid var(--blue)' : '' ?>">
                      <img src="<?= UPLOADS_URL . htmlspecialchars($img['filename']) ?>" alt="">
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
              <input type="hidden" name="data[filename]" id="imgpick-<?= $s['id'] ?>" value="<?= htmlspecialchars($data['filename'] ?? '') ?>">
              <button type="button" class="btn btn-ghost btn-sm" onclick="pickImage(<?= $s['id'] ?>,'',null)">Clear image</button>
            </div>

          <?php elseif ($s['type'] === 'pricing'): ?>
            <div class="field">
              <label>Note shown above the pricing table</label>
              <textarea name="body" rows="2"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>
            <p style="color:var(--gray);font-size:.82rem">Line items are managed in the <a href="#" onclick="showTab('pricing',document.querySelectorAll('.tab')[2]);return false" style="color:var(--blue)">Pricing Table tab</a>.</p>

          <?php elseif ($s['type'] === 'text'): ?>
            <div class="field">
              <label>Content (blank line = paragraph; start lines with • for bullets)</label>
              <textarea name="body" rows="9"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>

          <?php elseif ($s['type'] === 'image'): ?>
            <div class="field">
              <label>Image</label>
              <?php if (!empty($images)): ?>
                <div class="img-grid" style="margin-bottom:.5rem">
                  <?php foreach ($images as $img): ?>
                    <div class="img-thumb" onclick="pickImage(<?= $s['id'] ?>,'<?= htmlspecialchars($img['filename']) ?>',this)"
                         style="<?= ($data['filename'] ?? '')===$img['filename'] ? 'outline:2px solid var(--blue)' : '' ?>">
                      <img src="<?= UPLOADS_URL . htmlspecialchars($img['filename']) ?>" alt="">
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <p style="color:var(--gray);font-size:.8rem">No images yet — upload in the Images tab.</p>
              <?php endif; ?>
              <input type="hidden" name="data[filename]" id="imgpick-<?= $s['id'] ?>" value="<?= htmlspecialchars($data['filename'] ?? '') ?>">
            </div>
            <div class="field">
              <label>Caption</label>
              <input type="text" name="data[caption]" value="<?= htmlspecialchars($data['caption'] ?? '') ?>">
            </div>

          <?php elseif ($s['type'] === 'callout'): ?>
            <div class="field">
              <label>Callout Text</label>
              <textarea name="body" rows="3"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>
            <div class="field">
              <label>Accent Color</label>
              <select name="data[color]">
                <?php foreach (['teal'=>'Teal','coral'=>'Coral / Orange','amber'=>'Amber','blue'=>'Blue'] as $cv=>$cl): ?>
                  <option value="<?= $cv ?>" <?= ($data['color'] ?? 'teal')===$cv?'selected':'' ?>><?= $cl ?></option>
                <?php endforeach; ?>
              </select>
            </div>

          <?php elseif ($s['type'] === 'cta'): ?>
            <div class="field">
              <label>Closing Text</label>
              <textarea name="body" rows="3"><?= htmlspecialchars($s['body']) ?></textarea>
            </div>
            <div class="field-row" style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">
              <div class="field">
                <label>Contact Name</label>
                <input type="text" name="data[contact_name]" value="<?= htmlspecialchars($data['contact_name'] ?? $p['iww_name']) ?>">
              </div>
              <div class="field">
                <label>Contact Phone</label>
                <input type="text" name="data[contact_phone]" value="<?= htmlspecialchars($data['contact_phone'] ?? $p['iww_phone']) ?>">
              </div>
            </div>
          <?php endif; ?>

          <div style="display:flex;gap:.75rem;margin-top:1.2rem;align-items:center">
            <button type="submit" class="btn btn-primary">Save Section</button>
          </div>
          <div class="merge-help">
            Merge variables: <code>{{client_name}}</code> <code>{{client_company}}</code> <code>{{proposal_title}}</code>
            <code>{{total_once}}</code> <code>{{total_recurring}}</code> <code>{{creator_name}}</code> <code>{{date}}</code>
          </div>
        </form>
      </div>
      <?php endforeach; ?>
      <div id="sec-placeholder" style="color:var(--gray);font-size:.88rem;padding:1rem 0">
        ← Select a section from the sidebar to edit it.
      </div>
    </div>

    <!-- ███ SETTINGS panel ███ -->
    <div class="panel <?= $activeTab==='settings'?'active':'' ?>" id="panel-settings">
      <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" value="save_proposal">
        <div class="field"><label>Title</label>
          <input type="text" name="title" value="<?= htmlspecialchars($p['title']) ?>" required></div>
        <div class="field"><label>Subtitle</label>
          <input type="text" name="subtitle" value="<?= htmlspecialchars($p['subtitle']) ?>"></div>

        <div class="field"><label>Link to Client Record</label>
          <select name="client_id" onchange="fillClient(this)">
            <option value="">— none —</option>
            <?php foreach ($clients as $c): ?>
              <option value="<?= $c['id'] ?>" <?= $p['client_id']==$c['id']?'selected':'' ?>
                data-name="<?= htmlspecialchars($c['name']) ?>" data-co="<?= htmlspecialchars($c['company']) ?>"
                data-email="<?= htmlspecialchars($c['email']) ?>">
                <?= htmlspecialchars($c['company'] ?: $c['name']) ?><?= $c['name'] && $c['company'] ? ' — ' . htmlspecialchars($c['name']) : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
          <div class="field-hint">Manage the client list in the <a href="clients.php" style="color:var(--blue)">Clients tab</a>, including CSV import.</div>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 1rem">
          <div class="field"><label>Client Name</label>
            <input type="text" name="client_name" value="<?= htmlspecialchars($p['client_name']) ?>"></div>
          <div class="field"><label>Client Company</label>
            <input type="text" name="client_co" value="<?= htmlspecialchars($p['client_co']) ?>"></div>
          <div class="field"><label>Client Email</label>
            <input type="email" name="client_email" value="<?= htmlspecialchars($p['client_email']) ?>"></div>
          <div class="field"><label>Client Logo</label>
            <input type="file" name="client_logo" accept="image/*">
            <?php if ($p['client_logo']): ?>
              <div style="margin-top:.4rem"><img src="<?= UPLOADS_URL . htmlspecialchars($p['client_logo']) ?>" style="max-height:36px;border-radius:5px;background:rgba(255,255,255,.08);padding:.25rem .5rem"></div>
            <?php endif; ?>
          </div>
          <div class="field"><label>Status</label>
            <select name="status">
              <?php foreach (['draft','sent','viewed','signed','confirmed'] as $st): ?>
                <option value="<?= $st ?>" <?= $p['status']===$st?'selected':'' ?>><?= ucfirst($st) ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="field"><label>Theme</label>
            <select name="theme">
              <?php foreach ($themeList as $key=>$t): ?>
                <option value="<?= $key ?>" <?= $p['theme']===$key?'selected':'' ?>><?= $t['label'] ?></option>
              <?php endforeach; ?>
            </select></div>
          <div class="field"><label>Access Password (blank = public)</label>
            <input type="text" name="password" value="<?= htmlspecialchars($p['password']) ?>"></div>
          <div class="field"><label>Payment URL (shown after signing)</label>
            <input type="url" name="payment_url" value="<?= htmlspecialchars($p['payment_url']) ?>" placeholder="https://pay.example.com/deposit"></div>
          <div class="field"><label>Webhook URL (fired on confirmed signature)</label>
            <input type="url" name="webhook_url" value="<?= htmlspecialchars($p['webhook_url']) ?>" placeholder="https://hooks.example.com/..."></div>
        </div>
        <hr style="border-color:var(--border);margin:1.2rem 0">
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:0 1rem">
          <div class="field"><label>Sender Name</label>
            <input type="text" name="iww_name" value="<?= htmlspecialchars($p['iww_name']) ?>"></div>
          <div class="field"><label>Sender Email</label>
            <input type="email" name="iww_email" value="<?= htmlspecialchars($p['iww_email']) ?>"></div>
          <div class="field"><label>Sender Phone</label>
            <input type="text" name="iww_phone" value="<?= htmlspecialchars($p['iww_phone']) ?>"></div>
        </div>
        <div style="display:flex;gap:.75rem;margin-top:.5rem">
          <button type="submit" class="btn btn-primary">Save Settings</button>
          <button type="button" class="btn btn-ghost" onclick="duplicateProposal(false)">Duplicate Proposal</button>
          <button type="button" class="btn btn-ghost" onclick="duplicateProposal(true)">Save as Template</button>
        </div>
      </form>
    </div>

    <!-- ███ PRICING panel ███ -->
    <div class="panel <?= $activeTab==='pricing'?'active':'' ?>" id="panel-pricing">
      <form method="POST" id="pricing-form">
        <input type="hidden" name="action" value="save_pricing">
        <div style="display:flex;align-items:center;gap:1rem;margin-bottom:1rem">
          <h3 style="font-size:.95rem;flex:1">Line Items</h3>
          <button type="button" class="btn btn-ghost btn-sm" onclick="openCatalog()">+ Add from Catalog</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="addPricingRow()">+ Custom Row</button>
        </div>
        <table class="pricing-table">
          <thead><tr>
            <th style="width:22%">Item</th><th style="width:28%">Description</th>
            <th style="width:8%">Qty</th><th style="width:9%">Unit</th>
            <th style="width:11%">Price ($)</th><th style="width:10%">Billing</th>
            <th style="width:9%">Optional</th><th style="width:3%"></th>
          </tr></thead>
          <tbody id="pricing-rows">
            <?php foreach ($pricing as $item): ?>
            <tr>
              <td><input type="text" name="pname[]" value="<?= htmlspecialchars($item['name']) ?>">
                  <input type="hidden" name="pcat[]" value="<?= (int)$item['catalog_item_id'] ?>"></td>
              <td><input type="text" name="pdesc[]" value="<?= htmlspecialchars($item['description']) ?>"></td>
              <td><input type="number" name="pqty[]" value="<?= $item['qty'] ?: 1 ?>" step="0.5" min="0" onchange="updateTotals()"></td>
              <td><select name="punit[]">
                    <?php foreach (['flat'=>'flat','hrs'=>'hrs','qty'=>'qty','pages'=>'pages','mo'=>'mo'] as $uv=>$ul): ?>
                      <option value="<?= $uv ?>" <?= ($item['unit_label'] ?: 'flat')===$uv?'selected':'' ?>><?= $ul ?></option>
                    <?php endforeach; ?>
                  </select></td>
              <td><input type="number" name="pprice[]" value="<?= $item['unit_price'] ?>" step="0.01" min="0" onchange="updateTotals()"></td>
              <td><select name="precur[]" onchange="updateTotals()">
                    <option value="once"    <?= $item['recur']==='once'?'selected':'' ?>>One-time</option>
                    <option value="monthly" <?= $item['recur']==='monthly'?'selected':'' ?>>Monthly</option>
                    <option value="annual"  <?= $item['recur']==='annual'?'selected':'' ?>>Annual</option>
                  </select></td>
              <td style="text-align:center">
                <select name="popt[]" onchange="updateTotals()">
                  <option value="0" <?= !$item['is_optional']?'selected':'' ?>>Required</option>
                  <option value="1" <?= $item['is_optional']?'selected':'' ?>>Optional</option>
                </select>
                <input type="hidden" name="psel[]" value="<?= $item['is_selected_default'] ? 1 : 0 ?>">
              </td>
              <td><button type="button" class="sb-del" style="opacity:1" onclick="this.closest('tr').remove();updateTotals()">×</button></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <div style="display:flex;justify-content:flex-end;gap:3rem;padding:.7rem .3rem;border-top:1px solid var(--border);font-size:.88rem">
          <span>One-time: <strong style="color:var(--teal)" id="total-once">$<?= number_format($oneTotal, 2) ?></strong></span>
          <span>Recurring: <strong style="color:var(--teal)" id="total-recur">$<?= number_format($recTotal, 2) ?>/yr</strong></span>
        </div>
        <div style="margin-top:.8rem">
          <button type="submit" class="btn btn-primary">Save Pricing</button>
          <span style="font-size:.76rem;color:var(--gray);margin-left:.8rem">Optional items can be toggled on/off by the client on the live proposal.</span>
        </div>
      </form>
    </div>

    <!-- ███ IMAGES panel ███ -->
    <div class="panel" id="panel-images">
      <div class="drop-zone" onclick="document.getElementById('file-input').click()" id="drop-zone">
        <input type="file" id="file-input" accept="image/*" multiple>
        <div style="font-size:1.8rem;margin-bottom:.4rem">📷</div>
        <div>Click or drag images here to upload</div>
        <div style="font-size:.76rem;margin-top:.3rem">JPG, PNG, WEBP — max 5MB each</div>
      </div>
      <div id="upload-status" style="margin:.7rem 0;font-size:.8rem;color:var(--teal)"></div>
      <div class="img-grid" id="img-gallery">
        <?php foreach ($images as $img): ?>
          <div class="img-thumb" id="img-<?= $img['id'] ?>">
            <img src="<?= UPLOADS_URL . htmlspecialchars($img['filename']) ?>" title="<?= htmlspecialchars($img['orig_name']) ?>">
            <button class="img-thumb-del" onclick="deleteImage(<?= $img['id'] ?>)">×</button>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- ███ SLIDE DECK panel ███ -->
    <div class="panel" id="panel-deck">
      <div style="display:flex;align-items:center;gap:1rem;margin-bottom:1.2rem;flex-wrap:wrap">
        <h3 style="font-size:.95rem;flex:1">Slide Deck</h3>
        <?php if ($hasLLM): ?>
          <button class="ai-btn" onclick="generateDeck(this)">✨ Generate from Proposal</button>
        <?php endif; ?>
        <a href="../deck.php?slug=<?= urlencode($p['slug']) ?>" target="_blank" class="btn btn-teal btn-sm">▶ Present Online</a>
        <a href="../deck_pptx.php?slug=<?= urlencode($p['slug']) ?>" class="btn btn-ghost btn-sm">Download .pptx</a>
      </div>
      <div id="deck-status" style="font-size:.8rem;margin-bottom:.8rem;color:var(--gray)"></div>
      <div id="deck-slides">
        <?php if (empty($deckSlides)): ?>
          <p style="color:var(--gray);font-size:.86rem">No slides yet. Click <strong>Generate from Proposal</strong> to create a deck with AI, or add slides manually below.</p>
        <?php endif; ?>
      </div>
      <div style="display:flex;gap:.75rem;margin-top:1rem">
        <button class="btn btn-ghost btn-sm" onclick="addSlide()">+ Add Slide</button>
        <button class="btn btn-primary btn-sm" onclick="saveDeck(this)">Save Deck</button>
      </div>
    </div>

    <!-- ███ ACTIVITY panel ███ -->
    <div class="panel" id="panel-activity">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem">
        <div>
          <h3 style="margin-bottom:.75rem;font-size:.95rem">Signatures</h3>
          <?php if (empty($sigs)): ?><p style="color:var(--gray);font-size:.83rem">No signatures yet.</p><?php endif; ?>
          <?php foreach ($sigs as $sg): ?>
            <div class="card" style="padding:.9rem 1rem;margin-bottom:.6rem">
              <div style="display:flex;justify-content:space-between">
                <div>
                  <span style="font-size:.65rem;padding:.15rem .5rem;border-radius:20px;font-weight:700;
                        background:<?= $sg['status']==='confirmed'?'rgba(34,197,94,.15)':'rgba(245,200,66,.15)' ?>;
                        color:<?= $sg['status']==='confirmed'?'#22c55e':'#f5c842' ?>">
                    <?= $sg['status']==='confirmed' ? '✓ Confirmed' : '⏳ Pending' ?>
                  </span>
                  <div style="font-weight:700;font-size:.88rem;margin-top:.3rem"><?= htmlspecialchars($sg['name']) ?></div>
                  <div style="font-size:.78rem;color:var(--teal)"><?= htmlspecialchars($sg['email']) ?></div>
                  <?php if ($sg['final_once_total'] > 0): ?>
                    <div style="font-size:.74rem;color:var(--gray);margin-top:.2rem">Locked total: $<?= number_format((float)$sg['final_once_total'], 0) ?><?= $sg['final_recur_total'] > 0 ? ' + $' . number_format((float)$sg['final_recur_total'], 0) . '/yr' : '' ?></div>
                  <?php endif; ?>
                </div>
                <div style="font-size:.72rem;color:var(--gray);text-align:right">
                  <?= date('M j, g:i a', strtotime($sg['submitted_at'])) ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>

          <h3 style="margin:1.4rem 0 .75rem;font-size:.95rem">Sent History</h3>
          <?php if (empty($sends)): ?><p style="color:var(--gray);font-size:.83rem">Not sent yet.</p><?php endif; ?>
          <?php foreach ($sends as $snd): ?>
            <div style="font-size:.8rem;padding:.5rem 0;border-bottom:1px solid rgba(30,41,59,.5)">
              📧 <?= htmlspecialchars($snd['to_email']) ?>
              <span style="color:var(--gray)">— <?= date('M j, g:i a', strtotime($snd['sent_at'])) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
        <div>
          <h3 style="margin-bottom:.75rem;font-size:.95rem">Recent Views (external)</h3>
          <?php if (empty($views)): ?><p style="color:var(--gray);font-size:.83rem">No views recorded yet.</p>
          <?php else: ?>
            <table class="data">
              <thead><tr><th>Time</th><th>IP</th><th>Device</th></tr></thead>
              <tbody>
                <?php foreach ($views as $v): ?>
                  <tr>
                    <td><?= date('M j g:i a', strtotime($v['viewed_at'])) ?></td>
                    <td style="font-family:monospace;font-size:.74rem"><?= htmlspecialchars($v['ip']) ?></td>
                    <td><?= htmlspecialchars($v['device']) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ███ Modals ███ -->
<div class="modal-bg" id="url-modal" onclick="if(event.target===this)closeModal('url-modal')">
  <div class="modal">
    <h2 style="font-size:1.1rem;margin-bottom:.4rem">✨ Analyze a Website</h2>
    <p style="font-size:.82rem;color:var(--gray);margin-bottom:1.2rem">
      The AI will review the site, fill the <strong>Challenge</strong> section with findings, build
      <strong>Solution</strong> pages with suggestions, and capture desktop + mobile screenshots.
    </p>
    <div class="field">
      <label>Website URL</label>
      <input type="url" id="analyze-url" placeholder="https://clientsite.com" value="<?= htmlspecialchars($p['source_url']) ?>">
    </div>
    <div class="field">
      <label>Special focus (optional)</label>
      <input type="text" id="analyze-focus" placeholder="e.g. booking flow, mobile experience, SEO">
    </div>
    <div id="analyze-out" style="display:none;font-size:.82rem;padding:.6rem .9rem;border-radius:7px;margin-bottom:1rem"></div>
    <div style="display:flex;gap:.75rem;justify-content:flex-end">
      <button class="btn btn-ghost" onclick="closeModal('url-modal')">Cancel</button>
      <button class="ai-btn" id="analyze-btn" onclick="analyzeUrl()">✨ Analyze &amp; Fill Sections</button>
    </div>
  </div>
</div>

<div class="modal-bg" id="send-modal" onclick="if(event.target===this)closeModal('send-modal')">
  <div class="modal">
    <h2 style="font-size:1.1rem;margin-bottom:1.2rem">📧 Send Proposal</h2>
    <div class="field">
      <label>To</label>
      <input type="email" id="send-to" value="<?= htmlspecialchars($p['client_email']) ?>" placeholder="client@company.com">
    </div>
    <div class="field">
      <label>Subject</label>
      <input type="text" id="send-subject" value="Your proposal from {{agency_name}} — {{proposal_title}}">
    </div>
    <div class="field">
      <label>Cover Letter (merge variables supported)</label>
      <textarea id="send-cover" rows="10"><?= htmlspecialchars($defaultCover) ?></textarea>
      <div class="field-hint">A "View Your Proposal" button with the link is added automatically below your letter.</div>
    </div>
    <div id="send-out" style="display:none;font-size:.82rem;padding:.6rem .9rem;border-radius:7px;margin-bottom:1rem"></div>
    <div style="display:flex;gap:.75rem;justify-content:flex-end">
      <button class="btn btn-ghost" onclick="closeModal('send-modal')">Cancel</button>
      <button class="btn btn-teal" id="send-btn" onclick="sendProposal()">Send Proposal →</button>
    </div>
  </div>
</div>

<div class="modal-bg" id="library-modal" onclick="if(event.target===this)closeModal('library-modal')">
  <div class="modal" style="width:640px">
    <h2 style="font-size:1.1rem;margin-bottom:1rem">📚 Content Library</h2>
    <input type="text" id="library-search" placeholder="Search by title or keyword…"
           style="width:100%;padding:.6rem .9rem;background:var(--bg);border:1px solid var(--border);border-radius:7px;color:var(--white);margin-bottom:1rem"
           oninput="searchLibrary()">
    <div id="library-results" style="max-height:380px;overflow-y:auto"></div>
  </div>
</div>

<div class="modal-bg" id="catalog-modal" onclick="if(event.target===this)closeModal('catalog-modal')">
  <div class="modal" style="width:620px">
    <h2 style="font-size:1.1rem;margin-bottom:1rem">💰 Add from Catalog</h2>
    <div id="catalog-results" style="max-height:400px;overflow-y:auto">
      <p style="color:var(--gray);font-size:.84rem">Loading…</p>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
<script>
const PROPOSAL_ID = <?= $id ?>;
// AI model picker: remember choice, attach it to every ai.php request
(function(){
  const sel = document.getElementById('ai-model');
  if (!sel) return;
  const saved = localStorage.getItem('iww_ai_model');
  if (saved && [...sel.options].some(o => o.value === saved)) sel.value = saved;
  else { const d = sel.querySelector('[data-default]'); if (d) sel.value = d.value; }
  sel.addEventListener('change', () => localStorage.setItem('iww_ai_model', sel.value));
  const _fetch = window.fetch.bind(window);
  window.fetch = (u, o) => {
    if (typeof u === 'string' && u.startsWith('ai.php') && o && typeof o.body === 'string') {
      try {
        const b = JSON.parse(o.body); const [pid, ...m] = sel.value.split('|');
        b.provider_id = parseInt(pid, 10); b.model = m.join('|');
        o = { ...o, body: JSON.stringify(b) };
      } catch(e) {}
    }
    return _fetch(u, o);
  };
})();
const CTX = { title: <?= json_encode($p['title']) ?>, client: <?= json_encode(trim($p['client_name'] . ' ' . $p['client_co'])) ?> };
let deckSlides = <?= json_encode($deckSlides) ?>;

// ── UI helpers ────────────────────────────────────────────────────────────
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }
function copyText(t, btn) {
  navigator.clipboard.writeText(t).then(() => {
    const o = btn.textContent; btn.textContent = 'Copied!';
    setTimeout(() => btn.textContent = o, 1500);
  });
}
function showTab(name, el) {
  document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
  document.querySelectorAll('.panel').forEach(p => p.classList.remove('active'));
  if (el) el.classList.add('active');
  document.getElementById('panel-' + name)?.classList.add('active');
}
function showSection(id) {
  document.querySelectorAll('.sec-editor').forEach(e => e.style.display = 'none');
  document.querySelectorAll('.sb-item').forEach(e => e.classList.remove('active'));
  document.getElementById('sec-placeholder').style.display = 'none';
  const el = document.getElementById('sec-' + id);
  if (el) el.style.display = 'block';
  document.getElementById('sb-' + id)?.classList.add('active');
  showTab('sections', document.querySelector('.tab'));
}
<?php if ($activeSec): ?>showSection(<?= $activeSec ?>);<?php elseif (!empty($sections)): ?>showSection(<?= $sections[0]['id'] ?>);<?php endif; ?>

// ── Drag & drop reorder ───────────────────────────────────────────────────
new Sortable(document.getElementById('section-list'), {
  handle: '.drag', animation: 150, ghostClass: 'sortable-ghost',
  onEnd: async () => {
    const order = [...document.querySelectorAll('#section-list .sb-item')].map(el => ({
      id: parseInt(el.dataset.id), parent_id: el.dataset.parent ? parseInt(el.dataset.parent) : null
    }));
    await fetch('api.php?action=reorder', {
      method: 'POST', headers: {'Content-Type':'application/json'},
      body: JSON.stringify({ proposal_id: PROPOSAL_ID, order })
    });
  }
});

// ── Image picking inside sections ─────────────────────────────────────────
function pickImage(sectionId, filename, el) {
  document.getElementById('imgpick-' + sectionId).value = filename;
  const form = document.getElementById('sec-' + sectionId);
  form.querySelectorAll('.img-thumb').forEach(t => t.style.outline = '');
  if (el) el.style.outline = '2px solid var(--blue)';
}

// ── AI: suggest section content ──────────────────────────────────────────
async function aiSuggest(sectionId, type) {
  const form = document.getElementById('form-' + sectionId);
  const out  = document.getElementById('ai-out-' + sectionId);
  const body = form.querySelector('[name=body]');
  const heading = form.querySelector('[name=heading]');
  const rough = (body?.value || '') + '\n' + (form.querySelector('[name="data[points]"]')?.value || '')
              + '\n' + (form.querySelector('[name="data[cards]"]')?.value || '');
  if (!rough.trim()) {
    out.style.display='block'; out.style.background='rgba(239,68,68,.12)'; out.style.color='#ef4444';
    out.textContent = 'Write some rough notes in the fields first — the AI will polish them.';
    return;
  }
  out.style.display='block'; out.style.background='rgba(124,58,237,.12)'; out.style.color='#a78bfa';
  out.textContent = '✨ Thinking…';
  try {
    const res = await fetch('ai.php', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({ action:'suggest_section', type, text: rough.trim(),
        context: { ...CTX, heading: heading?.value || '' } })
    });
    const d = await res.json();
    if (!d.ok) throw new Error(d.error);
    const r = d.result;
    if (r.heading && heading) heading.value = r.heading;
    if (r.subtitle) { const f = form.querySelector('[name="data[subtitle]"]'); if (f) f.value = r.subtitle; }
    if (r.body && body) body.value = r.body;
    if (r.points) { const f = form.querySelector('[name="data[points]"]'); if (f) f.value = r.points; }
    if (r.cards)  { const f = form.querySelector('[name="data[cards]"]');  if (f) f.value = r.cards; }
    out.style.background='rgba(34,197,94,.12)'; out.style.color='#22c55e';
    out.textContent = '✓ Content updated — review and click Save Section.';
  } catch(e) {
    out.style.background='rgba(239,68,68,.12)'; out.style.color='#ef4444';
    out.textContent = '✗ ' + e.message;
  }
}

// ── AI: URL analysis ──────────────────────────────────────────────────────
async function analyzeUrl() {
  const url = document.getElementById('analyze-url').value.trim();
  const out = document.getElementById('analyze-out');
  const btn = document.getElementById('analyze-btn');
  if (!url) return;
  out.style.display='block'; out.style.background='rgba(124,58,237,.12)'; out.style.color='#a78bfa';
  out.textContent = '✨ Fetching site, analyzing with AI, capturing screenshots… this can take up to a minute.';
  btn.disabled = true;
  try {
    const res = await fetch('ai.php', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({ action:'analyze_url', proposal_id: PROPOSAL_ID, url,
                             focus: document.getElementById('analyze-focus').value.trim() })
    });
    const d = await res.json();
    if (!d.ok) throw new Error(d.error);
    out.style.background='rgba(34,197,94,.12)'; out.style.color='#22c55e';
    out.textContent = `✓ Done — ${d.challenges} challenges, ${d.pages} solution pages, ${d.screenshots} screenshots. Reloading…`;
    setTimeout(() => location.href = 'proposal.php?id=' + PROPOSAL_ID, 1400);
  } catch(e) {
    out.style.background='rgba(239,68,68,.12)'; out.style.color='#ef4444';
    out.textContent = '✗ ' + e.message;
    btn.disabled = false;
  }
}

// ── AI: TOC + Executive Summary ──────────────────────────────────────────
async function generateIntro(btn) {
  btn.disabled = true; const orig = btn.textContent; btn.textContent = '✨ Working…';
  try {
    const res = await fetch('ai.php', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({ action:'generate_intro', proposal_id: PROPOSAL_ID })
    });
    const d = await res.json();
    if (!d.ok) throw new Error(d.error);
    location.href = 'proposal.php?id=' + PROPOSAL_ID;
  } catch(e) {
    alert('AI error: ' + e.message);
    btn.disabled = false; btn.textContent = orig;
  }
}

// ── Duplicate / template ─────────────────────────────────────────────────
async function duplicateProposal(asTemplate) {
  const res = await fetch('api.php?action=' + (asTemplate ? 'save_template' : 'duplicate'), {
    method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ proposal_id: PROPOSAL_ID })
  });
  const d = await res.json();
  if (d.ok) location.href = 'proposal.php?id=' + d.id;
  else alert(d.error);
}

// ── Send proposal ────────────────────────────────────────────────────────
async function sendProposal() {
  const out = document.getElementById('send-out');
  const btn = document.getElementById('send-btn');
  out.style.display='block'; out.style.background='rgba(255,255,255,.05)'; out.style.color='#9ca3af';
  out.textContent = 'Sending…'; btn.disabled = true;
  try {
    const res = await fetch('api.php?action=send_proposal', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({
        proposal_id: PROPOSAL_ID,
        to:      document.getElementById('send-to').value.trim(),
        subject: document.getElementById('send-subject').value.trim(),
        cover_letter: document.getElementById('send-cover').value
      })
    });
    const d = await res.json();
    if (!d.ok) throw new Error(d.error);
    out.style.background='rgba(34,197,94,.12)'; out.style.color='#22c55e';
    out.textContent = '✓ Sent to ' + d.to;
    setTimeout(() => closeModal('send-modal'), 1800);
  } catch(e) {
    out.style.background='rgba(239,68,68,.12)'; out.style.color='#ef4444';
    out.textContent = '✗ ' + e.message;
  }
  btn.disabled = false;
}

// ── Library ──────────────────────────────────────────────────────────────
let libraryTarget = null;
function openLibrary(sectionId) { libraryTarget = sectionId; openModal('library-modal'); searchLibrary(); }
async function searchLibrary() {
  const q = document.getElementById('library-search').value;
  const res = await fetch('api.php?action=library_search&type=text&q=' + encodeURIComponent(q));
  const d = await res.json();
  const box = document.getElementById('library-results');
  box.innerHTML = d.items.length ? '' : '<p style="color:var(--gray);font-size:.84rem">No matches.</p>';
  d.items.forEach(it => {
    const div = document.createElement('div');
    div.style.cssText = 'padding:.8rem;border:1px solid var(--border);border-radius:8px;margin-bottom:.6rem;cursor:pointer';
    div.innerHTML = `<div style="font-weight:700;font-size:.86rem">${esc(it.title)}</div>
      <div style="font-size:.76rem;color:var(--gray);margin:.2rem 0">${esc(it.preview)}…</div>
      <div style="font-size:.68rem;color:var(--teal)">${esc(it.keywords)}</div>`;
    div.onclick = () => {
      const body = document.querySelector('#form-' + libraryTarget + ' [name=body]');
      if (body) body.value = (body.value ? body.value + '\n\n' : '') + it.content;
      closeModal('library-modal');
    };
    box.appendChild(div);
  });
}
function saveToLibrary(sectionId) {
  const form  = document.getElementById('form-' + sectionId);
  const body  = form.querySelector('[name=body]')?.value || '';
  const title = prompt('Library title for this text block:', form.querySelector('[name=heading]')?.value || '');
  if (!title) return;
  const keywords = prompt('Keywords (comma-separated, for search):', '') || '';
  fetch('api.php?action=library_save', {
    method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ action:'library_save', type:'text', title, keywords, content: body })
  }).then(r=>r.json()).then(d => alert(d.ok ? 'Saved to library.' : d.error));
}
function esc(s){ const d=document.createElement('div'); d.textContent=s||''; return d.innerHTML; }

// ── Catalog picker ───────────────────────────────────────────────────────
async function openCatalog() {
  openModal('catalog-modal');
  const res = await fetch('api.php?action=catalog_list');
  const d = await res.json();
  const box = document.getElementById('catalog-results');
  if (!d.items.length) {
    box.innerHTML = '<p style="color:var(--gray);font-size:.84rem">Catalog is empty. Add products/services in the <a href="catalog.php" style="color:var(--blue)">Catalog tab</a>.</p>';
    return;
  }
  box.innerHTML = '';
  d.items.forEach(it => {
    const div = document.createElement('div');
    div.style.cssText = 'padding:.8rem;border:1px solid var(--border);border-radius:8px;margin-bottom:.6rem;cursor:pointer;display:flex;justify-content:space-between;align-items:center';
    div.innerHTML = `<div><div style="font-weight:700;font-size:.86rem">${esc(it.name)}</div>
      <div style="font-size:.75rem;color:var(--gray)">${esc(it.description)}</div></div>
      <div style="color:var(--teal);font-weight:700;white-space:nowrap;margin-left:1rem">$${Number(it.unit_price).toLocaleString()}${it.recur!=='once'?'/'+it.recur:''}</div>`;
    div.onclick = () => { addPricingRow(it); closeModal('catalog-modal'); };
    box.appendChild(div);
  });
}

// ── Pricing rows ─────────────────────────────────────────────────────────
function addPricingRow(cat) {
  const tbody = document.getElementById('pricing-rows');
  const tr = document.createElement('tr');
  const c = cat || {};
  tr.innerHTML = `
    <td><input type="text" name="pname[]" value="${esc(c.name||'')}" placeholder="Item name">
        <input type="hidden" name="pcat[]" value="${c.id||0}"></td>
    <td><input type="text" name="pdesc[]" value="${esc(c.description||'')}"></td>
    <td><input type="number" name="pqty[]" value="${c.default_qty||1}" step="0.5" min="0" onchange="updateTotals()"></td>
    <td><select name="punit[]">
        ${['flat','hrs','qty','pages','mo'].map(u=>`<option value="${u}" ${(c.unit_label||'flat')===u?'selected':''}>${u}</option>`).join('')}
        </select></td>
    <td><input type="number" name="pprice[]" value="${c.unit_price||0}" step="0.01" min="0" onchange="updateTotals()"></td>
    <td><select name="precur[]" onchange="updateTotals()">
        <option value="once" ${(c.recur||'once')==='once'?'selected':''}>One-time</option>
        <option value="monthly" ${c.recur==='monthly'?'selected':''}>Monthly</option>
        <option value="annual" ${c.recur==='annual'?'selected':''}>Annual</option></select></td>
    <td style="text-align:center"><select name="popt[]" onchange="updateTotals()">
        <option value="0" ${!Number(c.is_optional_default)?'selected':''}>Required</option>
        <option value="1" ${Number(c.is_optional_default)?'selected':''}>Optional</option></select>
        <input type="hidden" name="psel[]" value="1"></td>
    <td><button type="button" class="sb-del" style="opacity:1" onclick="this.closest('tr').remove();updateTotals()">×</button></td>`;
  tbody.appendChild(tr);
  updateTotals();
}
function updateTotals() {
  let once = 0, recur = 0;
  document.querySelectorAll('#pricing-rows tr').forEach(tr => {
    const qty   = parseFloat(tr.querySelector('[name="pqty[]"]')?.value || 1);
    const price = parseFloat(tr.querySelector('[name="pprice[]"]')?.value || 0);
    const type  = tr.querySelector('[name="precur[]"]')?.value || 'once';
    const line  = qty * price;
    if (type === 'once') once += line; else recur += line;
  });
  document.getElementById('total-once').textContent  = '$' + once.toLocaleString('en-US', {minimumFractionDigits:2});
  document.getElementById('total-recur').textContent = '$' + recur.toLocaleString('en-US', {minimumFractionDigits:2}) + '/yr';
}

// ── Image upload ─────────────────────────────────────────────────────────
const dropZone = document.getElementById('drop-zone');
const fileInput = document.getElementById('file-input');
dropZone.addEventListener('dragover', e => { e.preventDefault(); dropZone.style.borderColor='var(--blue)'; });
dropZone.addEventListener('dragleave', () => dropZone.style.borderColor='');
dropZone.addEventListener('drop', e => { e.preventDefault(); dropZone.style.borderColor=''; uploadFiles(e.dataTransfer.files); });
fileInput.addEventListener('change', () => uploadFiles(fileInput.files));
function uploadFiles(files) {
  const status = document.getElementById('upload-status');
  [...files].forEach(file => {
    const fd = new FormData();
    fd.append('file', file); fd.append('proposal_id', PROPOSAL_ID);
    status.textContent = 'Uploading ' + file.name + '…';
    fetch('upload.php', { method:'POST', body: fd }).then(r=>r.json()).then(d => {
      if (d.ok) {
        status.textContent = '✓ Uploaded ' + file.name;
        const div = document.createElement('div');
        div.className = 'img-thumb'; div.id = 'img-' + d.id;
        div.innerHTML = `<img src="${d.url}"><button class="img-thumb-del" onclick="deleteImage(${d.id})">×</button>`;
        document.getElementById('img-gallery').prepend(div);
      } else status.textContent = '✗ ' + (d.error || 'Upload failed');
    }).catch(() => status.textContent = '✗ Upload failed');
  });
}
function deleteImage(imgId) {
  if (!confirm('Delete this image?')) return;
  fetch('upload.php', { method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({action:'delete', id: imgId}) })
    .then(r=>r.json()).then(d => { if (d.ok) document.getElementById('img-'+imgId)?.remove(); });
}

// ── Client auto-fill ─────────────────────────────────────────────────────
function fillClient(sel) {
  const o = sel.selectedOptions[0];
  if (!o || !o.value) return;
  const f = sel.closest('form');
  if (o.dataset.name)  f.querySelector('[name=client_name]').value  = o.dataset.name;
  if (o.dataset.co)    f.querySelector('[name=client_co]').value    = o.dataset.co;
  if (o.dataset.email) f.querySelector('[name=client_email]').value = o.dataset.email;
}

// ── Slide deck editor ────────────────────────────────────────────────────
function renderDeck() {
  const box = document.getElementById('deck-slides');
  box.innerHTML = '';
  deckSlides.forEach((s, i) => {
    const div = document.createElement('div');
    div.className = 'slide-card';
    div.innerHTML = `
      <div style="display:flex;gap:.6rem;align-items:center;margin-bottom:.5rem">
        <span style="font-size:.68rem;color:var(--gray);font-weight:700">SLIDE ${i+1}</span>
        <select onchange="deckSlides[${i}].type=this.value" style="background:var(--bg);border:1px solid var(--border);border-radius:5px;color:var(--white);font-size:.74rem;padding:.2rem .4rem">
          ${['cover','content','pricing','closing'].map(t=>`<option value="${t}" ${s.type===t?'selected':''}>${t}</option>`).join('')}
        </select>
        <span style="flex:1"></span>
        <button class="sb-del" style="opacity:1" onclick="deckSlides.splice(${i},1);renderDeck()">×</button>
      </div>
      <input type="text" value="${esc(s.title||'')}" placeholder="Slide title" onchange="deckSlides[${i}].title=this.value">
      <input type="text" value="${esc(s.subtitle||'')}" placeholder="Subtitle (optional)" onchange="deckSlides[${i}].subtitle=this.value">
      <textarea rows="4" placeholder="Bullets, one per line" onchange="deckSlides[${i}].bullets=this.value.split('\\n').filter(x=>x.trim())">${esc((s.bullets||[]).join('\n'))}</textarea>`;
    box.appendChild(div);
  });
  if (!deckSlides.length) box.innerHTML = '<p style="color:var(--gray);font-size:.86rem">No slides yet. Click <strong>Generate from Proposal</strong> or <strong>+ Add Slide</strong>.</p>';
}
function addSlide() { deckSlides.push({type:'content',title:'',subtitle:'',bullets:[]}); renderDeck(); }
async function saveDeck(btn) {
  btn.disabled = true;
  const res = await fetch('api.php?action=save_deck', {
    method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({ proposal_id: PROPOSAL_ID, slides: deckSlides })
  });
  const d = await res.json();
  document.getElementById('deck-status').textContent = d.ok ? '✓ Deck saved.' : '✗ ' + d.error;
  btn.disabled = false;
}
async function generateDeck(btn) {
  btn.disabled = true; const orig = btn.textContent; btn.textContent = '✨ Generating…';
  document.getElementById('deck-status').textContent = 'The AI is summarizing your proposal into slides…';
  try {
    const res = await fetch('ai.php', {
      method:'POST', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({ action:'generate_deck', proposal_id: PROPOSAL_ID })
    });
    const d = await res.json();
    if (!d.ok) throw new Error(d.error);
    location.href = 'proposal.php?id=' + PROPOSAL_ID + '&tab=deck';
  } catch(e) {
    document.getElementById('deck-status').textContent = '✗ ' + e.message;
    btn.disabled = false; btn.textContent = orig;
  }
}
renderDeck();
<?php if ($activeTab === 'deck'): ?>showTab('deck', document.querySelectorAll('.tab')[4]);<?php endif; ?>
</script>
</body></html>
