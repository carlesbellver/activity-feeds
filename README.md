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

## Install

1. Upload the files to the web directory for your domain or subdomain.
2. Make sure PHP can write to this application directory and `logs/`. On DreamHost, files uploaded by the same account normally have suitable ownership already.
3. Visit `index.php` and create the first account.
4. Set `SIGNUP_ENABLED` to `false` in `config.php` when you no longer want visitors to create accounts.
5. Set `MAX_FAILED_LOGIN_ATTEMPTS` to the number of consecutive failures allowed for each username-and-IP pair before a one-hour lockout.

Do not remove `.htaccess`: it prevents visitors from downloading configuration,
password hashes, logs, and other dotfiles. Use HTTPS in production so credentials are encrypted in transit.

The signup form loads the ALTCHA widget from jsDelivr. Challenge generation and
verification remain local to `index.php`; no CAPTCHA account or API key is required.
ALTCHA requires JavaScript and a secure browser context (HTTPS in production).

DreamHost Shared Hosting enables OPcache by default, so this small application does
not add project-level OPcache settings. After uploading, a Shell user can confirm
the selected runtime and lint the PHP files with DreamHost's version-specific binary:

```sh
/usr/local/php85/bin/php -v
/usr/local/php85/bin/php -l config.php
/usr/local/php85/bin/php -l index.php
```

## How accounts are stored

Usernames are normalized to lowercase and each account gets a directory at the application root:

```text
alice/
├── .htaccess
├── .password_hash
├── .key-books-i-read     (optional API key for that feed; see "Item API")
└── books-i-read.xml      (one file per RSS feed; see "RSS feeds")
```

The hash is created by PHP's `password_hash()` with `PASSWORD_DEFAULT`; plaintext passwords
are never stored. The per-user `.htaccess` allows the web server to serve only `<slug>.xml`
feed files and denies everything else, including directory listings; the root `.htaccess`
additionally denies every dotfile (`.password_hash`, `.htaccess`, `.feeds.lock`). Your
application can safely read and write that user's other data files through PHP beside
`.password_hash`, but any new public file type needs an explicit rule in `USER_ACCESS_FILE_PUBLIC_FEEDS`.
Usernames cannot collide with application files or the `logs` directory.

Because Apache may run as a different Unix user than PHP, account directories are
`0755` and feed files and the per-user `.htaccess` are `0644`. `.password_hash` stays `0640` and the lock file `0600`.

Account deletion requests are recorded in the ignored and access-protected `deleted-accounts.txt` file.
Deleted accounts cannot sign in, and their per-user `.htaccess` is immediately rewritten
to deny everything so their feeds stop being served. On a login attempt more than 30
days after the request, the account directory is permanently removed and its registry entry is pruned.

## RSS feeds

Signed-in users manage RSS 2.0 feeds from the home page: create, edit, and delete feeds,
and within a feed add, edit, and delete items. Each feed is one standards-compliant
XML file in the root of the user's account directory, named after a **slug** the user
chooses (lowercase letters, numbers, hyphens, and underscores, up to 64 characters):

```text
alice/
├── .htaccess
├── .password_hash
├── .feeds.lock
└── books-i-read.xml
```

The feed address is simply `https://<domain>/alice/books-i-read.xml`. Apache serves
the file directly, so it handles `ETag`, `Last-Modified`, and conditional requests
(`304 Not Modified`) itself; PHP is not involved when readers fetch a feed. The per-user
`.htaccess` also sets `Content-Type: application/rss+xml` and a five-minute `Cache-Control`.

Changing a feed's slug on its settings page renames the file. The old address stops
working, so readers subscribed to it will stop receiving updates; the settings page
warns about this. Because feeds are public static files, a feed cannot be private;
delete the feed to take it offline.

Writes take an exclusive lock on `.feeds.lock` and replace the XML file atomically,
so concurrent edits cannot corrupt a feed and readers never see a half-written file.
Slugs cannot contain dots or slashes, so they cannot escape the user directory or collide
with dotfiles. Account deletion locks the directory down immediately and removes everything
at the 30-day purge.

