<?php
/**
 * IWW Proposals — admin AJAX API
 * Actions: reorder, duplicate, save_template, library_search, library_save,
 *          catalog_list, test_smtp, send_proposal, save_deck
 */
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_render.php';
require_once dirname(__DIR__) . '/_mailer.php';

requireAuth();
header('Content-Type: application/json');

$input  = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $_GET['action'] ?? ($input['action'] ?? '');

function out(array $a): never { echo json_encode($a); exit; }

// ── Drag-and-drop reorder ──────────────────────────────────────────────────
if ($action === 'reorder') {
    $proposalId = (int)($input['proposal_id'] ?? 0);
    $order      = $input['order'] ?? []; // [{id, parent_id|null}, ...] in display order
    if (!$proposalId || !is_array($order)) out(['ok'=>false,'error'=>'Bad request']);
    db()->beginTransaction();
    try {
        $n = 0;
        foreach ($order as $item) {
            q('UPDATE sections SET sort_order=?, parent_id=? WHERE id=? AND proposal_id=?',
              [$n++, !empty($item['parent_id']) ? (int)$item['parent_id'] : null,
               (int)$item['id'], $proposalId]);
        }
        q('UPDATE proposals SET updated_at=datetime("now") WHERE id=?', [$proposalId]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        out(['ok'=>false,'error'=>$e->getMessage()]);
    }
    out(['ok'=>true]);
}

// ── Duplicate proposal / save as template ─────────────────────────────────
if ($action === 'duplicate' || $action === 'save_template') {
    $srcId = (int)($input['proposal_id'] ?? 0);
    try {
        $newId = cloneProposal($srcId, trim($input['title'] ?? ''), $action === 'save_template', currentUserId());
        out(['ok'=>true,'id'=>$newId]);
    } catch (Throwable $e) {
        out(['ok'=>false,'error'=>$e->getMessage()]);
    }
}

// ── Library search ─────────────────────────────────────────────────────────
if ($action === 'library_search') {
    $qstr = trim($_GET['q'] ?? ($input['q'] ?? ''));
    $type = trim($_GET['type'] ?? ($input['type'] ?? ''));
    $sql  = 'SELECT * FROM library_items WHERE 1=1';
    $params = [];
    if ($type)  { $sql .= ' AND type=?'; $params[] = $type; }
    if ($qstr)  {
        $sql .= ' AND (title LIKE ? OR keywords LIKE ? OR content LIKE ?)';
        $like = "%$qstr%";
        array_push($params, $like, $like, $like);
    }
    $sql .= ' ORDER BY created_at DESC LIMIT 60';
    $items = rows($sql, $params);
    foreach ($items as &$it) {
        $it['url'] = $it['filename'] ? UPLOADS_URL . $it['filename'] : '';
        $it['preview'] = mb_substr(strip_tags($it['content']), 0, 160);
    }
    out(['ok'=>true,'items'=>$items]);
}

// ── Save to library ────────────────────────────────────────────────────────
if ($action === 'library_save') {
    $title = trim($input['title'] ?? '');
    if (!$title) out(['ok'=>false,'error'=>'Title required']);
    q('INSERT INTO library_items (type,title,keywords,category,content,filename,created_by) VALUES (?,?,?,?,?,?,?)',
      [$input['type'] ?? 'text', $title, trim($input['keywords'] ?? ''),
       trim($input['category'] ?? ''), $input['content'] ?? '',
       trim($input['filename'] ?? ''), currentUserId()]);
    out(['ok'=>true,'id'=>insertId()]);
}

// ── Catalog list (for "Add from Catalog" picker) ──────────────────────────
if ($action === 'catalog_list') {
    $items = rows('SELECT * FROM catalog_items WHERE active=1 ORDER BY category, name');
    out(['ok'=>true,'items'=>$items]);
}

// ── SMTP test ──────────────────────────────────────────────────────────────
if ($action === 'test_smtp') {
    $to = currentUser()['email'] ?: config_get('agency_email', 'sites@industrialwebworks.net');
    $r  = sendMail($to, 'IWW Proposals — SMTP test',
        emailTemplate('SMTP is working!', '<p>This test email confirms your SMTP settings are correct.</p>'),
        'This test email confirms your SMTP settings are correct.');
    out($r['ok'] ? ['ok'=>true,'to'=>$to] : ['ok'=>false,'error'=>$r['error']]);
}

// ── Send proposal to client ────────────────────────────────────────────────
if ($action === 'send_proposal') {
    $proposalId = (int)($input['proposal_id'] ?? 0);
    $p = row('SELECT * FROM proposals WHERE id=?', [$proposalId]);
    if (!$p) out(['ok'=>false,'error'=>'Proposal not found']);

    $to      = trim($input['to'] ?? $p['client_email']);
    $subject = trim($input['subject'] ?? '');
    $cover   = trim($input['cover_letter'] ?? '');
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) out(['ok'=>false,'error'=>'Valid recipient email required']);
    if (!$subject) out(['ok'=>false,'error'=>'Subject required']);

    // Resolve merge variables
    $subject = renderVars($subject, $p);
    $cover   = renderVars($cover, $p);
    $url     = PROPOSALS_URL . '/view.php?slug=' . $p['slug'];

    $coverHtml = renderBodyHtml($cover);
    $html = emailTemplate($p['title'], $coverHtml, 'View Your Proposal →', $url);
    $r = sendMail($to, $subject, $html, $cover . "\n\nView your proposal: $url");
    if (!$r['ok']) out(['ok'=>false,'error'=>$r['error']]);

    q('INSERT INTO proposal_sends (proposal_id,sent_by,to_email,subject,cover_letter) VALUES (?,?,?,?,?)',
      [$proposalId, currentUserId(), $to, $subject, $cover]);
    if ($p['status'] === 'draft') {
        q('UPDATE proposals SET status="sent", updated_at=datetime("now") WHERE id=?', [$proposalId]);
    }
    out(['ok'=>true,'to'=>$to]);
}

// ── Save deck (manual edits from the Slide Deck tab) ──────────────────────
if ($action === 'save_deck') {
    $proposalId = (int)($input['proposal_id'] ?? 0);
    $slides     = $input['slides'] ?? [];
    if (!$proposalId || !is_array($slides)) out(['ok'=>false,'error'=>'Bad request']);
    $existing = row('SELECT id FROM proposal_decks WHERE proposal_id=?', [$proposalId]);
    if ($existing) {
        q('UPDATE proposal_decks SET slides_json=?, updated_at=datetime("now") WHERE proposal_id=?',
          [json_encode($slides), $proposalId]);
    } else {
        q('INSERT INTO proposal_decks (proposal_id,slides_json) VALUES (?,?)', [$proposalId, json_encode($slides)]);
    }
    out(['ok'=>true]);
}

out(['ok'=>false,'error'=>'Unknown action']);
