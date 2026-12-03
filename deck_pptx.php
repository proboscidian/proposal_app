<?php
/**
 * IWW Proposals — PowerPoint (.pptx) export of the slide deck
 * /proposals/deck_pptx.php?slug=my-proposal
 */
require_once __DIR__ . '/_db.php';
require_once __DIR__ . '/_config.php';
require_once __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\IOFactory;
use PhpOffice\PhpPresentation\Style\Color;
use PhpOffice\PhpPresentation\Style\Alignment;
use PhpOffice\PhpPresentation\Style\Fill;
use PhpOffice\PhpPresentation\DocumentLayout;

$slug = trim($_GET['slug'] ?? '');
$p    = $slug ? row('SELECT * FROM proposals WHERE slug=?', [$slug]) : null;
if (!$p) { http_response_code(404); die('Proposal not found'); }

if ($p['password']) {
    session_start();
    if (empty($_SESSION['prop_pw_' . $p['id']])) {
        header('Location: view.php?slug=' . urlencode($slug));
        exit;
    }
}

$deck   = row('SELECT * FROM proposal_decks WHERE proposal_id=?', [$p['id']]);
$slides = $deck ? (json_decode($deck['slides_json'], true) ?: []) : [];
if (!$slides) { die('No slide deck yet — generate one in the proposal editor first.'); }

$th = themes()[$p['theme']] ?? themes()['ocean'];
// Colors as ARGB (strip #, prepend FF)
$bgColor     = 'FF' . strtoupper(ltrim($th['bg'], '#'));
$accentColor = 'FF' . strtoupper(ltrim($th['accent'], '#'));
$whiteColor  = 'FFFFFFFF';
$lightColor  = 'FFE2E8F0';
$grayColor   = 'FF9CA3AF';

$agencyName = $p['iww_name'] ?: config_get('agency_name', 'Industrial Web Works');

// Pricing totals for the pricing slide
$pricing = rows('SELECT * FROM pricing_items WHERE proposal_id=? ORDER BY sort_order', [$p['id']]);
$once = 0; $recur = 0;
foreach ($pricing as $it) {
    $line = (float)$it['unit_price'] * (float)($it['qty'] ?: 1);
    if (!$it['is_optional'] || $it['is_selected_default']) {
        if ($it['recur'] === 'once') $once += $line; else $recur += $line;
    }
}

$ppt = new PhpPresentation();
$ppt->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);
$ppt->getDocumentProperties()
    ->setCreator($agencyName)
    ->setTitle($p['title'])
    ->setSubject('Proposal Presentation');

// 16:9 layout is 960x540 pt
const SW = 960; const SH = 540;

$first = true;
foreach ($slides as $idx => $s) {
    $slide = $first ? $ppt->getActiveSlide() : $ppt->createSlide();
    $first = false;
    $type  = $s['type'] ?? 'content';

    // Background fill
    $bgStyle = new \PhpOffice\PhpPresentation\Slide\Background\Color();
    $bgStyle->setColor(new Color($bgColor));
    $slide->setBackground($bgStyle);

    $isCenter = in_array($type, ['cover', 'closing']);

    // Eyebrow
    $eyebrowText = match ($type) {
        'cover'   => strtoupper($agencyName . '  ·  PROPOSAL'),
        'pricing' => 'INVESTMENT',
        'closing' => 'NEXT STEPS',
        default   => strtoupper(mb_substr($p['title'], 0, 60)),
    };
    $shape = $slide->createRichTextShape()
        ->setHeight(28)->setWidth(SW - 120)->setOffsetX(60)->setOffsetY($isCenter ? 110 : 56);
    $shape->getActiveParagraph()->getAlignment()
        ->setHorizontal($isCenter ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT);
    $run = $shape->createTextRun($eyebrowText);
    $run->getFont()->setBold(true)->setSize(11)->setColor(new Color($accentColor))->setName('Segoe UI');

    // Title
    $titleY = $isCenter ? 150 : 92;
    $shape = $slide->createRichTextShape()
        ->setHeight(110)->setWidth(SW - 120)->setOffsetX(60)->setOffsetY($titleY);
    $shape->getActiveParagraph()->getAlignment()
        ->setHorizontal($isCenter ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT);
    $run = $shape->createTextRun($s['title'] ?? '');
    $run->getFont()->setBold(true)->setSize($type === 'cover' ? 40 : 32)->setColor(new Color($whiteColor))->setName('Segoe UI');

    $y = $titleY + ($type === 'cover' ? 105 : 80);

    // Subtitle
    if (!empty($s['subtitle'])) {
        $shape = $slide->createRichTextShape()
            ->setHeight(50)->setWidth(SW - 160)->setOffsetX(80)->setOffsetY($y);
        $shape->getActiveParagraph()->getAlignment()
            ->setHorizontal($isCenter ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT);
        $run = $shape->createTextRun($s['subtitle']);
        $run->getFont()->setSize(16)->setColor(new Color($lightColor))->setName('Segoe UI');
        $y += 54;
    }

    // Pricing figure
    if ($type === 'pricing') {
        $priceText = '$' . number_format($once, 0) . ($recur > 0 ? '  +  $' . number_format($recur, 0) . '/yr' : '');
        $shape = $slide->createRichTextShape()
            ->setHeight(78)->setWidth(SW - 120)->setOffsetX(60)->setOffsetY($y);
        $run = $shape->createTextRun($priceText);
        $run->getFont()->setBold(true)->setSize(44)->setColor(new Color($accentColor))->setName('Segoe UI');
        $y += 90;
    }

    // Bullets
    if (!empty($s['bullets'])) {
        $shape = $slide->createRichTextShape()
            ->setHeight(SH - $y - 50)->setWidth(SW - 160)->setOffsetX(80)->setOffsetY($y);
        $firstB = true;
        foreach ($s['bullets'] as $b) {
            $para = $firstB ? $shape->getActiveParagraph() : $shape->createParagraph();
            $firstB = false;
            $para->getAlignment()
                 ->setHorizontal($isCenter ? Alignment::HORIZONTAL_CENTER : Alignment::HORIZONTAL_LEFT);
            $runB = $para->createTextRun(($isCenter ? '' : '▸  ') . $b);
            $runB->getFont()->setSize(16)->setColor(new Color($lightColor))->setName('Segoe UI');
        }
    }

    // Closing contact line
    if ($type === 'closing') {
        $shape = $slide->createRichTextShape()
            ->setHeight(32)->setWidth(SW - 120)->setOffsetX(60)->setOffsetY(SH - 80);
        $shape->getActiveParagraph()->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $run = $shape->createTextRun($p['iww_phone'] . '  ·  ' . $p['iww_email']);
        $run->getFont()->setBold(true)->setSize(14)->setColor(new Color($accentColor))->setName('Segoe UI');
    }

    // Footer page tag (skip cover)
    if ($type !== 'cover') {
        $shape = $slide->createRichTextShape()
            ->setHeight(20)->setWidth(300)->setOffsetX(60)->setOffsetY(SH - 34);
        $run = $shape->createTextRun($agencyName . '  —  ' . ($idx + 1));
        $run->getFont()->setSize(9)->setColor(new Color($grayColor))->setName('Segoe UI');
    }
}

$filename = preg_replace('/[^a-z0-9\-]+/i', '-', $p['title']) . '-deck.pptx';
header('Content-Type: application/vnd.openxmlformats-officedocument.presentationml.presentation');
header('Content-Disposition: attachment; filename="' . $filename . '"');
$writer = IOFactory::createWriter($ppt, 'PowerPoint2007');
$writer->save('php://output');
