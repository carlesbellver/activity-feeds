<?php
declare(strict_types=1);

/**
 * Per-user Bluesky cross-posting: each newly added feed item (from the web form or the item
 * API) can be posted to the user's Bluesky account. Edits and deletions are not sent.
 *
 * The connection lives in <user>/.bluesky (mode 0600, never served) as JSON with the server
 * (PDS, normally https://bsky.social), the handle, an app password, the account's DID, and the
 * current session tokens. The app password is kept so an expired session can be renewed.
 * Requires accounts.php and feeds.php.
 */

require_once __DIR__ . '/crosspost.php';

const BLUESKY_FILE = '.bluesky';
const BLUESKY_ACTIONS = ['connect_bluesky', 'disconnect_bluesky'];
const BLUESKY_DEFAULT_SERVER = 'https://bsky.social';
// The app.bsky.feed.post lexicon limits a post's text to 300 graphemes and 3,000 bytes.
const BLUESKY_MAX_GRAPHEMES = 300;
const BLUESKY_MAX_BYTES = 3000;
const BLUESKY_FIELD_MAX_BYTES = 253;

function blueskyPath(string $username): string
{
    return userDirectory($username) . DIRECTORY_SEPARATOR . BLUESKY_FILE;
}

/** @return array{server: string, identifier: string, appPassword: string, did: string, handle: string, accessJwt: string, refreshJwt: string}|null */
function readBlueskyConnection(string $username): ?array
{
    $contents = @file_get_contents(blueskyPath($username));
    $data = is_string($contents) ? json_decode($contents, true) : null;
    if (!is_array($data)) {
        return null;
    }
    $connection = [];
    foreach (['server', 'identifier', 'appPassword', 'did', 'handle', 'accessJwt', 'refreshJwt'] as $key) {
        if (!is_string($data[$key] ?? null)) {
            return null;
        }
        $connection[$key] = $data[$key];
    }

    return crossPostServerUrl($connection['server']) === $connection['server'] ? $connection : null;
}

