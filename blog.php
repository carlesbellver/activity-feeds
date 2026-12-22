<?php
declare(strict_types=1);

/**
 * Public one-page blog: every item from all of a user's feeds, newest first.
 *
 *   /@alice  (rewritten to blog.php?user=alice by .htaccess)
 *
 * The page is cached in <user>/.blog-cache.html (a dotfile, so Apache never serves it).
 * The cache starts with a fingerprint of the user's feed files (names, modification times,
 * and sizes) and of this page's code; when a feed is added, changed, renamed, or deleted,
 * the fingerprint no longer matches and the page is rebuilt.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/accounts.php';
require_once __DIR__ . '/feeds.php';

const BLOG_CACHE_FILE = '.blog-cache.html';

if (PHP_VERSION_ID < 80500) {
    http_response_code(500);
    exit('PHP 8.5 or newer is required.');
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', LOG_DIR . '/php-error.log');

header('X-Content-Type-Options: nosniff');
// A static page: no scripts at all, and only the page's own inline styles.
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; "
    . "base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

/**
 * Whether the user's feeds are public. A deleted account's directory stays on disk for
 * 30 days with an .htaccess that denies everything; the normal one allows <slug>.xml files.
 */
function blogIsPublic(string $username): bool
{
    $access = @file_get_contents(userDirectory($username) . DIRECTORY_SEPARATOR . '.htaccess');

    return is_string($access) && str_contains($access, '<FilesMatch');
}

/** URL path of the app's directory, such as "/" or "/feeds/". */
function blogBasePath(): string
{
    $path = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';

    return preg_match('#\A/[A-Za-z0-9._~/-]*\z#', $path) === 1 ? $path : '/';
}

/** Fingerprint of everything the page is built from. */
function blogFingerprint(string $username): string
{
    clearstatcache();
    $parts = [];
    foreach (feedSlugs($username) as $slug) {
        $path = feedPath($username, $slug);
        $parts[] = $slug . ':' . (int) @filemtime($path) . ':' . (int) @filesize($path);
    }
    sort($parts);
    $parts[] = 'base:' . blogBasePath();
    foreach ([__FILE__, __DIR__ . '/feeds.php'] as $code) {
        $parts[] = basename($code) . ':' . (int) @filemtime($code);
    }

    return hash('sha256', implode("\n", $parts));
}

