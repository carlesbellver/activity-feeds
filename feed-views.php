<?php
declare(strict_types=1);

/**
 * HTML for the signed-in feed views, included inside the card by index.php.
 * Uses the request state prepared there: $view, $flash, $fieldErrors, $formValues,
 * $itemPreview, $feeds, $feed, $item, $feedId, and $itemId.
 */

if (!function_exists('renderField')) {
    /** Renders one labelled input or textarea with its help text and error message. */
    function renderField(
        string $id,
        string $name,
        string $label,
        string $value,
        ?string $error,
        string $help = '',
        int $maxLength = 0,
        bool $multiline = false,
        bool $required = false,
        bool $autofocus = false,
        array $extraAttributes = []
    ): void {
        $describedBy = $id . '-help' . ($error !== null ? ' ' . $id . '-error' : '');
        $attributes = ' id="' . escape($id) . '" name="' . escape($name) . '"'
            . ($maxLength > 0 ? ' maxlength="' . $maxLength . '"' : '')
            . ($required ? ' required' : '')
            . ($autofocus ? ' autofocus' : '')
            . ($error !== null ? ' aria-invalid="true"' : '')
            . ' aria-describedby="' . escape($describedBy) . '"';
        foreach ($extraAttributes as $attributeName => $attributeValue) {
            $attributes .= ' ' . $attributeName . '="' . escape($attributeValue) . '"';
        }
        ?>
        <div class="field">
            <label for="<?= escape($id) ?>"><?= escape($label) ?></label>
            <?php if ($multiline): ?>
                <textarea rows="6"<?= $attributes ?>><?= escape($value) ?></textarea>
            <?php else: ?>
                <input type="text" value="<?= escape($value) ?>" autocomplete="off"<?= $attributes ?>>
            <?php endif; ?>
            <small id="<?= escape($id) ?>-help"><?= escape($help) ?></small>
            <?php if ($error !== null): ?>
                <small class="field-error" id="<?= escape($id) ?>-error"><?= escape($error) ?></small>
            <?php endif; ?>
        </div>
        <?php
    }
}

if (!function_exists('renderItemPreview')) {
    /**
     * Shows an item as it would be saved. The description is the sanitized HTML that goes
     * into the feed (only whitelisted tags and checked links), so it is output as is.
     *
     * @param array<string, mixed>|null $preview see itemPreview() in feeds.php
     */
    function renderItemPreview(?array $preview): void
    {
        if ($preview === null) {
            return;
        }
        ?>
        <section class="item-preview" id="item-preview" aria-labelledby="item-preview-heading">
            <h4 id="item-preview-heading">Preview <small>(not saved yet)</small></h4>
            <div class="item-preview-body">
                <?php if ($preview['title'] !== ''): ?>
                    <p class="item-preview-title"><strong><?= escape($preview['title']) ?></strong></p>
                <?php endif; ?>
                <?php if ($preview['html'] !== ''): ?>
                    <div class="item-preview-description"><?= $preview['html'] ?></div>
                <?php endif; ?>
                <?php if ($preview['link'] !== ''): ?>
                    <p><a href="<?= escape($preview['link']) ?>" rel="noopener noreferrer"><?= escape($preview['link']) ?></a></p>
                <?php endif; ?>
            </div>
            <?php if ($preview['mastodon'] !== null): ?>
                <h4>Mastodon post</h4>
                <pre class="item-preview-mastodon"><?= escape($preview['mastodon']) ?></pre>
                <small><?= $preview['mastodonLength'] ?> of <?= $preview['mastodonMax'] ?> characters (links count as a fixed length)</small>
            <?php endif; ?>
            <?php if ($preview['bluesky'] !== null): ?>
                <h4>Bluesky post</h4>
                <?php if ($preview['bluesky']['text'] !== ''): ?>
                    <pre class="item-preview-mastodon"><?= escape($preview['bluesky']['text']) ?></pre>
                <?php endif; ?>
                <?php if ($preview['bluesky']['cardUri'] !== ''): ?>
                    <div class="item-preview-card">
                        <strong><?= escape($preview['bluesky']['cardTitle']) ?></strong>
                        <small><?= escape((string) parse_url($preview['bluesky']['cardUri'], PHP_URL_HOST)) ?></small>
                    </div>
                <?php endif; ?>
                <small><?= $preview['bluesky']['length'] ?> of <?= BLUESKY_MAX_GRAPHEMES ?> characters<?= $preview['bluesky']['cardUri'] !== '' ? '; the link goes in a preview card' : '' ?></small>
            <?php endif; ?>
        </section>
        <?php
    }
}

