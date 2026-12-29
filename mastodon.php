<?php
declare(strict_types=1);

/**
 * Per-user Mastodon cross-posting: each newly added feed item (from the web form or the
 * item API) is posted to the user's Mastodon account. Edits and deletions are not sent.
 *
 * The connection lives in <user>/.mastodon (mode 0600, never served) as JSON with the
 * server's https origin, an access token, the account name for display, and the server's
 * post length rules. Requires accounts.php and feeds.php.
 */

require_once __DIR__ . '/crosspost.php';

const MASTODON_FILE = '.mastodon';
const MASTODON_ACTIONS = ['connect_mastodon', 'disconnect_mastodon'];
const MASTODON_DEFAULT_MAX_CHARACTERS = 500;
// Mastodon counts every link as this many characters, whatever its real length.
const MASTODON_DEFAULT_URL_LENGTH = 23;
const MASTODON_TOKEN_MAX_BYTES = 200;

function mastodonPath(string $username): string
{
    return userDirectory($username) . DIRECTORY_SEPARATOR . MASTODON_FILE;
}

/** @return array{server: string, token: string, account: string, maxCharacters: int, urlLength: int}|null */
function readMastodonConnection(string $username): ?array
{
    $contents = @file_get_contents(mastodonPath($username));
    $data = is_string($contents) ? json_decode($contents, true) : null;
    if (!is_array($data) || !is_string($data['server'] ?? null) || !is_string($data['token'] ?? null)
        || mastodonServerUrl($data['server']) !== $data['server']) {
        return null;
    }

    return [
        'server' => $data['server'],
        'token' => $data['token'],
        'account' => is_string($data['account'] ?? null) ? $data['account'] : '',
        'maxCharacters' => is_int($data['maxCharacters'] ?? null) && $data['maxCharacters'] > 0
            ? $data['maxCharacters'] : MASTODON_DEFAULT_MAX_CHARACTERS,
        'urlLength' => is_int($data['urlLength'] ?? null) && $data['urlLength'] > 0
            ? $data['urlLength'] : MASTODON_DEFAULT_URL_LENGTH,
    ];
}

/**
 * Normalizes what the user typed as their server ("mastodon.social", "https://mastodon.social/",
 * or a handle like "@alice@mastodon.social") to "https://<host>"; see crossPostServerUrl().
 */
function mastodonServerUrl(string $input): ?string
{
    $input = trim($input);
    if (preg_match('/\A@?[^@\s\/]+@([^@\s\/]+)\z/', $input, $matches) === 1) {
        $input = $matches[1];
    }

    return crossPostServerUrl($input);
}

/**
 * Calls the Mastodon API (form-encoded) through crossPostRequest().
 *
 * @param array<string, string> $fields
 * @param list<string> $headers
 * @return array{status: int, body: mixed, error: ?string}
 */
function mastodonRequest(string $method, string $server, string $path, ?string $token, array $fields = [], array $headers = []): array
{
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    return crossPostRequest($method, $server, $path, $headers, $method === 'POST' ? http_build_query($fields) : null);
}

/**
 * Checks the server and token with Mastodon, then saves the connection.
 *
 * @return array<string, string> errors keyed by form field ('mastodon_server', 'mastodon_token', 'mastodon')
 */
