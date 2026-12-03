<?php
/**
 * IWW Proposals — AI endpoints (JSON)
 * Actions: test_provider, analyze_url, suggest_section, generate_intro, generate_deck
 */
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_llm.php';
require_once dirname(__DIR__) . '/_scraper.php';

requireAuth();
header('Content-Type: application/json');
set_time_limit(180);

$input  = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $input['action'] ?? ($_GET['action'] ?? '');

// Optional per-request model choice from the editor picker
if (!empty($input['provider_id'])) {
    $ov = ['provider_id' => (int)$input['provider_id']];
    $m  = trim((string)($input['model'] ?? ''));
    if ($m !== '' && preg_match('#^[A-Za-z0-9._:/\-]{1,120}$#', $m)) $ov['model'] = $m;
    $GLOBALS['LLM_OVERRIDE'] = $ov;
}

function out(array $a): never { echo json_encode($a); exit; }

// ── Test provider ──────────────────────────────────────────────────────────
if ($action === 'test_provider') {
    $r = llm_test(
        $input['provider'] ?? 'anthropic',
        trim($input['api_key'] ?? ''),
        trim($input['model'] ?? ''),
        trim($input['base_url'] ?? '')
    );
    out($r['ok'] ? ['ok'=>true,'reply'=>trim($r['text'])] : ['ok'=>false,'error'=>$r['error']]);
}

// ── URL analysis → Challenge + Solution sections ──────────────────────────
if ($action === 'analyze_url') {
    $proposalId = (int)($input['proposal_id'] ?? 0);
    $p = row('SELECT * FROM proposals WHERE id=?', [$proposalId]);
    if (!$p) out(['ok'=>false,'error'=>'Proposal not found']);

    $url = scraper_validate_url($input['url'] ?? '');
    if (!$url) out(['ok'=>false,'error'=>'Invalid or unreachable URL']);

    $site = scraper_fetch($url);
    if (!$site['ok']) out(['ok'=>false,'error'=>$site['error']]);

    $extraFocus = trim($input['focus'] ?? '');

    $system = 'You are a senior web strategy consultant at a web design agency. You analyze client websites '
            . 'and produce specific, factual, constructive assessments. You write in confident, plain English. '
            . 'You always respond with valid JSON only — no markdown, no commentary.';

    $user = "Analyze this website for a redesign proposal.\n\n"
          . "URL: $url\n"
          . "Page title: {$site['title']}\n"
          . "Meta description: {$site['description']}\n"
          . "Navigation: " . implode(' | ', array_slice($site['nav'], 0, 20)) . "\n"
          . "Headings:\n" . implode("\n", array_slice($site['headings'], 0, 25)) . "\n\n"
          . "Page text (truncated):\n{$site['text']}\n\n"
          . ($extraFocus ? "The proposal creator wants special focus on: $extraFocus\n\n" : '')
          . "Client: {$p['client_name']} / {$p['client_co']}\n\n"
          . "Return JSON with EXACTLY this shape:\n"
          . '{
  "challenge_summary": "2-3 sentence overview of the core problems with the current site",
  "challenge_points": [
    {"title": "Short problem title", "detail": "One sentence explaining the problem and its business impact"}
  ],
  "solution_summary": "2-3 sentence overview of the proposed redesign approach",
  "solution_pages": [
    {
      "heading": "Page/workstream name (e.g. Modern Homepage Redesign)",
      "intro": "1-2 sentence intro for this part of the solution",
      "cards": [
        {"icon": "one relevant emoji", "title": "Feature title", "detail": "One sentence benefit"}
      ]
    }
  ]
}' . "\n\nProvide 3-6 challenge_points, 2-4 solution_pages, each with 2-4 cards. Be specific to THIS site — reference actual content, navigation, and gaps you observed.";

    $r = llm_json($system, $user, ['max_tokens'=>4096]);
    if (!$r['ok']) out(['ok'=>false,'error'=>$r['error']]);
    $d = $r['data'];

    // Capture screenshots (non-fatal if Chrome fails)
    $shots = scraper_screenshots($url, $proposalId);

    // ── Write into sections ────────────────────────────────────────────
    db()->beginTransaction();
    try {
        // Challenge → existing problem section or create one
        $probSec = row('SELECT * FROM sections WHERE proposal_id=? AND type="problem" ORDER BY sort_order LIMIT 1', [$proposalId]);
        $points  = [];
        foreach (($d['challenge_points'] ?? []) as $cp) {
            $points[] = ($cp['title'] ?? '') . ' | ' . ($cp['detail'] ?? '');
        }
        $probData = json_encode(['points' => implode("\n", $points)]);
        if ($probSec) {
            q('UPDATE sections SET body=?, data=? WHERE id=?',
              [$d['challenge_summary'] ?? '', $probData, $probSec['id']]);
        } else {
            $maxOrd = row('SELECT MAX(sort_order) m FROM sections WHERE proposal_id=?', [$proposalId])['m'] ?? 0;
            q('INSERT INTO sections (proposal_id,type,heading,body,data,sort_order) VALUES (?,?,?,?,?,?)',
              [$proposalId, 'problem', 'The Challenge', $d['challenge_summary'] ?? '', $probData, $maxOrd+1]);
        }

        // Solution parent section
        $solSec = row('SELECT * FROM sections WHERE proposal_id=? AND type="solution" ORDER BY sort_order LIMIT 1', [$proposalId]);
        if ($solSec) {
            q('UPDATE sections SET body=? WHERE id=?', [$d['solution_summary'] ?? '', $solSec['id']]);
            $solId  = (int)$solSec['id'];
            $solOrd = (int)$solSec['sort_order'];
        } else {
            $maxOrd = row('SELECT MAX(sort_order) m FROM sections WHERE proposal_id=?', [$proposalId])['m'] ?? 0;
            q('INSERT INTO sections (proposal_id,type,heading,body,sort_order) VALUES (?,?,?,?,?)',
              [$proposalId, 'solution', 'Our Solution', $d['solution_summary'] ?? '', $maxOrd+1]);
            $solId  = insertId();
            $solOrd = $maxOrd+1;
        }

        // Replace existing solution sub-pages generated earlier
        q('DELETE FROM sections WHERE proposal_id=? AND type="solution_page" AND parent_id=?', [$proposalId, $solId]);
        $n = 1;
        foreach (($d['solution_pages'] ?? []) as $sp) {
            $cards = [];
            foreach (($sp['cards'] ?? []) as $c) {
                $cards[] = ($c['icon'] ?? '✅') . ' | ' . ($c['title'] ?? '') . ' | ' . ($c['detail'] ?? '');
            }
            q('INSERT INTO sections (proposal_id,type,parent_id,heading,body,data,sort_order) VALUES (?,?,?,?,?,?,?)',
              [$proposalId, 'solution_page', $solId, $sp['heading'] ?? "Solution $n",
               $sp['intro'] ?? '', json_encode(['cards'=>implode("\n", $cards)]), $solOrd * 100 + $n]);
            $n++;
        }

        // Save source URL on the proposal
        q('UPDATE proposals SET source_url=?, updated_at=datetime("now") WHERE id=?', [$url, $proposalId]);

        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        out(['ok'=>false,'error'=>'DB error: ' . $e->getMessage()]);
    }

    out([
        'ok'            => true,
        'challenges'    => count($d['challenge_points'] ?? []),
        'pages'         => count($d['solution_pages'] ?? []),
        'screenshots'   => count($shots),
    ]);
}