if (!function_exists('renderSlugAddress')) {
    /** Shows where the feed will be published; a script keeps it in step with the slug field. */
    function renderSlugAddress(string $slugInputId, string $username, string $slug): void
    {
        $prefix = substr(publicFeedUrl($username, 'x'), 0, -strlen('x.xml'));
        ?>
        <p class="slug-address">
            Feed address:
            <code data-slug-address="<?= escape($slugInputId) ?>" data-prefix="<?= escape($prefix) ?>"><?= escape($prefix . ($slug !== '' ? $slug : 'your-slug') . '.xml') ?></code>
        </p>
        <?php
    }
}

$itemHelp = 'Optional. Markdown allowed: **bold**, *italics*, [links](https://example.com), lists with lines starting with - or 1., and quotes with lines starting with >. Line breaks are kept.';
?>
<?php if (is_array($flash)): ?>
    <div class="notice notice-<?= escape($flash['type']) ?>" role="status"><?= escape($flash['message']) ?></div>
<?php endif; ?>
<?php if (isset($fieldErrors['form'])): ?>
    <div class="notice notice-error" role="alert"><?= escape($fieldErrors['form']) ?></div>
<?php endif; ?>

<?php if ($view === 'home'): ?>
    <header class="page-header">
        <div>
            <h2 class="page-title">Your feeds</h2>
        </div>
        <a class="button button-small" href="<?= escape(feedPageUrl('feed-new')) ?>">New feed</a>
    </header>

    <?php if ($feeds === []): ?>
        <div class="empty-state">
            <p>You don't have any feeds yet. A feed is a list of updates that people can follow in a feed reader.</p>
            <a class="button button-small" href="<?= escape(feedPageUrl('feed-new')) ?>">Create your first feed</a>
        </div>
    <?php else: ?>
        <ul class="feed-list">
            <?php foreach ($feeds as $listedFeed): ?>
                <li class="feed-row">
                    <div class="feed-summary">
                        <a class="feed-title" href="<?= escape(feedPageUrl('feed', $listedFeed['slug'])) ?>"><?= escape($listedFeed['title']) ?></a>
                        <small>
                            <code><a href="<?= escape(rawurlencode((string) $_SESSION['username']) . '/' . rawurlencode($listedFeed['slug']) . '.xml') ?>"><?= escape('/' . $_SESSION['username'] . '/' . $listedFeed['slug'] . '.xml') ?></a></code> ·
                            <?= $listedFeed['itemCount'] ?> <?= $listedFeed['itemCount'] === 1 ? 'item' : 'items' ?>
                            <?php if ($listedFeed['updated'] > 0): ?>· Updated <?= escape(gmdate('M j, Y', $listedFeed['updated'])) ?><?php endif; ?>
                        </small>
                    </div>
                    <div class="row-actions">
                        <a class="button button-small" href="<?= escape(feedPageUrl('feed', $listedFeed['slug'])) ?>#add-item">Add item</a>
                        <a class="button button-small button-secondary" href="<?= escape(feedPageUrl('feed', $listedFeed['slug'])) ?>">Open</a>
                        <a class="button button-small button-secondary" href="<?= escape(feedPageUrl('feed-edit', $listedFeed['slug'])) ?>">Settings</a>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
