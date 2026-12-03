<?php
/**
 * IWW Proposals — website scraper + headless Chrome screenshots
 * Used by the URL Analyzer to feed site content to the LLM.
 */
require_once __DIR__ . '/_db.php';

const CHROME_BIN = '/usr/bin/google-chrome';

/**
 * Validate a URL for fetching: http(s) only, public IPs only (SSRF guard).
 * Returns normalized URL or null.
 */
function scraper_validate_url(string $url): ?string {
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
    $parts = parse_url($url);
    if (!$parts || empty($parts['host'])) return null;
    $host = $parts['host'];

    // Resolve and check against private ranges
    $ips = gethostbynamel($host) ?: [];
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
    if (!$ips) return null;
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null; // private/reserved IP — reject
        }
    }
    return $url;
}


/**
 * Hairpin-NAT workaround. On this host (Azure) the server cannot reach its OWN public IP,
 * so sites hosted on this same server (e.g. client sites in Plesk) refuse connections when
 * fetched by hostname. If the URL's host resolves to this server's public IP, return the
 * server's private IP to connect to instead (Host header/SNI stay the same). Else null.
 */
function scraper_server_ips(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $file = __DIR__ . '/data/cache/server_ips.json';
    if (is_file($file) && filemtime($file) > time() - 86400) {
        $d = json_decode(file_get_contents($file), true);
        if (!empty($d['public']) && !empty($d['private'])) return $cache = $d;
    }
    $private = null;
    foreach (preg_split('/\s+/', trim((string)@shell_exec('hostname -I 2>/dev/null'))) as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !str_starts_with($ip, '127.') && !str_starts_with($ip, '172.17.')) { $private = $ip; break; }
    }
    $public = null;
    $ch = curl_init('https://api.ipify.org');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>5]);
    $r = trim((string)curl_exec($ch)); curl_close($ch);
    if (filter_var($r, FILTER_VALIDATE_IP)) $public = $r;
    $cache = ['public'=>$public, 'private'=>$private];
    if ($public && $private) {
        @mkdir(dirname($file), 0775, true);
        @file_put_contents($file, json_encode($cache));
    }
    return $cache;
}

function scraper_local_ip_for(string $url): ?string {
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) return null;
    $ips = gethostbynamel($host) ?: [];
    $srv = scraper_server_ips();
    if ($srv['public'] && $srv['private'] && in_array($srv['public'], $ips, true)) return $srv['private'];
    return null;
}

/** Hostnames to remap for a URL (host plus its www/non-www twin, which sites commonly redirect between). */
function scraper_host_variants(string $host): array {
    $twin = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
    return [$host, $twin];
}

/**
 * Fetch a page and extract its text content for LLM analysis.
 * Returns ['ok'=>bool, 'title', 'description', 'headings'=>[], 'nav'=>[], 'text', 'error']
 */
function scraper_fetch(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 4,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36 IWW-Proposal-Analyzer',
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    if ($local = scraper_local_ip_for($url)) {
        $resolve = [];
        foreach (scraper_host_variants(parse_url($url, PHP_URL_HOST)) as $h)
            foreach ([80, 443] as $port) $resolve[] = "$h:$port:$local";
        curl_setopt($ch, CURLOPT_RESOLVE, $resolve);
    }
    $html = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err)  return ['ok'=>false, 'error'=>"Could not fetch site: $err"];
    if ($code >= 400 || !$html) return ['ok'=>false, 'error'=>"Site returned HTTP $code"];

    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp = new DOMXPath($doc);

    // Remove script/style/noscript nodes
    foreach ($xp->query('//script|//style|//noscript|//svg') as $node) {
        $node->parentNode->removeChild($node);
    }

    $title = '';
    foreach ($xp->query('//title') as $n) { $title = trim($n->textContent); break; }

    $description = '';
    foreach ($xp->query('//meta[@name="description"]/@content') as $n) { $description = trim($n->value); break; }

    $headings = [];
    foreach ($xp->query('//h1|//h2|//h3') as $n) {
        $t = trim(preg_replace('/\s+/', ' ', $n->textContent));
        if ($t && strlen($t) < 200) $headings[] = $n->nodeName . ': ' . $t;
        if (count($headings) >= 40) break;
    }

    $nav = [];
    foreach ($xp->query('//nav//a | //header//a') as $n) {
        $t = trim(preg_replace('/\s+/', ' ', $n->textContent));
        if ($t && strlen($t) < 60 && !in_array($t, $nav)) $nav[] = $t;
        if (count($nav) >= 30) break;
    }

    $bodyText = '';
    foreach ($xp->query('//body') as $b) { $bodyText = $b->textContent; break; }
    $bodyText = trim(preg_replace('/\s+/', ' ', $bodyText));
    $bodyText = mb_substr($bodyText, 0, 8000); // cap for prompt budget

    return [
        'ok'          => true,
        'title'       => $title,
        'description' => $description,
        'headings'    => $headings,
        'nav'         => $nav,
        'text'        => $bodyText,
        'error'       => '',
    ];
}

/**
 * Capture desktop + mobile screenshots via headless Chrome.
 * Returns array of ['filename','label'] entries (may be empty on failure).
 */
function scraper_screenshots(string $url, ?int $proposalId = null): array {
    if (!is_executable(CHROME_BIN)) return [];

    $shots = [
        ['label'=>'Desktop view', 'size'=>'1440,900',  'suffix'=>'desktop'],
        ['label'=>'Mobile view',  'size'=>'390,844',   'suffix'=>'mobile'],
    ];
    $out = [];
    $mapArg = '';
    if ($local = scraper_local_ip_for($url)) {
        $rules = [];
        foreach (scraper_host_variants(parse_url($url, PHP_URL_HOST)) as $h) $rules[] = "MAP $h $local";
        $mapArg = '--host-resolver-rules=' . escapeshellarg(implode(', ', $rules)) . ' ';
    }
    foreach ($shots as $s) {
        $filename = 'shot_' . uniqid() . '_' . $s['suffix'] . '.png';
        $dest     = UPLOADS_DIR . $filename;
        $cmd = sprintf(
            '%s --headless --disable-gpu --no-sandbox --hide-scrollbars --window-size=%s ' .
            '%s--screenshot=%s --timeout=20000 --virtual-time-budget=8000 %s 2>&1',
            escapeshellcmd(CHROME_BIN),
            escapeshellarg($s['size']),
            $mapArg,
            escapeshellarg($dest),
            escapeshellarg($url)
        );
        exec($cmd, $output, $rc);
        if ($rc === 0 && file_exists($dest) && filesize($dest) > 1000) {
            @chmod($dest, 0644);
            q('INSERT INTO images (proposal_id,filename,orig_name,caption) VALUES (?,?,?,?)',
              [$proposalId, $filename, basename(parse_url($url, PHP_URL_HOST) ?? 'site') . '-' . $s['suffix'] . '.png',
               $s['label'] . ' — ' . $url]);
            $out[] = ['filename'=>$filename, 'label'=>$s['label'], 'image_id'=>insertId()];
        } else {
            @unlink($dest);
        }
    }
    return $out;
}