function connectMastodon(string $username, string $serverInput, string $token): array
{
    $errors = [];
    $server = mastodonServerUrl($serverInput);
    if ($server === null) {
        $errors['mastodon_server'] = 'Enter your Mastodon server’s address, such as mastodon.social.';
    }
    if ($token === '') {
        $errors['mastodon_token'] = 'Enter an access token.';
    } elseif (strlen($token) > MASTODON_TOKEN_MAX_BYTES || preg_match('/\A[\x21-\x7E]+\z/', $token) !== 1) {
        $errors['mastodon_token'] = 'That doesn’t look like an access token.';
    }
    if ($errors !== [] || $server === null) {
        return $errors;
    }

    $account = mastodonRequest('GET', $server, '/api/v1/accounts/verify_credentials', $token);
    if ($account['error'] !== null) {
        return ['mastodon_server' => $account['error']];
    }
    if ($account['status'] === 401) {
        return ['mastodon_token' => 'The server rejected this access token.'];
    }
    if ($account['status'] === 403) {
        return ['mastodon_token' => 'This token can’t read your profile. Give it the “profile” (or “read:accounts”) scope as well as “write:statuses”.'];
    }
    $acct = is_array($account['body']) ? ($account['body']['acct'] ?? null) : null;
    if ($account['status'] !== 200 || !is_string($acct) || $acct === '') {
        return ['mastodon_server' => 'That doesn’t look like a Mastodon server (it answered with HTTP ' . $account['status'] . ').'];
    }

    // The post length rules are optional extras; fall back to Mastodon's defaults.
    $instance = mastodonRequest('GET', $server, '/api/v2/instance', null);
    $statuses = is_array($instance['body']) ? ($instance['body']['configuration']['statuses'] ?? null) : null;
    $maxCharacters = is_array($statuses) && is_int($statuses['max_characters'] ?? null) ? $statuses['max_characters'] : MASTODON_DEFAULT_MAX_CHARACTERS;
    $urlLength = is_array($statuses) && is_int($statuses['characters_reserved_per_url'] ?? null) ? $statuses['characters_reserved_per_url'] : MASTODON_DEFAULT_URL_LENGTH;

    $connection = [
        'server' => $server,
        'token' => $token,
        'account' => '@' . (str_contains($acct, '@') ? $acct : $acct . '@' . parse_url($server, PHP_URL_HOST)),
        'maxCharacters' => $maxCharacters,
        'urlLength' => $urlLength,
    ];
    $json = json_encode($connection, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json) || !writeFileAtomically(mastodonPath($username), $json . "\n", 0600)) {
        return ['mastodon' => 'The Mastodon connection could not be saved. Please try again.'];
    }

    return [];
}

function disconnectMastodon(string $username): bool
{
    $path = mastodonPath($username);

    return !file_exists($path) || @unlink($path);
}

/**
 * Posts a newly added item to the user's Mastodon account. The item id is sent as the
 * idempotency key, so a retried request cannot create a second post.
 *
 * @return array{posted: bool, error: ?string}|null null when the user has not connected Mastodon
 */
function postItemToMastodon(string $username, string $itemId, string $title, string $link, string $descriptionHtml): ?array
{
    $connection = readMastodonConnection($username);
    if ($connection === null) {
        return null;
    }

    $status = mastodonStatusText($title, $descriptionHtml, $link, $connection['maxCharacters'], $connection['urlLength']);
    $response = mastodonRequest('POST', $connection['server'], '/api/v1/statuses', $connection['token'],
        ['status' => $status], ['Idempotency-Key: ' . $itemId]);

    $error = $response['error'];
    if ($error === null && $response['status'] === 401) {
        $error = 'Mastodon rejected the access token. Reconnect your account in Settings.';
    } elseif ($error === null && $response['status'] === 403) {
        $error = 'The access token isn’t allowed to post. Give it the “write:statuses” scope and reconnect in Settings.';
    } elseif ($error === null && ($response['status'] < 200 || $response['status'] > 299)) {
        $detail = is_array($response['body']) && is_string($response['body']['error'] ?? null) ? $response['body']['error'] : '';
        $error = 'Mastodon answered with HTTP ' . $response['status'] . ($detail !== '' ? ': ' . itemExcerpt(escape($detail), 200) : '.');
    }

    recordEvent($error === null ? 'mastodon_posted' : 'mastodon_post_error', $username);

    return ['posted' => $error === null, 'error' => $error];
}

/**
 * Builds the post: the description as plain text and the link, separated by a blank line, or
 * the title and description when there is no link (Mastodon's preview card for the link
 * already shows the page's title). Long descriptions are shortened to fit; see crossPostText().
 */
function mastodonStatusText(string $title, string $descriptionHtml, string $link, int $maxCharacters, int $urlLength): string
{
    return crossPostText($link !== '' ? '' : $title, crossPostPlainText($descriptionHtml), $link,
        static fn (string $text): bool => mastodonLength($text, $urlLength) <= $maxCharacters);
}

/** Counts characters the way Mastodon does, with every link counting as a fixed length. */
function mastodonLength(string $text, int $urlLength): int
{
    $text = preg_replace('~https?://\S+~u', str_repeat('x', $urlLength), $text) ?? $text;

    return (int) preg_match_all('/./su', $text);
}