<?php elseif ($view === 'feed-new'): ?>
    <nav class="breadcrumb" aria-label="Breadcrumb">
        <a href="index.php">Feeds</a><span aria-hidden="true">/</span><span>New feed</span>
    </nav>
    <header class="form-header">
        <p class="eyebrow">New feed</p>
        <h2 class="page-title">Create a feed</h2>
        <p>Describe the feed. You'll add items to it next.</p>
    </header>

    <form method="post" action="<?= escape(feedPageUrl('feed-new')) ?>" class="auth-form" novalidate>
        <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
        <input type="hidden" name="action" value="create_feed">
        <?php renderField('feed-title', 'title', 'Title', $formValues['title'] ?? '', $fieldErrors['title'] ?? null, 'The name readers see, such as "Project updates".', FEED_TITLE_MAX_BYTES, false, true, true); ?>
        <?php renderField('feed-slug', 'slug', 'Slug', $formValues['slug'] ?? '', $fieldErrors['slug'] ?? null, 'Lowercase letters, numbers, hyphens, and underscores. This becomes the feed\'s file name, such as books-i-read.', FEED_SLUG_MAX_BYTES, false, true, false, ['data-slug-source' => 'feed-title', 'autocapitalize' => 'none', 'spellcheck' => 'false']); ?>
        <?php renderSlugAddress('feed-slug', (string) $_SESSION['username'], $formValues['slug'] ?? ''); ?>
        <?php renderField('feed-link', 'link', 'Website address', $formValues['link'] ?? '', $fieldErrors['link'] ?? null, 'The website this feed is about, starting with http:// or https://.', FEED_LINK_MAX_BYTES, false, true); ?>
        <?php renderField('feed-description', 'description', 'Description', $formValues['description'] ?? '', $fieldErrors['description'] ?? null, 'One or two sentences about what this feed covers.', FEED_DESCRIPTION_MAX_BYTES, true, true); ?>
        <button class="button" type="submit">Create feed<span aria-hidden="true">→</span></button>
    </form>
