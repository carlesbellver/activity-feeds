<?php
declare(strict_types=1);

/**
 * Account helpers shared by index.php (the web interface) and api.php (the item API).
 *
 * Requires config.php to be loaded first (USER_ROOT, LOG_DIR). Nothing here touches
 * the session, so it is safe to include from scripts that never start one.
 */

const RESERVED_USERNAMES = [
    'logs', 'index.php', 'config.php', 'style.css', 'readme.md',
];

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function usernameError(string $username): ?string
{
    if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{2,31}\z/', $username)) {
        return 'Use 3–32 characters: start with a letter, then use letters, numbers, hyphens, or underscores.';
    }

    if (in_array(strtolower($username), RESERVED_USERNAMES, true)) {
        return 'That username is reserved.';
    }

    return null;
}

function userDirectory(string $username): string
{
    // usernameError() prevents slashes, dots, and traversal sequences.
    return USER_ROOT . DIRECTORY_SEPARATOR . strtolower($username);
}

function ensureLogDirectory(): bool
{
    return is_dir(LOG_DIR) || @mkdir(LOG_DIR, 0750, true) || is_dir(LOG_DIR);
}

function recordEvent(string $event, string $username): void
{
    if (!ensureLogDirectory()) {
        return;
    }

    $entry = sprintf(
        "%s\t%s\t%s\t%s\n",
        gmdate('c'),
        preg_replace('/[^a-z_]/', '', $event),
        strtolower($username),
        $_SERVER['REMOTE_ADDR'] ?? 'unknown'
    );
    @file_put_contents(LOG_DIR . '/auth.log', $entry, FILE_APPEND | LOCK_EX);
}