function renderBlog(string $username): string
{
    $feeds = [];
    foreach (feedSlugs($username) as $slug) {
        $feed = readFeed($username, $slug);
        if ($feed !== null) {
            $feeds[] = $feed;
        }
    }
    usort($feeds, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

    $items = [];
    foreach ($feeds as $feed) {
        foreach ($feed['items'] as $item) {
            $items[] = $item + ['feedTitle' => $feed['title'], 'feedSlug' => $feed['slug']];
        }
    }
    usort($items, static fn (array $a, array $b): int => $b['published'] <=> $a['published']);

    // Root-relative links (no host name, so the cache works under any), built from where the
    // app is installed, so they also work at /@alice/ with a trailing slash.
    $base = blogBasePath();
    $feedUrl = static fn (string $slug): string => $base . rawurlencode($username) . '/' . rawurlencode($slug) . '.xml';
    $pageTitle = $username . ' · ' . APP_NAME;

    ob_start();
    ?>
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= escape($pageTitle) ?></title>
    <link rel="icon" href="<?= escape($base) ?>favicon.ico" sizes="any">
    <?php foreach ($feeds as $feed): ?>
    <link rel="alternate" type="application/rss+xml" title="<?= escape($feed['title']) ?>" href="<?= escape($feedUrl($feed['slug'])) ?>">
    <?php endforeach; ?>
    <style>
        :root { --ink: #171d22; --muted: #666c73; --paper: #f7f5ee; --white: #fffef9; --green: #234b5f; --line: #d9ddd8; }
        * { box-sizing: border-box; }
        body { margin: 0; color: var(--ink); background: var(--paper); font: 1.05rem/1.65 Georgia, "Times New Roman", serif; }
        main { width: min(100% - 2.5rem, 40rem); margin: 0 auto; padding: 3rem 0 4rem; }
        a { color: var(--green); text-underline-offset: .15em; }
        header { margin-bottom: 2.5rem; padding-bottom: 1.5rem; border-bottom: 1px solid var(--line); }
        h1 { margin: 0; font-size: 2.2rem; font-weight: 500; overflow-wrap: anywhere; }
        .feeds { margin: .6rem 0 0; padding: 0; list-style: none; display: flex; flex-wrap: wrap; gap: .3rem 1rem;
            color: var(--muted); font: .85rem/1.5 system-ui, sans-serif; }
        article { margin: 0 0 2.25rem; padding-bottom: 2.25rem; border-bottom: 1px solid var(--line); overflow-wrap: anywhere; }
        article:last-child { border-bottom: 0; }
        h2 { margin: 0 0 .25rem; font-size: 1.35rem; font-weight: 600; line-height: 1.3; }
        h2 a { color: inherit; }
        .meta { margin: 0 0 .75rem; color: var(--muted); font: .8rem/1.5 system-ui, sans-serif; }
        .meta a { color: inherit; }
        .description > :first-child { margin-top: 0; }
        .description > :last-child { margin-bottom: 0; }
        blockquote { margin: 1rem 0; padding-left: 1rem; border-left: 3px solid var(--line); color: var(--muted); }
        .source { margin: .75rem 0 0; font: .85rem/1.5 system-ui, sans-serif; }
        .empty { color: var(--muted); }
    </style>
</head>
<body>
<main>
    <header>
        <h1><?= escape($username) ?></h1>
        <?php if ($feeds !== []): ?>
            <ul class="feeds">
                <?php foreach ($feeds as $feed): ?>
                    <li><a href="<?= escape($feedUrl($feed['slug'])) ?>" title="Subscribe to this feed"><?= escape($feed['title']) ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </header>

    <?php if ($items === []): ?>
        <p class="empty">Nothing here yet.</p>
    <?php endif; ?>
    <?php foreach ($items as $item): ?>
        <?php $anchor = 'item-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $item['id'] !== '' ? $item['id'] : (string) $item['published']); ?>
        <article id="<?= escape($anchor) ?>">
            <?php if ($item['title'] !== ''): ?>
                <h2><?php if ($item['link'] !== '' && isHttpUrl($item['link'])): ?><a href="<?= escape($item['link']) ?>"><?= escape($item['title']) ?></a><?php else: ?><?= escape($item['title']) ?><?php endif; ?></h2>
            <?php endif; ?>
            <p class="meta">
                <?php if ($item['published'] > 0): ?>
                    <a href="#<?= escape($anchor) ?>"><time datetime="<?= escape(gmdate('c', $item['published'])) ?>"><?= escape(gmdate('j M Y', $item['published'])) ?></time></a> ·
                <?php endif; ?>
                <a href="<?= escape($feedUrl($item['feedSlug'])) ?>"><?= escape($item['feedTitle']) ?></a>
            </p>
            <?php if ($item['description'] !== ''): ?>
                <?php // Stored descriptions were sanitized when saved; sanitize again in case a file was edited by hand. ?>
                <div class="description"><?= sanitizeItemHtml($item['description']) ?></div>
            <?php endif; ?>
            <?php if ($item['title'] === '' && $item['link'] !== '' && isHttpUrl($item['link'])): ?>
                <p class="source"><a href="<?= escape($item['link']) ?>"><?= escape($item['link']) ?></a></p>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</main>
</body>
</html>
<?php

    return (string) ob_get_clean();
}

$username = strtolower(trim(queryString('user')));
if (usernameError($username) !== null || !blogIsPublic($username)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Not found.\n");
}

$cachePath = userDirectory($username) . DIRECTORY_SEPARATOR . BLOG_CACHE_FILE;
$fingerprint = '<!-- ' . blogFingerprint($username) . " -->\n";
$cached = @file_get_contents($cachePath);
if (is_string($cached) && str_starts_with($cached, $fingerprint)) {
    $html = substr($cached, strlen($fingerprint));
} else {
    $html = renderBlog($username);
    // If the cache can't be written, the page is still served; it is just rebuilt next time.
    writeFileAtomically($cachePath, $fingerprint . $html, 0600);
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
echo $html;
