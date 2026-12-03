<?php
require_once __DIR__ . '/_db.php';
require_once __DIR__ . '/_config.php';
require_once __DIR__ . '/_render.php';

$slug  = trim($_GET['slug'] ?? '');
$print = isset($_GET['print']);
$p     = $slug ? row('SELECT * FROM proposals WHERE slug=?', [$slug]) : null;
if (!$p) { http_response_code(404); die('<h1>Proposal not found</h1>'); }

// ── Password check (bypassed in print mode only for local Chrome renders) ──
$isLocalPdfRender = $print && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1']);
if ($p['password'] && !$isLocalPdfRender) {
    session_start();
    $key = 'prop_pw_' . $p['id'];
    if (!empty($_POST['pw'])) {
        if ($_POST['pw'] === $p['password']) $_SESSION[$key] = true;
        else $pwError = 'Incorrect password.';
    }
    if (empty($_SESSION[$key])) {
        $err = isset($pwError) ? '<p class="err">' . htmlspecialchars($pwError) . '</p>' : '';
        $t = htmlspecialchars($p['title']);
        echo <<<HTML
        <!DOCTYPE html><html lang="en"><head>
        <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
        <title>Access Required</title>
        <style>*{box-sizing:border-box;margin:0;padding:0}
        body{background:#0a0d14;color:#fff;font-family:'Segoe UI',system-ui,sans-serif;
             display:flex;align-items:center;justify-content:center;min-height:100vh}
        .c{background:#111827;border:1px solid #1e293b;border-radius:14px;padding:2.5rem 2rem;width:320px;text-align:center}
        h1{font-size:1.2rem;margin-bottom:.5rem}p{color:#6b7280;font-size:.85rem;margin-bottom:1.5rem}
        input{width:100%;padding:.7rem 1rem;background:#0a0d14;border:1px solid #1e293b;
              border-radius:7px;color:#fff;font-size:.95rem;margin-bottom:.9rem}
        button{width:100%;padding:.7rem;background:#3b82f6;color:#fff;border:none;border-radius:7px;
               font-weight:700;cursor:pointer}
        .err{color:#f97316;font-size:.8rem;margin-bottom:.75rem}</style></head>
        <body><div class="c">
        <h1>🔒 Access Required</h1><p>$t</p>$err
        <form method="POST"><input type="password" name="pw" placeholder="Password" autofocus>
        <button type="submit">View Proposal →</button></form>
        </div></body></html>
        HTML;
        exit;
    }
}

// ── Load content ──────────────────────────────────────────────────────────
$allSections = rows('SELECT * FROM sections WHERE proposal_id=? ORDER BY sort_order', [$p['id']]);
$sections = []; $childMap = [];
foreach ($allSections as $s) { if ($s['parent_id']) $childMap[$s['parent_id']][] = $s; }
foreach ($allSections as $s) {
    if ($s['parent_id']) continue;
    $sections[] = $s;
    foreach ($childMap[$s['id']] ?? [] as $c) $sections[] = $c;
}
$pricing = rows('SELECT * FROM pricing_items WHERE proposal_id=? ORDER BY sort_order', [$p['id']]);
$th      = themes()[$p['theme']] ?? themes()['ocean'];
$accent  = $th['accent']; $cta = $th['cta']; $bg = $th['bg'];

$agencyName = $p['iww_name'] ?: config_get('agency_name', 'Industrial Web Works');
$agencyLogo = config_get('agency_logo');

// Required/optional totals (defaults for initial render)
$reqOnce = 0; $reqRec = 0;
foreach ($pricing as $it) {
    $line = (float)$it['unit_price'] * (float)($it['qty'] ?: 1);
    $counts = !$it['is_optional'] || $it['is_selected_default'];
    if ($counts) {
        if ($it['recur'] === 'once') $reqOnce += $line; else $reqRec += $line;
    }
}

/** Resolve merge vars + escape for display */
function v(string $text, array $p, array $pricing): string {
    return htmlspecialchars(renderVars($text, $p, ['pricing' => $pricing]));
}
/** Body with merge vars → HTML (paragraphs/bullets) */
function vBody(string $text, array $p, array $pricing): string {
    return renderBodyHtml(renderVars($text, $p, ['pricing' => $pricing]));
}

// TOC entries: top-level sections with headings (skip hero/toc), plus solution pages
$tocEntries = [];
foreach ($sections as $s) {
    if (in_array($s['type'], ['hero','toc','image','callout'])) continue;
    if (!$s['heading']) continue;
    $tocEntries[] = ['id' => 'sec-' . $s['id'], 'label' => $s['heading'], 'child' => (bool)$s['parent_id']];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($p['title']) ?></title>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --bg: <?= $bg ?>; --accent: <?= $accent ?>; --cta: <?= $cta ?>;
      --white: #fff; --gray: #6b7280; --light: #e2e8f0; --steel: #1e293b;
      --font: 'Segoe UI', system-ui, sans-serif;
    }
    html { scroll-behavior: smooth; }
    body { background: var(--bg); color: var(--white); font-family: var(--font); line-height: 1.6; }

    nav.topnav { position: fixed; top: 0; left: 0; right: 0; z-index: 99;
          background: rgba(0,0,0,.55); backdrop-filter: blur(12px);
          border-bottom: 1px solid rgba(255,255,255,.06);
          padding: .7rem 2rem; display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
    .nav-brand { font-size: .72rem; font-weight: 700; letter-spacing: .14em;
                 text-transform: uppercase; color: var(--accent); display:flex; align-items:center; gap:.6rem; }
    .nav-brand img { height: 26px; }
    .nav-links { display: flex; gap: 1.1rem; list-style: none; align-items:center; }
    .nav-links a { color: var(--gray); text-decoration: none; font-size: .74rem;
                   letter-spacing: .05em; text-transform: uppercase; transition: color .2s; }
    .nav-links a:hover, .nav-links a.active { color: var(--accent); }
    @media(max-width:760px){ .nav-links { display:none; } }

    section { padding: 4.6rem 2rem; }
    .inner { max-width: 900px; margin: 0 auto; }
    .section-tag { font-size: .7rem; font-weight: 700; letter-spacing: .18em;
                   text-transform: uppercase; color: var(--accent); margin-bottom: .75rem; }
    .section-title { font-size: clamp(1.7rem,4vw,2.5rem); font-weight: 800; line-height: 1.15; margin-bottom: 1.2rem; }
    .section-sub { font-size: 1.02rem; color: var(--light); max-width: 680px; margin-bottom: 1.6rem; line-height: 1.65; }

    .reveal, .reveal-left, .reveal-right {
      opacity: 0; transform: translateY(22px); transition: opacity .65s ease, transform .65s ease; }
    .reveal-left  { transform: translateX(-22px); }
    .reveal-right { transform: translateX(22px); }
    .reveal.visible, .reveal-left.visible, .reveal-right.visible { opacity: 1; transform: none; }
    .d1{transition-delay:.1s}.d2{transition-delay:.2s}.d3{transition-delay:.3s}.d4{transition-delay:.4s}.d5{transition-delay:.5s}

    .hero-eyebrow { font-size: .72rem; font-weight: 700; letter-spacing: .2em;
                    text-transform: uppercase; color: var(--accent); margin-bottom: 1rem; }
    .hero-headline { font-size: clamp(2.2rem,6vw,3.8rem); font-weight: 900; line-height: 1.08; margin-bottom: 1.2rem; }
    .hero-sub { font-size: 1.12rem; color: var(--light); max-width: 580px; margin-bottom: 2rem; }
    .hero-badge { display: inline-flex; align-items: center; gap: .75rem;
                  background: rgba(255,255,255,.05); border: 1px solid rgba(255,255,255,.1);
                  border-radius: 40px; padding: .6rem 1.2rem; font-size: .82rem; color: var(--light); }
    .hero-logos { display:flex; gap:1.4rem; align-items:center; margin-top:1.8rem; }
    .hero-logos img { max-height:44px; border-radius:6px; background:rgba(255,255,255,.07); padding:.4rem .7rem; }

    /* TOC */
    .toc-list { list-style:none; max-width:560px; }
    .toc-list li { border-bottom:1px solid rgba(255,255,255,.07); }
    .toc-list a { display:flex; justify-content:space-between; padding:.75rem .3rem;
                  color:var(--light); text-decoration:none; font-size:.95rem; transition:color .2s; }
    .toc-list a:hover { color:var(--accent); }
    .toc-list .toc-child a { padding-left:1.6rem; font-size:.86rem; color:var(--gray); }
    .toc-list .toc-child a:hover { color:var(--accent); }

    /* Exec summary */
    .exec-body p { margin-bottom:1.05rem; color:var(--light); font-size:1rem; line-height:1.75; }
    .exec-body { border-left:3px solid var(--accent); padding-left:1.6rem; }

    .prob-cards { display: flex; flex-direction: column; gap: .85rem; margin-top: 1.6rem; }
    .prob-card { background: rgba(255,255,255,.03); border-left: 3px solid <?= $cta ?>;
                 border-radius: 0 8px 8px 0; padding: 1rem 1.2rem; }
    .prob-card-title { font-weight: 700; font-size: .95rem; color: <?= $cta ?>; margin-bottom: .2rem; }
    .prob-card-body  { font-size: .85rem; color: var(--light); }

    .sol-grid { display: grid; grid-template-columns: repeat(auto-fill,minmax(240px,1fr)); gap: 1.1rem; margin-top: 1.8rem; }
    .sol-card { background: rgba(255,255,255,.04); border: 1px solid rgba(255,255,255,.08); border-radius: 12px; padding: 1.3rem; }
    .sol-icon { font-size: 1.5rem; margin-bottom: .6rem; }
    .sol-title { font-weight: 700; font-size: .95rem; color: var(--accent); margin-bottom: .4rem; }
    .sol-body  { font-size: .83rem; color: var(--light); line-height: 1.55; }

    .sol-page { background: rgba(255,255,255,.02); border-top: 1px solid rgba(255,255,255,.05); }
    .sol-page-img { width:100%; border-radius:12px; border:1px solid rgba(255,255,255,.08); margin-top:1.6rem; }

    /* Pricing */
    .pricing-card { background: rgba(255,255,255,.04); border: 1px solid rgba(255,255,255,.1);
                    border-radius: 14px; overflow: hidden; margin-top: 1.8rem; }
    .pricing-row { display: flex; align-items: center; gap: 1rem;
                   padding: .85rem 1.3rem; border-bottom: 1px solid rgba(255,255,255,.06); }
    .pricing-row:last-child { border-bottom: none; }
    .pricing-row.deselected { opacity: .4; }
    .pricing-check { flex-shrink:0; }
    .pricing-check input { width:19px; height:19px; accent-color: var(--accent); cursor:pointer; }
    .pricing-main { flex: 1; min-width: 0; }
    .pricing-name { font-size: .93rem; font-weight: 600; }
    .pricing-name .opt-tag { font-size:.62rem; font-weight:700; letter-spacing:.06em; color:var(--cta);
                             border:1px solid <?= $cta ?>44; border-radius:12px; padding:.08rem .45rem;
                             margin-left:.5rem; vertical-align:middle; text-transform:uppercase; }
    .pricing-desc { font-size: .77rem; color: var(--gray); margin-top: .1rem; }
    .pricing-qty { font-size:.75rem; color:var(--gray); white-space:nowrap; }
    .pricing-amount { font-weight: 700; color: var(--accent); white-space: nowrap; font-size: .95rem; text-align:right; min-width:90px; }
    .pricing-recur  { font-size: .68rem; color: var(--gray); font-weight: 400; }
    .pricing-totals { background: rgba(255,255,255,.04); border-top: 1px solid rgba(255,255,255,.12);
                      padding: 1rem 1.3rem; display: flex; justify-content: flex-end; gap: 2.6rem; flex-wrap: wrap; }
    .pricing-totals .t-label { font-size: .7rem; color: var(--gray); text-transform: uppercase; letter-spacing: .08em; margin-bottom: .2rem; }
    .pricing-totals .t-value { font-size: 1.25rem; font-weight: 800; color: var(--accent); }

    .text-body p  { margin-bottom: 1rem; color: var(--light); font-size: .96rem; }
    .text-body ul { margin: .5rem 0 1rem 1.4rem; }
    .text-body li { margin-bottom: .45rem; color: var(--light); font-size: .93rem; }

    .callout { border-left: 4px solid var(--accent); padding: 1.2rem 1.5rem;
               background: rgba(255,255,255,.04); border-radius: 0 10px 10px 0;
               font-size: 1.05rem; font-style: italic; color: var(--light); line-height: 1.65; }

    .proposal-img { width: 100%; border-radius: 12px; overflow: hidden;
                    border: 1px solid rgba(255,255,255,.08); }
    .proposal-img img { width: 100%; display: block; }
    .proposal-img-cap { padding: .6rem 1rem; background: rgba(0,0,0,.3); font-size: .77rem; color: var(--gray); font-style: italic; }

    .contact-box { background: rgba(255,255,255,.05); border: 1px solid rgba(255,255,255,.1);
                   border-radius: 14px; padding: 1.5rem 2rem; margin: 1.8rem auto 0; max-width: 440px; }
    .contact-box a { color: var(--accent); text-decoration: none; display: block; margin-top: .2rem; font-size:.9rem; }

    /* Sign */
    #sign-section { background: rgba(255,255,255,.02); }
    .sign-wrap { display: grid; grid-template-columns: 1fr 1.4fr; gap: 2.6rem; margin-top: 2.4rem; }
    @media(max-width:720px){ .sign-wrap { grid-template-columns:1fr; } }
    .sign-summary { background: rgba(255,255,255,.04); border-radius: 12px; padding: 1.7rem; }
    .sign-summary h3 { font-size: .82rem; font-weight: 700; color: var(--accent);
                        text-transform: uppercase; letter-spacing: .1em; margin-bottom: 1rem; }
    .sign-summary ul { list-style: none; }
    .sign-summary li { padding: .5rem 0; border-bottom: 1px solid rgba(255,255,255,.06);
                        font-size: .86rem; color: var(--light); display: flex; gap: .6rem; }
    .sign-summary li::before { content:'✓'; color:var(--accent); flex-shrink:0; }
    .sign-form-card { background: rgba(255,255,255,.04); border: 1px solid rgba(255,255,255,.1); border-radius: 14px; padding: 1.9rem; }
    .form-row { margin-bottom: .95rem; }
    .form-row label { display:block; font-size:.7rem; font-weight:700; text-transform:uppercase;
                       letter-spacing:.09em; color:var(--accent); margin-bottom:.32rem; }
    .form-row input { width:100%; padding:.62rem .9rem; background:rgba(0,0,0,.4);
                       border:1px solid rgba(255,255,255,.12); border-radius:7px; color:var(--white); font-size:.92rem; font-family:var(--font); }
    .form-row input:focus { outline:none; border-color:var(--accent); }
    .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:0 1rem; }
    .form-agree { display:flex; gap:.7rem; align-items:flex-start;
                   background:rgba(255,255,255,.04); border:1px solid rgba(255,255,255,.1);
                   border-radius:8px; padding:1rem; margin:1.1rem 0 1.3rem; }
    .form-agree input[type="checkbox"]{ width:18px; height:18px; flex-shrink:0; accent-color:var(--accent); margin-top:.15rem; }
    .form-agree label { font-size:.8rem; color:var(--light); line-height:1.55; cursor:pointer; }
    .sign-btn { width:100%; padding:.85rem; background:var(--accent); color:var(--bg);
                 border:none; border-radius:8px; font-size:1rem; font-weight:800; cursor:pointer; }
    .sign-btn:disabled { opacity:.4; cursor:not-allowed; }
    .form-error { color:<?= $cta ?>; font-size:.82rem; margin-bottom:.8rem; display:none; }
    .sign-success { display:none; text-align:center; padding:1.5rem; }
    .sign-success-icon { width:60px; height:60px; border-radius:50%; border:2px solid #22c55e;
                          background:rgba(34,197,94,.12); display:flex; align-items:center; justify-content:center;
                          font-size:1.5rem; margin:0 auto 1rem; }
    @keyframes spin { to { transform: rotate(360deg); } }

    footer { border-top: 1px solid var(--steel); padding: 2rem; text-align: center; font-size: .75rem; color: var(--gray); }
    .divider { height: 1px; background: linear-gradient(90deg, transparent, rgba(255,255,255,.08), transparent); margin: 0 2rem; }

    <?php if ($print): ?>
    /* ── PRINT MODE ─────────────────────────────────────────── */
    @page { size: letter; margin: 0; }
    html { scroll-behavior: auto; }
    body { background: var(--bg) !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    nav.topnav { display: none !important; }
    .reveal, .reveal-left, .reveal-right { opacity: 1 !important; transform: none !important; transition: none !important; }
    section { padding: 3rem 2.4rem; page-break-inside: avoid; }
    section.pb-before { page-break-before: always; }
    #sign-section, .no-print { display: none !important; }
    .print-sig { display: block !important; }
    .pricing-check { display: none !important; }
    .pricing-row.deselected { display: none; }
    <?php else: ?>
    .print-sig { display: none; }
    <?php endif; ?>
  </style>
</head>
<body>

<nav class="topnav">
  <div class="nav-brand">
    <?php if ($agencyLogo): ?><img src="<?= UPLOADS_URL . htmlspecialchars($agencyLogo) ?>" alt=""><?php endif; ?>
    ⚙ <?= htmlspecialchars($agencyName) ?>
  </div>
  <ul class="nav-links" id="nav-links">
    <?php foreach ($sections as $s): ?>
      <?php if (in_array($s['type'], ['hero','image','callout','toc']) || $s['parent_id'] || !$s['heading']) continue; ?>
      <li><a href="#sec-<?= $s['id'] ?>"><?= htmlspecialchars(mb_substr($s['heading'], 0, 24)) ?></a></li>
    <?php endforeach; ?>
    <li><a href="pdf.php?slug=<?= urlencode($p['slug']) ?>" style="color:var(--gray)">PDF ↓</a></li>
    <li><a href="#sign-section" style="color:var(--accent);font-weight:700">Sign</a></li>
  </ul>
</nav>

<?php
$first = true;
foreach ($sections as $s):
  $data  = json_decode($s['data'] ?? '{}', true) ?: [];
  $secId = "sec-{$s['id']}";
  $pb    = (!$first && $print && in_array($s['type'], ['problem','solution','solution_page','pricing','executive_summary','toc'])) ? 'pb-before' : '';
  $first = false;
?>

<?php if ($s['type'] === 'hero'): ?>
<section id="<?= $secId ?>" style="padding-top:8rem;min-height:<?= $print ? 'auto' : '80vh' ?>;display:flex;align-items:center;
  background:radial-gradient(ellipse at 30% 50%, <?= $accent ?>18 0%, transparent 60%)">
  <div class="inner">
    <p class="hero-eyebrow"><?= htmlspecialchars($agencyName) ?> · Confidential</p>
    <h1 class="hero-headline"><?= nl2br(v($s['heading'], $p, $pricing)) ?></h1>
    <?php if (!empty($data['subtitle'])): ?>
      <p class="hero-sub"><?= v($data['subtitle'], $p, $pricing) ?></p>
    <?php endif; ?>
    <?php if ($s['body']): ?>
      <div style="font-size:.95rem;color:var(--light);max-width:600px;margin-bottom:2rem" class="text-body">
        <?= vBody($s['body'], $p, $pricing) ?>
      </div>
    <?php endif; ?>
    <?php if ($p['client_name'] || $p['client_co']): ?>
    <div class="hero-badge">📋 <strong>Prepared for</strong>
      <?= htmlspecialchars(implode(' · ', array_filter([$p['client_name'], $p['client_co']]))) ?>
    </div>
    <?php endif; ?>
    <?php if ($agencyLogo || $p['client_logo']): ?>
    <div class="hero-logos">
      <?php if ($agencyLogo): ?><img src="<?= UPLOADS_URL . htmlspecialchars($agencyLogo) ?>" alt="<?= htmlspecialchars($agencyName) ?>"><?php endif; ?>
      <?php if ($p['client_logo']): ?><span style="color:var(--gray)">×</span><img src="<?= UPLOADS_URL . htmlspecialchars($p['client_logo']) ?>" alt="<?= htmlspecialchars($p['client_co']) ?>"><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</section>

<?php elseif ($s['type'] === 'toc'): ?>
<div class="divider"></div>
<section id="<?= $secId ?>" class="<?= $pb ?>">
  <div class="inner">
    <p class="section-tag reveal">Contents</p>
    <h2 class="section-title reveal d1"><?= v($s['heading'] ?: 'Table of Contents', $p, $pricing) ?></h2>
    <ul class="toc-list reveal d2">
      <?php $n = 1; foreach ($tocEntries as $te): if ($te['id'] === $secId) continue; ?>
        <li class="<?= $te['child'] ? 'toc-child' : '' ?>">
          <a href="#<?= $te['id'] ?>">
            <span><?= $te['child'] ? '' : sprintf('%02d&nbsp;&nbsp;', $n++) ?><?= htmlspecialchars($te['label']) ?></span>
            <span style="color:var(--accent)">→</span>
          </a>
        </li>
      <?php endforeach; ?>
      <li><a href="#sign-section"><span><?= sprintf('%02d&nbsp;&nbsp;', $n) ?>Sign the Proposal</span><span style="color:var(--accent)">→</span></a></li>
    </ul>
  </div>
</section>

<?php elseif ($s['type'] === 'executive_summary'): ?>
<div class="divider"></div>
<section id="<?= $secId ?>" class="<?= $pb ?>">
  <div class="inner">
    <p class="section-tag reveal">Overview</p>
    <h2 class="section-title reveal d1"><?= v($s['heading'], $p, $pricing) ?></h2>
    <div class="exec-body reveal d2"><?= vBody($s['body'], $p, $pricing) ?></div>
  </div>
</section>

<?php elseif ($s['type'] === 'problem'): ?>
<div class="divider"></div>
<section id="<?= $secId ?>" class="<?= $pb ?>">
  <div class="inner">
    <p class="section-tag reveal">The Challenge</p>
    <h2 class="section-title reveal d1"><?= v($s['heading'], $p, $pricing) ?></h2>
    <?php if ($s['body']): ?><div class="section-sub reveal d2 text-body"><?= vBody($s['body'], $p, $pricing) ?></div><?php endif; ?>
    <?php if (!empty($data['points'])): ?>
      <div class="prob-cards">
        <?php $pn = 2; foreach (explode("\n", $data['points']) as $pt):
          $pt = trim($pt); if (!$pt) continue;
          [$ptitle, $pbody] = array_pad(explode('|', $pt, 2), 2, '');
        ?>
          <div class="prob-card reveal d<?= min($pn++, 5) ?>">
            <div class="prob-card-title"><?= v(trim($ptitle), $p, $pricing) ?></div>
            <?php if (trim($pbody)): ?><div class="prob-card-body"><?= v(trim($pbody), $p, $pricing) ?></div><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php elseif ($s['type'] === 'solution'): ?>
<div class="divider"></div>
<section id="<?= $secId ?>" class="<?= $pb ?>">
  <div class="inner">
    <p class="section-tag reveal">The Solution</p>
    <h2 class="section-title reveal d1"><?= v($s['heading'], $p, $pricing) ?></h2>
    <?php if ($s['body']): ?><div class="section-sub reveal d2 text-body"><?= vBody($s['body'], $p, $pricing) ?></div><?php endif; ?>
    <?php if (!empty($data['cards'])): ?>
      <div class="sol-grid">
        <?php $cn = 2; foreach (explode("\n", $data['cards']) as $card):
          $card = trim($card); if (!$card) continue;
          [$icon, $ctitle, $cbody] = array_pad(array_map('trim', explode('|', $card, 3)), 3, '');
        ?>
          <div class="sol-card reveal d<?= min($cn++, 5) ?>">
            <div class="sol-icon"><?= htmlspecialchars($icon) ?></div>
            <div class="sol-title"><?= v($ctitle, $p, $pricing) ?></div>
            <?php if ($cbody): ?><div class="sol-body"><?= v($cbody, $p, $pricing) ?></div><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php elseif ($s['type'] === 'solution_page'): ?>
<section id="<?= $secId ?>" class="sol-page <?= $pb ?>">
  <div class="inner">
    <h3 class="section-title reveal" style="font-size:clamp(1.3rem,3vw,1.8rem)">
      <span style="color:var(--accent)">▸</span> <?= v($s['heading'], $p, $pricing) ?>
    </h3>
    <?php if ($s['body']): ?><div class="section-sub reveal d1 text-body"><?= vBody($s['body'], $p, $pricing) ?></div><?php endif; ?>
    <?php if (!empty($data['cards'])): ?>
      <div class="sol-grid">
        <?php $cn = 1; foreach (explode("\n", $data['cards']) as $card):
          $card = trim($card); if (!$card) continue;
          [$icon, $ctitle, $cbody] = array_pad(array_map('trim', explode('|', $card, 3)), 3, '');
        ?>
          <div class="sol-card reveal d<?= min($cn++, 5) ?>">
            <div class="sol-icon"><?= htmlspecialchars($icon) ?></div>
            <div class="sol-title"><?= v($ctitle, $p, $pricing) ?></div>
            <?php if ($cbody): ?><div class="sol-body"><?= v($cbody, $p, $pricing) ?></div><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if (!empty($data['filename'])): ?>
      <img class="sol-page-img reveal d2" src="<?= UPLOADS_URL . htmlspecialchars($data['filename']) ?>" alt="" loading="lazy">
    <?php endif; ?>
  </div>
</section>

<?php elseif ($s['type'] === 'pricing'): ?>
<div class="divider"></div>
<section id="<?= $secId ?>" class="<?= $pb ?>">
  <div class="inner">
    <p class="section-tag reveal">Investment</p>
    <h2 class="section-title reveal d1"><?= v($s['heading'], $p, $pricing) ?></h2>
    <?php if ($s['body']): ?><div class="section-sub reveal d2 text-body"><?= vBody($s['body'], $p, $pricing) ?></div><?php endif; ?>
    <?php if (!empty($pricing)): ?>
      <div class="pricing-card reveal d2" id="pricing-card">
        <?php foreach ($pricing as $item):
          $line     = (float)$item['unit_price'] * (float)($item['qty'] ?: 1);
          $selected = !$item['is_optional'] || $item['is_selected_default'];
        ?>
          <div class="pricing-row <?= (!$selected && $item['is_optional']) ? 'deselected' : '' ?>"
               data-line="<?= $line ?>" data-recur="<?= $item['recur'] ?>"
               data-optional="<?= $item['is_optional'] ? 1 : 0 ?>" data-id="<?= $item['id'] ?>"
               data-name="<?= htmlspecialchars($item['name']) ?>">
            <?php if ($item['is_optional']): ?>
              <div class="pricing-check no-print">
                <input type="checkbox" <?= $selected ? 'checked' : '' ?> onchange="togglePricing(this)"
                       title="Include this optional item">
              </div>
            <?php endif; ?>
            <div class="pricing-main">
              <div class="pricing-name">
                <?= htmlspecialchars($item['name']) ?>
                <?php if ($item['is_optional']): ?><span class="opt-tag">Optional</span><?php endif; ?>
              </div>
              <?php if ($item['description']): ?><div class="pricing-desc"><?= htmlspecialchars($item['description']) ?></div><?php endif; ?>
            </div>
            <?php if (($item['qty'] ?: 1) != 1 || ($item['unit_label'] && $item['unit_label'] !== 'flat')): ?>
              <div class="pricing-qty"><?= rtrim(rtrim(number_format((float)($item['qty'] ?: 1), 1), '0'), '.') ?> <?= htmlspecialchars($item['unit_label']) ?> × $<?= number_format((float)$item['unit_price'], 0) ?></div>
            <?php endif; ?>
            <div class="pricing-amount">
              $<?= number_format($line, 0) ?>
              <?php if ($item['recur'] !== 'once'): ?><span class="pricing-recur">/<?= $item['recur'] ?></span><?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
        <div class="pricing-totals">
          <div>
            <div class="t-label">One-time</div>
            <div class="t-value" id="pt-once">$<?= number_format($reqOnce, 0) ?></div>
          </div>
          <?php if ($reqRec > 0 || array_filter($pricing, fn($i) => $i['recur'] !== 'once')): ?>
          <div>
            <div class="t-label">Recurring</div>
            <div class="t-value" id="pt-recur">$<?= number_format($reqRec, 0) ?>/yr</div>
          </div>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php elseif ($s['type'] === 'text'): ?>
<div class="divider"></div>
<section id="<?= $secId ?>" class="<?= $pb ?>">
  <div class="inner">
    <?php if ($s['heading']): ?><h2 class="section-title reveal"><?= v($s['heading'], $p, $pricing) ?></h2><?php endif; ?>
    <?php if ($s['body']): ?><div class="text-body reveal d1"><?= vBody($s['body'], $p, $pricing) ?></div><?php endif; ?>
  </div>
</section>

<?php elseif ($s['type'] === 'image'): ?>
<?php if (!empty($data['filename'])): ?>
<section id="<?= $secId ?>" style="padding:2rem">
  <div class="inner">
    <div class="proposal-img reveal">
      <img src="<?= UPLOADS_URL . htmlspecialchars($data['filename']) ?>" alt="" loading="lazy">
      <?php if (!empty($data['caption'])): ?><div class="proposal-img-cap"><?= htmlspecialchars($data['caption']) ?></div><?php endif; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php elseif ($s['type'] === 'callout'): ?>
<section id="<?= $secId ?>" style="padding:2.4rem 2rem">
  <div class="inner">
    <?php $colors = ['teal'=>$accent,'coral'=>$cta,'amber'=>'#f5c842','blue'=>'#3b82f6'];
          $cc = $colors[$data['color'] ?? 'teal'] ?? $accent; ?>
    <div class="callout reveal" style="border-left-color:<?= $cc ?>"><?= v($s['body'], $p, $pricing) ?></div>
  </div>
</section>

<?php elseif ($s['type'] === 'cta'): ?>
<div class="divider"></div>
<section id="<?= $secId ?>" style="text-align:center" class="<?= $pb ?>">
  <div class="inner">
    <p class="section-tag reveal" style="text-align:center">Ready to move forward?</p>
    <h2 class="section-title reveal d1" style="text-align:center"><?= v($s['heading'], $p, $pricing) ?></h2>
    <?php if ($s['body']): ?><p class="section-sub reveal d2" style="margin:0 auto 1.4rem"><?= v($s['body'], $p, $pricing) ?></p><?php endif; ?>
    <div class="contact-box reveal d3">
      <div style="font-weight:700"><?= v($data['contact_name'] ?? $agencyName, $p, $pricing) ?></div>
      <a href="tel:<?= preg_replace('/\D/', '', $data['contact_phone'] ?? $p['iww_phone']) ?>"><?= htmlspecialchars($data['contact_phone'] ?? $p['iww_phone']) ?></a>
      <a href="mailto:<?= htmlspecialchars($p['iww_email']) ?>"><?= htmlspecialchars($p['iww_email']) ?></a>
    </div>
  </div>
</section>
<?php endif; ?>
<?php endforeach; ?>

<!-- Sign section -->
<div class="divider"></div>
<section id="sign-section">
  <div class="inner">
    <p class="section-tag reveal" style="text-align:center">Ready to commit?</p>
    <h2 class="section-title reveal d1" style="text-align:center">Sign the Proposal</h2>
    <p class="section-sub reveal d2" style="text-align:center;margin:0 auto">
      Your signature authorizes <?= htmlspecialchars($agencyName) ?> to begin the project as described.
      You'll receive a confirmation link by email.
    </p>
    <div class="sign-wrap">
      <div class="sign-summary reveal-left d2">
        <h3>What you're agreeing to</h3>
        <ul id="agree-summary">
          <li><?= htmlspecialchars($p['title']) ?> as described in this proposal</li>
          <li id="agree-total">Investment: <span id="agree-once">$<?= number_format($reqOnce, 0) ?></span><span id="agree-recur"><?= $reqRec > 0 ? ' + $' . number_format($reqRec, 0) . '/yr' : '' ?></span></li>
          <li>Work begins within 5 business days of confirmed signature</li>
          <li>Email confirmation sent to you and to <?= htmlspecialchars($agencyName) ?></li>
        </ul>
      </div>
      <div class="sign-form-card reveal-right d2">
        <div id="sign-form-wrap">
          <p class="form-error" id="sign-error"></p>
          <div class="form-grid">
            <div class="form-row"><label>Full Name *</label><input type="text" id="sf-name" placeholder="<?= htmlspecialchars($p['client_name'] ?: 'Your name') ?>"></div>
            <div class="form-row"><label>Email *</label><input type="email" id="sf-email" placeholder="<?= htmlspecialchars($p['client_email'] ?: 'you@company.com') ?>"></div>
          </div>
          <div class="form-grid">
            <div class="form-row"><label>Title</label><input type="text" id="sf-title" placeholder="Owner"></div>
            <div class="form-row"><label>Company</label><input type="text" id="sf-company" placeholder="<?= htmlspecialchars($p['client_co'] ?: 'Your company') ?>"></div>
          </div>
          <div class="form-row"><label>Date</label><input type="text" id="sf-date" readonly></div>
          <div class="form-agree">
            <input type="checkbox" id="sf-agree">
            <label for="sf-agree">I have reviewed this proposal and authorize <?= htmlspecialchars($agencyName) ?> to proceed with the described project at the investment totals shown above, including my selected optional items.</label>
          </div>
          <div id="sign-spinner" style="display:none;text-align:center;padding:.5rem">
            <span style="display:inline-block;width:20px;height:20px;border:2px solid rgba(255,255,255,.2);border-top-color:var(--accent);border-radius:50%;animation:spin .7s linear infinite"></span>
          </div>
          <button class="sign-btn" id="sign-submit" disabled>Sign &amp; Submit →</button>
        </div>
        <div class="sign-success" id="sign-success">
          <div class="sign-success-icon">✉</div>
          <h3>Check Your Email</h3>
          <p>We sent a confirmation link to <strong id="sign-email-sent"></strong>.</p>
          <p style="margin-top:.5rem;font-size:.82rem;color:var(--gray)">Click the link to complete your signature. Check spam if you don't see it.</p>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Print-mode signature block -->
<section class="print-sig" style="display:none;padding:3rem 2.4rem">
  <div class="inner">
    <h2 class="section-title">Acceptance &amp; Signature</h2>
    <p style="color:var(--light);font-size:.9rem;margin-bottom:2.2rem">
      By signing below, <?= htmlspecialchars($p['client_co'] ?: 'the client') ?> accepts this proposal
      and authorizes <?= htmlspecialchars($agencyName) ?> to proceed. One-time investment:
      <strong style="color:var(--accent)">$<?= number_format($reqOnce, 0) ?></strong><?= $reqRec > 0 ? ' plus $' . number_format($reqRec, 0) . '/yr recurring' : '' ?>.
    </p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:3rem">
      <div>
        <div style="border-bottom:1px solid var(--light);height:44px"></div>
        <p style="font-size:.78rem;color:var(--gray);margin-top:.4rem">Signature — <?= htmlspecialchars($p['client_name'] ?: 'Client') ?></p>
      </div>
      <div>
        <div style="border-bottom:1px solid var(--light);height:44px"></div>
        <p style="font-size:.78rem;color:var(--gray);margin-top:.4rem">Date</p>
      </div>
    </div>
    <p style="margin-top:2rem;font-size:.8rem;color:var(--gray)">
      Or sign online: <?= PROPOSALS_URL ?>/view.php?slug=<?= htmlspecialchars($p['slug']) ?>
    </p>
  </div>
</section>

<footer>
  <?= htmlspecialchars($agencyName) ?> · <?= htmlspecialchars($p['title']) ?> · Confidential · <?= date('Y') ?>
</footer>

<script>
// ── Reveal animations ─────────────────────────────────────────────────────
<?php if (!$print): ?>
const obs = new IntersectionObserver(entries =>
  entries.forEach(e => { if (e.isIntersecting) { e.target.classList.add('visible'); obs.unobserve(e.target); } }),
  { threshold: 0.1 });
document.querySelectorAll('.reveal,.reveal-left,.reveal-right').forEach(el => obs.observe(el));

const navLinks = document.querySelectorAll('#nav-links a');
const navObs = new IntersectionObserver(entries =>
  entries.forEach(e => {
    if (e.isIntersecting) navLinks.forEach(a => a.classList.toggle('active', a.getAttribute('href') === '#' + e.target.id));
  }), { rootMargin: '-40% 0px -55% 0px' });
document.querySelectorAll('section[id]').forEach(s => navObs.observe(s));
<?php else: ?>
document.querySelectorAll('.reveal,.reveal-left,.reveal-right').forEach(el => el.classList.add('visible'));
<?php endif; ?>

// ── Interactive optional pricing ──────────────────────────────────────────
function togglePricing(cb) {
  const row = cb.closest('.pricing-row');
  row.classList.toggle('deselected', !cb.checked);
  recalcTotals();
}
function recalcTotals() {
  let once = 0, recur = 0;
  document.querySelectorAll('.pricing-row').forEach(row => {
    const optional = row.dataset.optional === '1';
    const cb = row.querySelector('input[type=checkbox]');
    const included = !optional || (cb && cb.checked);
    if (!included) return;
    const line = parseFloat(row.dataset.line || 0);
    if (row.dataset.recur === 'once') once += line; else recur += line;
  });
  const fmt = n => '$' + Math.round(n).toLocaleString('en-US');
  const ptOnce = document.getElementById('pt-once');
  const ptRec  = document.getElementById('pt-recur');
  if (ptOnce) ptOnce.textContent = fmt(once);
  if (ptRec)  ptRec.textContent  = fmt(recur) + '/yr';
  const aOnce = document.getElementById('agree-once');
  const aRec  = document.getElementById('agree-recur');
  if (aOnce) aOnce.textContent = fmt(once);
  if (aRec)  aRec.textContent  = recur > 0 ? ' + ' + fmt(recur) + '/yr' : '';
  return { once, recur };
}
function selectedItems() {
  const sel = [];
  document.querySelectorAll('.pricing-row').forEach(row => {
    const optional = row.dataset.optional === '1';
    const cb = row.querySelector('input[type=checkbox]');
    const included = !optional || (cb && cb.checked);
    sel.push({ id: parseInt(row.dataset.id), name: row.dataset.name, included, optional });
  });
  return sel;
}

<?php if (!$print): ?>
// ── Tracking ──────────────────────────────────────────────────────────────
(function() {
  const params = new URLSearchParams(location.search);
  if (params.get('viewer') === 'me')     localStorage.setItem('iww_internal', '1');
  if (params.get('viewer') === 'client') localStorage.removeItem('iww_internal');
  const isInternal = localStorage.getItem('iww_internal') === '1';
  fetch('<?= PROPOSALS_URL ?>/track.php', {
    method: 'POST', headers: {'Content-Type':'application/json'},
    body: JSON.stringify({ slug: '<?= $p['slug'] ?>', internal: isInternal,
                           w: innerWidth, h: innerHeight, referrer: document.referrer })
  }).catch(() => {});
})();

// ── Sign form ─────────────────────────────────────────────────────────────
(function() {
  document.getElementById('sf-date').value = new Date().toLocaleDateString('en-US', {year:'numeric',month:'long',day:'numeric'});
  const nameEl = document.getElementById('sf-name'), emailEl = document.getElementById('sf-email'),
        agreeEl = document.getElementById('sf-agree'), submitBtn = document.getElementById('sign-submit'),
        errorEl = document.getElementById('sign-error'), spinnerEl = document.getElementById('sign-spinner'),
        formWrap = document.getElementById('sign-form-wrap'), successEl = document.getElementById('sign-success');

  function validate() { submitBtn.disabled = !(nameEl.value.trim() && emailEl.value.includes('@') && agreeEl.checked); }
  [nameEl, emailEl].forEach(el => el.addEventListener('input', validate));
  agreeEl.addEventListener('change', validate);

  submitBtn.addEventListener('click', async () => {
    errorEl.style.display = 'none'; submitBtn.style.display = 'none'; spinnerEl.style.display = 'block';
    const totals = recalcTotals();
    try {
      const res = await fetch('<?= PROPOSALS_URL ?>/sign.php', {
        method: 'POST', headers: {'Content-Type':'application/json'},
        body: JSON.stringify({
          slug: '<?= $p['slug'] ?>',
          name: nameEl.value.trim(), email: emailEl.value.trim(),
          title: document.getElementById('sf-title').value.trim(),
          company: document.getElementById('sf-company').value.trim(),
          selected_items: selectedItems(),
          final_once_total: totals.once, final_recur_total: totals.recur
        })
      });
      const d = await res.json();
      spinnerEl.style.display = 'none';
      if (d.ok) {
        formWrap.style.display = 'none'; successEl.style.display = 'block';
        document.getElementById('sign-email-sent').textContent = d.email;
      } else {
        submitBtn.style.display = 'block';
        errorEl.textContent = d.error || 'Something went wrong.'; errorEl.style.display = 'block';
      }
    } catch (err) {
      spinnerEl.style.display = 'none'; submitBtn.style.display = 'block';
      errorEl.textContent = 'Could not submit — please email <?= htmlspecialchars($p['iww_email']) ?> directly.';
      errorEl.style.display = 'block';
    }
  });
})();
<?php endif; ?>
recalcTotals();
</script>
</body></html>
