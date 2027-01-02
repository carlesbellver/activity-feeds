<?php
declare(strict_types=1);

/**
 * Shows how a feed item would be posted to Mastodon and Bluesky, without posting anything.
 *
 * Usage:
 *   php85 mastodon-preview.php [--title=TEXT] [--link=URL] [--description=TEXT] [--max=500] [--url-length=23]
 *
 * --description=- reads the description (Markdown) from standard input, which is the
 * easiest way to enter several lines. In bash or zsh, $'one\ntwo' also gives a line break.
 *
 * Examples:
 *   php85 mastodon-preview.php --title="Finished Dune" --link=https://example.com/dune --description="Loved **it**."
 *   php85 mastodon-preview.php --title="Reading list" --description=$'- Dune\n- Emma\n\n> Less is more.'
 *   php85 mastodon-preview.php --description=- < description.md
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

require __DIR__ . '/accounts.php';
require __DIR__ . '/feeds.php';
require __DIR__ . '/mastodon.php';
require __DIR__ . '/bluesky.php';

$options = getopt('', ['title:', 'link:', 'description:', 'max:', 'url-length:', 'help']);
if ($options === false || isset($options['help']) || !array_intersect_key($options, array_flip(['title', 'link', 'description']))) {
    fwrite(STDERR, "Usage: php mastodon-preview.php [--title=TEXT] [--link=URL] [--description=TEXT|-] [--max=500] [--url-length=23]\n");
    exit(2);
}

$option = static fn (string $name): string => is_string($options[$name] ?? null) ? $options[$name] : '';
$title = trim($option('title'));
$link = trim($option('link'));
$description = $option('description') === '-' ? (string) stream_get_contents(STDIN) : $option('description');
$description = trim($description);
$maxCharacters = (int) ($option('max') ?: MASTODON_DEFAULT_MAX_CHARACTERS);
$urlLength = (int) ($option('url-length') ?: MASTODON_DEFAULT_URL_LENGTH);

// The same validation and conversion the web form and the API use.
['errors' => $errors, 'html' => $descriptionHtml] = prepareItem($title, $link, $description);
if ($errors !== []) {
    fwrite(STDERR, "The app would reject this item:\n");
    foreach ($errors as $field => $error) {
        fwrite(STDERR, "  {$field}: {$error}\n");
    }
    exit(1);
}

$status = mastodonStatusText($title, $descriptionHtml, $link, $maxCharacters, $urlLength);
$length = mastodonLength($status, $urlLength);

echo "Stored description HTML:\n", $descriptionHtml === '' ? '(none)' : $descriptionHtml, "\n\n";
echo "Mastodon post:\n", str_repeat('-', 40), "\n", $status, "\n", str_repeat('-', 40), "\n";
printf("%d of %d characters (links count as %d)%s\n", $length, $maxCharacters, $urlLength,
    $length > $maxCharacters ? ' - still too long; the server would reject it' : '');

$bluesky = blueskyPost($title, $descriptionHtml, $link);
echo "\nBluesky post:\n", str_repeat('-', 40), "\n", $bluesky['text'], "\n", str_repeat('-', 40), "\n";
if (isset($bluesky['embed'])) {
    printf("Preview card: %s <%s>\n", $bluesky['embed']['external']['title'], $bluesky['embed']['external']['uri']);
}
foreach ($bluesky['facets'] ?? [] as $facet) {
    $feature = $facet['features'][0];
    printf("Clickable %s (bytes %d-%d): %s\n", isset($feature['tag']) ? 'hashtag' : 'link',
        $facet['index']['byteStart'], $facet['index']['byteEnd'], $feature['tag'] ?? $feature['uri']);
}
printf("%d of %d characters, %d of %d bytes\n", blueskyLength($bluesky['text']), BLUESKY_MAX_GRAPHEMES, strlen($bluesky['text']), BLUESKY_MAX_BYTES);
