# Repository Guidelines

## Project Structure & Module Organization

This is a dependency-free PHP 8.5 application intended for DreamHost shared hosting.

- `index.php` contains request handling, authentication, account settings, and rendered HTML.
- `style.css` provides the responsive interface and component styles.
- `config.php.sample` is the tracked configuration template; copy it to the ignored `config.php` for local use.
- `.htaccess` protects configuration, logs, password hashes, and other sensitive files.
- `logs/` and per-user directories such as `alice/` are runtime data and must not be committed.
- `README.md` documents installation, storage, and deployment procedures.

Keep additions small and cohesive. If `index.php` becomes difficult to navigate, extract shared functions into narrowly named includes before adding another large workflow.

## Build, Test, and Development Commands

There is no build step or package manager. Prepare and run locally with PHP 8.5:

```sh
cp config.php.sample config.php
php -S 127.0.0.1:8080
```

Open `http://127.0.0.1:8080/index.php`. Before submitting changes, lint PHP files:

```sh
php -l index.php
php -l config.php.sample
```

On DreamHost, use `/usr/local/php85/bin/php` instead of `php`. Deployment is manual; follow the `rsync` example in `README.md` and always run it with `--dry-run` first.

## Coding Style & Naming Conventions

Use `declare(strict_types=1);`, four-space indentation in PHP and HTML, and meaningful camelCase function and variable names. Constants use `UPPER_SNAKE_CASE`; CSS classes use lowercase kebab-case. Escape rendered user data with `escape()`. Keep POST actions explicit (`change_password`, `logout`) and protect every state-changing form with the existing CSRF helpers. No formatter is configured, so preserve the surrounding style.

## Testing Guidelines

No automated test framework or coverage threshold currently exists. Lint all changed PHP files, then manually verify signup, login, logout, password changes, invalid CSRF handling, and responsive layouts. Use temporary accounts and confirm that plaintext passwords never appear in files or logs.

## Commit & Pull Request Guidelines

Existing history uses short, imperative subjects such as `Add .gitignore`. Follow that pattern and keep each commit focused. Pull requests should explain behavior and security impact, list verification performed, link relevant issues, and include screenshots for visible desktop or mobile changes. Never commit `config.php`, `logs/`, user directories, credentials, or password hashes.
