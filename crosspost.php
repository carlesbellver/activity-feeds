<?php
declare(strict_types=1);

/**
 * Shared helpers for posting new items to other services (mastodon.php, bluesky.php):
 * safe outgoing requests, turning stored description markup into plain text, and fitting
 * a post into a service's length limit. Requires accounts.php and feeds.php.
 */

const CROSSPOST_SERVER_MAX_BYTES = 253;
const CROSSPOST_CONNECT_TIMEOUT_SECONDS = 5;
const CROSSPOST_TIMEOUT_SECONDS = 10;

/**
 * Normalizes a server address ("mastodon.social", "https://bsky.social/") to "https://<host>".
 * Only a plain host name on the default https port is accepted, so the app cannot be pointed
 * at arbitrary addresses or ports.
 */
function crossPostServerUrl(string $input): ?string
{
    $input = trim($input);
    if ($input === '' || strlen($input) > CROSSPOST_SERVER_MAX_BYTES + 9) {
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
    if (strlen($host) > CROSSPOST_SERVER_MAX_BYTES || preg_match('/\A(?:' . $label . '\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/', $host) !== 1) {
        return null;
    }

    return 'https://' . $host;
}

/** Resolves a host to a public IPv4 address, refusing private, loopback, and reserved ones. */
function crossPostPublicAddress(string $host): ?string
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
 * Makes an https request to $server (as crossPostServerUrl() returns it) and decodes the JSON
 * answer. The connection is pinned to the checked address and redirects are not followed, so
 * a server name cannot be used to reach internal hosts.
 *
 * @param list<string> $headers
 * @return array{status: int, body: mixed, error: ?string}
 */
function crossPostRequest(string $method, string $server, string $path, array $headers = [], ?string $body = null): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => null, 'error' => 'This web server cannot make outgoing requests (PHP’s curl extension is missing).'];
    }
    $host = (string) parse_url($server, PHP_URL_HOST);
    $address = crossPostPublicAddress($host);
    if ($address === null) {
        return ['status' => 0, 'body' => null, 'error' => 'The server ' . $host . ' could not be found.'];
    }

    $handle = curl_init($server . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS_STR => 'https',
        CURLOPT_RESOLVE => [$host . ':443:' . $address],
        CURLOPT_CONNECTTIMEOUT => CROSSPOST_CONNECT_TIMEOUT_SECONDS,
        CURLOPT_TIMEOUT => CROSSPOST_TIMEOUT_SECONDS,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'User-Agent: ' . APP_NAME], $headers),
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body ?? '');
    }
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if (!is_string($response)) {
        error_log('Request to ' . $host . ' failed: ' . curl_error($handle));

        return ['status' => 0, 'body' => null, 'error' => 'The server ' . $host . ' could not be reached.'];
    }

    return ['status' => $status, 'body' => json_decode($response, true), 'error' => null];
}

/**
 * Joins title, description, and link with blank lines (empty parts are left out). If the
 * result doesn't fit, the description is shortened with "…", never in the middle of a link
 * or a character; the title and link are kept whole.
 *
 * @param callable(string): bool $fits
 */
function crossPostText(string $title, string $description, string $link, callable $fits): string
{
    $compose = static fn (string $text): string => implode("\n\n", array_filter(
        [$title, $text, $link],
        static fn (string $part): bool => $part !== ''
    ));
    if ($description === '' || $fits($compose($description))) {
        return $compose($description);
    }

    // Graphemes, so an emoji made of several code points is never cut in half.
    preg_match_all('/\X/u', $description, $matches);
    $characters = $matches[0];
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
        if ($fits($compose($candidate))) {
            $best = $candidate;
            $low = $middle + 1;
        } else {
            $high = $middle - 1;
        }
    }

    return $compose($best);
}

/**
 * Turns stored description markup into plain text: paragraphs are separated by blank lines,
 * list items become "- " or "1. " lines, quotes are put in quotation marks, and links become
 * just their text (their address is left out).
 */
function crossPostPlainText(string $html): string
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
    $text = crossPostPlainTextOf($body->childNodes);
    $text = preg_replace('/[ \t]*\n[ \t]*/', "\n", $text) ?? $text;
    $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

    return trim($text);
}

/** @param iterable<\Dom\Node> $nodes */
function crossPostPlainTextOf(iterable $nodes): string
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
                    $lines .= ($name === 'ul' ? '- ' : $number . '. ') . trim(crossPostPlainTextOf($child->childNodes)) . "\n";
                }
            }
            $text .= "\n\n" . $lines . "\n";
        } elseif ($name === 'p') {
            $text .= "\n\n" . trim(crossPostPlainTextOf($node->childNodes)) . "\n\n";
        } elseif ($name === 'blockquote') {
            $text .= "\n\n“" . trim(crossPostPlainTextOf($node->childNodes)) . "”\n\n";
        } elseif ($name === 'a') {
            $href = $node->getAttribute('href');
            $label = trim(crossPostPlainTextOf($node->childNodes));
            // Only the link's text goes into posts; the address is dropped, except for a link
            // with no text, whose address is all there is.
            $text .= $label === '' ? $href : $label;
        } else {
            $text .= crossPostPlainTextOf($node->childNodes);
        }
    }

    return $text;
}
