<?php
/**
 * IWW Proposals — online slide deck presentation
 * /proposals/deck.php?slug=my-proposal
 */
require_once __DIR__ . '/_db.php';
require_once __DIR__ . '/_config.php';

$slug = trim($_GET['slug'] ?? '');
$p    = $slug ? row('SELECT * FROM proposals WHERE slug=?', [$slug]) : null;
if (!$p) { http_response_code(404); die('<h1>Proposal not found</h1>'); }

if ($p['password']) {
    session_start();
    if (empty($_SESSION['prop_pw_' . $p['id']])) {
        header('Location: view.php?slug=' . urlencode($slug));
        exit;
    }
}

$deck   = row('SELECT * FROM proposal_decks WHERE proposal_id=?', [$p['id']]);
$slides = $deck ? (json_decode($deck['slides_json'], true) ?: []) : [];
if (!$slides) {
    die('<body style="background:#0a0d14;color:#9ca3af;font-family:sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh"><div style="text-align:center"><h2 style="color:#fff">No slide deck yet</h2><p>Generate one from the proposal editor first.</p></div></body>');
}

$th     = themes()[$p['theme']] ?? themes()['ocean'];
$accent = $th['accent']; $ctaC = $th['cta']; $bg = $th['bg'];
$agencyName = $p['iww_name'] ?: config_get('agency_name', 'Industrial Web Works');
$agencyLogo = config_get('agency_logo');

