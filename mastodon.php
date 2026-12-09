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

const MASTODON_FILE = '.mastodon';
const MASTODON_ACTIONS = ['connect_mastodon', 'disconnect_mastodon'];
const MASTODON_DEFAULT_MAX_CHARACTERS = 500;
// Mastodon counts every link as this many characters, whatever its real length.
const MASTODON_DEFAULT_URL_LENGTH = 23;
const MASTODON_TOKEN_MAX_BYTES = 200;
const MASTODON_SERVER_MAX_BYTES = 253;
const MASTODON_CONNECT_TIMEOUT_SECONDS = 5;
const MASTODON_TIMEOUT_SECONDS = 10;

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
 * or a handle like "@alice@mastodon.social") to "https://<host>". Only a plain host name on the
 * default https port is accepted, so the app cannot be pointed at arbitrary addresses or ports.
 */
function mastodonServerUrl(string $input): ?string
{
    $input = trim($input);
    if (preg_match('/\A@?[^@\s\/]+@([^@\s\/]+)\z/', $input, $matches) === 1) {
        $input = $matches[1];
    }
    if ($input === '' || strlen($input) > MASTODON_SERVER_MAX_BYTES + 9) {
        return null;
    }
    if (preg_match('~\A[a-z][a-z0-9+.-]*://~i', $input) !== 1) {
        $input = 'https://' . $input;
    }
    $parts = parse_url($input);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || (isset($parts['port']) && $parts['port'] !== 443) || !in_array($parts['path'] ?? '', ['', '/'], true)) {
        return null;
    }
    $host = strtolower($parts['host'] ?? '');
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
    if (strlen($host) > MASTODON_SERVER_MAX_BYTES || preg_match('/\A(?:' . $label . '\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/', $host) !== 1) {
        return null;
    }

    return 'https://' . $host;
}

/** Resolves a host to a public IPv4 address, refusing private, loopback, and reserved ones. */
function mastodonPublicAddress(string $host): ?string
{
    $addresses = gethostbynamel($host);
    if ($addresses === false || $addresses === []) {
        return null;
    }
    foreach ($addresses as $address) {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }
    }

    return $addresses[0];
}

/**
 * Calls the Mastodon API. The connection is pinned to the checked address and redirects
 * are not followed, so a server name cannot be used to reach internal hosts.
 *
 * @param array<string, string> $fields
 * @param list<string> $headers
 * @return array{status: int, body: mixed, error: ?string}
 */
