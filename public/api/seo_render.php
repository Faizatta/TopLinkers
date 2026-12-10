<?php
/**
 * Server-Side SEO Renderer for Dynamic Routes:
 *   /property/{slug}
 *   /blog/{slug}
 *   /projects/{slug}
 *
 * Injects per-record <title>, <meta name="description">, <link rel="canonical">,
 * Open Graph / Twitter cards, JSON-LD structured data, and crawlable core HTML
 * into dist/index.html before serving, and returns real 301 / 404 HTTP statuses.
 */

declare(strict_types=1);

require_once __DIR__ . '/seo_helpers.php';

$baseUrl = 'https://toplinkersgroup.com';
$rootDir = dirname(__DIR__);

// Locate SQLite Database
$dbPath = __DIR__ . '/data/database.sqlite';
if (!file_exists($dbPath)) {
    $dbPath = dirname(__DIR__, 2) . '/backend/database/database.sqlite';
}

function tl_serve_404(string $rootDir): void {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $notFoundFile = $rootDir . '/404.html';
    if (is_file($notFoundFile)) {
        readfile($notFoundFile);
    } else {
        echo '<!doctype html><html><head><meta name="robots" content="noindex,nofollow"><title>404 Not Found | TopLinkers</title></head><body><h1>404 - Page Not Found</h1></body></html>';
    }
    exit;
}

function tl_redirect_301(string $url): void {
    header('Location: ' . $url, true, 301);
    header('Cache-Control: public, max-age=3600');
    exit;
}

/**
 * Malformed legacy slugs (spaces, repeated hyphens, uppercase) -> 301 to the clean slug,
 * so the .htaccess legacy rules / live record can resolve them instead of returning 404.
 */
function tl_redirect_if_unclean_slug(string $baseUrl, string $prefix, string $rawSlug): void {
    $clean = tl_slugify($rawSlug, 'item');
    if ($clean !== '' && $clean !== $rawSlug && strpos($clean, 'item-') !== 0) {
        tl_redirect_301($baseUrl . '/' . $prefix . '/' . rawurlencode($clean));
    }
}

/** Remove repeated comma-separated parts, e.g. "I-16/4, PHA Apartments, Islamabad, Islamabad". */
function tl_clean_location(string $loc): string {
    $parts = array_filter(array_map('trim', explode(',', $loc)), fn($p) => $p !== '');
    $seen = [];
    $out = [];
    foreach ($parts as $p) {
        $k = strtolower($p);
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $out[] = $p;
    }
    return implode(', ', $out);
}

function tl_esc(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function tl_truncate(string $str, int $max = 155): string {
    $clean = trim(preg_replace('/\s+/', ' ', strip_tags($str)) ?? '');
    if (mb_strlen($clean, 'UTF-8') <= $max) {
        return $clean;
    }
    return rtrim(mb_substr($clean, 0, $max - 1, 'UTF-8')) . '…';
}

$type = strtolower(trim((string)($_GET['type'] ?? '')));
$rawSlug = rawurldecode(trim((string)($_GET['slug'] ?? ''), "/ \t\n\r\0\x0B"));

if ($rawSlug === '' || !in_array($type, ['property', 'blog', 'project'], true)) {
    tl_serve_404($rootDir);
}

if (!file_exists($dbPath)) {
    // Fallback to static index.html only if DB doesn't exist
    tl_serve_404($rootDir);
}

try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    tl_ensure_seo_schema($pdo);
} catch (Exception $e) {
    tl_serve_404($rootDir);
}

$title = '';
$description = '';
$canonicalUrl = '';
$ogImage = $baseUrl . '/toplinkers-logo.jpg';
$ogType = 'website';
$jsonLdBlocks = [];
$ssrContentHtml = '';