// Pricing for the pricing slide footer
$pricing = rows('SELECT * FROM pricing_items WHERE proposal_id=? ORDER BY sort_order', [$p['id']]);
$once = 0; $recur = 0;
foreach ($pricing as $it) {
    $line = (float)$it['unit_price'] * (float)($it['qty'] ?: 1);
    if (!$it['is_optional'] || $it['is_selected_default']) {
        if ($it['recur'] === 'once') $once += $line; else $recur += $line;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= htmlspecialchars($p['title']) ?> — Presentation</title>
  <style>
    *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
    :root{--bg:<?= $bg ?>;--accent:<?= $accent ?>;--cta:<?= $ctaC ?>;--light:#e2e8f0;--gray:#6b7280}
    html,body{height:100%;overflow:hidden}
    body{background:#000;color:#fff;font-family:'Segoe UI',system-ui,sans-serif}
    .stage{position:fixed;inset:0;display:flex;align-items:center;justify-content:center}
    .slide{position:absolute;width:min(96vw,calc(96vh*16/9));aspect-ratio:16/9;
           background:var(--bg);border-radius:14px;padding:clamp(1.5rem,5vmin,4rem);
           display:none;flex-direction:column;justify-content:center;overflow:hidden;
           box-shadow:0 20px 80px rgba(0,0,0,.6)}
    .slide.active{display:flex;animation:slideIn .45s ease}
    @keyframes slideIn{from{opacity:0;transform:translateX(40px)}to{opacity:1;transform:none}}
    .slide::before{content:'';position:absolute;inset:0;
           background:radial-gradient(ellipse at 25% 40%, <?= $accent ?>14 0%, transparent 55%);pointer-events:none}
    .s-eyebrow{font-size:clamp(.6rem,1.4vmin,.85rem);font-weight:700;letter-spacing:.22em;
               text-transform:uppercase;color:var(--accent);margin-bottom:1.2em}
    .s-title{font-size:clamp(1.5rem,5.5vmin,3.4rem);font-weight:900;line-height:1.1;margin-bottom:.4em}
    .s-subtitle{font-size:clamp(.9rem,2.4vmin,1.4rem);color:var(--light);margin-bottom:1em;max-width:85%}
    .s-bullets{list-style:none;margin-top:.5em}
    .s-bullets li{font-size:clamp(.85rem,2.4vmin,1.35rem);color:var(--light);
                  padding:.45em 0;display:flex;gap:.7em;line-height:1.45}
    .s-bullets li::before{content:'▸';color:var(--accent);font-weight:700;flex-shrink:0}
    .slide.cover{text-align:center;align-items:center}
    .slide.cover .s-title{font-size:clamp(1.9rem,7vmin,4.4rem)}
    .slide.cover .s-bullets li{justify-content:center}
    .slide.cover .s-bullets li::before{display:none}
    .slide.closing{text-align:center;align-items:center}
    .s-logos{display:flex;gap:1.5rem;align-items:center;justify-content:center;margin-top:2em}
    .s-logos img{max-height:7vmin;border-radius:8px;background:rgba(255,255,255,.08);padding:.6vmin 1.2vmin}
    .s-price{font-size:clamp(1.8rem,6vmin,3.8rem);font-weight:900;color:var(--accent);margin:.3em 0}
    .s-price small{font-size:.4em;color:var(--gray);font-weight:600}
    .hud{position:fixed;bottom:0;left:0;right:0;padding:.9rem 1.6rem;display:flex;
         align-items:center;gap:1rem;z-index:10;opacity:.25;transition:opacity .25s}
    .hud:hover{opacity:1}
    .hud button,.hud a{background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.14);
         color:#fff;border-radius:7px;padding:.45rem .9rem;font-size:.8rem;cursor:pointer;
         text-decoration:none;font-family:inherit}
    .hud button:hover,.hud a:hover{background:rgba(255,255,255,.16)}
    .hud .counter{font-size:.8rem;color:#9ca3af;margin:0 .4rem}
    .hud .spacer{flex:1}
    .brand-tag{position:fixed;top:1rem;right:1.4rem;font-size:.68rem;letter-spacing:.14em;
               text-transform:uppercase;color:rgba(255,255,255,.35);z-index:10}
  </style>
</head>
<body>
<div class="brand-tag"><?= htmlspecialchars($agencyName) ?></div>
<div class="stage" id="stage">
  <?php foreach ($slides as $i => $s):
    $type = $s['type'] ?? 'content';
  ?>
  <div class="slide <?= htmlspecialchars($type) ?> <?= $i === 0 ? 'active' : '' ?>" data-i="<?= $i ?>">
    <?php if ($type === 'cover'): ?>
      <p class="s-eyebrow"><?= htmlspecialchars($agencyName) ?> · Proposal</p>
      <h1 class="s-title"><?= htmlspecialchars($s['title'] ?? $p['title']) ?></h1>
      <?php if (!empty($s['subtitle'])): ?><p class="s-subtitle" style="margin:0 auto"><?= htmlspecialchars($s['subtitle']) ?></p><?php endif; ?>
      <?php if (!empty($s['bullets'])): ?>
        <ul class="s-bullets"><?php foreach ($s['bullets'] as $b): ?><li><?= htmlspecialchars($b) ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
      <?php if ($agencyLogo || $p['client_logo']): ?>
        <div class="s-logos">
          <?php if ($agencyLogo): ?><img src="<?= UPLOADS_URL . htmlspecialchars($agencyLogo) ?>"><?php endif; ?>
          <?php if ($p['client_logo']): ?><span style="color:var(--gray)">×</span><img src="<?= UPLOADS_URL . htmlspecialchars($p['client_logo']) ?>"><?php endif; ?>
        </div>
      <?php endif; ?>
    <?php elseif ($type === 'pricing'): ?>
      <p class="s-eyebrow">Investment</p>
      <h2 class="s-title"><?= htmlspecialchars($s['title'] ?? 'Investment Summary') ?></h2>
      <?php if (!empty($s['subtitle'])): ?><p class="s-subtitle"><?= htmlspecialchars($s['subtitle']) ?></p><?php endif; ?>
      <div class="s-price">$<?= number_format($once, 0) ?><?= $recur > 0 ? ' <small>+ $' . number_format($recur, 0) . '/yr</small>' : '' ?></div>
      <?php if (!empty($s['bullets'])): ?>
        <ul class="s-bullets"><?php foreach ($s['bullets'] as $b): ?><li><?= htmlspecialchars($b) ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
    <?php elseif ($type === 'closing'): ?>
      <p class="s-eyebrow">Next Steps</p>
      <h2 class="s-title"><?= htmlspecialchars($s['title'] ?? 'Let\'s Get Started') ?></h2>
      <?php if (!empty($s['subtitle'])): ?><p class="s-subtitle" style="margin:0 auto"><?= htmlspecialchars($s['subtitle']) ?></p><?php endif; ?>
      <?php if (!empty($s['bullets'])): ?>
        <ul class="s-bullets"><?php foreach ($s['bullets'] as $b): ?><li><?= htmlspecialchars($b) ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
      <p style="margin-top:1.6em;color:var(--accent);font-weight:700;font-size:clamp(.9rem,2.4vmin,1.3rem)">
        <?= htmlspecialchars($p['iww_phone']) ?> · <?= htmlspecialchars($p['iww_email']) ?>
      </p>
    <?php else: ?>
      <p class="s-eyebrow"><?= htmlspecialchars($p['title']) ?></p>
      <h2 class="s-title"><?= htmlspecialchars($s['title'] ?? '') ?></h2>
      <?php if (!empty($s['subtitle'])): ?><p class="s-subtitle"><?= htmlspecialchars($s['subtitle']) ?></p><?php endif; ?>
      <?php if (!empty($s['bullets'])): ?>
        <ul class="s-bullets"><?php foreach ($s['bullets'] as $b): ?><li><?= htmlspecialchars($b) ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>

<div class="hud">
  <button onclick="prev()">← Prev</button>
  <button onclick="next()">Next →</button>
  <span class="counter"><span id="cur">1</span> / <?= count($slides) ?></span>
  <span class="spacer"></span>
  <button onclick="toggleFullscreen()">⛶ Fullscreen</button>
  <a href="deck_pptx.php?slug=<?= urlencode($p['slug']) ?>">Download .pptx</a>
  <a href="view.php?slug=<?= urlencode($p['slug']) ?>">Full Proposal →</a>
</div>

<script>
const slides = document.querySelectorAll('.slide');
let cur = 0;
function show(i) {
  cur = Math.max(0, Math.min(slides.length - 1, i));
  slides.forEach((s, j) => s.classList.toggle('active', j === cur));
  document.getElementById('cur').textContent = cur + 1;
}
function next() { show(cur + 1); }
function prev() { show(cur - 1); }
document.addEventListener('keydown', e => {
  if (['ArrowRight',' ','PageDown','Enter'].includes(e.key)) { e.preventDefault(); next(); }
  if (['ArrowLeft','PageUp','Backspace'].includes(e.key))    { e.preventDefault(); prev(); }
  if (e.key === 'f') toggleFullscreen();
  if (e.key === 'Home') show(0);
  if (e.key === 'End')  show(slides.length - 1);
});
let touchX = null;
document.addEventListener('touchstart', e => touchX = e.touches[0].clientX);
document.addEventListener('touchend', e => {
  if (touchX === null) return;
  const dx = e.changedTouches[0].clientX - touchX;
  if (dx < -40) next(); if (dx > 40) prev();
  touchX = null;
});
document.addEventListener('click', e => {
  if (e.target.closest('.hud')) return;
  next();
});
function toggleFullscreen() {
  if (document.fullscreenElement) document.exitFullscreen();
  else document.documentElement.requestFullscreen();
}
</script>
</body></html>
