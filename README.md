[![License](https://img.shields.io/badge/license-MIT_license-blue.svg)](https://raw.githubusercontent.com/dblume/activity-feeds/refs/heads/release/activity-feeds/LICENSE)
![php 8.5](https://img.shields.io/badge/php-8.5-green.svg)
![AI](https://img.shields.io/badge/AI-vibe%20coded-orange.svg)

# Activity Feeds

A lightweight, dependency-free PHP app for maintaining user activity feeds in RSS 2.0 format.
Useful for sharing things like which books you read, trails you hiked, etc.
Provides both a web GUI and API for adding items.

Dave Winer and Aaron Swartz were right. We need something like RSS to share our
activity feeds. When LibraryThing and Goodreads removed user activity feeds for
the books we're reading, I had to create a new tool to replace their feeds.

## The "release/activity-feeds" branch

The "release/activity-feeds" branch has the full app. It was built upon
the main branch.

## The "main" branch

This is a starting point for new sites that require user login.

See also the tag "start-here".

It provides signup, login, logout, per-user data directories, CSRF protection,
secure password hashing, ALTCHA proof-of-work verification for signup, a
restrictive Content Security Policy, and a responsive CSS Grid interface.

## Requirements

- PHP 8.5.x
- Apache with `.htaccess` support (standard on DreamHost shared hosting)
- HTTPS enabled for the deployed domain

## Screens

### The "Add Item" Screen

The most important screen is the add item screen, this is the one users will be
visiting the most often.

![activity\_feed\_add\_item\_screen.png](https://dblume.github.io/images/activity_feed_add_item_screen.png)

### The "Feed Settings" Screen

This is an example of a feed settings page. It shows how to enable and use
the web API too.

![activity\_feed\_settings\_screen.png](https://dblume.github.io/images/activity_feed_settings_screen.png)

## How accounts are stored

Usernames are normalized to lowercase and each account gets a directory at the application root:

```text
alice/
├── .htaccess
├── .password_hash
├── .key-books-i-read     (optional API key for that feed; see "Item API")
├── .mastodon            (optional Mastodon server and access token; see "Mastodon")
└── books-i-read.xml      (one file per RSS feed; see "RSS feeds")
```

The hash is created by PHP's `password_hash()` with `PASSWORD_DEFAULT`; plaintext passwords
are never stored.

## RSS feeds

Signed-in users manage RSS 2.0 feeds from the home page: create, edit, and delete feeds,
and within a feed add, edit, and delete items. Each feed is one standards-compliant
XML file in the root of the user's account directory, named after a **slug** the user
chooses (lowercase letters, numbers, hyphens, and underscores, up to 64 characters)

The feed address is simply `https://<domain>/<user>/<feed>.xml`. Apache serves
the file directly, so it handles `ETag`, `Last-Modified`, and conditional requests
(`304 Not Modified`) itself.

## "Add Item" API

A feed's settings page can enable API access, which shows a secret key and a ready-to-run
example.

```sh
curl -X POST https://example.com/api.php \
  -d key=alice.books-i-read.<secret> \
  -d title="Finished reading Dune" \
  -d link=https://example.com/dune \
  -d description="Loved it."
```

Send the key as the `key` field or an `Authorization: Bearer <key>` header.
The body may be form-encoded or JSON. To send JSON with the key in a Bearer header
(which keeps the key out of the body):

```sh
curl -X POST https://example.com/api.php \
  -H "Authorization: Bearer alice.books-i-read.<secret>" \
  -H "Content-Type: application/json" \
  -d '{"title": "Finished reading Dune", "link": "https://example.com/dune", "description": "Loved it."}'
```

Responses are JSON:
`201` with the new item's `id`, `401` for any bad key, `422` with per-field errors,
`405`/`413`/`415` for bad requests.
If the feed's owner has connected Mastodon, the `201` response also has `"mastodon": "posted"`
or `"mastodon": "failed"` with a `mastodon_error` message; the item is added either way.

## Mastodon

In Settings, a user can connect a Mastodon account by entering their server (such as
`mastodon.social`) and an access token. To get one, on the Mastodon server go to Preferences →
Development → New application and give it the `write:statuses` and `profile` scopes
(`read:accounts` instead of `profile` on servers older than Mastodon 4.3).

From then on, every item added to any of the user's feeds, from the web form or the API, is
posted to that account as the title, the description as plain text (quotes in quotation marks),
and the link, separated by blank lines (missing parts are left out). If the post would exceed the server's character limit,
the description is shortened with "…". Edited and deleted items are not changed on Mastodon. If
posting fails, the item is still added and the user sees why.

Posting needs PHP's curl extension. Only `https` servers on the default port are accepted, and
the server name must resolve to a public address.

## Deployment and Testing Tips

To test in the dev sandbox even without Apache, run PHP like so:

```sh
php -S localhost:8000
```

Only the human with admin permission may deploy to production:

Deploy with `deploy.sh`. Run from the `release/activity-feeds` branch:

```sh
./deploy.sh <ssh-target> <remote-dir> [--go]
```

- `ssh-target` is `user@host` (or a Host alias from `~/.ssh/config`).
- `remote-dir` is the destination directory; a relative path is relative to the remote home directory.
- Without `--go` the script only does an rsync dry run. `--go` may appear anywhere in the arguments.

Ex.,

```sh
./deploy.sh me@example.com path/to/dir          # dry run
./deploy.sh me@example.com path/to/dir --go     # deploy
```

To redeploy automatically whenever a tracked file is saved, use [`entr`](https://eradman.com/entrproject/):

```sh
git ls-files | entr -c sh -c './deploy.sh me@example.com path/to/dir --go'
```

## Is it any good?

[Yes](https://news.ycombinator.com/item?id=3067434).


## License

This software uses the [MIT license](https://raw.githubusercontent.com/dblume/activity-feeds/refs/heads/release/activity-feeds/LICENSE)