if ($type === 'property') {
    $stmt = $pdo->prepare("SELECT * FROM properties WHERE slug = ? OR LOWER(slug) = LOWER(?) LIMIT 1");
    $stmt->execute([$rawSlug, $rawSlug]);
    $prop = $stmt->fetch();

    if (!$prop) {
        // Check slug_redirects table
        $rStmt = $pdo->prepare("SELECT * FROM slug_redirects WHERE entity_type = 'property' AND (old_slug = ? OR LOWER(old_slug) = LOWER(?)) LIMIT 1");
        $rStmt->execute([$rawSlug, $rawSlug]);
        $redir = $rStmt->fetch();
        if ($redir) {
            if (!empty($redir['target_url'])) {
                tl_redirect_301($baseUrl . $redir['target_url']);
            }
            if (!empty($redir['new_slug'])) {
                tl_redirect_301($baseUrl . '/property/' . rawurlencode((string)$redir['new_slug']));
            }
        }
        tl_redirect_if_unclean_slug($baseUrl, 'property', $rawSlug);
        tl_serve_404($rootDir);
    }

    $status = strtolower((string)($prop['status'] ?? 'active'));
    if (in_array($status, ['sold', 'deleted', 'inactive'], true)) {
        tl_redirect_301($baseUrl . tl_property_type_url((string)($prop['type'] ?? '')));
    }
    if ($status === 'draft') {
        tl_serve_404($rootDir);
    }
    if ($prop['slug'] !== $rawSlug) {
        tl_redirect_301($baseUrl . '/property/' . rawurlencode((string)$prop['slug']));
    }

    $priceStr = tl_format_pkr($prop['price'] ?? 0);
    $purposeLabel = (strtolower((string)($prop['purpose'] ?? 'for-sale')) === 'for-rent') ? 'for Rent' : 'for Sale';
    $location = tl_clean_location(trim((string)($prop['location'] ?? 'Islamabad')));
    $area = trim((string)($prop['area'] ?? ''));
    $beds = (int)($prop['bedrooms'] ?? 0);
    $baths = (int)($prop['bathrooms'] ?? 0);

    $autoTitle = "{$prop['title']} {$purposeLabel} in {$location} – {$priceStr} | Top Linkers Group";
    if (mb_strlen($autoTitle, 'UTF-8') > 68) {
        $autoTitle = "{$prop['title']} in {$location} – {$priceStr} | Top Linkers";
    }
    $title = !empty($prop['meta_title']) ? trim((string)$prop['meta_title']) : $autoTitle;

    $specParts = [];
    if ($beds > 0) $specParts[] = "{$beds} Bed";
    if ($baths > 0) $specParts[] = "{$baths} Bath";
    if ($area !== '') $specParts[] = $area;
    $specsText = !empty($specParts) ? implode(', ', $specParts) . '. ' : '';
    $autoDesc = tl_truncate("{$prop['title']} {$purposeLabel} in {$location} at {$priceStr}. {$specsText}" . (string)($prop['description'] ?? 'Verified listing by Top Linkers Group Islamabad.'), 158);
    $description = !empty($prop['meta_description']) ? trim((string)$prop['meta_description']) : $autoDesc;

    $canonicalUrl = "{$baseUrl}/property/{$prop['slug']}";
    $rawImg = (string)($prop['image'] ?? '');
    if ($rawImg !== '' && strpos($rawImg, 'data:') !== 0) {
        $ogImage = (strpos($rawImg, 'http') === 0) ? $rawImg : ($baseUrl . '/' . ltrim($rawImg, '/'));
    }

    $typeUrl = tl_property_type_url((string)($prop['type'] ?? ''));

    // Fetch 4-6 similar properties for crawlable internal links
    $simStmt = $pdo->prepare("SELECT slug, title, price, location, area FROM properties WHERE id != ? AND COALESCE(status, 'active') = 'active' AND (LOWER(type) = LOWER(?) OR LOWER(location) LIKE LOWER(?)) ORDER BY featured DESC, id DESC LIMIT 6");
    $simStmt->execute([(int)$prop['id'], (string)($prop['type'] ?? ''), '%' . $location . '%']);
    $similar = $simStmt->fetchAll();

    $jsonLdBlocks[] = [
        '@context' => 'https://schema.org',
        '@type' => 'RealEstateListing',
        'name' => $prop['title'],
        'description' => $description,
        'url' => $canonicalUrl,
        'image' => [$ogImage],
        'datePosted' => $prop['created_at'] ?? date('c'),
        'offers' => [
            '@type' => 'Offer',
            'price' => (int)($prop['offer_enabled'] && $prop['offer_price'] ? $prop['offer_price'] : $prop['price']),
            'priceCurrency' => 'PKR',
            'availability' => 'https://schema.org/InStock',
            'url' => $canonicalUrl,
        ],
        'address' => [
            '@type' => 'PostalAddress',
            'streetAddress' => $location,
            'addressLocality' => 'Islamabad',
            'addressCountry' => 'PK',
        ],
    ];
    $jsonLdBlocks[] = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $baseUrl . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Listings', 'item' => $baseUrl . '/listings'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $prop['title'], 'item' => $canonicalUrl],
        ],
    ];

    $simLinks = '';
    foreach ($similar as $s) {
        $sPrice = tl_format_pkr($s['price'] ?? 0);
        $simLinks .= '<li><a href="/property/' . tl_esc((string)$s['slug']) . '">' . tl_esc((string)$s['title']) . ' (' . tl_esc((string)$s['location']) . ' - ' . tl_esc($sPrice) . ')</a></li>';
    }
    $ssrContentHtml = '<article>'
        . '<h1>' . tl_esc((string)$prop['title']) . '</h1>'
        . '<p>Price: ' . tl_esc($priceStr) . ' | Location: ' . tl_esc($location) . ' | Area: ' . tl_esc($area) . '</p>'
        . '<p>' . tl_esc((string)($prop['description'] ?? $description)) . '</p>'
        . '<nav aria-label="Property Categories"><a href="' . tl_esc($typeUrl) . '">More ' . tl_esc(ucfirst((string)$prop['type'])) . ' Properties</a> | <a href="/listings">All Islamabad Properties</a></nav>'
        . ($simLinks !== '' ? '<section><h2>Similar Properties</h2><ul>' . $simLinks . '</ul></section>' : '')
        . '</article>';

} elseif ($type === 'blog') {
    $stmt = $pdo->prepare("SELECT * FROM blogs WHERE slug = ? OR LOWER(slug) = LOWER(?) LIMIT 1");
    $stmt->execute([$rawSlug, $rawSlug]);
    $blog = $stmt->fetch();

    if (!$blog) {
        $rStmt = $pdo->prepare("SELECT * FROM slug_redirects WHERE entity_type = 'blog' AND (old_slug = ? OR LOWER(old_slug) = LOWER(?)) LIMIT 1");
        $rStmt->execute([$rawSlug, $rawSlug]);
        $redir = $rStmt->fetch();
        if ($redir) {
            if (!empty($redir['target_url'])) tl_redirect_301($baseUrl . $redir['target_url']);
            if (!empty($redir['new_slug'])) tl_redirect_301($baseUrl . '/blog/' . rawurlencode((string)$redir['new_slug']));
        }
        tl_redirect_if_unclean_slug($baseUrl, 'blog', $rawSlug);
        tl_serve_404($rootDir);
    }

    if ((int)($blog['is_published'] ?? 1) !== 1) {
        tl_serve_404($rootDir);
    }
    if ($blog['slug'] !== $rawSlug) {
        tl_redirect_301($baseUrl . '/blog/' . rawurlencode((string)$blog['slug']));
    }

    $title = !empty($blog['meta_title']) ? trim((string)$blog['meta_title']) : "{$blog['title']} | Top Linkers Group";
    $description = !empty($blog['meta_description'])
        ? trim((string)$blog['meta_description'])
        : tl_truncate((string)($blog['summary'] ?: $blog['content'] ?: $blog['title']), 158);
    $canonicalUrl = "{$baseUrl}/blog/{$blog['slug']}";
    $ogType = 'article';

    $rawImg = (string)($blog['image'] ?? '');
    if ($rawImg !== '' && strpos($rawImg, 'data:') !== 0) {
        $ogImage = (strpos($rawImg, 'http') === 0) ? $rawImg : ($baseUrl . '/' . ltrim($rawImg, '/'));
    }

    $jsonLdBlocks[] = [
        '@context' => 'https://schema.org',
        '@type' => 'BlogPosting',
        'headline' => $blog['title'],
        'description' => $description,
        'image' => $ogImage,
        'url' => $canonicalUrl,
        'datePublished' => $blog['published_at'] ?? $blog['created_at'] ?? date('c'),
        'dateModified' => $blog['updated_at'] ?? $blog['created_at'] ?? date('c'),
        'author' => [
            '@type' => 'Person',
            'name' => $blog['author'] ?: 'TopLinkers Editorial',
        ],
        'publisher' => [
            '@type' => 'Organization',
            'name' => 'Top Linkers Group',
            'logo' => ['@type' => 'ImageObject', 'url' => $baseUrl . '/toplinkers-logo.jpg'],
        ],
    ];
    $jsonLdBlocks[] = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $baseUrl . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Blog', 'item' => $baseUrl . '/blog'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $blog['title'], 'item' => $canonicalUrl],
        ],
    ];

    $ssrContentHtml = '<article>'
        . '<h1>' . tl_esc((string)$blog['title']) . '</h1>'
        . '<p>' . tl_esc($description) . '</p>'
        . '<div>' . strip_tags((string)($blog['content'] ?? ''), '<p><h2><h3><ul><ol><li><strong><a>') . '</div>'
        . '<p><a href="/blog">All Real Estate Insights</a> | <a href="/listings">Browse Properties</a></p>'
        . '</article>';

} elseif ($type === 'project') {
    $stmt = $pdo->prepare("SELECT * FROM projects WHERE slug = ? OR LOWER(slug) = LOWER(?) LIMIT 1");
    $stmt->execute([$rawSlug, $rawSlug]);
    $project = $stmt->fetch();

    if (!$project) {
        $rStmt = $pdo->prepare("SELECT * FROM slug_redirects WHERE entity_type = 'project' AND (old_slug = ? OR LOWER(old_slug) = LOWER(?)) LIMIT 1");
        $rStmt->execute([$rawSlug, $rawSlug]);
        $redir = $rStmt->fetch();
        if ($redir) {
            if (!empty($redir['target_url'])) tl_redirect_301($baseUrl . $redir['target_url']);
            if (!empty($redir['new_slug'])) tl_redirect_301($baseUrl . '/projects/' . rawurlencode((string)$redir['new_slug']));
        }
        tl_redirect_if_unclean_slug($baseUrl, 'projects', $rawSlug);
        tl_serve_404($rootDir);
    }

    if (strtolower((string)($project['status'] ?? 'draft')) !== 'published') {
        tl_serve_404($rootDir);
    }
    if ($project['slug'] !== $rawSlug) {
        tl_redirect_301($baseUrl . '/projects/' . rawurlencode((string)$project['slug']));
    }

    $loc = tl_clean_location(trim((string)($project['location'] ?? 'Islamabad')));
    $title = !empty($project['meta_title']) ? trim((string)$project['meta_title']) : "{$project['name']} – {$loc} | Top Linkers Group";
    $description = !empty($project['meta_description'])
        ? trim((string)$project['meta_description'])
        : tl_truncate((string)($project['description'] ?: "{$project['name']} in {$loc}. Explore payment plans, amenities, floor plans & verified units for sale with Top Linkers Group."), 158);
    $canonicalUrl = "{$baseUrl}/projects/{$project['slug']}";

    $images = json_decode($project['images'] ?? '[]', true) ?: [];
    if (!empty($images[0]) && strpos((string)$images[0], 'data:') !== 0) {
        $rawImg = (string)$images[0];
        $ogImage = (strpos($rawImg, 'http') === 0) ? $rawImg : ($baseUrl . '/' . ltrim($rawImg, '/'));
    }

    $propStmt = $pdo->prepare("SELECT slug, title, price, location FROM properties WHERE COALESCE(status, 'active') = 'active' AND (LOWER(project_slug) = LOWER(?) OR LOWER(title) LIKE LOWER(?) OR LOWER(location) LIKE LOWER(?)) ORDER BY featured DESC, id DESC LIMIT 20");
    $likeName = '%' . $project['name'] . '%';
    $propStmt->execute([$project['slug'], $likeName, $likeName]);
    $linkedProps = $propStmt->fetchAll();

    $jsonLdBlocks[] = [
        '@context' => 'https://schema.org',
        '@type' => 'Residence',
        'name' => $project['name'],
        'description' => $description,
        'url' => $canonicalUrl,
        'image' => $ogImage,
        'address' => [
            '@type' => 'PostalAddress',
            'addressLocality' => $loc,
            'addressCountry' => 'PK',
        ],
    ];
    $jsonLdBlocks[] = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $baseUrl . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Listings', 'item' => $baseUrl . '/listings'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $project['name'], 'item' => $canonicalUrl],
        ],
    ];

    $propLinks = '';
    foreach ($linkedProps as $lp) {
        $propLinks .= '<li><a href="/property/' . tl_esc((string)$lp['slug']) . '">' . tl_esc((string)$lp['title']) . ' - ' . tl_esc(tl_format_pkr($lp['price'] ?? 0)) . '</a></li>';
    }
    $ssrContentHtml = '<article>'
        . '<h1>' . tl_esc((string)$project['name']) . '</h1>'
        . '<p>Location: ' . tl_esc($loc) . ($project['developer'] ? ' | Developer: ' . tl_esc((string)$project['developer']) : '') . '</p>'
        . '<p>' . tl_esc((string)($project['description'] ?? $description)) . '</p>'
        . ($propLinks !== '' ? '<section><h2>Available Properties in ' . tl_esc((string)$project['name']) . '</h2><ul>' . $propLinks . '</ul></section>' : '')
        . '</article>';
}

