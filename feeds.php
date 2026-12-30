<?php
declare(strict_types=1);

/**
 * RSS 2.0 feed storage, validation, and request handling.
 *
 * Each feed is one RSS 2.0 XML file at <user>/<slug>.xml, served directly by
 * Apache (so it handles ETag, Last-Modified, and 304 responses itself). The slug
 * only ever contains [a-z0-9_-], so user text cannot escape the user directory.
 * The feed keeps at most maxItemsPerFeed() items, for readers; its full archive,
 * <user>/<slug>.archive.xml, keeps every item and is updated alongside it.
 * Requires accounts.php (escape, userDirectory, recordEvent), mastodon.php and bluesky.php
 * (posting new items, MASTODON_FILE, BLUESKY_FILE), plus the helpers and constants
 * defined in index.php (flash, redirect, USER_ACCESS_FILE_DENY_ALL) for the web-only functions.
 */

const FEED_ACTIONS = [
    'create_feed', 'update_feed', 'delete_feed', 'create_item', 'update_item', 'delete_item',
    'enable_api_key', 'disable_api_key',
];
const FEED_VIEWS = ['feed-new', 'feed-edit', 'feed', 'item-edit'];
const FEEDS_LOCK_FILE = '.feeds.lock';
// Per-feed API key files hold only the random secret: <user>/.key-<slug> (mode 0600, never served).
const API_KEY_FILE_PREFIX = '.key-';
const API_KEY_SECRET_PATTERN = '[a-f0-9]{48}';
const FEED_SLUG_MAX_BYTES = 64;
const DEFAULT_MAX_FEEDS_PER_USER = 50;
const DEFAULT_MAX_ITEMS_PER_FEED = 100;
const FEED_TITLE_MAX_BYTES = 200;
const FEED_LINK_MAX_BYTES = 500;
const FEED_DESCRIPTION_MAX_BYTES = 1000;
const ITEM_DESCRIPTION_MAX_BYTES = 5000;
// Raw input is capped before parsing; the sanitized result is capped again.
const ITEM_DESCRIPTION_INPUT_MAX_BYTES = 20000;
const ITEM_BLOCK_TAGS = ['p', 'ul', 'ol', 'li', 'blockquote'];
const ITEM_ALLOWED_TAGS = ['a', 'b', 'strong', 'i', 'em', 'p', 'br', 'ul', 'ol', 'li', 'blockquote'];
// Elements removed together with their contents; any other unlisted element is unwrapped.
const ITEM_DROPPED_TAGS = [
    'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'noscript', 'template',
    'textarea', 'title', 'select', 'head', 'svg', 'math', 'applet', 'audio', 'video', 'canvas',
];

function maxFeedsPerUser(): int
{
    $configured = defined('MAX_FEEDS_PER_USER') ? MAX_FEEDS_PER_USER : DEFAULT_MAX_FEEDS_PER_USER;

    return is_int($configured) && $configured > 0 ? $configured : DEFAULT_MAX_FEEDS_PER_USER;
}

function maxItemsPerFeed(): int
{
    $configured = defined('MAX_ITEMS_PER_FEED') ? MAX_ITEMS_PER_FEED : DEFAULT_MAX_ITEMS_PER_FEED;

    return is_int($configured) && $configured > 0 ? $configured : DEFAULT_MAX_ITEMS_PER_FEED;
}

function postString(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? $value : '';
}

function queryString(string $key): string
{
    $value = $_GET[$key] ?? '';

    return is_string($value) ? $value : '';
}

function validSlug(string $slug): bool
{
    return preg_match('/\A[a-z0-9_-]{1,' . FEED_SLUG_MAX_BYTES . '}\z/', $slug) === 1;
}

function slugError(string $slug): ?string
{
    if ($slug === '') {
        return 'The slug is required.';
    }
    if (strlen($slug) > FEED_SLUG_MAX_BYTES) {
        return 'The slug is too long (at most ' . FEED_SLUG_MAX_BYTES . ' characters).';
    }
    if (preg_match('/\A[a-z0-9_-]+\z/', $slug) !== 1) {
        return 'Use only lowercase letters, numbers, hyphens, and underscores.';
    }

    return null;
}

function validItemId(string $itemId): bool
{
    return preg_match('/\A[a-f0-9]{16}\z/', $itemId) === 1;
}

function feedPath(string $username, string $slug): string
{
    // Callers pass only slugs accepted by validSlug() or slugError(); neither allows dots or slashes.
    return userDirectory($username) . DIRECTORY_SEPARATOR . $slug . '.xml';
}

/** @return list<string> */
function feedSlugs(string $username): array
{
    $entries = @scandir(userDirectory($username));
    if ($entries === false) {
        return [];
    }

    $slugs = [];
    foreach ($entries as $entry) {
        if (preg_match('/\A([a-z0-9_-]{1,' . FEED_SLUG_MAX_BYTES . '})\.xml\z/', $entry, $matches) === 1) {
            $slugs[] = $matches[1];
        }
    }

    return $slugs;
}

function feedPageUrl(string $view, string $slug = '', string $itemId = ''): string
{
    $query = ['view' => $view];
    if ($slug !== '') {
        $query['feed'] = $slug;
    }
    if ($itemId !== '') {
        $query['item'] = $itemId;
    }

    return 'index.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function publicFeedUrl(string $username, string $slug): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (preg_match('/\A[a-z0-9.\-:\[\]]{1,255}\z/i', $host) !== 1) {
        $host = 'localhost';
    }
    $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');

    return ($https ? 'https' : 'http') . '://' . $host . $basePath . '/' . strtolower($username) . '/' . $slug . '.xml';
}

/** Absolute URL of a file in this app's directory, such as api.php. */
function appUrl(string $file): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (preg_match('/\A[a-z0-9.\-:\[\]]{1,255}\z/i', $host) !== 1) {
        $host = 'localhost';
    }
    $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');

    return ($https ? 'https' : 'http') . '://' . $host . $basePath . '/' . $file;
}

function apiUrl(): string
{
    return appUrl('api.php');
}

/**
 * A javascript: bookmarklet that opens this feed's add-item form in a new tab, prefilled
 * with the current page's title and address and any selected text as a Markdown quote.
 * The selection's Markdown and HTML characters are escaped so it stays plain text, and it
 * is shortened if needed to keep the request URL within what web servers accept.
 */