/** @param array{server: string, identifier: string, appPassword: string, did: string, handle: string, accessJwt: string, refreshJwt: string} $connection */
function saveBlueskyConnection(string $username, array $connection): bool
{
    $json = json_encode($connection, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return is_string($json) && writeFileAtomically(blueskyPath($username), $json . "\n", 0600);
}

/**
 * Calls an XRPC method on the server with a JSON body (null for none).
 *
 * @param array<string, mixed>|null $payload
 * @return array{status: int, body: mixed, error: ?string}
 */
function blueskyRequest(string $server, string $method, ?array $payload, ?string $token): array
{
    $headers = [];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $body = null;
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    return crossPostRequest('POST', $server, '/xrpc/' . $method, $headers, $body === false ? '' : $body);
}

/** The error code and message Bluesky sends with a failed request, if any. */
function blueskyErrorText(array $response): string
{
    $body = is_array($response['body']) ? $response['body'] : [];
    $message = is_string($body['message'] ?? null) ? $body['message'] : (is_string($body['error'] ?? null) ? $body['error'] : '');

    return 'Bluesky answered with HTTP ' . $response['status'] . ($message !== '' ? ': ' . itemExcerpt(escape($message), 200) : '.');
}

/**
 * Signs in with the handle and app password, and saves the connection.
 *
 * @return array<string, string> errors keyed by form field ('bluesky_identifier', 'bluesky_password', 'bluesky_server', 'bluesky')
 */
function connectBluesky(string $username, string $identifier, string $appPassword, string $serverInput): array
{
    $errors = [];
    $identifier = ltrim(trim($identifier), '@');
    if ($identifier === '') {
        $errors['bluesky_identifier'] = 'Enter your Bluesky handle, such as alice.bsky.social.';
    } elseif (strlen($identifier) > BLUESKY_FIELD_MAX_BYTES || preg_match('/\A[\x21-\x7E]+\z/', $identifier) !== 1) {
        $errors['bluesky_identifier'] = 'That doesn’t look like a Bluesky handle.';
    }
    if ($appPassword === '') {
        $errors['bluesky_password'] = 'Enter an app password.';
    } elseif (strlen($appPassword) > BLUESKY_FIELD_MAX_BYTES || preg_match('/\A[\x21-\x7E]+\z/', $appPassword) !== 1) {
        $errors['bluesky_password'] = 'That doesn’t look like an app password.';
    }
    $server = trim($serverInput) === '' ? BLUESKY_DEFAULT_SERVER : crossPostServerUrl($serverInput);
    if ($server === null) {
        $errors['bluesky_server'] = 'Enter your server’s address, or leave it empty for bsky.social.';
    }
    if ($errors !== [] || $server === null) {
        return $errors;
    }

    $session = blueskyRequest($server, 'com.atproto.server.createSession', ['identifier' => $identifier, 'password' => $appPassword], null);
    if ($session['error'] !== null) {
        return ['bluesky_server' => $session['error']];
    }
    if ($session['status'] === 401) {
        return ['bluesky_password' => 'Bluesky rejected this handle and app password.'];
    }
    $body = is_array($session['body']) ? $session['body'] : [];
    if ($session['status'] !== 200 || !is_string($body['did'] ?? null) || !is_string($body['accessJwt'] ?? null) || !is_string($body['refreshJwt'] ?? null)) {
        return ['bluesky' => blueskyErrorText($session)];
    }

    $saved = saveBlueskyConnection($username, [
        'server' => $server,
        'identifier' => $identifier,
        'appPassword' => $appPassword,
        'did' => $body['did'],
        'handle' => is_string($body['handle'] ?? null) ? $body['handle'] : $identifier,
        'accessJwt' => $body['accessJwt'],
        'refreshJwt' => $body['refreshJwt'],
    ]);

    return $saved ? [] : ['bluesky' => 'The Bluesky connection could not be saved. Please try again.'];
}

function disconnectBluesky(string $username): bool
{
    $path = blueskyPath($username);

    return !file_exists($path) || @unlink($path);
}

/** Whether a response means the session token has expired or is no longer valid. */
function blueskySessionExpired(array $response): bool
{
    $error = is_array($response['body']) && is_string($response['body']['error'] ?? null) ? $response['body']['error'] : '';

    return in_array($response['status'], [400, 401], true) && in_array($error, ['ExpiredToken', 'InvalidToken'], true);
}

/**
 * Renews the session, first with the refresh token and then, if that is also expired, by
 * signing in again with the app password. Saves the new tokens.
 *
 * @param array{server: string, identifier: string, appPassword: string, did: string, handle: string, accessJwt: string, refreshJwt: string} $connection
 */
function renewBlueskySession(string $username, array &$connection): bool
{
    $session = blueskyRequest($connection['server'], 'com.atproto.server.refreshSession', null, $connection['refreshJwt']);
    if ($session['status'] !== 200) {
        $session = blueskyRequest($connection['server'], 'com.atproto.server.createSession',
            ['identifier' => $connection['identifier'], 'password' => $connection['appPassword']], null);
    }
    $body = is_array($session['body']) ? $session['body'] : [];
    if ($session['status'] !== 200 || !is_string($body['accessJwt'] ?? null) || !is_string($body['refreshJwt'] ?? null)) {
        return false;
    }
    $connection['accessJwt'] = $body['accessJwt'];
    $connection['refreshJwt'] = $body['refreshJwt'];
    saveBlueskyConnection($username, $connection);

    return true;
}

/**
 * Posts a newly added item to the user's Bluesky account.
 *
 * @return array{posted: bool, error: ?string}|null null when the user has not connected Bluesky
 */
function postItemToBluesky(string $username, string $title, string $link, string $descriptionHtml): ?array
{
    $connection = readBlueskyConnection($username);
    if ($connection === null) {
        return null;
    }

    $record = ['$type' => 'app.bsky.feed.post'] + blueskyPost($title, $descriptionHtml, $link)
        + ['createdAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z')];
    $payload = ['repo' => $connection['did'], 'collection' => 'app.bsky.feed.post', 'record' => $record];

    $response = blueskyRequest($connection['server'], 'com.atproto.repo.createRecord', $payload, $connection['accessJwt']);
    if (blueskySessionExpired($response)) {
        if (!renewBlueskySession($username, $connection)) {
            recordEvent('bluesky_post_error', $username);

            return ['posted' => false, 'error' => 'Bluesky rejected the saved app password. Reconnect your account in Settings.'];
        }
        $response = blueskyRequest($connection['server'], 'com.atproto.repo.createRecord', $payload, $connection['accessJwt']);
    }

    $error = $response['error'];
    if ($error === null && $response['status'] !== 200) {
        $error = blueskyErrorText($response);
    }
    recordEvent($error === null ? 'bluesky_posted' : 'bluesky_post_error', $username);

    return ['posted' => $error === null, 'error' => $error];
}