// Inject SEO tags and core content into index.html
$indexFile = $rootDir . '/index.html';
if (!is_file($indexFile)) {
    tl_serve_404($rootDir);
}
$html = file_get_contents($indexFile);
if ($html === false) {
    tl_serve_404($rootDir);
}

$escTitle = tl_esc($title);
$escDesc = tl_esc($description);
$escCan = tl_esc($canonicalUrl);
$escImg = tl_esc($ogImage);

$html = preg_replace('/<title>.*?<\/title>/is', "<title>{$escTitle}</title>", $html, 1) ?? $html;
$html = preg_replace('/<meta\s+name="description"\s+content="[^"]*"\s*\/?>/i', '<meta name="description" content="' . $escDesc . '" />', $html, 1) ?? $html;
$html = preg_replace('/<link\s+rel="canonical"\s+href="[^"]*"\s*\/?>/i', '<link rel="canonical" href="' . $escCan . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+property="og:type"\s+content="[^"]*"\s*\/?>/i', '<meta property="og:type" content="' . tl_esc($ogType) . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+property="og:url"\s+content="[^"]*"\s*\/?>/i', '<meta property="og:url" content="' . $escCan . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+property="og:title"\s+content="[^"]*"\s*\/?>/i', '<meta property="og:title" content="' . $escTitle . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+property="og:description"\s+content="[^"]*"\s*\/?>/i', '<meta property="og:description" content="' . $escDesc . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+property="og:image"\s+content="[^"]*"\s*\/?>/i', '<meta property="og:image" content="' . $escImg . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+name="twitter:url"\s+content="[^"]*"\s*\/?>/i', '<meta name="twitter:url" content="' . $escCan . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+name="twitter:title"\s+content="[^"]*"\s*\/?>/i', '<meta name="twitter:title" content="' . $escTitle . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+name="twitter:description"\s+content="[^"]*"\s*\/?>/i', '<meta name="twitter:description" content="' . $escDesc . '" />', $html, 1) ?? $html;
$html = preg_replace('/<meta\s+name="twitter:image"\s+content="[^"]*"\s*\/?>/i', '<meta name="twitter:image" content="' . $escImg . '" />', $html, 1) ?? $html;

$jsonLdHtml = '';
foreach ($jsonLdBlocks as $block) {
    $jsonLdHtml .= "\n    <script type=\"application/ld+json\">" . json_encode($block, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "</script>";
}
$html = str_replace('</head>', $jsonLdHtml . "\n  </head>", $html);

if ($ssrContentHtml !== '') {
    $srShell = '<div id="app"><div class="sr-only">' . $ssrContentHtml . '</div></div>';
    $html = str_replace('<div id="app"></div>', $srShell, $html);
}

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=60, must-revalidate');
echo $html;
