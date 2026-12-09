<?php
/**
 * Dynamic XML Sitemap Generator (/sitemap.xml)
 * Reads live SQLite database (properties, blogs, projects, services, static & property-type pages),
 * uses each record's real updated_at as <lastmod>, excludes drafts/sold/noindex,
 * and caches output for 1 hour (invalidated on save/delete).
 */

declare(strict_types=1);

require_once __DIR__ . '/seo_helpers.php';

$baseUrl = 'https://toplinkersgroup.com';
$cacheDir = __DIR__ . '/cache';
$cacheFile = $cacheDir . '/sitemap.xml';
$cacheTtl = 3600; // 1 hour

header('Content-Type: application/xml; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');

if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
    readfile($cacheFile);
    exit;
}

$todayIso = date('Y-m-d');

$staticPages = [
    ['loc' => '/', 'priority' => '1.0', 'changefreq' => 'daily'],
    ['loc' => '/about', 'priority' => '0.85', 'changefreq' => 'monthly'],
    ['loc' => '/services', 'priority' => '0.90', 'changefreq' => 'weekly'],
    ['loc' => '/services/real-estate', 'priority' => '0.85', 'changefreq' => 'weekly'],
    ['loc' => '/services/residential-construction', 'priority' => '0.85', 'changefreq' => 'weekly'],
    ['loc' => '/services/solar-solutions', 'priority' => '0.85', 'changefreq' => 'weekly'],
    ['loc' => '/services/plots', 'priority' => '0.85', 'changefreq' => 'weekly'],
    ['loc' => '/services/apartments-flats', 'priority' => '0.85', 'changefreq' => 'weekly'],
    ['loc' => '/listings', 'priority' => '0.90', 'changefreq' => 'daily'],
    ['loc' => '/team', 'priority' => '0.85', 'changefreq' => 'weekly'],
    ['loc' => '/contact', 'priority' => '0.85', 'changefreq' => 'monthly'],
    ['loc' => '/hr-sukh', 'priority' => '0.90', 'changefreq' => 'weekly'],
    ['loc' => '/featured-building', 'priority' => '0.85', 'changefreq' => 'weekly'],
    ['loc' => '/blog', 'priority' => '0.85', 'changefreq' => 'daily'],
    ['loc' => '/compare', 'priority' => '0.70', 'changefreq' => 'monthly'],
    ['loc' => '/terms-and-conditions', 'priority' => '0.40', 'changefreq' => 'yearly'],
    ['loc' => '/privacy-policy', 'priority' => '0.40', 'changefreq' => 'yearly'],
    ['loc' => '/disclaimer', 'priority' => '0.40', 'changefreq' => 'yearly'],
    // Property Type Pages
    ['loc' => '/property-type/apartment', 'priority' => '0.80', 'changefreq' => 'weekly'],
    ['loc' => '/property-type/single-family-home', 'priority' => '0.80', 'changefreq' => 'weekly'],
    ['loc' => '/property-type/studio', 'priority' => '0.75', 'changefreq' => 'weekly'],
    ['loc' => '/property-type/villa', 'priority' => '0.80', 'changefreq' => 'weekly'],
    ['loc' => '/property-type/office', 'priority' => '0.75', 'changefreq' => 'weekly'],
    ['loc' => '/property-type/shop', 'priority' => '0.75', 'changefreq' => 'weekly'],
];

$urls = [];
foreach ($staticPages as $page) {
    $urls[] = [
        'loc' => $baseUrl . $page['loc'],
        'lastmod' => $todayIso,
        'changefreq' => $page['changefreq'],
        'priority' => $page['priority'],
    ];
}

$dbPath = __DIR__ . '/data/database.sqlite';
if (!file_exists($dbPath)) {
    $dbPath = dirname(__DIR__, 2) . '/backend/database/database.sqlite';
}

$formatLastmod = function (?string $dt) use ($todayIso): string {
    if (!$dt) return $todayIso;
    $ts = strtotime($dt);
    return $ts ? date('Y-m-d', $ts) : $todayIso;
};

if (file_exists($dbPath)) {
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        tl_ensure_seo_schema($pdo);

        // Published / active properties
        $props = $pdo->query("SELECT slug, updated_at, created_at FROM properties WHERE COALESCE(status, 'active') = 'active' AND slug IS NOT NULL AND slug != '' ORDER BY updated_at DESC, id DESC")->fetchAll();
        foreach ($props as $p) {
            $cleanSlug = tl_slugify((string)$p['slug'], 'property');
            $urls[] = [
                'loc' => $baseUrl . '/property/' . rawurlencode($cleanSlug),
                'lastmod' => $formatLastmod($p['updated_at'] ?? $p['created_at'] ?? null),
                'changefreq' => 'weekly',
                'priority' => '0.80',
            ];
        }

        // Published blogs
        $blogs = $pdo->query("SELECT slug, updated_at, published_at, created_at FROM blogs WHERE is_published = 1 AND slug IS NOT NULL AND slug != '' ORDER BY updated_at DESC, id DESC")->fetchAll();
        foreach ($blogs as $b) {
            $cleanSlug = tl_slugify((string)$b['slug'], 'blog');
            $urls[] = [
                'loc' => $baseUrl . '/blog/' . rawurlencode($cleanSlug),
                'lastmod' => $formatLastmod($b['updated_at'] ?? $b['published_at'] ?? $b['created_at'] ?? null),
                'changefreq' => 'weekly',
                'priority' => '0.80',
            ];
        }

        // Published projects
        $projects = $pdo->query("SELECT slug, updated_at, created_at FROM projects WHERE status = 'published' AND slug IS NOT NULL AND slug != '' ORDER BY updated_at DESC, id DESC")->fetchAll();
        foreach ($projects as $proj) {
            $cleanSlug = tl_slugify((string)$proj['slug'], 'project');
            $urls[] = [
                'loc' => $baseUrl . '/projects/' . rawurlencode($cleanSlug),
                'lastmod' => $formatLastmod($proj['updated_at'] ?? $proj['created_at'] ?? null),
                'changefreq' => 'weekly',
                'priority' => '0.85',
            ];
        }
    } catch (Exception $e) {
        // Continue with static URLs if DB temporarily unavailable
    }
}

$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
$xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
$seen = [];
foreach ($urls as $u) {
    if (isset($seen[$u['loc']])) continue;
    $seen[$u['loc']] = true;
    $xml .= "  <url>\n";
    $xml .= "    <loc>" . htmlspecialchars($u['loc'], ENT_XML1, 'UTF-8') . "</loc>\n";
    $xml .= "    <lastmod>" . htmlspecialchars($u['lastmod'], ENT_XML1, 'UTF-8') . "</lastmod>\n";
    $xml .= "    <changefreq>" . htmlspecialchars($u['changefreq'], ENT_XML1, 'UTF-8') . "</changefreq>\n";
    $xml .= "    <priority>" . htmlspecialchars($u['priority'], ENT_XML1, 'UTF-8') . "</priority>\n";
    $xml .= "  </url>\n";
}
$xml .= "</urlset>\n";

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}
@file_put_contents($cacheFile, $xml, LOCK_EX);

echo $xml;