<?php elseif ($view === 'feed-edit' && $feed !== null): ?>
    <nav class="breadcrumb" aria-label="Breadcrumb">
        <a href="index.php">Feeds</a><span aria-hidden="true">/</span><a href="<?= escape(feedPageUrl('feed', $feed['slug'])) ?>"><?= escape($feed['title']) ?></a><span aria-hidden="true">/</span><span>Settings</span>
    </nav>
    <header class="form-header">
        <p class="eyebrow">Feed settings</p>
        <h2 class="page-title">Feed details</h2>
    </header>

    <?php
    $detailValues = $formValues !== [] ? $formValues : ['slug' => $feed['slug'], 'title' => $feed['title'], 'link' => $feed['link'], 'description' => $feed['description']];
    $publicUrl = publicFeedUrl((string) $_SESSION['username'], $feed['slug']);
    ?>
    <form method="post" action="<?= escape(feedPageUrl('feed-edit', $feed['slug'])) ?>" class="auth-form" novalidate>
        <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
        <input type="hidden" name="action" value="update_feed">
        <input type="hidden" name="feed" value="<?= escape($feed['slug']) ?>">
        <?php renderField('feed-title', 'title', 'Title', $detailValues['title'] ?? '', $fieldErrors['title'] ?? null, 'The name readers see.', FEED_TITLE_MAX_BYTES, false, true); ?>
        <?php renderField('feed-slug', 'slug', 'Slug', $detailValues['slug'] ?? '', $fieldErrors['slug'] ?? null, 'Changing the slug moves the feed to a new address. Readers subscribed to the old address will stop receiving updates, and any API key prefix changes too.', FEED_SLUG_MAX_BYTES, false, true, false, ['autocapitalize' => 'none', 'spellcheck' => 'false']); ?>
        <?php renderSlugAddress('feed-slug', (string) $_SESSION['username'], $detailValues['slug'] ?? ''); ?>
        <?php renderField('feed-link', 'link', 'Website address', $detailValues['link'] ?? '', $fieldErrors['link'] ?? null, 'Starts with http:// or https://.', FEED_LINK_MAX_BYTES, false, true); ?>
        <?php renderField('feed-description', 'description', 'Description', $detailValues['description'] ?? '', $fieldErrors['description'] ?? null, 'One or two sentences about what this feed covers.', FEED_DESCRIPTION_MAX_BYTES, true, true); ?>
        <button class="button" type="submit">Save details<span aria-hidden="true">→</span></button>
    </form>

    <section class="feed-address" aria-labelledby="feed-address-heading">
        <h3 id="feed-address-heading">Public feed address</h3>
        <p>Anyone with this address can subscribe to the feed in a feed reader. The file is served directly by the web server.</p>
        <div class="copy-field">
            <input id="public-feed-url" type="text" value="<?= escape($publicUrl) ?>" readonly aria-label="Public feed address">
            <button class="button button-small button-secondary" type="button" data-copy-from="public-feed-url">Copy</button>
        </div>
    </section>

    <?php
    $apiSecret = readApiKey((string) $_SESSION['username'], $feed['slug']);
    $apiToken = $apiSecret === null ? '' : apiToken((string) $_SESSION['username'], $feed['slug'], $apiSecret);
    ?>
    <section class="feed-address" aria-labelledby="bookmarklet-heading">
        <h3 id="bookmarklet-heading">Add items from any web page</h3>
        <p>Drag this button to your browser’s bookmarks bar. On any page, optionally select some text, then click the bookmark: this feed’s “Add an item” form opens in a new tab with the page’s title and address, and the selected text as a quote. Check it, then click Add item.</p>
        <p><a class="button button-small button-secondary" href="<?= escape(bookmarkletCode($feed['slug'])) ?>">Add to <?= escape($feed['title']) ?></a></p>
    </section>

    <section class="feed-address" aria-labelledby="api-heading">
        <h3 id="api-heading">Add items by API</h3>
        <p>Scripts can add items to this feed with an HTTP POST. The key below can add items to this feed only, and can also download a backup of all your feeds. Keep it secret, and regenerate it if it leaks.</p>
        <?php if ($apiSecret === null): ?>
            <form method="post" action="<?= escape(feedPageUrl('feed-edit', $feed['slug'])) ?>">
                <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                <input type="hidden" name="action" value="enable_api_key">
                <input type="hidden" name="feed" value="<?= escape($feed['slug']) ?>">
                <button class="button button-small button-secondary" type="submit">Enable API access</button>
            </form>
        <?php else: ?>
            <div class="copy-field">
                <input id="api-key" type="text" value="<?= escape($apiToken) ?>" readonly aria-label="API key">
                <button class="button button-small button-secondary" type="button" data-copy-from="api-key">Copy</button>
            </div>
            <p>Example (<code>link</code> and <code>description</code> are optional; <code>description</code> may use Markdown):</p>
            <pre class="code-example"><?= escape("curl -X POST " . apiUrl() . " \\\n  -d key=" . $apiToken . " \\\n  -d title=\"Finished reading Dune\" \\\n  -d link=https://example.com/dune \\\n  -d description=\"Loved it.\"") ?></pre>
            <p>You can also send <code>Authorization: Bearer &lt;key&gt;</code> and a JSON body. Add <code>mastodon=false</code> or <code>bluesky=false</code> to add an item without posting it there. To download a backup ZIP of all your feeds, send <code>action=backup</code> instead of an item. Changing this feed's slug changes the key's prefix, so update your scripts if you rename it.</p>
            <div class="row-actions">
                <form method="post" action="<?= escape(feedPageUrl('feed-edit', $feed['slug'])) ?>"
                      data-confirm="Generate a new key? The current key will stop working immediately.">
                    <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                    <input type="hidden" name="action" value="enable_api_key">
                    <input type="hidden" name="feed" value="<?= escape($feed['slug']) ?>">
                    <button class="button button-small button-secondary" type="submit">Regenerate key</button>
                </form>
                <form method="post" action="<?= escape(feedPageUrl('feed-edit', $feed['slug'])) ?>"
                      data-confirm="Turn off API access? Scripts using this key will stop working.">
                    <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                    <input type="hidden" name="action" value="disable_api_key">
                    <input type="hidden" name="feed" value="<?= escape($feed['slug']) ?>">
                    <button class="button button-small button-danger" type="submit">Disable</button>
                </form>
            </div>
        <?php endif; ?>
    </section>

    <section class="account-deletion" aria-labelledby="delete-feed-heading">
        <h3 id="delete-feed-heading">Delete this feed</h3>
        <p>This permanently removes the feed and all <?= $feed['itemCount'] ?> of its items. Its public address will stop working.</p>
        <form method="post" action="<?= escape(feedPageUrl('feed-edit', $feed['slug'])) ?>"
              data-confirm="Delete this feed and all its items? This cannot be undone.">
            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
            <input type="hidden" name="action" value="delete_feed">
            <input type="hidden" name="feed" value="<?= escape($feed['slug']) ?>">
            <button class="button button-danger" type="submit">Delete feed<span aria-hidden="true">→</span></button>
        </form>
    </section>
