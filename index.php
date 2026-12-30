<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/accounts.php';
require_once __DIR__ . '/feeds.php';
require_once __DIR__ . '/mastodon.php';
require_once __DIR__ . '/bluesky.php';

if (PHP_VERSION_ID < 80500) {
    http_response_code(500);
    exit('PHP 8.5 or newer is required.');
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', LOG_DIR . '/php-error.log');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
$cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
session_name('SmallApp' . substr(hash('sha256', __DIR__), 0, 12));
session_set_cookie_params([
    'lifetime' => 0,
    // Scope the cookie to this app so several copies can share one domain.
    'path' => $cookiePath,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

$cspNonce = base64_encode(random_bytes(18));
header('Cache-Control: no-store, private');
header(
    "Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; "
    . "frame-ancestors 'none'; object-src 'none'; script-src 'nonce-{$cspNonce}'; "
    . "style-src 'self' 'nonce-{$cspNonce}'; worker-src 'self' blob:"
);

const PASSWORD_FILE = '.password_hash';
const DELETED_ACCOUNTS_FILE = __DIR__ . '/deleted-accounts.txt';
const DELETED_ACCOUNT_RETENTION_SECONDS = 30 * 24 * 60 * 60;
const LOGIN_LOCKOUT_SECONDS = 3600;
const DEFAULT_MAX_FAILED_LOGIN_ATTEMPTS = 5;
const ALTCHA_CHALLENGE_TTL_SECONDS = 300;
const ALTCHA_PBKDF2_COST = 2500;
const ALTCHA_MIN_COUNTER = 500;
const ALTCHA_MAX_COUNTER = 1500;
// Valid cost-12 bcrypt hash used to make unknown-user logins take comparable time.
const DUMMY_PASSWORD_HASH = '$2y$12$4Umg0rCJwMswRw/l.SwHvuQV01coP0eWmGzd61QH2RvAOMANUBGC.';
// Applied when an account is deleted: Apache serves nothing from the user's directory.
const USER_ACCESS_FILE_DENY_ALL = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
// The normal state: only <slug>.xml feeds and their <slug>.archive.xml archives are served;
// every other file (and any directory listing) is denied. Dotfiles are also denied by the root .htaccess.
const USER_ACCESS_FILE_PUBLIC_FEEDS = <<<'HTACCESS'
Options -Indexes

<IfModule mod_authz_core.c>
    Require all denied
    <FilesMatch "^[a-z0-9_-]+(?:\.archive)?\.xml$">
        Require all granted
    </FilesMatch>
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
    <FilesMatch "^[a-z0-9_-]+(?:\.archive)?\.xml$">
        Order allow,deny
        Allow from all
    </FilesMatch>
</IfModule>

<IfModule mod_mime.c>
    AddType application/rss+xml .xml
</IfModule>
<IfModule mod_headers.c>
    Header set Cache-Control "public, max-age=300"
</IfModule>

HTACCESS;

/** @param array<string, string> $parameters Extra query parameters, such as the feed to show. */
function redirect(string $view = '', array $parameters = []): void
{
    $query = $view === '' ? [] : ['view' => $view];
    $query += $parameters;
    $location = 'index.php' . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    header('Location: ' . $location, true, 303);
    exit;
}

function logoutAndRedirect(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ]);
    }
    session_destroy();
    redirect();
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function validCsrfToken(mixed $token): bool
{
    return is_string($token) && hash_equals(csrfToken(), $token);
}

function altchaSessionSecret(): string
{
    if (!isset($_SESSION['altcha_secret']) || !is_string($_SESSION['altcha_secret'])
        || !preg_match('/\A[0-9a-f]{64}\z/', $_SESSION['altcha_secret'])) {
        $_SESSION['altcha_secret'] = bin2hex(random_bytes(32));
    }

    return (string) hex2bin($_SESSION['altcha_secret']);
}

function altchaHmac(string $purpose, string $value): string
{
    $key = hash_hmac('sha256', $purpose, altchaSessionSecret(), true);

    return hash_hmac('sha256', $value, $key);
}

/** @param array<string, mixed> $parameters */
function altchaCanonicalParameters(array $parameters): string
{
    ksort($parameters, SORT_STRING);

    return json_encode(
        $parameters,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}

/** @return array{parameters: array<string, int|string>, signature: string} */
function createAltchaChallenge(): array
{
    $nonce = random_bytes(16);
    $salt = random_bytes(16);
    $counter = random_int(ALTCHA_MIN_COUNTER, ALTCHA_MAX_COUNTER);
    $derivedKey = hash_pbkdf2(
        'sha256',
        $nonce . pack('N', $counter),
        $salt,
        ALTCHA_PBKDF2_COST,
        32,
        true
    );
    $parameters = [
        'algorithm' => 'PBKDF2/SHA-256',
        'cost' => ALTCHA_PBKDF2_COST,
        'expiresAt' => time() + ALTCHA_CHALLENGE_TTL_SECONDS,
        'keyLength' => 32,
        'keyPrefix' => bin2hex(substr($derivedKey, 0, 16)),
        'keySignature' => altchaHmac('key-signature', $derivedKey),
        'nonce' => bin2hex($nonce),
        'salt' => bin2hex($salt),
    ];
    $signature = altchaHmac('challenge-signature', altchaCanonicalParameters($parameters));
    $issuedChallenges = $_SESSION['altcha_challenges'] ?? [];
    if (!is_array($issuedChallenges)) {
        $issuedChallenges = [];
    }
    $issuedChallenges = array_filter(
        $issuedChallenges,
        static fn (mixed $expiresAt): bool => is_int($expiresAt) && $expiresAt >= time()
    );
    $issuedChallenges[$signature] = $parameters['expiresAt'];
    $_SESSION['altcha_challenges'] = array_slice($issuedChallenges, -5, null, true);

    return ['parameters' => $parameters, 'signature' => $signature];
}

function validAltchaPayload(mixed $encodedPayload): bool
{
    if (!is_string($encodedPayload) || $encodedPayload === '' || strlen($encodedPayload) > 8192) {
        return false;
    }
    $json = base64_decode($encodedPayload, true);
    if ($json === false) {
        return false;
    }

    try {
        $payload = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return false;
    }
    if (!is_array($payload) || !is_array($payload['challenge'] ?? null)
        || !is_array($payload['solution'] ?? null)) {
        return false;
    }
    $challenge = $payload['challenge'];
    $parameters = $challenge['parameters'] ?? null;
    $solution = $payload['solution'];
    $signature = $challenge['signature'] ?? null;
    if (!is_array($parameters) || !is_string($signature)
        || !preg_match('/\A[0-9a-f]{64}\z/', $signature)) {
        return false;
    }

    $issuedChallenges = $_SESSION['altcha_challenges'] ?? [];
    $issuedUntil = is_array($issuedChallenges) ? ($issuedChallenges[$signature] ?? null) : null;
    if (!is_int($issuedUntil)) {
        return false;
    }
    unset($_SESSION['altcha_challenges'][$signature]);

    $expectedKeys = [
        'algorithm', 'cost', 'expiresAt', 'keyLength', 'keyPrefix', 'keySignature', 'nonce', 'salt',
    ];
    $parameterKeys = array_keys($parameters);
    sort($parameterKeys, SORT_STRING);
    sort($expectedKeys, SORT_STRING);
    if ($parameterKeys !== $expectedKeys
        || ($parameters['algorithm'] ?? null) !== 'PBKDF2/SHA-256'
        || ($parameters['cost'] ?? null) !== ALTCHA_PBKDF2_COST
        || ($parameters['keyLength'] ?? null) !== 32
        || !is_int($parameters['expiresAt'] ?? null)
        || $parameters['expiresAt'] !== $issuedUntil
        || $parameters['expiresAt'] < time()
        || $parameters['expiresAt'] > time() + ALTCHA_CHALLENGE_TTL_SECONDS
        || !is_string($parameters['nonce'] ?? null)
        || !preg_match('/\A[0-9a-f]{32}\z/', $parameters['nonce'])
        || !is_string($parameters['salt'] ?? null)
        || !preg_match('/\A[0-9a-f]{32}\z/', $parameters['salt'])
        || !is_string($parameters['keyPrefix'] ?? null)
        || !preg_match('/\A[0-9a-f]{32}\z/', $parameters['keyPrefix'])
        || !is_string($parameters['keySignature'] ?? null)
        || !preg_match('/\A[0-9a-f]{64}\z/', $parameters['keySignature'])) {
        return false;
    }

    try {
        $expectedSignature = altchaHmac('challenge-signature', altchaCanonicalParameters($parameters));
    } catch (JsonException) {
        return false;
    }
    $counter = $solution['counter'] ?? null;
    $derivedKeyHex = $solution['derivedKey'] ?? null;
    if (!hash_equals($expectedSignature, $signature)
        || !is_int($counter) || $counter < 0 || $counter > ALTCHA_MAX_COUNTER
        || !is_string($derivedKeyHex) || !preg_match('/\A[0-9a-f]{64}\z/', $derivedKeyHex)
        || !str_starts_with($derivedKeyHex, $parameters['keyPrefix'])) {
        return false;
    }
    $derivedKey = hex2bin($derivedKeyHex);

    return $derivedKey !== false
        && hash_equals($parameters['keySignature'], altchaHmac('key-signature', $derivedKey));
}

function maxFailedLoginAttempts(): int
{
    $configuredMaximum = defined('MAX_FAILED_LOGIN_ATTEMPTS')
        ? (int) constant('MAX_FAILED_LOGIN_ATTEMPTS')
        : DEFAULT_MAX_FAILED_LOGIN_ATTEMPTS;

    return max(1, $configuredMaximum);
}

function loginAttemptFile(string $username): string
{
    $identifier = strtolower(trim($username));
    $ipAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $key = hash('sha256', $identifier . "\0" . $ipAddress);

    return LOG_DIR . '/login-attempts/' . $key . '.json';
}

/** @return array{count: int, locked_until: int} */
function readLoginAttemptState(string $username): array
{
    $path = loginAttemptFile($username);
    $handle = @fopen($path, 'r');
    if ($handle === false) {
        return ['count' => 0, 'locked_until' => 0];
    }

    if (!flock($handle, LOCK_SH)) {
        fclose($handle);
        return ['count' => 0, 'locked_until' => 0];
    }

    $contents = stream_get_contents($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    $state = is_string($contents) ? json_decode($contents, true) : null;

    if (!is_array($state)) {
        return ['count' => 0, 'locked_until' => 0];
    }

    return [
        'count' => max(0, (int) ($state['count'] ?? 0)),
        'locked_until' => max(0, (int) ($state['locked_until'] ?? 0)),
    ];
}

function loginIsLocked(string $username): bool
{
    $state = readLoginAttemptState($username);

    return $state['locked_until'] > time();
}

function recordFailedLogin(string $username): bool
{
    if (!ensureLogDirectory()) {
        return false;
    }

    $directory = LOG_DIR . '/login-attempts';
    if (!is_dir($directory) && !@mkdir($directory, 0750) && !is_dir($directory)) {
        return false;
    }

    $path = loginAttemptFile($username);
    $handle = @fopen($path, 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        return false;
    }

    $contents = stream_get_contents($handle);
    $state = is_string($contents) ? json_decode($contents, true) : null;
    $lockedUntil = is_array($state) ? max(0, (int) ($state['locked_until'] ?? 0)) : 0;
    $count = is_array($state) ? max(0, (int) ($state['count'] ?? 0)) : 0;
    if ($lockedUntil <= time()) {
        $count = $lockedUntil === 0 ? $count + 1 : 1;
        $lockedUntil = $count >= maxFailedLoginAttempts() ? time() + LOGIN_LOCKOUT_SECONDS : 0;
    }

    rewind($handle);
    ftruncate($handle, 0);
    $stored = fwrite($handle, json_encode([
        'count' => $count,
        'locked_until' => $lockedUntil,
    ], JSON_THROW_ON_ERROR) . "\n") !== false;
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    if ($stored) {
        @chmod($path, 0640);
    }

    return $stored && $lockedUntil > time();
}

function resetLoginAttempts(string $username): void
{
    $path = loginAttemptFile($username);
    if (is_file($path)) {
        @unlink($path);
    }
}

/** @return array<string, int> */
function parseDeletedAccounts(string $contents): array
{
    $accounts = [];
    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        if ($line === '') {
            continue;
        }

        [$username, $requestedAt] = array_pad(explode("\t", $line, 2), 2, '');
        $timestamp = strtotime($requestedAt);
        if (usernameError($username) === null && $timestamp !== false) {
            $accounts[strtolower($username)] = $timestamp;
        }
    }

    return $accounts;
}

/** @param resource $handle @param array<string, int> $accounts */
function writeDeletedAccounts($handle, array $accounts): bool
{
    ksort($accounts);
    $contents = '';
    foreach ($accounts as $username => $requestedAt) {
        $contents .= $username . "\t" . gmdate('c', $requestedAt) . "\n";
    }

    rewind($handle);
    if (!ftruncate($handle, 0)) {
        return false;
    }

    return $contents === '' || fwrite($handle, $contents) === strlen($contents);
}

function requestAccountDeletion(string $username): bool
{
    $handle = @fopen(DELETED_ACCOUNTS_FILE, 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        return false;
    }

    $contents = stream_get_contents($handle);
    $accounts = parseDeletedAccounts(is_string($contents) ? $contents : '');
    $accounts[strtolower($username)] = time();
    $stored = writeDeletedAccounts($handle, $accounts);
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    if ($stored) {
        @chmod(DELETED_ACCOUNTS_FILE, 0640);
    }

    return $stored;
}

function removeAccountDirectory(string $directory): bool
{
    if (is_link($directory)) {
        return @unlink($directory);
    }
    if (!is_dir($directory)) {
        return !file_exists($directory);
    }

    $entries = scandir($directory);
    if ($entries === false) {
        return false;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        $removed = is_dir($path) && !is_link($path)
            ? removeAccountDirectory($path)
            : @unlink($path);
        if (!$removed) {
            return false;
        }
    }

    return @rmdir($directory);
}

function deletedAccountExists(string $username): bool
{
    if (usernameError($username) !== null || !is_file(DELETED_ACCOUNTS_FILE)) {
        return false;
    }

    $handle = @fopen(DELETED_ACCOUNTS_FILE, 'r+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        return false;
    }

    $contents = stream_get_contents($handle);
    $accounts = parseDeletedAccounts(is_string($contents) ? $contents : '');
    $normalizedUsername = strtolower($username);
    $requestedAt = $accounts[$normalizedUsername] ?? null;
    if ($requestedAt !== null && $requestedAt <= time() - DELETED_ACCOUNT_RETENTION_SECONDS
        && removeAccountDirectory(userDirectory($normalizedUsername))) {
        unset($accounts[$normalizedUsername]);
        writeDeletedAccounts($handle, $accounts);
        fflush($handle);
        recordEvent('account_deleted', $normalizedUsername);
    }

    flock($handle, LOCK_UN);
    fclose($handle);

    return $requestedAt !== null;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['altcha'])) {
    if ($_GET['altcha'] !== 'challenge' || !SIGNUP_ENABLED || isset($_SESSION['username'])) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(createAltchaChallenge(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

$view = isset($_SESSION['username']) ? 'home' : 'login';
$requestedView = $_GET['view'] ?? null;
$slug = '';
$itemId = '';
$formValues = [];
// Set when the Preview button was used on an item form (see itemPreview()).
$itemPreview = null;
if ($requestedView === 'settings' && isset($_SESSION['username'])) {
    $view = 'settings';
} elseif (is_string($requestedView) && in_array($requestedView, FEED_VIEWS, true) && isset($_SESSION['username'])) {
    $view = $requestedView;
    $slug = queryString('feed');
    $itemId = queryString('item');
} elseif ($requestedView === 'signup' && SIGNUP_ENABLED && !isset($_SESSION['username'])) {
    $view = 'signup';
} elseif ($requestedView === 'login' && !isset($_SESSION['username'])) {
    $view = 'login';
}

// Folders created before feed archives existed only serve <slug>.xml; let them serve
// <slug>.archive.xml too. A deleted account's .htaccess has no such rule, so it is left alone.
if (isset($_SESSION['username'])) {
    $accessFile = userDirectory((string) $_SESSION['username']) . DIRECTORY_SEPARATOR . '.htaccess';
    $access = @file_get_contents($accessFile);
    $oldRule = '<FilesMatch "^[a-z0-9_-]+\.xml$">';
    if (is_string($access) && str_contains($access, $oldRule)) {
        writeFileAtomically($accessFile, str_replace($oldRule, '<FilesMatch "^[a-z0-9_-]+(?:\.archive)?\.xml$">', $access), 0644);
    }
}

// The bookmarklet opens a feed page with title, link, and description in the query string
// to prefill the add-item form. Signed-out users get the prefilled form after they sign in.
$bookmarkletValues = array_filter(
    ['title' => queryString('title'), 'link' => queryString('link'), 'description' => queryString('description')],
    static fn (string $value): bool => $value !== ''
);
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $requestedView === 'feed' && $bookmarkletValues !== []) {
    if (isset($_SESSION['username'])) {
        $formValues = $bookmarkletValues;
    } else {
        $_SESSION['pending_item'] = ['feed' => queryString('feed')] + $bookmarkletValues;
    }
}

$fieldErrors = [];
$oldUsername = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $fieldErrors['form'] = 'This form expired. Refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'logout') {
            logoutAndRedirect();
        }

        if ($action === 'delete_account' && isset($_SESSION['username'])) {
            $view = 'settings';
            $username = (string) $_SESSION['username'];
            if (requestAccountDeletion($username)) {
                resetLoginAttempts($username);
                // Feeds are static files that Apache serves without PHP, so take them offline now
                // instead of waiting for the 30-day purge.
                if (!lockDownUserDirectory($username)) {
                    recordEvent('account_lockdown_error', $username);
                }
                recordEvent('account_deletion_requested', $username);
                logoutAndRedirect();
            }

            $fieldErrors['form'] = 'Your account deletion request could not be recorded. Please try again.';
            recordEvent('account_deletion_error', $username);
        }

        if ($action === 'change_password' && isset($_SESSION['username'])) {
            $view = 'settings';
            $username = (string) $_SESSION['username'];
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
            $storedHash = @file_get_contents(userDirectory($username) . '/' . PASSWORD_FILE);

            if (!is_string($storedHash) || str_contains($currentPassword, "\0")
                || !password_verify($currentPassword, trim($storedHash))) {
                $fieldErrors['current_password'] = 'Your current password is incorrect.';
            }

            $newPasswordLength = strlen($newPassword);
            if (str_contains($newPassword, "\0")) {
                $fieldErrors['new_password'] = 'The password cannot contain a null byte.';
            } elseif ($newPasswordLength < MIN_PASSWORD_LENGTH || $newPasswordLength > MAX_PASSWORD_LENGTH) {
                $fieldErrors['new_password'] = 'Use a password between ' . MIN_PASSWORD_LENGTH . ' and ' . MAX_PASSWORD_LENGTH . ' bytes.';
            } elseif ($newPassword === $currentPassword) {
                $fieldErrors['new_password'] = 'Choose a password different from your current password.';
            }

            if (!hash_equals($newPassword, $confirmPassword)) {
                $fieldErrors['confirm_password'] = 'The new passwords do not match.';
            }

            if ($fieldErrors === []) {
                $temporaryPasswordFile = null;
                try {
                    $newHash = password_hash($newPassword, PASSWORD_ALGORITHM);
                    $passwordFile = userDirectory($username) . '/' . PASSWORD_FILE;
                    $temporaryPasswordFile = userDirectory($username) . '/.password_hash.' . bin2hex(random_bytes(8)) . '.tmp';
                    $stored = file_put_contents($temporaryPasswordFile, $newHash . "\n", LOCK_EX) !== false;
                    if ($stored) {
                        @chmod($temporaryPasswordFile, 0640);
                        $stored = @rename($temporaryPasswordFile, $passwordFile);
                    }
                } catch (Throwable $exception) {
                    $stored = false;
                    error_log('Password change failed: ' . $exception->getMessage());
                }
                if (is_string($temporaryPasswordFile) && is_file($temporaryPasswordFile)) {
                    @unlink($temporaryPasswordFile);
                }

                if ($stored) {
                    session_regenerate_id(true);
                    unset($_SESSION['csrf_token']);
                    recordEvent('password_changed', $username);
                    flash('success', 'Your password has been changed.');
                    redirect('settings');
                }

                $fieldErrors['form'] = 'Your password could not be changed. Please try again.';
                recordEvent('password_change_error', $username);
            }
        }

        if ($action === 'download_backup' && isset($_SESSION['username'])) {
            $view = 'settings';
            $username = (string) $_SESSION['username'];
            $backup = createFeedsBackup($username);
            if ($backup['path'] !== null) {
                recordEvent('backup_downloaded', $username);
                // Usernames are limited to letters, numbers, - and _, so the name needs no quoting.
                $filename = 'activity-feeds-' . strtolower($username) . '-' . gmdate('Y-m-d') . '.zip';
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                header('Content-Length: ' . (string) filesize($backup['path']));
                readfile($backup['path']);
                @unlink($backup['path']);
                exit;
            }
            $fieldErrors['backup'] = (string) $backup['error'];
        }

        if (in_array($action, BLUESKY_ACTIONS, true) && isset($_SESSION['username'])) {
            $view = 'settings';
            $username = (string) $_SESSION['username'];
            if ($action === 'connect_bluesky') {
                $fieldErrors = connectBluesky($username, postString('bluesky_identifier'), trim(postString('bluesky_password')), postString('bluesky_server'));
                $connection = $fieldErrors === [] ? readBlueskyConnection($username) : null;
                if ($connection !== null) {
                    recordEvent('bluesky_connected', $username);
                    flash('success', 'Bluesky connected. New feed items will be posted to @' . $connection['handle'] . '.');
                    redirect('settings');
                }
                if ($fieldErrors === []) {
                    $fieldErrors['bluesky'] = 'The Bluesky connection could not be saved. Please try again.';
                }
                $formValues['bluesky_identifier'] = postString('bluesky_identifier');
                $formValues['bluesky_server'] = postString('bluesky_server');
            } elseif (disconnectBluesky($username)) {
                recordEvent('bluesky_disconnected', $username);
                flash('success', 'Bluesky disconnected. New feed items will no longer be posted there.');
                redirect('settings');
            } else {
                $fieldErrors['bluesky'] = 'Bluesky could not be disconnected. Please try again.';
            }
        }

        if (in_array($action, MASTODON_ACTIONS, true) && isset($_SESSION['username'])) {
            $view = 'settings';
            $username = (string) $_SESSION['username'];
            if ($action === 'connect_mastodon') {
                $fieldErrors = connectMastodon($username, postString('mastodon_server'), trim(postString('mastodon_token')));
                $connection = $fieldErrors === [] ? readMastodonConnection($username) : null;
                if ($connection !== null) {
                    recordEvent('mastodon_connected', $username);
                    flash('success', 'Mastodon connected. New feed items will be posted to ' . $connection['account'] . '.');
                    redirect('settings');
                }
                if ($fieldErrors === []) {
                    $fieldErrors['mastodon'] = 'The Mastodon connection could not be saved. Please try again.';
                }
                $formValues['mastodon_server'] = postString('mastodon_server');
            } elseif (disconnectMastodon($username)) {
                recordEvent('mastodon_disconnected', $username);
                flash('success', 'Mastodon disconnected. New feed items will no longer be posted there.');
                redirect('settings');
            } else {
                $fieldErrors['mastodon'] = 'Mastodon could not be disconnected. Please try again.';
            }
        }

        if (in_array($action, FEED_ACTIONS, true) && isset($_SESSION['username'])) {
            $feedResult = handleFeedAction($action, (string) $_SESSION['username']);
            $view = $feedResult['view'];
            $fieldErrors = $feedResult['errors'];
            $formValues = $feedResult['values'];
            $slug = $feedResult['slug'];
            $itemId = $feedResult['itemId'];
            $itemPreview = $feedResult['preview'];
        }

        $oldUsername = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if ($action === 'change_password' || $action === 'delete_account' || in_array($action, FEED_ACTIONS, true)
            || in_array($action, MASTODON_ACTIONS, true) || in_array($action, BLUESKY_ACTIONS, true) || $action === 'download_backup') {
            // Signed-in actions were handled above. Ignore unauthenticated attempts.
        } elseif ($action === 'signup' && SIGNUP_ENABLED) {
            $view = 'signup';
            if (!validAltchaPayload($_POST['altcha'] ?? null)) {
                $fieldErrors['form'] = 'Please complete the human verification and try again.';
            }
            $usernameProblem = usernameError($oldUsername);
            if ($usernameProblem !== null) {
                $fieldErrors['username'] = $usernameProblem;
            }
            $passwordLength = strlen($password);
            if (str_contains($password, "\0")) {
                $fieldErrors['password'] = 'The password cannot contain a null byte.';
            } elseif ($passwordLength < MIN_PASSWORD_LENGTH || $passwordLength > MAX_PASSWORD_LENGTH) {
                $fieldErrors['password'] = 'Use a password between ' . MIN_PASSWORD_LENGTH . ' and ' . MAX_PASSWORD_LENGTH . ' bytes.';
            }

            if ($fieldErrors === []) {
                $directory = userDirectory($oldUsername);
                // mkdir is our atomic uniqueness check, preventing signup races.
                if (!@mkdir($directory, 0755)) {
                    $fieldErrors['username'] = 'That username is already in use.';
                } else {
                    try {
                        $hash = password_hash($password, PASSWORD_ALGORITHM);
                    } catch (Throwable $exception) {
                        $hash = null;
                        error_log('Password hashing failed: ' . $exception->getMessage());
                    }
                    $accessFile = $directory . '/.htaccess';
                    $passwordFile = $directory . '/' . PASSWORD_FILE;
                    $accessProtected = file_put_contents($accessFile, USER_ACCESS_FILE_PUBLIC_FEEDS, LOCK_EX) !== false;
                    $stored = $accessProtected && $hash !== null
                        && file_put_contents($passwordFile, $hash . "\n", LOCK_EX) !== false;

                    if (!$stored) {
                        @unlink($passwordFile);
                        @unlink($accessFile);
                        @rmdir($directory);
                        $fieldErrors['form'] = 'The account could not be created. Please try again.';
                        recordEvent('signup_error', $oldUsername);
                    } else {
                        // The directory and .htaccess must be readable by the web server so it can serve
                        // feeds; the password hash stays private to the account owner and group.
                        @chmod($passwordFile, 0640);
                        @chmod($accessFile, 0644);
                        @chmod($directory, 0755);
                        recordEvent('signup_success', $oldUsername);
                        flash('success', 'Account created. You can now sign in.');
                        redirect('login');
                    }
                }
            }
        } elseif ($action === 'login') {
            $view = 'login';
            if (deletedAccountExists($oldUsername)) {
                $fieldErrors['form'] = 'Login failed. This account has been deleted.';
                recordEvent('deleted_account_login_failure', $oldUsername);
            } elseif (loginIsLocked($oldUsername)) {
                $fieldErrors['form'] = 'Too many failed login attempts. You have been temporarily locked out. Try again after one hour.';
                recordEvent('login_blocked', usernameError($oldUsername) === null ? $oldUsername : 'invalid');
            } else {
                $validUsername = usernameError($oldUsername) === null;
                $hash = false;
                if ($validUsername) {
                    $hash = @file_get_contents(userDirectory($oldUsername) . '/' . PASSWORD_FILE);
                }

                $candidateHash = is_string($hash) ? trim($hash) : DUMMY_PASSWORD_HASH;
                $passwordMatches = !str_contains($password, "\0") && password_verify($password, $candidateHash);

                if (is_string($hash) && $passwordMatches) {
                    if (password_needs_rehash($candidateHash, PASSWORD_ALGORITHM)) {
                        try {
                            $newHash = password_hash($password, PASSWORD_ALGORITHM);
                            $passwordFile = userDirectory($oldUsername) . '/' . PASSWORD_FILE;
                            if (file_put_contents($passwordFile, $newHash . "\n", LOCK_EX) !== false) {
                                @chmod($passwordFile, 0640);
                            }
                        } catch (Throwable $exception) {
                            // A rehash failure should not reject otherwise valid credentials.
                            error_log('Password rehash failed: ' . $exception->getMessage());
                        }
                    }
                    session_regenerate_id(true);
                    $_SESSION['username'] = strtolower($oldUsername);
                    unset($_SESSION['csrf_token']);
                    resetLoginAttempts($oldUsername);
                    recordEvent('login_success', $oldUsername);
                    $pendingItem = $_SESSION['pending_item'] ?? null;
                    unset($_SESSION['pending_item']);
                    if (is_array($pendingItem)) {
                        redirect('feed', $pendingItem);
                    }
                    redirect();
                }

                $lockedOut = recordFailedLogin($oldUsername);
                // Generic errors avoid revealing whether an account exists.
                $fieldErrors['form'] = $lockedOut
                    ? 'Too many failed login attempts. You have been temporarily locked out. Try again after one hour.'
                    : 'The username or password is incorrect.';
                recordEvent('login_failure', $validUsername ? $oldUsername : 'invalid');
            }
        } elseif ($action === 'signup') {
            $view = 'login';
            $fieldErrors['form'] = 'New account registration is currently closed.';
        }
    }
}