// ── Per-section content suggestion ─────────────────────────────────────────
if ($action === 'suggest_section') {
    $type  = $input['type'] ?? 'text';
    $rough = trim($input['text'] ?? '');
    $ctx   = $input['context'] ?? [];
    if (!$rough) out(['ok'=>false,'error'=>'Write some rough notes first, then click Suggest.']);

    $ctxStr = '';
    if (!empty($ctx['title']))   $ctxStr .= "Proposal: {$ctx['title']}\n";
    if (!empty($ctx['client']))  $ctxStr .= "Client: {$ctx['client']}\n";
    if (!empty($ctx['heading'])) $ctxStr .= "Section heading: {$ctx['heading']}\n";

    $system = 'You are a professional B2B proposal writer for a web design agency. '
            . 'Confident, specific, client-benefit focused. Respond with valid JSON only.';

    $formats = [
        'hero'          => '{"heading":"6-10 word punchy headline","subtitle":"one 15-25 word sentence","body":"2-3 sentence intro paragraph"}',
        'problem'       => '{"body":"2-3 sentence problem overview","points":"3-5 lines, each formatted as: Title | one-sentence detail, separated by \\n"}',
        'solution'      => '{"body":"2-3 sentence solution overview","cards":"3-5 lines, each formatted as: emoji | Title | one-sentence benefit, separated by \\n"}',
        'solution_page' => '{"heading":"concise page heading","body":"1-2 sentence intro","cards":"2-4 lines, each formatted as: emoji | Title | one-sentence benefit, separated by \\n"}',
        'pricing'       => '{"body":"2-3 sentence value-focused pricing note"}',
        'callout'       => '{"body":"one powerful 15-30 word callout sentence"}',
        'cta'           => '{"body":"3-4 sentence warm, confident closing paragraph"}',
        'executive_summary' => '{"body":"3-4 paragraph executive summary, paragraphs separated by \\n\\n"}',
        'text'          => '{"heading":"optional improved heading","body":"polished 2-3 paragraph copy; bullet lines may start with • "}',
    ];
    $format = $formats[$type] ?? $formats['text'];

    $user = "$ctxStr\nThe proposal creator wrote these rough notes for a '$type' section:\n---\n$rough\n---\n\n"
          . "Rewrite as polished proposal content. Return JSON exactly matching: $format";

    $r = llm_json($system, $user, ['max_tokens'=>2048]);
    if (!$r['ok']) out(['ok'=>false,'error'=>$r['error']]);
    out(['ok'=>true,'result'=>$r['data']]);
}