function mastodonRequest(string $method, string $server, string $path, ?string $token, array $fields = [], array $headers = []): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => null, 'error' => 'This web server cannot make outgoing requests (PHP’s curl extension is missing).'];
    }
    $host = (string) parse_url($server, PHP_URL_HOST);
    $address = mastodonPublicAddress($host);
    if ($address === null) {
        return ['status' => 0, 'body' => null, 'error' => 'The server ' . $host . ' could not be found.'];
    }

    $requestHeaders = ['Accept: application/json', 'User-Agent: ' . APP_NAME];
    if ($token !== null) {
        $requestHeaders[] = 'Authorization: Bearer ' . $token;
    }
    $handle = curl_init($server . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS_STR => 'https',
        CURLOPT_RESOLVE => [$host . ':443:' . $address],
        CURLOPT_CONNECTTIMEOUT => MASTODON_CONNECT_TIMEOUT_SECONDS,
        CURLOPT_TIMEOUT => MASTODON_TIMEOUT_SECONDS,
        CURLOPT_HTTPHEADER => array_merge($requestHeaders, $headers),
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if (!is_string($response)) {
        error_log('Mastodon request to ' . $host . ' failed: ' . curl_error($handle));

        return ['status' => 0, 'body' => null, 'error' => 'The server ' . $host . ' could not be reached.'];
    }

    return ['status' => $status, 'body' => json_decode($response, true), 'error' => null];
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
 * Builds the post: title, description as plain text, and link, separated by blank lines
 * (empty parts are left out). The title is left out when there is a link, because
 * Mastodon's preview card for the link already shows the page's title. If the post is too
 * long for the server, the description is shortened with "…"; the title and link are kept whole.
 */
function mastodonStatusText(string $title, string $descriptionHtml, string $link, int $maxCharacters, int $urlLength): string
{
    if ($link !== '') {
        $title = '';
    }
    $compose = static fn (string $description): string => implode("\n\n", array_filter(
        [$title, $description, $link],
        static fn (string $part): bool => $part !== ''
    ));
    $description = mastodonPlainText($descriptionHtml);
    if ($description === '' || mastodonLength($compose($description), $urlLength) <= $maxCharacters) {
        return $compose($description);
    }

    $characters = preg_split('//u', $description, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $shortened = static function (int $keep) use ($characters): string {
        $text = implode('', array_slice($characters, 0, $keep));
        // Never end on half a link: drop a URL that the cut went through.
        if (isset($characters[$keep]) && trim($characters[$keep]) !== '') {
            $text = preg_replace('~https?://\S*\z~u', '', $text) ?? $text;
        }
        $text = rtrim($text, " \t\n(");

        return $text === '' ? '' : $text . '…';
    };
    $best = '';
    $low = 0;
    $high = count($characters) - 1;
    while ($low <= $high) {
        $middle = intdiv($low + $high, 2);
        $candidate = $shortened($middle);
        if (mastodonLength($compose($candidate), $urlLength) <= $maxCharacters) {
            $best = $candidate;
            $low = $middle + 1;
        } else {
            $high = $middle - 1;
        }
    }

    return $compose($best);
}

/** Counts characters the way Mastodon does, with every link counting as a fixed length. */
function mastodonLength(string $text, int $urlLength): int
{
    $text = preg_replace('~https?://\S+~u', str_repeat('x', $urlLength), $text) ?? $text;

    return (int) preg_match_all('/./su', $text);
}

/**
 * Turns stored description markup into plain text: paragraphs are separated by blank lines,
 * list items become "- " or "1. " lines, quotes are put in quotation marks, and links show
 * their address after their text.
 */
function mastodonPlainText(string $html): string
{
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
    $text = mastodonPlainTextOf($body->childNodes);
    $text = preg_replace('/[ \t]*\n[ \t]*/', "\n", $text) ?? $text;
    $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

    return trim($text);
}

/** @param iterable<\Dom\Node> $nodes */
function mastodonPlainTextOf(iterable $nodes): string
{
    $text = '';
    foreach ($nodes as $node) {
        if ($node instanceof \Dom\Text) {
            $text .= $node->data;
            continue;
        }
        if (!$node instanceof \Dom\Element) {
            continue;
        }
        $name = strtolower($node->localName);
        if ($name === 'br') {
            $text .= "\n";
        } elseif ($name === 'ul' || $name === 'ol') {
            $lines = '';
            $number = 0;
            foreach ($node->childNodes as $child) {
                if ($child instanceof \Dom\Element && strtolower($child->localName) === 'li') {
                    $number++;
                    $lines .= ($name === 'ul' ? '- ' : $number . '. ') . trim(mastodonPlainTextOf($child->childNodes)) . "\n";
                }
            }
            $text .= "\n\n" . $lines . "\n";
        } elseif ($name === 'p') {
            $text .= "\n\n" . trim(mastodonPlainTextOf($node->childNodes)) . "\n\n";
        } elseif ($name === 'blockquote') {
            $text .= "\n\n“" . trim(mastodonPlainTextOf($node->childNodes)) . "”\n\n";
        } elseif ($name === 'a') {
            $href = $node->getAttribute('href');
            $label = trim(mastodonPlainTextOf($node->childNodes));
            $text .= $label === '' || $label === $href ? $href : $label . ' (' . $href . ')';
        } else {
            $text .= mastodonPlainTextOf($node->childNodes);
        }
    }

    return $text;
}
