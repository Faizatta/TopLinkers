<?php
/**
 * TopLinkers SEO, Slug Normalization, Redirects, Projects & Schema Helpers
 */

declare(strict_types=1);

if (!function_exists('tl_slugify')) {
    function tl_slugify(string $text, string $fallbackPrefix = 'item'): string {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (function_exists('iconv')) {
            $converted = @iconv('utf-8', 'us-ascii//TRANSLIT//IGNORE', $text);
            if ($converted !== false) {
                $text = $converted;
            }
        }
        $text = strtolower($text);
        $text = preg_replace('/[^a-z0-9]+/', '-', $text);
        $text = preg_replace('/-+/', '-', (string)$text);
        $text = trim((string)$text, '-');
        return $text !== '' ? $text : ($fallbackPrefix . '-' . time());
    }
}

if (!function_exists('tl_unique_slug')) {
    function tl_unique_slug(PDO $pdo, string $table, string $rawSlugOrTitle, ?int $excludeId = null, string $fallbackPrefix = 'item'): string {
        $base = tl_slugify($rawSlugOrTitle, $fallbackPrefix);
        $candidate = $base;
        $counter = 2;
        while (true) {
            if ($excludeId !== null) {
                $stmt = $pdo->prepare("SELECT id FROM {$table} WHERE slug = ? AND id != ? LIMIT 1");
                $stmt->execute([$candidate, $excludeId]);
            } else {
                $stmt = $pdo->prepare("SELECT id FROM {$table} WHERE slug = ? LIMIT 1");
                $stmt->execute([$candidate]);
            }
            if (!$stmt->fetchColumn()) {
                return $candidate;
            }
            $candidate = $base . '-' . $counter;
            $counter++;
        }
    }
}