Item descriptions accept a small set of HTML tags (`a`, `b`, `strong`, `i`, `em`, `p`,
`br`, `ul`, `ol`, `li`). They are parsed with PHP's HTML5 parser and rebuilt from a
whitelist, so scripts, event handlers, and non-http(s) links are removed. The feed
code lives in `feeds.php` and its screens in `feed-views.php`. `MAX_FEEDS_PER_USER` (default 50)
caps how many feeds a user can create. Feeds are rolling: `MAX_ITEMS_PER_FEED` (default 100)
is how many items a feed keeps, and adding one beyond that silently discards
the oldest. Lowering the setting trims existing feeds the next time an item is added
to them. The `dom` PHP extension is required.

**Local development note:** `php -S` ignores `.htaccess`, so it serves every file in
a user directory (including `.password_hash`) and does not emulate conditional requests.
Use it for development only, never with real accounts, and verify the access rules
and `304` behavior on the real Apache host or a local Apache. After deploying, check
that `/alice/books-i-read.xml` returns `200` with `ETag` and `Last-Modified`, that
repeating the request with `If-None-Match` returns `304`, and that `/alice/`, 
`/alice/.password_hash`, `/alice/.htaccess`, `/alice/.feeds.lock`, `/alice/.key-books-i-read`,
and `/accounts.php` return `403`.

## Item API

A feed's settings page can enable API access, which shows a secret key and a ready-to-run
example. The key looks like `alice.books-i-read.<48 hex characters>`: the user and
feed name tell the server which key file to check, and the random part is the secret.
It is stored in plaintext (so the settings page can show it again) in `<user>/.key-<slug>`,
mode `0600`, which Apache never serves. The key can only add items to that one feed.
Regenerating or disabling it takes effect immediately; deleting or renaming the feed,
or deleting the account, also affects it (a rename keeps the secret but changes the key's prefix).

```sh
curl -X POST https://example.com/api.php \
  -d key=alice.books-i-read.<secret> \
  -d title="Finished reading Dune" \
  -d link=https://example.com/dune \
  -d description="Loved it."
```

Send the key as the `key` field or an `Authorization: Bearer <key>` header, never in
the URL. The body may be form-encoded or JSON (64 KB maximum). Responses are JSON:
`201` with the new item's `id`, `401` for any bad key, `422` with per-field errors,
`405`/`413`/`415` for bad requests. Items follow the same validation and sanitizing
as the web form, and the feed's rolling item limit still applies, so a leaked key can
push out old items: regenerate it if that happens.

## Login and signup organization

Both flows deliberately live in `index.php`. For a small starter they share enough
session, validation, messages, and HTML that separate `login.php` and `signup.php`
files would add duplication. They remain distinct screens:

- `index.php?view=login`
- `index.php?view=signup`

If the application grows, move the shared authentication functions into an include
outside the public web root and split the controllers then.

## Production notes

- Keep `MIN_PASSWORD_LENGTH` at 12 or higher.
- The 72-byte maximum avoids bcrypt's input truncation. Revisit it if PHP changes `PASSWORD_DEFAULT` to a different algorithm.
- Successful logins automatically refresh hashes when PHP's default algorithm or cost changes.
- PHP errors are written to `logs/php-error.log` and are not displayed to visitors.
- Back up user directories and keep the backups private.
- Authentication events are appended to `logs/auth.log`; the log never contains passwords.
- Failed-login counters are stored under `logs/login-attempts/`, keyed by a hash of the normalized username and client IP. A successful login or expired lockout resets the counter.
- This starter does not include password reset, email verification, rate limiting across multiple servers, or administrator tools.
- For a public-facing or higher-risk app, add server-level rate limiting and consider storing account data outside the document root or in a database.

## Deployment Tips for Admin

Only the human with admin permission may do this.

Deploy with `deploy.sh`, run from the `release/activity-feeds` branch:

```sh
./deploy.sh <ssh-target> <remote-dir> [--go]
```

- `ssh-target` is `user@host` (or a Host alias from `~/.ssh/config`).
- `remote-dir` is the destination directory; a relative path is relative to the remote home directory.
- Without `--go` the script only does an rsync dry run. `--go` may appear anywhere in the arguments.

```sh
./deploy.sh me@example.com path/to/dir          # dry run
./deploy.sh me@example.com path/to/dir --go     # deploy
```

To redeploy automatically whenever a tracked file is saved, use [`entr`](https://eradman.com/entrproject/):

```sh
git ls-files | entr -c sh -c './deploy.sh me@example.com path/to/dir --go'
```