// ── Table of Contents + Executive Summary ─────────────────────────────────
if ($action === 'generate_intro') {
    $proposalId = (int)($input['proposal_id'] ?? 0);
    $p = row('SELECT * FROM proposals WHERE id=?', [$proposalId]);
    if (!$p) out(['ok'=>false,'error'=>'Proposal not found']);

    $sections = rows('SELECT * FROM sections WHERE proposal_id=? ORDER BY sort_order', [$proposalId]);
    $pricing  = rows('SELECT * FROM pricing_items WHERE proposal_id=? ORDER BY sort_order', [$proposalId]);

    // Build a digest of the proposal for the LLM
    $digest = "Title: {$p['title']}\nSubtitle: {$p['subtitle']}\nClient: {$p['client_name']} ({$p['client_co']})\n\nSections:\n";
    foreach ($sections as $s) {
        if (in_array($s['type'], ['toc','executive_summary'])) continue;
        $digest .= strtoupper($s['type']) . ': ' . $s['heading'] . "\n";
        if ($s['body']) $digest .= '  ' . mb_substr($s['body'], 0, 400) . "\n";
        $d = json_decode($s['data'] ?: '{}', true) ?: [];
        foreach (['points','cards'] as $k) {
            if (!empty($d[$k])) $digest .= '  ' . str_replace("\n", "\n  ", mb_substr($d[$k], 0, 500)) . "\n";
        }
    }
    $once = 0; $recur = 0;
    foreach ($pricing as $it) {
        $line = (float)$it['unit_price'] * (float)($it['qty'] ?: 1);
        if ($it['recur'] === 'once') $once += $line; else $recur += $line;
    }
    if ($once)  $digest .= "\nOne-time investment: \$" . number_format($once, 0);
    if ($recur) $digest .= "\nRecurring investment: \$" . number_format($recur, 0) . "/yr";

    $system = 'You are a professional B2B proposal writer. Respond with valid JSON only.';
    $user = "Here is a complete web design proposal:\n\n$digest\n\n"
          . "Write an executive summary for the start of this proposal. Return JSON exactly:\n"
          . '{"executive_summary":"3-4 short paragraphs separated by \n\n — summarize the opportunity, the core challenges, the proposed solution, and the expected outcome. Mention the investment only if it strengthens the pitch."}';

    $r = llm_json($system, $user, ['max_tokens'=>2048]);
    if (!$r['ok']) out(['ok'=>false,'error'=>$r['error']]);
    $summary = $r['data']['executive_summary'] ?? '';

    db()->beginTransaction();
    try {
        // Position both right after hero (hero is usually sort_order 0)
        $hero    = row('SELECT * FROM sections WHERE proposal_id=? AND type="hero" ORDER BY sort_order LIMIT 1', [$proposalId]);
        $baseOrd = $hero ? (int)$hero['sort_order'] : -1;

        // Shift all sections after hero by +2 to make room (only if creating new)
        $tocSec = row('SELECT * FROM sections WHERE proposal_id=? AND type="toc" LIMIT 1', [$proposalId]);
        $sumSec = row('SELECT * FROM sections WHERE proposal_id=? AND type="executive_summary" LIMIT 1', [$proposalId]);

        if (!$tocSec || !$sumSec) {
            q('UPDATE sections SET sort_order = sort_order + 2 WHERE proposal_id=? AND sort_order > ?',
              [$proposalId, $baseOrd]);
        }

        // TOC content is auto-generated at render time; store placeholder
        if ($tocSec) {
            q('UPDATE sections SET heading=? WHERE id=?', ['Table of Contents', $tocSec['id']]);
        } else {
            q('INSERT INTO sections (proposal_id,type,heading,sort_order) VALUES (?,?,?,?)',
              [$proposalId, 'toc', 'Table of Contents', $baseOrd + 1]);
        }

        if ($sumSec) {
            q('UPDATE sections SET body=? WHERE id=?', [$summary, $sumSec['id']]);
        } else {
            q('INSERT INTO sections (proposal_id,type,heading,body,sort_order) VALUES (?,?,?,?,?)',
              [$proposalId, 'executive_summary', 'Executive Summary', $summary, $baseOrd + 2]);
        }
        q('UPDATE proposals SET updated_at=datetime("now") WHERE id=?', [$proposalId]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        out(['ok'=>false,'error'=>'DB error: ' . $e->getMessage()]);
    }
    out(['ok'=>true]);
}

// ── Slide deck generation ──────────────────────────────────────────────────
if ($action === 'generate_deck') {
    $proposalId = (int)($input['proposal_id'] ?? 0);
    $p = row('SELECT * FROM proposals WHERE id=?', [$proposalId]);
    if (!$p) out(['ok'=>false,'error'=>'Proposal not found']);

    $sections = rows('SELECT * FROM sections WHERE proposal_id=? ORDER BY sort_order', [$proposalId]);
    $pricing  = rows('SELECT * FROM pricing_items WHERE proposal_id=? ORDER BY sort_order', [$proposalId]);

    $digest = "Title: {$p['title']}\nSubtitle: {$p['subtitle']}\nClient: {$p['client_name']} ({$p['client_co']})\n\n";
    foreach ($sections as $s) {
        if ($s['type'] === 'toc') continue;
        $digest .= strtoupper($s['type']) . ': ' . $s['heading'] . "\n";
        if ($s['body']) $digest .= '  ' . mb_substr($s['body'], 0, 350) . "\n";
        $d = json_decode($s['data'] ?: '{}', true) ?: [];
        foreach (['points','cards'] as $k) {
            if (!empty($d[$k])) $digest .= '  ' . str_replace("\n", "\n  ", mb_substr($d[$k], 0, 400)) . "\n";
        }
    }
    $once = 0; $recur = 0;
    foreach ($pricing as $it) {
        $line = (float)$it['unit_price'] * (float)($it['qty'] ?: 1);
        if ($it['recur'] === 'once') $once += $line; else $recur += $line;
    }
    $digest .= "\nPricing lines:\n";
    foreach ($pricing as $it) $digest .= "- {$it['name']}: \$" . number_format((float)$it['unit_price'],0) . " ({$it['recur']})" . ($it['is_optional'] ? ' [optional]' : '') . "\n";
    if ($once)  $digest .= "One-time total: \$" . number_format($once, 0) . "\n";
    if ($recur) $digest .= "Recurring total: \$" . number_format($recur, 0) . "/yr\n";

    $system = 'You create concise, punchy sales presentation decks from proposals. '
            . 'Slides must be scannable: short titles, max 5 bullets, max 12 words per bullet. '
            . 'Respond with valid JSON only.';
    $user = "Create a slide deck from this proposal:\n\n$digest\n\n"
          . "Return JSON exactly:\n"
          . '{"slides":[{"type":"cover|content|pricing|closing","title":"slide title","subtitle":"optional subtitle or empty string","bullets":["bullet 1","bullet 2"]}]}'
          . "\n\n6-10 slides total: cover slide, overview/summary, challenges, one per solution area, investment summary (pricing type), next steps (closing type).";

    $r = llm_json($system, $user, ['max_tokens'=>3072]);
    if (!$r['ok']) out(['ok'=>false,'error'=>$r['error']]);
    $slides = $r['data']['slides'] ?? [];
    if (!$slides) out(['ok'=>false,'error'=>'LLM returned no slides']);

    $existing = row('SELECT id FROM proposal_decks WHERE proposal_id=?', [$proposalId]);
    if ($existing) {
        q('UPDATE proposal_decks SET slides_json=?, updated_at=datetime("now") WHERE proposal_id=?',
          [json_encode($slides), $proposalId]);
    } else {
        q('INSERT INTO proposal_decks (proposal_id,slides_json) VALUES (?,?)',
          [$proposalId, json_encode($slides)]);
    }
    out(['ok'=>true,'count'=>count($slides)]);
}

out(['ok'=>false,'error'=>'Unknown action']);