if (!function_exists('tl_record_slug_redirect')) {
    function tl_record_slug_redirect(PDO $pdo, string $entityType, string $oldSlug, ?string $newSlug = null, ?string $targetUrl = null): void {
        $oldSlug = trim($oldSlug);
        if ($oldSlug === '' || ($newSlug !== null && $oldSlug === $newSlug)) {
            return;
        }
        $stmt = $pdo->prepare("INSERT INTO slug_redirects (entity_type, old_slug, new_slug, target_url, status_code, created_at)
            VALUES (:type, :old_slug, :new_slug, :target_url, 301, CURRENT_TIMESTAMP)
            ON CONFLICT(entity_type, old_slug) DO UPDATE SET
                new_slug = COALESCE(:new_slug, new_slug),
                target_url = COALESCE(:target_url, target_url)");
        $stmt->execute([
            ':type' => $entityType,
            ':old_slug' => $oldSlug,
            ':new_slug' => $newSlug,
            ':target_url' => $targetUrl,
        ]);
    }
}

if (!function_exists('tl_ensure_seo_schema')) {
    function tl_ensure_seo_schema(PDO $pdo): void {
        static $initialized = false;
        if ($initialized) return;
        $initialized = true;

        // 1. Add missing SEO & status columns to properties
        $propCols = array_column($pdo->query("PRAGMA table_info(properties)")->fetchAll(), 'name');
        if (!in_array('status', $propCols, true)) {
            $pdo->exec("ALTER TABLE properties ADD COLUMN status TEXT DEFAULT 'active'");
        }
        if (!in_array('meta_title', $propCols, true)) {
            $pdo->exec("ALTER TABLE properties ADD COLUMN meta_title TEXT");
        }
        if (!in_array('meta_description', $propCols, true)) {
            $pdo->exec("ALTER TABLE properties ADD COLUMN meta_description TEXT");
        }
        if (!in_array('project_slug', $propCols, true)) {
            $pdo->exec("ALTER TABLE properties ADD COLUMN project_slug TEXT");
        }

        // 2. Add missing SEO columns to blogs
        $blogCols = array_column($pdo->query("PRAGMA table_info(blogs)")->fetchAll(), 'name');
        if (!in_array('meta_title', $blogCols, true)) {
            $pdo->exec("ALTER TABLE blogs ADD COLUMN meta_title TEXT");
        }
        if (!in_array('meta_description', $blogCols, true)) {
            $pdo->exec("ALTER TABLE blogs ADD COLUMN meta_description TEXT");
        }

        // 3. Slug redirects table (old_slug -> new_slug or target_url)
        $pdo->exec("CREATE TABLE IF NOT EXISTS slug_redirects (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entity_type TEXT NOT NULL DEFAULT 'property',
            old_slug TEXT NOT NULL,
            new_slug TEXT,
            target_url TEXT,
            status_code INTEGER NOT NULL DEFAULT 301,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(entity_type, old_slug)
        )");

        // 4. Projects / Buildings landing pages table
        $pdo->exec("CREATE TABLE IF NOT EXISTS projects (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            slug TEXT NOT NULL UNIQUE,
            location TEXT DEFAULT 'Islamabad',
            developer TEXT,
            description TEXT,
            amenities TEXT,
            payment_plan TEXT,
            map_embed TEXT,
            images TEXT,
            faq TEXT,
            status TEXT NOT NULL DEFAULT 'draft',
            meta_title TEXT,
            meta_description TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");

        // Seed requested 13 projects as drafts if not already present
        $seedProjects = [
            ['Al Mustafa Valley', 'al-mustafa-valley', 'Islamabad'],
            ['18 West Residencia', '18-west-residencia', 'Islamabad'],
            ['Opal Square Islamabad', 'opal-square-islamabad', 'Gulberg Greens, Islamabad'],
            ['Banu Hafeez', 'banu-hafeez', 'Islamabad'],
            ['Rayyan Heights', 'rayyan-heights', 'Islamabad'],
            ['Omnia Heights', 'omnia-heights', 'Islamabad'],
            ['Askaan Plaza', 'askaan-plaza', 'Islamabad'],
            ['Green Trust Tower', 'green-trust-tower', 'Islamabad'],
            ['Lignum Tower', 'lignum-tower', 'Islamabad'],
            ['Paris Rose Apartments', 'paris-rose-apartments', 'Islamabad'],
            ['Sapphire Heights 2', 'sapphire-heights-2', 'Islamabad'],
            ['Pine Heights', 'pine-heights', 'Islamabad'],
            ['Sukoon Vista', 'sukoon-vista', 'Islamabad'],
        ];
        $seedStmt = $pdo->prepare("INSERT OR IGNORE INTO projects (name, slug, location, status, created_at, updated_at) VALUES (?, ?, ?, 'draft', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        foreach ($seedProjects as $proj) {
            $seedStmt->execute($proj);
        }

        // 5. Auto-clean any broken slugs (spaces, double dashes, uppercase) on first run
        $brokenProps = $pdo->query("SELECT id, title, slug FROM properties WHERE slug IS NULL OR slug = '' OR slug LIKE '% %' OR slug LIKE '%--%' OR slug != LOWER(slug)")->fetchAll();
        if (!empty($brokenProps)) {
            $upd = $pdo->prepare("UPDATE properties SET slug = ? WHERE id = ?");
            foreach ($brokenProps as $row) {
                $oldSlug = (string)($row['slug'] ?? '');
                $cleanSlug = tl_unique_slug($pdo, 'properties', $oldSlug !== '' ? $oldSlug : (string)$row['title'], (int)$row['id'], 'property');
                $upd->execute([$cleanSlug, (int)$row['id']]);
                if ($oldSlug !== '' && $oldSlug !== $cleanSlug) {
                    tl_record_slug_redirect($pdo, 'property', $oldSlug, $cleanSlug);
                }
            }
        }

        $brokenBlogs = $pdo->query("SELECT id, title, slug FROM blogs WHERE slug IS NULL OR slug = '' OR slug LIKE '% %' OR slug LIKE '%--%' OR slug != LOWER(slug)")->fetchAll();
        if (!empty($brokenBlogs)) {
            $upd = $pdo->prepare("UPDATE blogs SET slug = ? WHERE id = ?");
            foreach ($brokenBlogs as $row) {
                $oldSlug = (string)($row['slug'] ?? '');
                $cleanSlug = tl_unique_slug($pdo, 'blogs', $oldSlug !== '' ? $oldSlug : (string)$row['title'], (int)$row['id'], 'blog');
                $upd->execute([$cleanSlug, (int)$row['id']]);
                if ($oldSlug !== '' && $oldSlug !== $cleanSlug) {
                    tl_record_slug_redirect($pdo, 'blog', $oldSlug, $cleanSlug);
                }
            }
        }
    }
}

if (!function_exists('tl_invalidate_sitemap_cache')) {
    function tl_invalidate_sitemap_cache(): void {
        $cacheFile = __DIR__ . '/cache/sitemap.xml';
        if (is_file($cacheFile)) {
            @unlink($cacheFile);
        }
    }
}

if (!function_exists('tl_format_pkr')) {
    function tl_format_pkr($price): string {
        $num = (int)$price;
        if ($num <= 0) return 'Call for Price';
        if ($num >= 10000000) {
            return 'PKR ' . rtrim(rtrim(number_format($num / 10000000, 2), '0'), '.') . ' Crore';
        }
        if ($num >= 100000) {
            return 'PKR ' . rtrim(rtrim(number_format($num / 100000, 1), '0'), '.') . ' Lac';
        }
        return 'PKR ' . number_format($num);
    }
}

if (!function_exists('tl_property_type_url')) {
    function tl_property_type_url(?string $type): string {
        $t = strtolower(trim((string)$type));
        $map = [
            'apartment' => '/property-type/apartment',
            'flat' => '/property-type/apartment',
            'penthouse' => '/property-type/apartment',
            'house' => '/property-type/single-family-home',
            'single-family-home' => '/property-type/single-family-home',
            'villa' => '/property-type/villa',
            'farmhouse' => '/property-type/villa',
            'studio' => '/property-type/studio',
            'office' => '/property-type/office',
            'shop' => '/property-type/shop',
            'commercial' => '/property-type/shop',
        ];
        return $map[$t] ?? '/listings';
    }
}