/**
 * The post's content. With a link, the text is the description and the link becomes a preview
 * card titled with the item's title; Bluesky doesn't build cards itself, and this one is made
 * without fetching the page. Without a link, the text is the title and description. The text is
 * shortened to fit, and links and hashtags in it are made clickable with facets.
 *
 * @return array{text: string, facets?: list<array<string, mixed>>, embed?: array<string, mixed>}
 */
function blueskyPost(string $title, string $descriptionHtml, string $link): array
{
    $fits = static fn (string $text): bool => blueskyLength($text) <= BLUESKY_MAX_GRAPHEMES && strlen($text) <= BLUESKY_MAX_BYTES;
    $description = crossPostPlainText($descriptionHtml);
    $text = $link !== '' ? crossPostText('', $description, '', $fits) : crossPostText($title, $description, '', $fits);

    $post = ['text' => $text];
    $facets = array_merge(blueskyLinkFacets($text), blueskyTagFacets($text));
    usort($facets, static fn (array $a, array $b): int => $a['index']['byteStart'] <=> $b['index']['byteStart']);
    if ($facets !== []) {
        $post['facets'] = $facets;
    }
    if ($link !== '') {
        $post['embed'] = [
            '$type' => 'app.bsky.embed.external',
            'external' => ['uri' => $link, 'title' => $title !== '' ? $title : $link, 'description' => ''],
        ];
    }

    return $post;
}

/** Counts graphemes, as Bluesky does: an emoji made of several code points counts once. */
function blueskyLength(string $text): int
{
    return (int) preg_match_all('/\X/u', $text);
}

/**
 * Link facets for the http(s) addresses in the text. Bluesky marks links by byte offsets, which
 * PCRE's offsets already are. Trailing punctuation and unbalanced closing brackets (as in
 * "text (https://…)") are not part of a link.
 *
 * @return list<array<string, mixed>>
 */
function blueskyLinkFacets(string $text): array
{
    $facets = [];
    preg_match_all('~https?://[^\s<>"]+~u', $text, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as [$url, $offset]) {
        while ($url !== '') {
            $last = substr($url, -1);
            if (str_contains('.,;:!?\'"', $last)
                || ($last === ')' && substr_count($url, ')') > substr_count($url, '('))
                || ($last === ']' && substr_count($url, ']') > substr_count($url, '['))) {
                $url = substr($url, 0, -1);
                continue;
            }
            break;
        }
        if (!isHttpUrl($url)) {
            continue;
        }
        $facets[] = [
            'index' => ['byteStart' => $offset, 'byteEnd' => $offset + strlen($url)],
            'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => $url]],
        ];
    }

    return $facets;
}

/**
 * Tag facets for the hashtags in the text, following Bluesky's own detection: a "#" at the start
 * or after whitespace (so never inside a link), not followed by a digit, up to the next space.
 * Trailing punctuation is not part of the tag ("#rss." tags "rss"). The facet covers the "#",
 * but the tag itself is stored without it. Tags are limited to 64 characters and 640 bytes.
 *
 * @return list<array<string, mixed>>
 */
function blueskyTagFacets(string $text): array
{
    $facets = [];
    preg_match_all('/(?<!\S)#([^\d\s]\S*)/u', $text, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[1] as [$tag, $tagOffset]) {
        $tag = preg_replace('/\p{P}+\z/u', '', $tag) ?? '';
        if ($tag === '' || blueskyLength($tag) > 64 || strlen($tag) > 640) {
            continue;
        }
        $facets[] = [
            'index' => ['byteStart' => $tagOffset - 1, 'byteEnd' => $tagOffset + strlen($tag)],
            'features' => [['$type' => 'app.bsky.richtext.facet#tag', 'tag' => $tag]],
        ];
    }

    return $facets;
}