// Load whatever the signed-in feed views are about to show.
$feeds = [];
$feed = null;
$item = null;
if ($view === 'home') {
    $feeds = listFeeds((string) $_SESSION['username']);
} elseif (in_array($view, ['feed-edit', 'feed', 'item-edit'], true)) {
    $feed = readFeed((string) $_SESSION['username'], $slug);
    if ($feed === null) {
        flash('error', 'That feed could not be found.');
        redirect();
    }
    if ($view === 'item-edit') {
        foreach ($feed['items'] as $candidate) {
            if ($candidate['id'] === $itemId) {
                $item = $candidate;
                break;
            }
        }
        if ($item === null) {
            flash('error', 'That item could not be found.');
            redirect('feed', ['feed' => $slug]);
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$title = match ($view) {
    'signup' => 'Create account',
    'settings' => 'Settings',
    'home' => 'Your feeds',
    'feed-new' => 'New feed',
    'feed-edit' => 'Feed settings',
    'feed' => $feed['title'] ?? 'Feed',
    'item-edit' => 'Edit item',
    default => 'Welcome back',
};
$wideCard = in_array($view, ['home', 'feed', 'item-edit'], true);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="csp-nonce" content="<?= escape($cspNonce) ?>">
    <title><?= escape($title) ?> · <?= escape(APP_NAME) ?></title>
    <link rel="icon" href="favicon.ico" sizes="any">
    <?php // The file's modification time in the address makes browsers fetch it again after each change. ?>
    <link rel="stylesheet" href="style.css?v=<?= (int) @filemtime(__DIR__ . '/style.css') ?>">
    <?php if ($view === 'signup'): ?>
        <script async defer nonce="<?= escape($cspNonce) ?>"
                src="https://cdn.jsdelivr.net/gh/altcha-org/altcha/dist/main/altcha.min.js" type="module"></script>
    <?php endif; ?>
</head>
<body>
<header class="header">
    <a class="brand" href="index.php" id="app-name" aria-label="<?= escape(APP_NAME) ?> home">
        <img class="brand-mark" src="favicon.ico" alt="">
        <span><?= escape(APP_NAME) ?></span>
    </a>
    <?php if (isset($_SESSION['username'])): ?>
        <div class="header-actions">
            <a class="header-link" href="index.php">Feeds</a>
            <details class="profile-menu">
                <summary>
                    <span class="profile-avatar" aria-hidden="true"><?= escape(strtoupper(substr((string) $_SESSION['username'], 0, 1))) ?></span>
                    <span><?= escape((string) $_SESSION['username']) ?></span>
                    <span class="menu-caret" aria-hidden="true">▾</span>
                </summary>
                <div class="profile-popover">
                    <a href="index.php?view=settings">Settings...</a>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                        <input type="hidden" name="action" value="logout">
                        <button type="submit">Logout</button>
                    </form>
                </div>
            </details>
        </div>
    <?php endif; ?>
</header>

<main class="shell">
    <section class="panel">
        <div class="card<?= $wideCard ? ' card-wide' : '' ?>">
            <?php if ($view === 'home' || in_array($view, FEED_VIEWS, true)): ?>
                <?php require __DIR__ . '/feed-views.php'; ?>
            <?php elseif ($view === 'settings'): ?>
                <header class="form-header">
                    <p class="eyebrow">Account settings</p>
                    <h2>Change your password</h2>
                    <p>Confirm your current password, then choose a new one.</p>
                </header>

                <?php if (is_array($flash)): ?>
                    <div class="notice notice-<?= escape($flash['type']) ?>" role="status"><?= escape($flash['message']) ?></div>
                <?php endif; ?>
                <?php if (isset($fieldErrors['form'])): ?>
                    <div class="notice notice-error" role="alert"><?= escape($fieldErrors['form']) ?></div>
                <?php endif; ?>

                <form method="post" action="index.php?view=settings" class="auth-form" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                    <input type="hidden" name="action" value="change_password">

                    <div class="field">
                        <label for="current-password">Current password</label>
                        <input id="current-password" name="current_password" type="password" autocomplete="current-password" required
                               maxlength="<?= MAX_PASSWORD_LENGTH ?>" <?= isset($fieldErrors['current_password']) ? 'aria-invalid="true" aria-describedby="current-password-error"' : '' ?>>
                        <?php if (isset($fieldErrors['current_password'])): ?>
                            <small class="field-error" id="current-password-error"><?= escape($fieldErrors['current_password']) ?></small>
                        <?php endif; ?>
                    </div>

                    <div class="field">
                        <label for="new-password">New password</label>
                        <input id="new-password" name="new_password" type="password" autocomplete="new-password" required
                               minlength="<?= MIN_PASSWORD_LENGTH ?>" maxlength="<?= MAX_PASSWORD_LENGTH ?>"
                               <?= isset($fieldErrors['new_password']) ? 'aria-invalid="true" aria-describedby="new-password-help"' : 'aria-describedby="new-password-help"' ?>>
                        <small id="new-password-help" class="<?= isset($fieldErrors['new_password']) ? 'field-error' : '' ?>">
                            <?= isset($fieldErrors['new_password']) ? escape($fieldErrors['new_password']) : 'At least ' . MIN_PASSWORD_LENGTH . ' characters' ?>
                        </small>
                    </div>

                    <div class="field">
                        <label for="confirm-password">Confirm new password</label>
                        <input id="confirm-password" name="confirm_password" type="password" autocomplete="new-password" required
                               maxlength="<?= MAX_PASSWORD_LENGTH ?>" <?= isset($fieldErrors['confirm_password']) ? 'aria-invalid="true" aria-describedby="confirm-password-error"' : '' ?>>
                        <?php if (isset($fieldErrors['confirm_password'])): ?>
                            <small class="field-error" id="confirm-password-error"><?= escape($fieldErrors['confirm_password']) ?></small>
                        <?php endif; ?>
                    </div>

                    <button class="button" type="submit">Change password<span aria-hidden="true">→</span></button>
                </form>

                <?php $blogUrl = appUrl('@' . strtolower((string) $_SESSION['username'])); ?>
                <section class="settings-section" aria-labelledby="blog-heading">
                    <h3 id="blog-heading">Your blog page</h3>
                    <p>All the items from all your feeds, newest first, on one public page. It lists every feed, including ones whose address you haven’t shared.</p>
                    <p><a href="<?= escape($blogUrl) ?>"><?= escape($blogUrl) ?></a></p>
                </section>

                <?php $mastodonConnection = readMastodonConnection((string) $_SESSION['username']); ?>
                <section class="settings-section" aria-labelledby="mastodon-heading">
                    <h3 id="mastodon-heading">Mastodon</h3>
                    <?php if (isset($fieldErrors['mastodon'])): ?>
                        <div class="notice notice-error" role="alert"><?= escape($fieldErrors['mastodon']) ?></div>
                    <?php endif; ?>
                    <?php if ($mastodonConnection !== null): ?>
                        <p>New items in any of your feeds are posted to <strong><?= escape($mastodonConnection['account']) ?></strong>. Edited or deleted items are not changed on Mastodon.</p>
                        <form method="post" action="index.php?view=settings">
                            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                            <input type="hidden" name="action" value="disconnect_mastodon">
                            <button class="button button-secondary" type="submit">Disconnect Mastodon</button>
                        </form>
                    <?php else: ?>
                        <p>Post each new item in your feeds to your Mastodon account. On your Mastodon server, go to Preferences → Development → New application, give it the “write:statuses” and “profile” scopes, and paste its access token here.</p>
                        <form method="post" action="index.php?view=settings" class="auth-form" novalidate>
                            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                            <input type="hidden" name="action" value="connect_mastodon">
                            <div class="field">
                                <label for="mastodon-server">Server</label>
                                <input id="mastodon-server" name="mastodon_server" type="text" autocomplete="off" autocapitalize="none" spellcheck="false"
                                       maxlength="<?= CROSSPOST_SERVER_MAX_BYTES + 9 ?>" value="<?= escape($formValues['mastodon_server'] ?? '') ?>"
                                       aria-describedby="mastodon-server-help<?= isset($fieldErrors['mastodon_server']) ? ' mastodon-server-error' : '' ?>"<?= isset($fieldErrors['mastodon_server']) ? ' aria-invalid="true"' : '' ?>>
                                <small id="mastodon-server-help">Such as mastodon.social</small>
                                <?php if (isset($fieldErrors['mastodon_server'])): ?>
                                    <small class="field-error" id="mastodon-server-error"><?= escape($fieldErrors['mastodon_server']) ?></small>
                                <?php endif; ?>
                            </div>
                            <div class="field">
                                <label for="mastodon-token">Access token</label>
                                <input id="mastodon-token" name="mastodon_token" type="password" autocomplete="off"
                                       maxlength="<?= MASTODON_TOKEN_MAX_BYTES ?>"
                                       <?= isset($fieldErrors['mastodon_token']) ? 'aria-invalid="true" aria-describedby="mastodon-token-error"' : '' ?>>
                                <?php if (isset($fieldErrors['mastodon_token'])): ?>
                                    <small class="field-error" id="mastodon-token-error"><?= escape($fieldErrors['mastodon_token']) ?></small>
                                <?php endif; ?>
                            </div>
                            <button class="button" type="submit">Connect Mastodon<span aria-hidden="true">→</span></button>
                        </form>
                    <?php endif; ?>
                </section>

                <?php $blueskyConnection = readBlueskyConnection((string) $_SESSION['username']); ?>
                <section class="settings-section" aria-labelledby="bluesky-heading">
                    <h3 id="bluesky-heading">Bluesky</h3>
                    <?php if (isset($fieldErrors['bluesky'])): ?>
                        <div class="notice notice-error" role="alert"><?= escape($fieldErrors['bluesky']) ?></div>
                    <?php endif; ?>
                    <?php if ($blueskyConnection !== null): ?>
                        <p>New items in any of your feeds can be posted to <strong>@<?= escape($blueskyConnection['handle']) ?></strong>. Edited or deleted items are not changed on Bluesky.</p>
                        <form method="post" action="index.php?view=settings">
                            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                            <input type="hidden" name="action" value="disconnect_bluesky">
                            <button class="button button-secondary" type="submit">Disconnect Bluesky</button>
                        </form>
                    <?php else: ?>
                        <p>Post each new item in your feeds to your Bluesky account. Use an app password, not your account password: in Bluesky, go to Settings → Privacy and security → App passwords and add one.</p>
                        <form method="post" action="index.php?view=settings" class="auth-form" novalidate>
                            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                            <input type="hidden" name="action" value="connect_bluesky">
                            <?php
                            $blueskyFields = [
                                ['bluesky-identifier', 'bluesky_identifier', 'Handle', 'text', 'Such as alice.bsky.social'],
                                ['bluesky-password', 'bluesky_password', 'App password', 'password', 'Such as abcd-efgh-ijkl-mnop'],
                                ['bluesky-server', 'bluesky_server', 'Server', 'text', 'Optional. Leave empty for bsky.social; fill in only if your account is on another server.'],
                            ];
                            ?>
                            <?php foreach ($blueskyFields as [$fieldId, $fieldName, $fieldLabel, $fieldType, $fieldHelp]): ?>
                                <?php $fieldError = $fieldErrors[$fieldName] ?? null; ?>
                                <div class="field">
                                    <label for="<?= $fieldId ?>"><?= escape($fieldLabel) ?></label>
                                    <input id="<?= $fieldId ?>" name="<?= $fieldName ?>" type="<?= $fieldType ?>" autocomplete="off" autocapitalize="none" spellcheck="false"
                                           maxlength="<?= BLUESKY_FIELD_MAX_BYTES ?>"<?= $fieldType === 'text' ? ' value="' . escape($formValues[$fieldName] ?? '') . '"' : '' ?>
                                           aria-describedby="<?= $fieldId ?>-help<?= $fieldError !== null ? ' ' . $fieldId . '-error' : '' ?>"<?= $fieldError !== null ? ' aria-invalid="true"' : '' ?>>
                                    <small id="<?= $fieldId ?>-help"><?= escape($fieldHelp) ?></small>
                                    <?php if ($fieldError !== null): ?>
                                        <small class="field-error" id="<?= $fieldId ?>-error"><?= escape($fieldError) ?></small>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <button class="button" type="submit">Connect Bluesky<span aria-hidden="true">→</span></button>
                        </form>
                    <?php endif; ?>
                </section>

                <section class="settings-section" aria-labelledby="backup-heading">
                    <h3 id="backup-heading">Backup</h3>
                    <?php if (isset($fieldErrors['backup'])): ?>
                        <div class="notice notice-error" role="alert"><?= escape($fieldErrors['backup']) ?></div>
                    <?php endif; ?>
                    <p>Download all your feeds as a ZIP file, with one RSS file per feed. API keys and your Mastodon token are not included.</p>
                    <form method="post" action="index.php?view=settings">
                        <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                        <input type="hidden" name="action" value="download_backup">
                        <button class="button button-secondary" type="submit">Download backup</button>
                    </form>
                </section>

                <section class="account-deletion" aria-labelledby="delete-account-heading">
                    <h3 id="delete-account-heading">Delete your account</h3>
                    <p>This immediately disables sign-in. Your account data will be permanently removed after 30 days.</p>
                    <form method="post" action="index.php?view=settings" id="delete-account-form">
                        <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                        <input type="hidden" name="action" value="delete_account">
                        <button class="button button-danger" type="submit">Delete account<span aria-hidden="true">→</span></button>
                    </form>
                </section>
            <?php else: ?>
                <header class="form-header">
                    <?php if ($view === 'signup'): ?>
                        <p class="eyebrow">Get started</p>
                    <?php endif; ?>
                    <h2><?= $view === 'signup' ? 'Create your account' : 'Sign in to continue' ?></h2>
                    <?php if ($view === 'signup'): ?>
                        <p>Choose a username and a strong password.</p>
                    <?php endif; ?>
                </header>

                <?php if (is_array($flash)): ?>
                    <div class="notice notice-<?= escape($flash['type']) ?>" role="status"><?= escape($flash['message']) ?></div>
                <?php endif; ?>
                <?php if (isset($fieldErrors['form'])): ?>
                    <div class="notice notice-error" role="alert"><?= escape($fieldErrors['form']) ?></div>
                <?php endif; ?>

                <form method="post" class="auth-form" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
                    <input type="hidden" name="action" value="<?= $view === 'signup' ? 'signup' : 'login' ?>">

                    <div class="field">
                        <label for="username">Username</label>
                        <input id="username" name="username" type="text" value="<?= escape($oldUsername) ?>"
                               autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="32" required
                               aria-describedby="username-help<?= isset($fieldErrors['username']) ? ' username-error' : '' ?>"
                               <?= isset($fieldErrors['username']) ? 'aria-invalid="true"' : '' ?>>
                        <small id="username-help"><?= $view === 'signup' ? '3–32 characters; letters, numbers, – and _' : 'Your account username' ?></small>
                        <?php if (isset($fieldErrors['username'])): ?>
                            <small class="field-error" id="username-error"><?= escape($fieldErrors['username']) ?></small>
                        <?php endif; ?>
                    </div>

                    <div class="field">
                        <div class="label-row">
                            <label for="password">Password</label>
                            <button class="text-button" type="button" id="toggle-password" aria-controls="password" aria-pressed="false">Show</button>
                        </div>
                        <input id="password" name="password" type="password" autocomplete="<?= $view === 'signup' ? 'new-password' : 'current-password' ?>"
                               minlength="<?= $view === 'signup' ? MIN_PASSWORD_LENGTH : 1 ?>" maxlength="<?= MAX_PASSWORD_LENGTH ?>" required
                               <?= isset($fieldErrors['password']) ? 'aria-invalid="true" aria-describedby="password-error"' : '' ?>>
                        <?php if (isset($fieldErrors['password'])): ?>
                            <small class="field-error" id="password-error"><?= escape($fieldErrors['password']) ?></small>
                        <?php elseif ($view === 'signup'): ?>
                            <small>At least <?= MIN_PASSWORD_LENGTH ?> characters</small>
                        <?php endif; ?>
                    </div>

                    <?php if ($view === 'signup'): ?>
                        <altcha-widget challenge="index.php?altcha=challenge" type="checkbox"></altcha-widget>
                    <?php endif; ?>

                    <button class="button" type="submit" id="auth-submit"><?= $view === 'signup' ? 'Create account' : 'Sign in' ?><span aria-hidden="true">→</span></button>
                </form>

                <?php if (SIGNUP_ENABLED): ?>
                    <p class="switch-auth">
                        <?= $view === 'signup' ? 'Already have an account?' : 'New here?' ?>
                        <a href="index.php?view=<?= $view === 'signup' ? 'login' : 'signup' ?>"><?= $view === 'signup' ? 'Sign in' : 'Create an account' ?></a>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <p class="footer-copy"><?= escape(APP_TAGLINE) ?></p>
    </section>
</main>
<script nonce="<?= escape($cspNonce) ?>">
    const toggle = document.getElementById('toggle-password');
    const password = document.getElementById('password');
    if (toggle && password) {
        toggle.addEventListener('click', () => {
            const showing = password.type === 'text';
            password.type = showing ? 'password' : 'text';
            toggle.textContent = showing ? 'Show' : 'Hide';
            toggle.setAttribute('aria-pressed', String(!showing));
        });
    }

    const authUsername = document.getElementById('username');
    const authSubmit = document.getElementById('auth-submit');
    if (authUsername && password && authSubmit) {
        const isFilled = (input) => {
            if (input.value !== '') {
                return true;
            }
            try {
                // Chrome withholds autofilled values from scripts until a user gesture.
                return input.matches(':-webkit-autofill');
            } catch (error) {
                return false;
            }
        };
        let userInteracted = false;
        const focusFirstIncomplete = () => {
            if (userInteracted) {
                return;
            }
            const target = !isFilled(authUsername) ? authUsername
                : !isFilled(password) ? password
                : authSubmit;
            if (document.activeElement !== target) {
                target.focus();
            }
        };
        const stopAutoFocus = () => { userInteracted = true; };
        authUsername.form.addEventListener('keydown', stopAutoFocus);
        authUsername.form.addEventListener('pointerdown', stopAutoFocus);
        focusFirstIncomplete();
        // Chrome applies autofill shortly after load, so re-check briefly.
        [100, 300, 600].forEach((delay) => setTimeout(focusFirstIncomplete, delay));
    }

    const profileMenu = document.querySelector('.profile-menu');
    if (profileMenu) {
        document.addEventListener('click', (event) => {
            if (profileMenu.open && !profileMenu.contains(event.target)) {
                profileMenu.open = false;
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && profileMenu.open) {
                profileMenu.open = false;
                profileMenu.querySelector('summary').focus();
            }
        });
    }

    // Date fields are in the device's time zone; send its offset for the chosen date, so
    // daylight saving time is taken into account.
    document.querySelectorAll('input[data-timezone-offset]').forEach((dateInput) => {
        const offsetInput = document.getElementById(dateInput.dataset.timezoneOffset);
        if (!offsetInput || !dateInput.form) {
            return;
        }
        dateInput.form.addEventListener('submit', () => {
            const date = dateInput.value ? new Date(dateInput.value) : null;
            offsetInput.value = date && !Number.isNaN(date.getTime()) ? String(date.getTimezoneOffset()) : '';
        });
    });

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm)) {
                event.preventDefault();
            }
        });
    });

    document.querySelectorAll('button[data-copy-from]').forEach((button) => {
        button.addEventListener('click', async () => {
            const source = document.getElementById(button.dataset.copyFrom);
            if (!source) {
                return;
            }
            source.select();
            try {
                await navigator.clipboard.writeText(source.value);
                button.textContent = 'Copied';
            } catch (error) {
                button.textContent = 'Press Ctrl+C';
            }
            setTimeout(() => { button.textContent = 'Copy'; }, 2000);
        });
    });

    const slugify = (text) => text.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
        .replace(/[^a-z0-9]+/g, '-').replace(/^-+/, '').slice(0, 64).replace(/-+$/, '');

    document.querySelectorAll('[data-slug-address]').forEach((address) => {
        const slugInput = document.getElementById(address.dataset.slugAddress);
        if (!slugInput) {
            return;
        }
        const render = () => {
            address.textContent = address.dataset.prefix + (slugInput.value || 'your-slug') + '.xml';
        };
        slugInput.addEventListener('input', render);
        slugInput.addEventListener('slug-sync', render);
    });

    // On the new-feed form, suggest a slug from the title until the user edits the slug themselves.
    document.querySelectorAll('input[data-slug-source]').forEach((slugInput) => {
        const source = document.getElementById(slugInput.dataset.slugSource);
        if (!source) {
            return;
        }
        let edited = slugInput.value !== '';
        slugInput.addEventListener('input', () => { edited = true; });
        source.addEventListener('input', () => {
            if (!edited) {
                slugInput.value = slugify(source.value);
                slugInput.dispatchEvent(new Event('slug-sync'));
            }
        });
    });

    const deleteAccountForm = document.getElementById('delete-account-form');
    if (deleteAccountForm) {
        deleteAccountForm.addEventListener('submit', (event) => {
            const confirmed = window.confirm('Delete your account? This action is irreversible and you will be signed out immediately.');
            if (!confirmed) {
                event.preventDefault();
            }
        });
    }
</script>
</body>
</html>