function bookmarkletCode(string $slug): string
{
    $target = appUrl('index.php') . '?' . http_build_query(['view' => 'feed', 'feed' => $slug], '', '&', PHP_QUERY_RFC3986);
    $script = <<<'JS'
        (() => {
            let s = String(getSelection()).replace(/\r\n?/g, '\n').replace(/\n\s*\n+/g, '\n').trim();
            let cut = false;
            while (encodeURIComponent(s).length > 5000) { s = s.slice(0, -50); cut = true; }
            const u = new URL(TARGET);
            u.searchParams.set('title', document.title.trim());
            u.searchParams.set('link', location.href);
            if (s) {
                s = s.replace(/[\\*_[\]]/g, '\\$&').replace(/&(?=#?[a-z0-9]+;)/gi, '&amp;').replace(/</g, '&lt;');
                u.searchParams.set('description', (s.trim() + (cut ? '…' : '')).split('\n').map((l) => '> ' + l.trim()).join('\n'));
            }
            u.hash = 'add-item';
            window.open(u.href, '_blank');
        })()
        JS;
    $script = preg_replace('/\s*\n\s*/', '', $script) ?? $script;

    return 'javascript:' . rawurlencode(str_replace('TARGET', json_encode($target, JSON_UNESCAPED_SLASHES), $script));
}

/**
 * Runs $callback while holding an exclusive lock on the user's feeds, so that
 * read-modify-write cycles cannot overwrite each other. Returns null on failure.
 */
function withFeedsLock(string $username, callable $callback): mixed
{
    $lockPath = userDirectory($username) . DIRECTORY_SEPARATOR . FEEDS_LOCK_FILE;
    $handle = @fopen($lockPath, 'c');
    if ($handle === false) {
        return null;
    }
    @chmod($lockPath, 0600);
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return null;
    }

    try {
        return $callback();
    } catch (Throwable $exception) {
        error_log('Feed operation failed: ' . $exception->getMessage());
        return null;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function newFeedDocument(string $title, string $link, string $description): DOMDocument
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $document->formatOutput = true;
    $rss = $document->createElement('rss');
    $rss->setAttribute('version', '2.0');
    $document->appendChild($rss);
    $channel = $document->createElement('channel');
    $rss->appendChild($channel);

    $fields = ['title' => $title, 'link' => $link, 'description' => $description, 'lastBuildDate' => gmdate(DATE_RSS)];
    foreach ($fields as $name => $value) {
        $element = $document->createElement($name);
        $element->appendChild($document->createTextNode($value));
        $channel->appendChild($element);
    }

    return $document;
}

function loadFeedDocument(string $path): ?DOMDocument
{
    $xml = @file_get_contents($path);
    if (!is_string($xml)) {
        return null;
    }

    $document = new DOMDocument('1.0', 'UTF-8');
    $document->preserveWhiteSpace = false;
    $document->formatOutput = true;
    $previousErrorHandling = libxml_use_internal_errors(true);
    $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrorHandling);

    return $loaded && channelOf($document) !== null ? $document : null;
}

/** Writes a temporary file and renames it over $path, so readers never see a partial file. */
function writeFileAtomically(string $path, string $contents, int $mode): bool
{
    $temporaryPath = dirname($path) . DIRECTORY_SEPARATOR . '.write.' . bin2hex(random_bytes(8)) . '.tmp';
    $saved = false;
    try {
        $saved = file_put_contents($temporaryPath, $contents, LOCK_EX) !== false;
        if ($saved) {
            @chmod($temporaryPath, $mode);
            $saved = @rename($temporaryPath, $path);
        }
    } finally {
        if (is_file($temporaryPath)) {
            @unlink($temporaryPath);
        }
    }

    return $saved;
}

function saveFeedDocument(string $path, DOMDocument $document): bool
{
    $xml = $document->saveXML();

    // Feeds are public, so Apache (which may run as another user) must be able to read them.
    return is_string($xml) && writeFileAtomically($path, $xml, 0644);
}

/**
 * The feed's full archive: the same feed with every item, without the item limit. Slugs
 * can't contain dots, so this name never clashes with a feed (and feedSlugs() skips it).
 */
function archivePath(string $username, string $slug): string
{
    return userDirectory($username) . DIRECTORY_SEPARATOR . $slug . '.archive.xml';
}

/**
 * Loads the feed's archive. A feed without one (created before archives existed) gets a copy
 * of the feed as loaded, so pass the feed before changing it; the archive then grows from there.
 */
function loadArchiveDocument(string $username, string $slug, DOMDocument $feedDocument): DOMDocument
{
    return loadFeedDocument(archivePath($username, $slug)) ?? clone $feedDocument;
}

/**
 * Applies $change to the archive's channel, updates its build date, and saves it. Called after
 * the feed itself is saved; a failed archive write is logged rather than failing the change,
 * since the feed is what readers use.
 *
 * @param callable(DOMDocument, DOMElement): void $change
 */
function saveArchiveChange(string $username, string $slug, DOMDocument $archive, callable $change): void
{
    $channel = channelOf($archive);
    if ($channel === null) {
        return;
    }
    $change($archive, $channel);
    touchFeed($archive, $channel);
    if (!saveFeedDocument(archivePath($username, $slug), $archive)) {
        error_log('The archive of feed ' . $slug . ' for ' . $username . ' could not be saved.');
    }
}

/** Inserts an item so the channel stays newest first by pubDate: before the first item not newer than it. */
function insertItemByDate(DOMElement $channel, DOMElement $item, int $published): void
{
    $next = null;
    foreach (itemElements($channel) as $existing) {
        $existingDate = strtotime(childText($existing, 'pubDate'));
        if ($existingDate === false || $existingDate <= $published) {
            $next = $existing;
            break;
        }
    }
    $channel->insertBefore($item, $next);
}

/** Stops Apache from serving anything in the user's directory (used when an account is deleted). */
function lockDownUserDirectory(string $username): bool
{
    $directory = userDirectory($username);

    if (!is_dir($directory)) {
        return false;
    }
    // Take the item API offline too: without its key file a deleted account can no longer post.
    // The Mastodon access token and Bluesky app password go as well.
    foreach (@scandir($directory) ?: [] as $entry) {
        if (str_starts_with($entry, API_KEY_FILE_PREFIX) || $entry === MASTODON_FILE || $entry === BLUESKY_FILE) {
            @unlink($directory . DIRECTORY_SEPARATOR . $entry);
        }
    }

    return writeFileAtomically($directory . DIRECTORY_SEPARATOR . '.htaccess', USER_ACCESS_FILE_DENY_ALL, 0644);
}

function apiKeyPath(string $username, string $slug): string
{
    // Callers pass only slugs accepted by validSlug(); it allows neither dots nor slashes.
    return userDirectory($username) . DIRECTORY_SEPARATOR . API_KEY_FILE_PREFIX . $slug;
}

/** Returns the feed's stored API secret, or null when API access is not enabled. */
function readApiKey(string $username, string $slug): ?string
{
    if (!validSlug($slug)) {
        return null;
    }
    $contents = @file_get_contents(apiKeyPath($username, $slug));
    $secret = is_string($contents) ? trim($contents) : '';

    return preg_match('/\A' . API_KEY_SECRET_PATTERN . '\z/', $secret) === 1 ? $secret : null;
}

/** Writes a fresh random secret (enabling API access, or replacing the old key). */
function createApiKey(string $username, string $slug): bool
{
    return withFeedsLock($username, static function () use ($username, $slug): bool {
        if (!is_file(feedPath($username, $slug))) {
            return false;
        }

        return writeFileAtomically(apiKeyPath($username, $slug), bin2hex(random_bytes(24)) . "\n", 0600);
    }) === true;
}

function deleteApiKey(string $username, string $slug): bool
{
    return withFeedsLock($username, static function () use ($username, $slug): bool {
        $path = apiKeyPath($username, $slug);

        return !file_exists($path) || @unlink($path);
    }) === true;
}

/** The token a client sends: it names the user and feed so the server can find the key file directly. */
function apiToken(string $username, string $slug, string $secret): string
{
    return strtolower($username) . '.' . $slug . '.' . $secret;
}

/**
 * Resolves an API token to the user and feed it grants access to, or null for any
 * problem (malformed, unknown user or feed, API disabled, wrong secret). Callers must
 * not reveal which of those it was.
 *
 * @return array{username: string, slug: string}|null
 */
function findFeedForApiToken(string $token): ?array
{
    $pattern = '/\A([a-zA-Z][a-zA-Z0-9_-]{2,31})\.([a-z0-9_-]{1,' . FEED_SLUG_MAX_BYTES . '})\.(' . API_KEY_SECRET_PATTERN . ')\z/';
    if (preg_match($pattern, $token, $matches) !== 1 || usernameError($matches[1]) !== null) {
        hash_equals(str_repeat('0', 48), str_repeat('1', 48));
        return null;
    }

    [, $username, $slug, $secret] = $matches;
    $stored = readApiKey($username, $slug);
    // Always compare something so unknown and known feeds take about the same time.
    if (!hash_equals($stored ?? str_repeat('0', 48), $secret) || $stored === null) {
        return null;
    }

    return ['username' => strtolower($username), 'slug' => $slug];
}

function channelOf(DOMDocument $document): ?DOMElement
{
    $root = $document->documentElement;
    if (!$root instanceof DOMElement || $root->tagName !== 'rss') {
        return null;
    }

    return childElement($root, 'channel');
}

function childElement(DOMElement $parent, string $name): ?DOMElement
{
    foreach ($parent->childNodes as $child) {
        if ($child instanceof DOMElement && $child->tagName === $name) {
            return $child;
        }
    }

    return null;
}

function childText(DOMElement $parent, string $name): string
{
    $child = childElement($parent, $name);

    return $child === null ? '' : $child->textContent;
}

function setChildText(DOMDocument $document, DOMElement $parent, string $name, string $text): void
{
    $element = childElement($parent, $name);
    if ($element === null) {
        $element = $document->createElement($name);
        $parent->appendChild($element);
    }
    while ($element->firstChild !== null) {
        $element->removeChild($element->firstChild);
    }
    $element->appendChild($document->createTextNode($text));
}

/** @return list<DOMElement> */
function itemElements(DOMElement $channel): array
{
    $items = [];
    foreach ($channel->childNodes as $child) {
        if ($child instanceof DOMElement && $child->tagName === 'item') {
            $items[] = $child;
        }
    }

    return $items;
}

function findItemElement(DOMElement $channel, string $itemId): ?DOMElement
{
    foreach (itemElements($channel) as $item) {
        if (childText($item, 'guid') === $itemId) {
            return $item;
        }
    }

    return null;
}

function buildItemElement(
    DOMDocument $document,
    string $itemId,
    string $title,
    string $link,
    string $descriptionHtml,
    string $pubDate
): DOMElement {
    $item = $document->createElement('item');
    $fields = ['title' => $title, 'link' => $link, 'description' => $descriptionHtml, 'pubDate' => $pubDate];
    foreach ($fields as $name => $value) {
        if ($value === '') {
            continue;
        }
        $element = $document->createElement($name);
        $element->appendChild($document->createTextNode($value));
        $item->appendChild($element);
    }

    $guid = $document->createElement('guid');
    $guid->setAttribute('isPermaLink', 'false');
    $guid->appendChild($document->createTextNode($itemId));
    $item->appendChild($guid);

    return $item;
}

function touchFeed(DOMDocument $document, DOMElement $channel): void
{
    setChildText($document, $channel, 'lastBuildDate', gmdate(DATE_RSS));
}

/**
 * @return array{slug: string, title: string, link: string, description: string, updated: int, itemCount: int,
 *     items: list<array{id: string, title: string, link: string, description: string, published: int}>}
 */
function parseFeedDocument(DOMDocument $document, string $slug, bool $withItems): array
{
    $channel = channelOf($document);
    if ($channel === null) {
        throw new RuntimeException('Feed document has no channel.');
    }

    $items = [];
    $itemCount = 0;
    foreach (itemElements($channel) as $item) {
        $itemCount++;
        if (!$withItems) {
            continue;
        }
        $published = strtotime(childText($item, 'pubDate'));
        $items[] = [
            'id' => childText($item, 'guid'),
            'title' => childText($item, 'title'),
            'link' => childText($item, 'link'),
            'description' => childText($item, 'description'),
            'published' => $published === false ? 0 : $published,
        ];
    }

    $updated = strtotime(childText($channel, 'lastBuildDate'));

    return [
        'slug' => $slug,
        'title' => childText($channel, 'title'),
        'link' => childText($channel, 'link'),
        'description' => childText($channel, 'description'),
        'updated' => $updated === false ? 0 : $updated,
        'itemCount' => $itemCount,
        'items' => $items,
    ];
}

/** @return array{slug: string, title: string, link: string, description: string, updated: int, itemCount: int, items: list<array{id: string, title: string, link: string, description: string, published: int}>}|null */
function readFeed(string $username, string $slug): ?array
{
    if (!validSlug($slug)) {
        return null;
    }
    $document = loadFeedDocument(feedPath($username, $slug));
    if ($document === null) {
        return null;
    }

    return parseFeedDocument($document, $slug, true);
}

/** @return list<array{slug: string, title: string, link: string, description: string, updated: int, itemCount: int, items: list<array{id: string, title: string, link: string, description: string, published: int}>}> */
function listFeeds(string $username): array
{
    $feeds = [];
    foreach (feedSlugs($username) as $slug) {
        $document = loadFeedDocument(feedPath($username, $slug));
        if ($document !== null) {
            $feeds[] = parseFeedDocument($document, $slug, false);
        }
    }
    usort($feeds, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

    return $feeds;
}

/** @return 'ok'|'slug_taken'|'limit'|'error' */
function createFeed(string $username, string $slug, string $title, string $link, string $description): string
{
    $status = withFeedsLock($username, static function () use ($username, $slug, $title, $link, $description): string {
        if (count(feedSlugs($username)) >= maxFeedsPerUser()) {
            return 'limit';
        }
        $path = feedPath($username, $slug);
        // rename() silently replaces existing files, so check explicitly (we hold the lock).
        if (file_exists($path)) {
            return 'slug_taken';
        }

        $document = newFeedDocument($title, $link, $description);
        if (!saveFeedDocument($path, $document)) {
            return 'error';
        }
        saveArchiveChange($username, $slug, clone $document, static function (): void {
        });

        return 'ok';
    });

    return is_string($status) ? $status : 'error';
}

/**
 * Updates a feed's channel fields and, when $newSlug differs, renames its file.
 * Content is saved under the current name first, so a failed rename loses nothing.
 *
 * @return 'ok'|'slug_taken'|'error'
 */
function updateFeed(string $username, string $slug, string $newSlug, string $title, string $link, string $description): string
{
    $status = withFeedsLock($username, static function () use ($username, $slug, $newSlug, $title, $link, $description): string {
        $path = feedPath($username, $slug);
        $newPath = feedPath($username, $newSlug);
        $document = loadFeedDocument($path);
        $channel = $document === null ? null : channelOf($document);
        if ($document === null || $channel === null) {
            return 'error';
        }
        if ($newSlug !== $slug && file_exists($newPath)) {
            return 'slug_taken';
        }

        $archive = loadArchiveDocument($username, $slug, $document);
        $setFields = static function (DOMDocument $document, DOMElement $channel) use ($title, $link, $description): void {
            setChildText($document, $channel, 'title', $title);
            setChildText($document, $channel, 'link', $link);
            setChildText($document, $channel, 'description', $description);
        };
        $setFields($document, $channel);
        touchFeed($document, $channel);
        if (!saveFeedDocument($path, $document)) {
            return 'error';
        }
        saveArchiveChange($username, $slug, $archive, $setFields);

        if ($newSlug === $slug) {
            return 'ok';
        }
        if (!@rename($path, $newPath)) {
            return 'error';
        }
        if (is_file(archivePath($username, $slug))) {
            @rename(archivePath($username, $slug), archivePath($username, $newSlug));
        }
        // The API token embeds the slug, so the key file follows the feed; the secret is unchanged.
        $keyPath = apiKeyPath($username, $slug);
        if (is_file($keyPath)) {
            @rename($keyPath, apiKeyPath($username, $newSlug));
        }

        return 'ok';
    });

    return is_string($status) ? $status : 'error';
}

function deleteFeed(string $username, string $slug): bool
{
    return withFeedsLock($username, static function () use ($username, $slug): bool {
        $path = feedPath($username, $slug);

        if (!is_file($path) || !@unlink($path)) {
            return false;
        }
        @unlink(archivePath($username, $slug));
        @unlink(apiKeyPath($username, $slug));

        return true;
    }) === true;
}

/**
 * Writes a ZIP of the user's feeds to a temporary file, for download. It holds only the
 * <slug>.xml feed files and their <slug>.archive.xml full archives, never API keys, the
 * Mastodon token, the Bluesky app password, or the password hash. Feeds are
 * read under the feeds lock, so each copy is complete. The caller deletes the file.
 *
 * @return array{path: ?string, error: ?string}
 */
function createFeedsBackup(string $username): array
{
    if (!class_exists('ZipArchive')) {
        return ['path' => null, 'error' => 'This web server can’t create ZIP files (PHP’s zip extension is missing).'];
    }
    $files = withFeedsLock($username, static function () use ($username): array {
        $files = [];
        foreach (feedSlugs($username) as $slug) {
            $xml = @file_get_contents(feedPath($username, $slug));
            if (is_string($xml)) {
                $files[$slug . '.xml'] = $xml;
            }
            $archive = @file_get_contents(archivePath($username, $slug));
            if (is_string($archive)) {
                $files[$slug . '.archive.xml'] = $archive;
            }
        }

        return $files;
    });
    if (!is_array($files)) {
        return ['path' => null, 'error' => 'Your feeds could not be read. Please try again.'];
    }
    if ($files === []) {
        return ['path' => null, 'error' => 'You have no feeds to back up yet.'];
    }

    $path = tempnam(sys_get_temp_dir(), 'feeds-backup-');
    $zip = new ZipArchive();
    if ($path === false || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
        if (is_string($path)) {
            @unlink($path);
        }
        return ['path' => null, 'error' => 'The backup could not be created. Please try again.'];
    }
    $folder = strtolower($username) . '-feeds/';
    foreach ($files as $name => $xml) {
        $zip->addFromString($folder . $name, $xml);
    }
    if (!$zip->close()) {
        @unlink($path);
        return ['path' => null, 'error' => 'The backup could not be created. Please try again.'];
    }

    return ['path' => $path, 'error' => null];
}

/** Adds an item dated $published (a Unix timestamp; now when null) and returns its id. */
function createItem(string $username, string $slug, string $title, string $link, string $descriptionHtml, ?int $published = null): ?string
{
    $published ??= time();
    $itemId = withFeedsLock($username, static function () use ($username, $slug, $title, $link, $descriptionHtml, $published): ?string {
        $path = feedPath($username, $slug);
        $document = loadFeedDocument($path);
        $channel = $document === null ? null : channelOf($document);
        if ($document === null || $channel === null) {
            return null;
        }

        $archive = loadArchiveDocument($username, $slug, $document);
        $itemId = bin2hex(random_bytes(8));
        $pubDate = gmdate(DATE_RSS, $published);
        // Newest first: readers sort by pubDate, and humans reading the XML expect it.
        insertItemByDate($channel, buildItemElement($document, $itemId, $title, $link, $descriptionHtml, $pubDate), $published);
        // Rolling feed: items are stored newest first, so drop from the end once over the cap.
        // The archive keeps them.
        foreach (array_slice(itemElements($channel), maxItemsPerFeed()) as $evicted) {
            $channel->removeChild($evicted);
        }
        touchFeed($document, $channel);
        if (!saveFeedDocument($path, $document)) {
            return null;
        }
        saveArchiveChange($username, $slug, $archive, static function (DOMDocument $archive, DOMElement $channel) use ($itemId, $title, $link, $descriptionHtml, $pubDate, $published): void {
            insertItemByDate($channel, buildItemElement($archive, $itemId, $title, $link, $descriptionHtml, $pubDate), $published);
        });

        return $itemId;
    });

    return is_string($itemId) ? $itemId : null;
}

function updateItem(string $username, string $slug, string $itemId, string $title, string $link, string $descriptionHtml): bool
{
    return withFeedsLock($username, static function () use ($username, $slug, $itemId, $title, $link, $descriptionHtml): bool {
        $path = feedPath($username, $slug);
        $document = loadFeedDocument($path);
        $channel = $document === null ? null : channelOf($document);
        $existing = $channel === null ? null : findItemElement($channel, $itemId);
        if ($document === null || $channel === null || $existing === null) {
            return false;
        }

        $archive = loadArchiveDocument($username, $slug, $document);
        $pubDate = childText($existing, 'pubDate');
        $pubDate = $pubDate === '' ? gmdate(DATE_RSS) : $pubDate;
        $replace = static function (DOMDocument $document, DOMElement $channel) use ($itemId, $title, $link, $descriptionHtml, $pubDate): void {
            $existing = findItemElement($channel, $itemId);
            if ($existing !== null) {
                $channel->replaceChild(buildItemElement($document, $itemId, $title, $link, $descriptionHtml, $pubDate), $existing);
            }
        };
        $replace($document, $channel);
        touchFeed($document, $channel);
        if (!saveFeedDocument($path, $document)) {
            return false;
        }
        saveArchiveChange($username, $slug, $archive, $replace);

        return true;
    }) === true;
}

function deleteItem(string $username, string $slug, string $itemId): bool
{
    return withFeedsLock($username, static function () use ($username, $slug, $itemId): bool {
        $path = feedPath($username, $slug);
        $document = loadFeedDocument($path);
        $channel = $document === null ? null : channelOf($document);
        $existing = $channel === null ? null : findItemElement($channel, $itemId);
        if ($document === null || $channel === null || $existing === null) {
            return false;
        }

        $archive = loadArchiveDocument($username, $slug, $document);
        $channel->removeChild($existing);
        touchFeed($document, $channel);
        if (!saveFeedDocument($path, $document)) {
            return false;
        }
        // Deleted on purpose, so it goes from the archive too.
        saveArchiveChange($username, $slug, $archive, static function (DOMDocument $archive, DOMElement $channel) use ($itemId): void {
            $existing = findItemElement($channel, $itemId);
            if ($existing !== null) {
                $channel->removeChild($existing);
            }
        });

        return true;
    }) === true;
}

function isHttpUrl(string $value): bool
{
    // FILTER_VALIDATE_URL accepts only ASCII, so check a copy with non-ASCII characters
    // percent-encoded (…/Tasmània → …/Tasm%C3%A0nia); the link itself is kept as typed.
    $ascii = preg_replace_callback('/[^\x00-\x7F]+/', static fn (array $m): string => rawurlencode($m[0]), $value) ?? '';
    if (filter_var($ascii, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $scheme = parse_url($value, PHP_URL_SCHEME);

    return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true);
}

function textFieldError(string $value, string $label, int $maxBytes, bool $required, bool $singleLine): ?string
{
    if ($value === '') {
        return $required ? $label . ' is required.' : null;
    }
    if (preg_match('//u', $value) !== 1) {
        return $label . ' must be valid UTF-8 text.';
    }
    // XML 1.0 cannot carry most control characters, so reject them up front.
    $forbidden = $singleLine
        ? '/[\x00-\x1F\x7F\x{FFFE}\x{FFFF}]/u'
        : '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFE}\x{FFFF}]/u';
    if (preg_match($forbidden, $value) === 1) {
        return $label . ' contains characters that are not allowed.';
    }
    if (strlen($value) > $maxBytes) {
        return $label . ' is too long (at most ' . $maxBytes . ' bytes).';
    }

    return null;
}

function webAddressError(string $value, string $label, bool $required): ?string
{
    $problem = textFieldError($value, $label, FEED_LINK_MAX_BYTES, $required, true);
    if ($problem !== null || $value === '') {
        return $problem;
    }

    return isHttpUrl($value) ? null : $label . ' must be a full address starting with http:// or https://.';
}

/** @return array<string, string> */
function feedFieldErrors(string $slug, string $title, string $link, string $description): array
{
    $errors = [];
    $problems = [
        'slug' => slugError($slug),
        'title' => textFieldError($title, 'The title', FEED_TITLE_MAX_BYTES, true, true),
        'link' => webAddressError($link, 'The link', true),
        'description' => textFieldError($description, 'The description', FEED_DESCRIPTION_MAX_BYTES, true, false),
    ];
    foreach ($problems as $field => $problem) {
        if ($problem !== null) {
            $errors[$field] = $problem;
        }
    }

    return $errors;
}

/**
 * Parses the add-item form's optional date, "YYYY-MM-DDTHH:MM" from a datetime-local input.
 * $offsetMinutes is the browser's time zone offset for that date, as JavaScript's
 * getTimezoneOffset() gives it (minutes behind UTC); without it the time is read as UTC.
 *
 * @return array{timestamp: ?int, error: ?string} timestamp is null when no date was given
 */
function parseItemDate(string $value, string $offsetMinutes): array
{
    $value = trim($value);
    if ($value === '') {
        return ['timestamp' => null, 'error' => null];
    }
    $date = false;
    if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?\z/', $value, $matches) === 1) {
        $format = isset($matches[1]) ? '!Y-m-d\TH:i:s' : '!Y-m-d\TH:i';
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        $problems = DateTimeImmutable::getLastErrors();
        if ($problems !== false && ($problems['warning_count'] > 0 || $problems['error_count'] > 0)) {
            $date = false;
        }
    }
    if ($date === false) {
        return ['timestamp' => null, 'error' => 'Enter a valid date and time.'];
    }

    $offset = preg_match('/\A-?\d{1,4}\z/', trim($offsetMinutes)) === 1 ? (int) trim($offsetMinutes) : 0;
    $timestamp = $date->getTimestamp() + (abs($offset) <= 18 * 60 ? $offset : 0) * 60;
    if ($timestamp < 0) {
        return ['timestamp' => null, 'error' => 'Use a date after 1970.'];
    }
    // A day of slack covers clock and time zone differences.
    if ($timestamp > time() + 86400) {
        return ['timestamp' => null, 'error' => 'The date can’t be in the future.'];
    }

    return ['timestamp' => $timestamp, 'error' => null];
}

/** @return array<string, string> */
function itemFieldErrors(string $title, string $link, string $rawDescription): array
{
    $errors = [];
    $problems = [
        'title' => textFieldError($title, 'The title', FEED_TITLE_MAX_BYTES, false, true),
        'link' => webAddressError($link, 'The link', false),
        'description' => textFieldError($rawDescription, 'The description', ITEM_DESCRIPTION_INPUT_MAX_BYTES, false, false),
    ];
    foreach ($problems as $field => $problem) {
        if ($problem !== null) {
            $errors[$field] = $problem;
        }
    }

    return $errors;
}

/**
 * Validates raw item fields, converts the description's Markdown, and sanitizes it. Shared by the web forms
 * and the API so both enforce the same rules.
 *
 * @return array{errors: array<string, string>, html: string}
 */
function prepareItem(string $title, string $link, string $rawDescription): array
{
    $errors = itemFieldErrors($title, $link, $rawDescription);
    $descriptionHtml = '';
    if ($errors === []) {
        $descriptionHtml = sanitizeItemHtml(markdownToHtml($rawDescription));
        if (strlen($descriptionHtml) > ITEM_DESCRIPTION_MAX_BYTES) {
            $errors['description'] = 'The description is too long (at most ' . ITEM_DESCRIPTION_MAX_BYTES . ' bytes).';
        }
        // RSS 2.0 requires at least one of title or description in each item.
        if ($title === '' && $descriptionHtml === '') {
            $errors['title'] = 'Add a title or a description.';
        }
    }

    return ['errors' => $errors, 'html' => $descriptionHtml];
}

/**
 * Reduces user-supplied item markup to a small whitelist of tags. Parsing uses
 * PHP's HTML5 parser; output is rebuilt from scratch rather than serialized, so
 * only whitelisted tags and a validated http(s) href on <a> can survive.
 * Without block tags, newlines become <br>; with them, whitespace is collapsed.
 */
function sanitizeItemHtml(string $html): string
{
    $html = trim(str_replace(["\r\n", "\r"], "\n", $html));
    if ($html === '') {
        return '';
    }

    $document = \Dom\HTMLDocument::createFromString(
        '<!DOCTYPE html><html><body>' . $html . '</body></html>',
        LIBXML_NOERROR,
        'UTF-8'
    );
    $body = $document->body;
    if ($body === null) {
        return '';
    }

    $hasBlocks = preg_match('/<\s*(?:p|ul|ol|li|blockquote)\b/i', $html) === 1;

    return trim(sanitizeChildren($body, $hasBlocks));
}

function sanitizeChildren(\Dom\Node $parent, bool $hasBlocks): string
{
    $parentName = $parent instanceof \Dom\Element ? strtolower($parent->localName) : '';
    $output = '';

    foreach ($parent->childNodes as $node) {
        if ($node instanceof \Dom\Text) {
            $text = $node->data;
            if ($hasBlocks) {
                $text = preg_replace('/\s+/u', ' ', $text) ?? '';
                if (trim($text) === '' && in_array($parentName, ['body', 'ul', 'ol'], true)) {
                    continue;
                }
                $output .= escape($text);
            } else {
                $output .= str_replace("\n", '<br>', escape($text));
            }
            continue;
        }
        if (!$node instanceof \Dom\Element) {
            continue;
        }

        $name = strtolower($node->localName);
        if ($node->namespaceURI !== 'http://www.w3.org/1999/xhtml' || in_array($name, ITEM_DROPPED_TAGS, true)) {
            continue;
        }

        if ($name === 'br') {
            $output .= '<br>';
            continue;
        }

        $inner = sanitizeChildren($node, $hasBlocks);
        if ($name === 'a') {
            $href = trim($node->getAttribute('href'));
            $output .= isHttpUrl($href) && strlen($href) <= FEED_LINK_MAX_BYTES
                ? '<a href="' . escape($href) . '">' . $inner . '</a>'
                : $inner;
        } elseif (in_array($name, ITEM_ALLOWED_TAGS, true)) {
            $output .= '<' . $name . '>' . $inner . '</' . $name . '>';
        } else {
            $output .= $inner;
        }
    }

    return $output;
}

/**
 * Converts the Markdown subset allowed in item descriptions to HTML: **bold** or __bold__,
 * *italics* or _italics_, [links](https://…), flat lists whose lines start with -, *, +,
 * or a number followed by . or ), and one-paragraph quotes whose lines start with >
 * (not nested). A backslash escapes a Markdown character. HTML the user
 * typed passes through untouched; if it already has block tags, only inline syntax is
 * converted. The result must still go through sanitizeItemHtml().
 */
function markdownToHtml(string $markdown): string
{
    $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
    if (preg_match('/<\s*(?:p|ul|ol|li|blockquote)\b/i', $markdown) === 1) {
        return markdownInlineToHtml($markdown);
    }

    // Blocks are ['p'|'blockquote', lines] or ['ul'|'ol', items]; a blank line ends any block.
    $blocks = [];
    $current = null;
    $hasBlocks = false;
    foreach (explode("\n", $markdown) as $line) {
        if (preg_match('/^ {0,3}>[ \t]?(.*)$/', $line, $matches) === 1) {
            if ($current !== null && $current[0] !== 'blockquote') {
                $blocks[] = $current;
                $current = null;
            }
            $current ??= ['blockquote', []];
            if (trim($matches[1]) !== '') {
                $current[1][] = $matches[1];
            }
            $hasBlocks = true;
        } elseif (preg_match('/^ {0,3}(?:([-*+])|\d{1,9}[.)])[ \t]+(\S.*)$/', $line, $matches) === 1) {
            $type = $matches[1] !== '' ? 'ul' : 'ol';
            if ($current === null || $current[0] !== $type) {
                if ($current !== null) {
                    $blocks[] = $current;
                }
                $current = [$type, []];
            }
            $current[1][] = $matches[2];
            $hasBlocks = true;
        } elseif (trim($line) === '') {
            if ($current !== null) {
                $blocks[] = $current;
            }
            $current = null;
        } else {
            if ($current !== null && $current[0] !== 'p') {
                $blocks[] = $current;
                $current = null;
            }
            $current ??= ['p', []];
            $current[1][] = $line;
        }
    }
    if ($current !== null) {
        $blocks[] = $current;
    }

    // Without lists or quotes, keep plain line breaks, which sanitizeItemHtml() turns into <br>.
    if (!$hasBlocks) {
        return markdownInlineToHtml($markdown);
    }

    $html = '';
    foreach ($blocks as [$type, $lines]) {
        if ($type === 'p' || $type === 'blockquote') {
            if ($lines !== []) {
                $html .= '<' . $type . '>' . str_replace("\n", '<br>', markdownInlineToHtml(trim(implode("\n", $lines)))) . '</' . $type . '>';
            }
            continue;
        }
        $html .= '<' . $type . '>';
        foreach ($lines as $item) {
            $html .= '<li>' . markdownInlineToHtml(trim($item)) . '</li>';
        }
        $html .= '</' . $type . '>';
    }

    return $html;
}

/** Converts inline Markdown in the text between any HTML tags, leaving the tags as they are. */
function markdownInlineToHtml(string $text): string
{
    $parts = preg_split('/(<[^>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return $text;
    }
    $html = '';
    foreach ($parts as $index => $part) {
        $html .= $index % 2 === 1 ? $part : markdownTextToHtml($part);
    }

    return $html;
}

function markdownTextToHtml(string $text): string
{
    // Escaped characters and link markup are set aside so emphasis rules cannot touch them.
    $held = [];
    $hold = static function (string $html) use (&$held): string {
        $held[] = $html;

        return "\x01" . (count($held) - 1) . "\x02";
    };
    $text = preg_replace_callback('/\\\\([\\\\*_\[\]()\-+.!#`>])/', static fn (array $m): string => $hold($m[1]), $text) ?? $text;
    $text = preg_replace_callback(
        '/\[([^\[\]]*)\]\((https?:\/\/[^\s()<>]+)\)/i',
        static fn (array $m): string => $hold('<a href="' . escape($m[2]) . '">') . $m[1] . $hold('</a>'),
        $text
    ) ?? $text;

    $span = '((?:(?!\n[ \t]*\n).)+?)';
    $notWord = '(?<![\p{L}\p{N}_])';
    $notWordAfter = '(?![\p{L}\p{N}_])';
    $text = preg_replace('/\*\*(?=\S)' . $span . '(?<=\S)\*\*/su', '<strong>$1</strong>', $text) ?? $text;
    $text = preg_replace('/' . $notWord . '__(?=\S)' . $span . '(?<=\S)__' . $notWordAfter . '/su', '<strong>$1</strong>', $text) ?? $text;
    $text = preg_replace('/\*(?=[^\s*])' . $span . '(?<=[^\s*])\*/su', '<em>$1</em>', $text) ?? $text;
    $text = preg_replace('/' . $notWord . '_(?=[^\s_])' . $span . '(?<=[^\s_])_' . $notWordAfter . '/su', '<em>$1</em>', $text) ?? $text;

    return preg_replace_callback('/\x01(\d+)\x02/', static fn (array $m): string => $held[(int) $m[1]], $text) ?? $text;
}

/**
 * Turns stored description markup back into the Markdown the user would type in the
 * edit form, so saving it again gives the same result. Markup that this Markdown subset
 * cannot express (such as nested lists) is returned as HTML, with its text escaped.
 */
function itemDescriptionForEditing(string $storedHtml): string
{
    if ($storedHtml === '') {
        return '';
    }
    $document = \Dom\HTMLDocument::createFromString(
        '<!DOCTYPE html><html><body>' . $storedHtml . '</body></html>',
        LIBXML_NOERROR,
        'UTF-8'
    );
    $body = $document->body;
    if ($body === null) {
        return '';
    }
    if (preg_match('/<\s*(?:p|ul|ol|li|blockquote)\b/i', $storedHtml) !== 1) {
        return markdownParagraph(markdownFromNodes($body->childNodes, "\n"));
    }

    $blocks = [];
    $loose = [];
    foreach ($body->childNodes as $node) {
        $name = $node instanceof \Dom\Element ? strtolower($node->localName) : '';
        if ($name === 'li' || !markdownCanExpress($node)) {
            return markdownFallbackHtml($body->childNodes);
        }
        if (!in_array($name, ['p', 'ul', 'ol', 'blockquote'], true)) {
            $loose[] = $node;
            continue;
        }
        $blocks[] = markdownParagraph(markdownFromNodes($loose, "\n"));
        $loose = [];
        if ($name === 'p') {
            $blocks[] = markdownParagraph(markdownFromNodes($node->childNodes, "\n"));
            continue;
        }
        if ($name === 'blockquote') {
            $quote = markdownParagraph(markdownFromNodes($node->childNodes, "\n"));
            $blocks[] = $quote === '' ? '' : (preg_replace('/^/m', '> ', $quote) ?? $quote);
            continue;
        }
        $items = [];
        foreach ($node->childNodes as $item) {
            $marker = $name === 'ul' ? '- ' : (count($items) + 1) . '. ';
            $items[] = $marker . markdownParagraph(markdownFromNodes($item->childNodes, '<br>'));
        }
        $blocks[] = implode("\n", $items);
    }
    $blocks[] = markdownParagraph(markdownFromNodes($loose, "\n"));

    return implode("\n\n", array_filter($blocks, static fn (string $block): bool => $block !== ''));
}

/**
 * Whether Markdown can express a node: inline content, a paragraph or quote of inline
 * content, or a list whose items hold only inline content.
 */
function markdownCanExpress(\Dom\Node $node, string $context = 'block'): bool
{
    if (!$node instanceof \Dom\Element) {
        return true;
    }
    $name = strtolower($node->localName);
    $allowed = match ($context) {
        'block' => ['p', 'ul', 'ol', 'blockquote', 'a', 'b', 'strong', 'i', 'em', 'br'],
        'list' => ['li'],
        default => ['a', 'b', 'strong', 'i', 'em', 'br'],
    };
    if (!in_array($name, $allowed, true)) {
        return false;
    }
    $childContext = $name === 'ul' || $name === 'ol' ? 'list' : 'inline';
    foreach ($node->childNodes as $child) {
        if ($childContext === 'list' && $child instanceof \Dom\Text) {
            return false;
        }
        if (!markdownCanExpress($child, $childContext)) {
            return false;
        }
    }

    return true;
}

/** @param iterable<\Dom\Node> $nodes */
function markdownFromNodes(iterable $nodes, string $lineBreak): string
{
    $markdown = '';
    foreach ($nodes as $node) {
        if ($node instanceof \Dom\Text) {
            $markdown .= markdownEscapeText($node->data);
            continue;
        }
        if (!$node instanceof \Dom\Element) {
            continue;
        }
        $name = strtolower($node->localName);
        $inner = markdownFromNodes($node->childNodes, $lineBreak);
        $markdown .= match ($name) {
            'br' => $lineBreak,
            'b', 'strong' => markdownWrap($inner, '**'),
            // Underscores keep italics next to bold unambiguous (***x*** cannot be read back).
            'i', 'em' => markdownWrap($inner, preg_match('/^\s*\*|\*\s*$/', $inner) === 1
                || in_array(strtolower($node->parentNode?->localName ?? ''), ['b', 'strong'], true) ? '_' : '*'),
            'a' => '[' . $inner . '](' . str_replace(['(', ')', ' '], ['%28', '%29', '%20'], $node->getAttribute('href')) . ')',
            default => $inner,
        };
    }

    return $markdown;
}

/** Puts emphasis markers around text, keeping surrounding whitespace outside them. */
function markdownWrap(string $inner, string $marker): string
{
    if (trim($inner) === '' || preg_match('/^(\s*)(.*?)(\s*)$/su', $inner, $matches) !== 1) {
        return $inner;
    }

    return $matches[1] . $marker . $matches[2] . $marker . $matches[3];
}

/** Escapes plain text so neither the Markdown nor the HTML step reads it as markup. */
function markdownEscapeText(string $text): string
{
    $text = preg_replace('/[\\\\*_\[\]]/', '\\\\$0', $text) ?? $text;
    $text = preg_replace('/&(?=#?[a-z0-9]+;)/i', '&amp;', $text) ?? $text;

    return str_replace('<', '&lt;', $text);
}

/** Tidies a paragraph's lines and escapes any that would otherwise start a list or quote. */
function markdownParagraph(string $markdown): string
{
    $markdown = trim(preg_replace('/[ \t]*\n[ \t]*/', "\n", $markdown) ?? $markdown);
    $markdown = preg_replace('/^>/m', '\\\\>', $markdown) ?? $markdown;
    $markdown = preg_replace('/^([-+])(?=[ \t])/m', '\\\\$1', $markdown) ?? $markdown;

    return preg_replace('/^(\d{1,9})([.)])(?=[ \t])/m', '$1\\\\$2', $markdown) ?? $markdown;
}

/**
 * Writes markup back as HTML, escaping its text for Markdown. Used when Markdown cannot
 * express the structure; HTML block tags in the input turn off Markdown's block syntax.
 *
 * @param iterable<\Dom\Node> $nodes
 */
function markdownFallbackHtml(iterable $nodes): string
{
    $html = '';
    foreach ($nodes as $node) {
        if ($node instanceof \Dom\Text) {
            $html .= markdownEscapeText($node->data);
            continue;
        }
        if (!$node instanceof \Dom\Element) {
            continue;
        }
        $name = strtolower($node->localName);
        $inner = markdownFallbackHtml($node->childNodes);
        $html .= match ($name) {
            'br' => '<br>',
            'a' => '<a href="' . escape($node->getAttribute('href')) . '">' . $inner . '</a>',
            default => '<' . $name . '>' . $inner . '</' . $name . '>',
        };
    }

    return $html;
}

/** Plain-text excerpt of stored description markup for list rows (not HTML-escaped). */
function itemExcerpt(string $storedHtml, int $maxCharacters = 160): string
{
    $text = html_entity_decode(strip_tags(str_replace('<', ' <', $storedHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if (preg_match('/\A.{0,' . $maxCharacters . '}/su', $text, $matches) !== 1 || $matches[0] === $text) {
        return $text;
    }

    return rtrim($matches[0]) . '…';
}

/**
 * @param array<string, string> $errors
 * @param array<string, string> $values
 * @param array<string, mixed>|null $preview see itemPreview()
 * @return array{view: string, errors: array<string, string>, values: array<string, string>, slug: string, itemId: string,
 *     preview: array<string, mixed>|null}
 */
function feedActionResult(string $view, array $errors, array $values, string $slug, string $itemId, ?array $preview = null): array
{
    return ['view' => $view, 'errors' => $errors, 'values' => $values, 'slug' => $slug, 'itemId' => $itemId, 'preview' => $preview];
}

/**
 * What a valid item would look like, for the Preview button: its stored description HTML and,
 * for each service it will be posted to (a new item, the service connected, and its checkbox
 * ticked), the exact post.
 *
 * @return array{title: string, link: string, html: string, mastodon: ?string, mastodonLength: int, mastodonMax: int,
 *     bluesky: ?array{text: string, length: int, cardTitle: string, cardUri: string}}
 */
function itemPreview(string $username, string $title, string $link, string $descriptionHtml, bool $toMastodon, bool $toBluesky): array
{
    $connection = $toMastodon ? readMastodonConnection($username) : null;
    $post = $connection === null ? null
        : mastodonStatusText($title, $descriptionHtml, $link, $connection['maxCharacters'], $connection['urlLength']);

    $bluesky = null;
    if ($toBluesky && readBlueskyConnection($username) !== null) {
        $blueskyPost = blueskyPost($title, $descriptionHtml, $link);
        $bluesky = [
            'text' => $blueskyPost['text'],
            'length' => blueskyLength($blueskyPost['text']),
            'cardTitle' => $blueskyPost['embed']['external']['title'] ?? '',
            'cardUri' => $blueskyPost['embed']['external']['uri'] ?? '',
        ];
    }

    return [
        'title' => $title,
        'link' => $link,
        'html' => $descriptionHtml,
        'mastodon' => $post,
        'mastodonLength' => $post === null ? 0 : mastodonLength($post, $connection['urlLength']),
        'mastodonMax' => $connection['maxCharacters'] ?? 0,
        'bluesky' => $bluesky,
    ];
}

/**
 * Handles one signed-in feed POST action. Successful actions flash a message and
 * redirect (never returning); otherwise the view and form state to re-render are returned.
 *
 * @return array{view: string, errors: array<string, string>, values: array<string, string>, slug: string, itemId: string}
 */
function handleFeedAction(string $action, string $username): array
{
    $slug = postString('feed');
    $itemId = postString('item');
    $title = trim(postString('title'));
    $link = trim(postString('link'));
    $description = trim(postString('description'));
    // 'feed' names the feed being acted on; 'slug' is the (new) file name the user typed.
    $newSlug = trim(postString('slug'));
    $values = ['slug' => $newSlug, 'title' => $title, 'link' => $link, 'description' => $description];
    // The add-item form's "Post to Mastodon" checkbox (shown only when Mastodon is connected).
    $postToMastodon = postString('post_to_mastodon') === '1';
    $values['post_to_mastodon'] = $postToMastodon ? '1' : '0';
    $postToBluesky = postString('post_to_bluesky') === '1';
    $values['post_to_bluesky'] = $postToBluesky ? '1' : '0';
    $values['published'] = trim(postString('published'));

    if ($action === 'create_feed') {
        $errors = feedFieldErrors($newSlug, $title, $link, $description);
        if ($errors === []) {
            $status = createFeed($username, $newSlug, $title, $link, $description);
            if ($status === 'ok') {
                recordEvent('feed_created', $username);
                flash('success', 'Feed created. Add your first item below.');
                redirect('feed', ['feed' => $newSlug]);
            }
            if ($status === 'slug_taken') {
                $errors['slug'] = 'You already have a feed with that slug. Choose another.';
            } elseif ($status === 'limit') {
                $errors['form'] = 'You can have at most ' . maxFeedsPerUser() . ' feeds. Delete one before creating another.';
            } else {
                $errors['form'] = 'The feed could not be saved. Please try again.';
                recordEvent('feed_create_error', $username);
            }
        }

        return feedActionResult('feed-new', $errors, $values, '', '');
    }

    $feed = readFeed($username, $slug);
    if ($feed === null) {
        flash('error', 'That feed could not be found.');
        redirect();
    }

    if ($action === 'update_feed') {
        $errors = feedFieldErrors($newSlug, $title, $link, $description);
        if ($errors === []) {
            $status = updateFeed($username, $slug, $newSlug, $title, $link, $description);
            if ($status === 'ok') {
                recordEvent($newSlug === $slug ? 'feed_updated' : 'feed_renamed', $username);
                flash('success', 'Feed details saved.');
                redirect('feed', ['feed' => $newSlug]);
            }
            if ($status === 'slug_taken') {
                $errors['slug'] = 'You already have a feed with that slug. Choose another.';
            } else {
                $errors['form'] = 'The feed could not be saved. Please try again.';
                recordEvent('feed_update_error', $username);
            }
        }

        return feedActionResult('feed-edit', $errors, $values, $slug, '');
    }

    if ($action === 'enable_api_key') {
        if (createApiKey($username, $slug)) {
            recordEvent('api_key_created', $username);
            flash('success', 'API key ready. Any earlier key for this feed no longer works.');
        } else {
            flash('error', 'The API key could not be created. Please try again.');
        }
        redirect('feed-edit', ['feed' => $slug]);
    }

    if ($action === 'disable_api_key') {
        if (deleteApiKey($username, $slug)) {
            recordEvent('api_key_deleted', $username);
            flash('success', 'API access turned off for this feed.');
        } else {
            flash('error', 'The API key could not be removed. Please try again.');
        }
        redirect('feed-edit', ['feed' => $slug]);
    }

    if ($action === 'delete_feed') {
        if (deleteFeed($username, $slug)) {
            recordEvent('feed_deleted', $username);
            flash('success', 'Feed deleted.');
            redirect();
        }
        recordEvent('feed_delete_error', $username);

        return feedActionResult('feed-edit', ['form' => 'The feed could not be deleted. Please try again.'], [], $slug, '');
    }

    $previewing = postString('preview') === '1';

    if ($action === 'create_item') {
        ['errors' => $errors, 'html' => $descriptionHtml] = prepareItem($title, $link, $description);
        ['timestamp' => $published, 'error' => $dateError] = parseItemDate($values['published'], postString('tz_offset'));
        if ($dateError !== null) {
            $errors['published'] = $dateError;
        }
        if ($errors === [] && $previewing) {
            return feedActionResult('feed', [], $values, $slug, '', itemPreview($username, $title, $link, $descriptionHtml, $postToMastodon, $postToBluesky));
        }
        if ($errors === []) {
            $newItemId = createItem($username, $slug, $title, $link, $descriptionHtml, $published);
            if ($newItemId !== null) {
                recordEvent('item_created', $username);
                // Each result is null when that service isn't connected or its box was unticked.
                $results = [
                    'Mastodon' => $postToMastodon ? postItemToMastodon($username, $newItemId, $title, $link, $descriptionHtml) : null,
                    'Bluesky' => $postToBluesky ? postItemToBluesky($username, $title, $link, $descriptionHtml) : null,
                ];
                $posted = [];
                $failures = [];
                foreach ($results as $service => $result) {
                    if ($result !== null && $result['posted']) {
                        $posted[] = $service;
                    } elseif ($result !== null) {
                        $failures[] = $service . ': ' . $result['error'];
                    }
                }
                $message = 'Item added' . ($posted === [] ? '' : ' and posted to ' . implode(' and ', $posted));
                if ($failures === []) {
                    flash('success', $message . '.');
                } else {
                    flash('error', $message . ', but posting failed. ' . implode(' ', $failures));
                }
                redirect('feed', ['feed' => $slug]);
            }
            $errors['form'] = 'The item could not be saved. Please try again.';
            recordEvent('item_create_error', $username);
        }

        return feedActionResult('feed', $errors, $values, $slug, '');
    }

    $itemExists = false;
    foreach ($feed['items'] as $item) {
        if ($item['id'] === $itemId) {
            $itemExists = true;
            break;
        }
    }
    if (!validItemId($itemId) || !$itemExists) {
        flash('error', 'That item could not be found.');
        redirect('feed', ['feed' => $slug]);
    }

    if ($action === 'update_item') {
        ['errors' => $errors, 'html' => $descriptionHtml] = prepareItem($title, $link, $description);
        if ($errors === [] && $previewing) {
            return feedActionResult('item-edit', [], $values, $slug, $itemId, itemPreview($username, $title, $link, $descriptionHtml, false, false));
        }
        if ($errors === []) {
            if (updateItem($username, $slug, $itemId, $title, $link, $descriptionHtml)) {
                recordEvent('item_updated', $username);
                flash('success', 'Item saved.');
                redirect('feed', ['feed' => $slug]);
            }
            $errors['form'] = 'The item could not be saved. Please try again.';
            recordEvent('item_update_error', $username);
        }

        return feedActionResult('item-edit', $errors, $values, $slug, $itemId);
    }

    // delete_item
    if (deleteItem($username, $slug, $itemId)) {
        recordEvent('item_deleted', $username);
        flash('success', 'Item deleted.');
        redirect('feed', ['feed' => $slug]);
    }
    recordEvent('item_delete_error', $username);

    return feedActionResult('feed', ['form' => 'The item could not be deleted. Please try again.'], [], $slug, '');
}