<?php elseif ($view === 'feed' && $feed !== null): ?>
    <nav class="breadcrumb" aria-label="Breadcrumb">
        <a href="index.php">Feeds</a><span aria-hidden="true">/</span><span><?= escape($feed['title']) ?></span>
    </nav>
    <header class="page-header">
        <div>
            <h2 class="page-title"><a href="<?= escape(publicFeedUrl((string) $_SESSION['username'], $feed['slug'])) ?>" title="Open the XML feed"><?= escape($feed['title']) ?></a></h2>
            <?php if ($feed['description'] !== ''): ?>
                <p class="lede"><?= escape($feed['description']) ?></p>
            <?php endif; ?>
        </div>
        <a class="button button-small button-secondary" href="<?= escape(feedPageUrl('feed-edit', $feed['slug'])) ?>">Feed settings</a>
    </header>

    <section class="item-form" id="add-item" aria-labelledby="add-item-heading">
        <h3 id="add-item-heading">Add an item</h3>
        <form method="post" action="<?= escape(feedPageUrl('feed', $feed['slug'])) ?>" class="auth-form" novalidate>
            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
            <input type="hidden" name="action" value="create_item">
            <input type="hidden" name="feed" value="<?= escape($feed['slug']) ?>">
            <?php renderField('item-title', 'title', 'Title', $formValues['title'] ?? '', $fieldErrors['title'] ?? null, 'What happened?', FEED_TITLE_MAX_BYTES, false, false, true); ?>
            <?php renderField('item-link', 'link', 'Link', $formValues['link'] ?? '', $fieldErrors['link'] ?? null, 'Optional. Where readers can learn more, starting with http:// or https://.', FEED_LINK_MAX_BYTES); ?>
            <?php renderField('item-description', 'description', 'Description', $formValues['description'] ?? '', $fieldErrors['description'] ?? null, $itemHelp, ITEM_DESCRIPTION_INPUT_MAX_BYTES, true); ?>
            <div class="field">
                <label for="item-published">Date</label>
                <?php // A script sends the device's time zone offset with it (see index.php); without it, UTC. ?>
                <input id="item-published" name="published" type="datetime-local" value="<?= escape($formValues['published'] ?? '') ?>"
                       data-timezone-offset="item-timezone-offset"
                       aria-describedby="item-published-help<?= isset($fieldErrors['published']) ? ' item-published-error' : '' ?>"<?= isset($fieldErrors['published']) ? ' aria-invalid="true"' : '' ?>>
                <input type="hidden" id="item-timezone-offset" name="tz_offset" value="">
                <small id="item-published-help">Optional. Leave empty to use the current date and time.</small>
                <?php if (isset($fieldErrors['published'])): ?>
                    <small class="field-error" id="item-published-error"><?= escape($fieldErrors['published']) ?></small>
                <?php endif; ?>
            </div>
            <?php $mastodonConnection = readMastodonConnection((string) $_SESSION['username']); ?>
            <?php if ($mastodonConnection !== null): ?>
                <?php // Ticked on a fresh form; after Preview or an error, keep what the user chose. ?>
                <label class="checkbox-field">
                    <input type="checkbox" name="post_to_mastodon" value="1"<?= ($formValues['post_to_mastodon'] ?? '1') === '1' ? ' checked' : '' ?>>
                    <span>Post to Mastodon as <?= escape($mastodonConnection['account']) ?></span>
                </label>
            <?php endif; ?>
            <?php $blueskyConnection = readBlueskyConnection((string) $_SESSION['username']); ?>
            <?php if ($blueskyConnection !== null): ?>
                <label class="checkbox-field">
                    <input type="checkbox" name="post_to_bluesky" value="1"<?= ($formValues['post_to_bluesky'] ?? '1') === '1' ? ' checked' : '' ?>>
                    <span>Post to Bluesky as @<?= escape($blueskyConnection['handle']) ?></span>
                </label>
            <?php endif; ?>
            <div class="form-actions">
                <button class="button" type="submit">Add item<span aria-hidden="true">→</span></button>
                <button class="button button-secondary" type="submit" name="preview" value="1"
                        formaction="<?= escape(feedPageUrl('feed', $feed['slug'])) ?>#item-preview">Preview</button>
            </div>
        </form>
        <?php renderItemPreview($itemPreview); ?>
    </section>

    <?php if ($feed['items'] === []): ?>
        <div class="empty-state">
            <p>This feed has no items yet. Add the first one above.</p>
        </div>
    <?php else: ?>
        <h3 class="list-heading"><?= $feed['itemCount'] ?> <?= $feed['itemCount'] === 1 ? 'item' : 'items' ?></h3>
        <ul class="item-list">
            <?php foreach ($feed['items'] as $listedItem): ?>
                <li class="item-row">
                    <div class="item-summary">
                        <?php $excerpt = itemExcerpt($listedItem['description']); ?>
                        <strong class="item-title"><?= escape($listedItem['title'] !== '' ? $listedItem['title'] : $excerpt) ?></strong>
                        <small>
                            <?php if ($listedItem['published'] > 0): ?><?= escape(gmdate('M j, Y H:i', $listedItem['published'])) ?> UTC<?php endif; ?>
                            <?php if ($listedItem['link'] !== ''): ?>· <a href="<?= escape($listedItem['link']) ?>" rel="noopener noreferrer">Link</a><?php endif; ?>
                        </small>
                        <?php if ($listedItem['title'] !== '' && $excerpt !== ''): ?>
                            <p class="item-excerpt"><?= escape($excerpt) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="row-actions">
                        <a class="button button-small button-secondary" href="<?= escape(feedPageUrl('item-edit', $feed['slug'], $listedItem['id'])) ?>">Edit</a>
                        <form method="post" action="<?= escape(feedPageUrl('feed', $feed['slug'])) ?>"
                              data-confirm="Delete this item? This cannot be undone.">
                            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                            <input type="hidden" name="action" value="delete_item">
                            <input type="hidden" name="feed" value="<?= escape($feed['slug']) ?>">
                            <input type="hidden" name="item" value="<?= escape($listedItem['id']) ?>">
                            <button class="button button-small button-danger" type="submit">Delete</button>
                        </form>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
