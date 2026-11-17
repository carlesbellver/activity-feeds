# Small PHP web app starter

A lightweight, dependency-free PHP 8.5 starter for DreamHost shared hosting. It provides signup, login, logout, per-user data directories, CSRF protection, secure password hashing, ALTCHA proof-of-work verification for signup, a restrictive Content Security Policy, and a responsive CSS Grid interface.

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

Do not remove `.htaccess`: it prevents visitors from downloading configuration, password hashes, logs, and other dotfiles. Use HTTPS in production so credentials are encrypted in transit.

The signup form loads the ALTCHA widget from jsDelivr. Challenge generation and verification remain local to `index.php`; no CAPTCHA account or API key is required. ALTCHA requires JavaScript and a secure browser context (HTTPS in production).

DreamHost Shared Hosting enables OPcache by default, so this small application does not add project-level OPcache settings. After uploading, a Shell user can confirm the selected runtime and lint the PHP files with DreamHost's version-specific binary:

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
└── .password_hash
```

The hash is created by PHP's `password_hash()` with `PASSWORD_DEFAULT`; plaintext passwords are never stored. The per-user `.htaccess` denies direct web access to everything in that directory. Your application can safely read and write that user's data files through PHP beside `.password_hash`. Usernames cannot collide with application files or the `logs` directory.

Account deletion requests are recorded in the ignored and access-protected `deleted-accounts.txt` file. Deleted accounts cannot sign in. On a login attempt more than 30 days after the request, the account directory is permanently removed and its registry entry is pruned.

## Login and signup organization

Both flows deliberately live in `index.php`. For a small starter they share enough session, validation, messages, and HTML that separate `login.php` and `signup.php` files would add duplication. They remain distinct screens:

- `index.php?view=login`
- `index.php?view=signup`

If the application grows, move the shared authentication functions into an include outside the public web root and split the controllers then.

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

```
git ls-files | entr -c sh -c 'rsync -avz --exclude=".git/" ./ $USER@$SERVER:$REMOTE_DIR/'
```

Experimental:

```
(shopt -s dotglob nullglob; ls -1d logs/* *.py *.php *.css *.md .htaccess) | entr sh -c \
    rsync -avz --include="/*.py" --include="/*.php" --include="/logs/***" --exclude="*" ./ $USER@$SERVER:$REMOTE_DIR/'
```
