<?php
/**
 * IWW Proposals — rendering helpers: merge variables, body text, proposal cloning.
 */
require_once __DIR__ . '/_db.php';
require_once __DIR__ . '/_config.php';

/**
 * Replace {{merge_variables}} in a text string using proposal context.
 */
function renderVars(string $text, array $p, array $extra = []): string {
    $pricing = $extra['pricing'] ?? rows('SELECT * FROM pricing_items WHERE proposal_id=? ORDER BY sort_order', [$p['id'] ?? 0]);
    $once = 0; $recur = 0;
    foreach ($pricing as $it) {
        $line = (float)$it['unit_price'] * (float)($it['qty'] ?: 1);
        if (($it['recur'] ?? 'once') === 'once') $once += $line; else $recur += $line;
    }
    $creator = null;
    if (!empty($p['created_by'])) $creator = row('SELECT * FROM users WHERE id=?', [$p['created_by']]);

    $vars = [
        '{{client_name}}'     => $p['client_name']  ?? '',
        '{{client_company}}'  => $p['client_co']    ?? '',
        '{{client_email}}'    => $p['client_email'] ?? '',
        '{{proposal_title}}'  => $p['title']        ?? '',
        '{{total_once}}'      => '$' . number_format($once, 0),
        '{{total_recurring}}' => '$' . number_format($recur, 0),
        '{{creator_name}}'    => $creator['name']  ?? ($p['iww_name']  ?? ''),
        '{{creator_email}}'   => $creator['email'] ?? ($p['iww_email'] ?? ''),
        '{{creator_phone}}'   => $creator['phone'] ?? ($p['iww_phone'] ?? ''),
        '{{agency_name}}'     => config_get('agency_name',  $p['iww_name']  ?? 'Industrial Web Works'),
        '{{agency_email}}'    => config_get('agency_email', $p['iww_email'] ?? ''),
        '{{agency_phone}}'    => config_get('agency_phone', $p['iww_phone'] ?? ''),
        '{{date}}'            => date('F j, Y'),
        '{{proposal_url}}'    => PROPOSALS_URL . '/view.php?slug=' . ($p['slug'] ?? ''),
    ];
    foreach ($extra as $k => $v) {
        if (is_string($v)) $vars['{{' . $k . '}}'] = $v;
    }
    return strtr($text, $vars);
}

/**
 * Render body text to HTML: blank line = paragraph, lines starting with • or - = bullets.
 */
function renderBodyHtml(string $text): string {
    $text = trim($text);
    if (!$text) return '';
    $html = '';
    foreach (preg_split("/\n\s*\n/", $text) as $block) {
        $block = trim($block);
        if (!$block) continue;
        $lines  = explode("\n", $block);
        $isList = count(array_filter($lines, fn($l) => preg_match('/^\s*[•\-]\s+/u', $l))) > 0;
        if ($isList) {
            $html .= '<ul>';
            foreach ($lines as $l) {
                $l = preg_replace('/^\s*[•\-]\s+/u', '', trim($l));
                if ($l) $html .= '<li>' . htmlspecialchars($l) . '</li>';
            }
            $html .= '</ul>';
        } else {
            $html .= '<p>' . nl2br(htmlspecialchars($block)) . '</p>';
        }
    }
    return $html;
}

/**
 * Deep-copy a proposal (sections incl. hierarchy, pricing items).
 * Returns new proposal id.
 */
function cloneProposal(int $srcId, string $newTitle = '', bool $asTemplate = false, int $createdBy = 0): int {
    $src = row('SELECT * FROM proposals WHERE id=?', [$srcId]);
    if (!$src) throw new RuntimeException('Source proposal not found');

    $title = $newTitle ?: ($src['title'] . ($asTemplate ? ' (Template)' : ' (Copy)'));
    $slug  = makeSlug($title);

    q('INSERT INTO proposals (slug,title,subtitle,client_name,client_co,client_email,status,theme,password,
         iww_name,iww_email,iww_phone,created_by,client_id,client_logo,is_template,payment_url,webhook_url,source_url)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [$slug, $title, $src['subtitle'],
       $asTemplate ? '' : $src['client_name'],
       $asTemplate ? '' : $src['client_co'],
       $asTemplate ? '' : $src['client_email'],
       'draft', $src['theme'], '',
       $src['iww_name'], $src['iww_email'], $src['iww_phone'],
       $createdBy ?: $src['created_by'],
       $asTemplate ? null : $src['client_id'],
       $asTemplate ? '' : $src['client_logo'],
       $asTemplate ? 1 : 0,
       $src['payment_url'], $src['webhook_url'],
       $asTemplate ? '' : $src['source_url']]);
    $newId = insertId();

    // Copy sections preserving parent/child links
    $secs   = rows('SELECT * FROM sections WHERE proposal_id=? ORDER BY sort_order', [$srcId]);
    $idMap  = [];
    foreach ($secs as $s) {
        q('INSERT INTO sections (proposal_id,type,parent_id,sort_order,heading,body,data) VALUES (?,?,?,?,?,?,?)',
          [$newId, $s['type'], null, $s['sort_order'], $s['heading'], $s['body'], $s['data']]);
        $idMap[$s['id']] = insertId();
    }
    // Second pass: fix parent_id references
    foreach ($secs as $s) {
        if ($s['parent_id'] && isset($idMap[$s['parent_id']], $idMap[$s['id']])) {
            q('UPDATE sections SET parent_id=? WHERE id=?', [$idMap[$s['parent_id']], $idMap[$s['id']]]);
        }
    }

    // Copy pricing
    foreach (rows('SELECT * FROM pricing_items WHERE proposal_id=? ORDER BY sort_order', [$srcId]) as $it) {
        q('INSERT INTO pricing_items (proposal_id,name,description,qty,unit_price,recur,sort_order,
             catalog_item_id,unit_label,is_optional,is_selected_default)
           VALUES (?,?,?,?,?,?,?,?,?,?,?)',
          [$newId, $it['name'], $it['description'], $it['qty'], $it['unit_price'], $it['recur'],
           $it['sort_order'], $it['catalog_item_id'], $it['unit_label'], $it['is_optional'], $it['is_selected_default']]);
    }
    return $newId;
}