<?php elseif ($view === 'item-edit' && $feed !== null && $item !== null): ?>
    <nav class="breadcrumb" aria-label="Breadcrumb">
        <a href="index.php">Feeds</a><span aria-hidden="true">/</span><a href="<?= escape(feedPageUrl('feed', $feed['slug'])) ?>"><?= escape($feed['title']) ?></a><span aria-hidden="true">/</span><span>Edit item</span>
    </nav>
    <header class="form-header">
        <p class="eyebrow">Edit item</p>
        <h2 class="page-title"><?= escape($item['title'] !== '' ? $item['title'] : itemExcerpt($item['description'])) ?></h2>
    </header>

    <?php
    $itemValues = $formValues !== [] ? $formValues : [
        'title' => $item['title'],
        'link' => $item['link'],
        'description' => itemDescriptionForEditing($item['description']),
    ];
    ?>
    <form method="post" action="<?= escape(feedPageUrl('item-edit', $feed['slug'], $item['id'])) ?>" class="auth-form" novalidate>
        <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
        <input type="hidden" name="action" value="update_item">
        <input type="hidden" name="feed" value="<?= escape($feed['slug']) ?>">
        <input type="hidden" name="item" value="<?= escape($item['id']) ?>">
        <?php renderField('item-title', 'title', 'Title', $itemValues['title'] ?? '', $fieldErrors['title'] ?? null, 'What happened?', FEED_TITLE_MAX_BYTES, false, false, true); ?>
        <?php renderField('item-link', 'link', 'Link', $itemValues['link'] ?? '', $fieldErrors['link'] ?? null, 'Optional. Starts with http:// or https://.', FEED_LINK_MAX_BYTES); ?>
        <?php renderField('item-description', 'description', 'Description', $itemValues['description'] ?? '', $fieldErrors['description'] ?? null, $itemHelp, ITEM_DESCRIPTION_INPUT_MAX_BYTES, true); ?>
        <div class="form-actions">
            <button class="button" type="submit">Save changes<span aria-hidden="true">→</span></button>
            <button class="button button-secondary" type="submit" name="preview" value="1"
                    formaction="<?= escape(feedPageUrl('item-edit', $feed['slug'], $item['id'])) ?>#item-preview">Preview</button>
            <a class="button button-secondary" href="<?= escape(feedPageUrl('feed', $feed['slug'])) ?>">Cancel</a>
        </div>
    </form>
    <?php renderItemPreview($itemPreview); ?>
<?php endif; ?>
