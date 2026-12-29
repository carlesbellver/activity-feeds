<?php
declare(strict_types=1);

/**
 * Item API: POST one new item to a feed using that feed's secret key.
 *
 * Send the key as the "key" body field or an "Authorization: Bearer <key>" header
 * (never in the query string, which web servers log). The body is form-encoded or JSON
 * with title, link, and description (title or description is required). There is no session or cookie here.
 * If the feed's owner has connected Mastodon, the new item is also posted there, unless the
 * body has mastodon=false (JSON false, or "false", "0", "no", or "off"). Bluesky works the same
 * way, with bluesky=false.
 *
 * With action=backup instead, the response is a ZIP of all the key owner's feeds, the same
 * download as the Backup button in Settings.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/accounts.php';
require_once __DIR__ . '/feeds.php';
require_once __DIR__ . '/mastodon.php';
require_once __DIR__ . '/bluesky.php';

const API_MAX_BODY_BYTES = 65536;

/** @param array<string, mixed> $body */
function apiRespond(int $status, array $body, array $headers = []): never
{
    http_response_code($status);
    foreach ($headers as $header) {
        header($header);
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

if (PHP_VERSION_ID < 80500) {
    http_response_code(500);
    exit('PHP 8.5 or newer is required.');
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', LOG_DIR . '/php-error.log');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    apiRespond(405, ['error' => 'method_not_allowed'], ['Allow: POST']);
}

if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > API_MAX_BODY_BYTES) {
    apiRespond(413, ['error' => 'body_too_large']);
}

$contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
if ($contentType === 'application/json') {
    $raw = (string) file_get_contents('php://input', false, null, 0, API_MAX_BODY_BYTES + 1);
    if (strlen($raw) > API_MAX_BODY_BYTES) {
        apiRespond(413, ['error' => 'body_too_large']);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
        apiRespond(400, ['error' => 'invalid_json']);
    }
    $input = $decoded;
} elseif ($contentType === 'application/x-www-form-urlencoded') {
    $input = $_POST;
} else {
    apiRespond(415, ['error' => 'unsupported_media_type']);
}

/** Reads a scalar field as a string; arrays and other types count as absent. */
function apiField(array $input, string $name): string
{
    $value = $input[$name] ?? '';

    return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
}

$token = '';
$authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (preg_match('/\ABearer\s+(\S+)\z/i', trim($authorization), $matches) === 1) {
    $token = $matches[1];
} else {
    $token = trim(apiField($input, 'key'));
}

$target = $token === '' ? null : findFeedForApiToken($token);
if ($target === null) {
    apiRespond(401, ['error' => 'invalid_key'], ['WWW-Authenticate: Bearer']);
}

$apiAction = trim(apiField($input, 'action'));
if ($apiAction === 'backup') {
    $backup = createFeedsBackup($target['username']);
    if ($backup['path'] === null) {
        recordEvent('api_backup_error', $target['username']);
        apiRespond(500, ['error' => 'backup_failed', 'message' => $backup['error']]);
    }
    recordEvent('api_backup_downloaded', $target['username']);
    $filename = 'activity-feeds-' . strtolower($target['username']) . '-' . gmdate('Y-m-d') . '.zip';
    http_response_code(200);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string) filesize($backup['path']));
    readfile($backup['path']);
    @unlink($backup['path']);
    exit;
}
if ($apiAction !== '') {
    apiRespond(400, ['error' => 'unknown_action']);
}

$title = trim(apiField($input, 'title'));
$link = trim(apiField($input, 'link'));
$description = trim(apiField($input, 'description'));
['errors' => $errors, 'html' => $descriptionHtml] = prepareItem($title, $link, $description);
if ($errors !== []) {
    apiRespond(422, ['error' => 'invalid_item', 'fields' => $errors]);
}

$itemId = createItem($target['username'], $target['slug'], $title, $link, $descriptionHtml);
if ($itemId === null) {
    recordEvent('api_item_create_error', $target['username']);
    apiRespond(500, ['error' => 'save_failed']);
}

recordEvent('api_item_created', $target['username']);
$response = [
    'id' => $itemId,
    'feed' => $target['slug'],
    'url' => publicFeedUrl($target['username'], $target['slug']),
];
/** Whether a body field asks to skip something: JSON false, or "false", "0", "no", or "off". */
function apiFieldIsFalse(array $input, string $name): bool
{
    $value = $input[$name] ?? true;

    return $value === false || $value === 0
        || (is_string($value) && in_array(strtolower(trim($value)), ['false', '0', 'no', 'off'], true));
}

// "mastodon" and "bluesky" are only present for services the user has connected: "posted",
// "failed" (with "<service>_error"), or "skipped". A failed post does not undo the item.
$services = [
    'mastodon' => [
        static fn (): ?array => postItemToMastodon($target['username'], $itemId, $title, $link, $descriptionHtml),
        static fn (): bool => readMastodonConnection($target['username']) !== null,
    ],
    'bluesky' => [
        static fn (): ?array => postItemToBluesky($target['username'], $title, $link, $descriptionHtml),
        static fn (): bool => readBlueskyConnection($target['username']) !== null,
    ],
];
foreach ($services as $service => [$post, $isConnected]) {
    if (apiFieldIsFalse($input, $service)) {
        if ($isConnected()) {
            $response[$service] = 'skipped';
        }
        continue;
    }
    $result = $post();
    if ($result !== null) {
        $response[$service] = $result['posted'] ? 'posted' : 'failed';
        if (!$result['posted']) {
            $response[$service . '_error'] = $result['error'];
        }
    }
}
apiRespond(201, $response);
