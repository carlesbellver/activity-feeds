# Activity Feeds (fork)

This is a fork of [dblume/activity-feeds](https://github.com/dblume/activity-feeds), a small
PHP app for per-user RSS 2.0 feeds. See the original repository for full documentation,
installation, and deployment instructions.

## Changes in this fork

1. **Markdown in item descriptions.** Bold, italics, links, flat ordered and unordered lists,
   and one-paragraph `>` quotes are converted to HTML, from the web form and the API. Simple
   HTML still works, and the edit form shows Markdown.
2. **Optional item titles.** As RSS 2.0 allows, an item needs a title or a description, not
   both. Untitled items show a description excerpt in the item list and on the edit page.
3. **Item date.** The add-item form has an optional date and time, in the device's time
   zone; empty means now. Items stay in newest-first order by date.
4. **Preview before saving.** The add-item and edit-item forms have a Preview button that
   shows the item as it will be stored and, for new items, the exact Mastodon and Bluesky
   posts.
5. **Mastodon cross-posting.** In Settings, users can connect their Mastodon account with a
   server address and an access token (`write:statuses` and `profile` scopes). Each new item
   is then posted as its description in plain text plus its link. The title is posted only
   when there is no link, since the link's preview card already shows the page title. Long
   descriptions are shortened to fit, and edits and deletions are not sent. The add-item
   form has a "Post to Mastodon" checkbox, and the API accepts `mastodon=false` to skip
   posting. Posting needs PHP's curl extension.
6. **Bluesky cross-posting.** Like Mastodon: in Settings, users connect with their handle and
   an app password, and new items can be posted with a "Post to Bluesky" checkbox (or skipped
   in the API with `bluesky=false`). Posts are fitted to Bluesky's 300 characters and links in
   them are clickable. When an item has a link, it is shown as a preview card titled with the
   item's title; the linked page is not fetched, so the card has no image.
7. **Public blog page.** Each user has a public page at `/@username` (Settings links to it)
   that shows all items from all their feeds, newest first, like a one-page blog. It lists every
   feed, including ones whose address hasn't been shared. The page is cached and rebuilt when a
   feed changes.
8. **Bookmarklet.** Each feed's settings page has a bookmarklet that opens the feed's
   "Add an item" form prefilled with the current page's title, address, and selected text
   as a quote.
9. **Full feed archives.** Besides `<slug>.xml`, which keeps the `MAX_ITEMS_PER_FEED` limit
   for feed readers, each feed has `<slug>.archive.xml` with every item ever added (minus items
   deleted on purpose). It is public but not linked anywhere. Feeds created before this change
   start their archive at their next change, from the items they hold at that moment.
10. **Backup.** Settings has a button to download all of the user's feeds and their full
   archives as a ZIP (no API keys or passwords). Any feed's API key can download the same ZIP by
   posting `action=backup` to `api.php`. It needs PHP's zip extension.
11. **RSS icon.** The favicon and header logo are now a feed icon.
