<?php
/**
 * SimpleFiles - a small PHP file manager that works on most hosting.
 *
 * One file, no database, no Composer, no CDN. PHP 7.4+.
 * ZipArchive is optional: folder ZIP download and ZIP extraction appear
 * only when the extension is present.
 *
 * Layout next to this file:
 *   files/   managed files (created on first run)
 *   data/    config.php (password hash + settings), upload chunks, login state
 *
 * MIT License.
 */

if (PHP_VERSION_ID < 70400) {
    http_response_code(500);
    exit('SimpleFiles needs PHP 7.4 or newer. This server runs PHP ' . PHP_VERSION . '.');
}

define('SF_VERSION', '1.0.0');
define('SF_ROOT', __DIR__);
define('SF_DATA', SF_ROOT . DIRECTORY_SEPARATOR . 'data');
define('SF_CONFIG_FILE', SF_DATA . DIRECTORY_SEPARATOR . 'config.php');
define('SF_CHUNK_DIR', SF_DATA . DIRECTORY_SEPARATOR . 'chunks');
define('SF_LOGIN_FILE', SF_DATA . DIRECTORY_SEPARATOR . 'login.json');

/* ---------------------------------------------------------------- helpers */

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function startsWith(string $text, string $prefix): bool
{
    return $prefix === '' || strncmp($text, $prefix, strlen($prefix)) === 0;
}

function endsWith(string $text, string $suffix): bool
{
    return $suffix === '' || substr($text, -strlen($suffix)) === $suffix;
}

function humanSize($bytes): string
{
    $bytes = (float)$bytes;
    if ($bytes < 1024) {
        return ((int)$bytes) . ' B';
    }
    $units = array('KB', 'MB', 'GB', 'TB');
    $i = -1;
    do {
        $bytes /= 1024;
        $i++;
    } while ($bytes >= 1024 && $i < count($units) - 1);
    return round($bytes, $bytes >= 100 ? 0 : 1) . ' ' . $units[$i];
}

function ensureDir(string $dir): bool
{
    return is_dir($dir) || @mkdir($dir, 0755, true);
}

function isHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
}

/** Extensions a web server might execute. Blocked unless config allows them. */
function isExecutableName(string $name): bool
{
    $lower = strtolower($name);
    if ($lower === '.htaccess' || $lower === 'web.config' || $lower === '.user.ini') {
        return true;
    }
    $ext = strtolower(pathinfo($lower, PATHINFO_EXTENSION));
    $blocked = array(
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phtml', 'phar',
        'cgi', 'pl', 'py', 'rb', 'asp', 'aspx', 'ashx', 'asmx', 'axd',
        'jsp', 'jspx', 'shtml', 'shtm', 'htaccess', 'ini', 'sh', 'bash',
    );
    if (in_array($ext, $blocked, true)) {
        return true;
    }
    // Double extensions such as file.php.123 or file.php.xxx
    return (bool)preg_match('/\.(php|phtml|phar|cgi|pl|asp|aspx|jsp|shtml)\./', $lower);
}

function mimeFor(string $path): string
{
    static $map = array(
        'txt' => 'text/plain', 'md' => 'text/plain', 'log' => 'text/plain',
        'csv' => 'text/csv', 'json' => 'application/json',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp',
        'ico' => 'image/x-icon', 'avif' => 'image/avif',
        'pdf' => 'application/pdf',
        'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
        'm4a' => 'audio/mp4', 'flac' => 'audio/flac',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
        'zip' => 'application/zip', 'gz' => 'application/gzip',
        'tar' => 'application/x-tar', 'rar' => 'application/vnd.rar',
        '7z' => 'application/x-7z-compressed',
    );
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (isset($map[$ext])) {
        return $map[$ext];
    }
    if (function_exists('mime_content_type')) {
        $mime = @mime_content_type($path);
        if (is_string($mime) && $mime !== '') {
            return $mime;
        }
    }
    return 'application/octet-stream';
}

function isTextName(string $name): bool
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return in_array($ext, array(
        'txt', 'md', 'log', 'csv', 'json', 'xml', 'ini', 'yml', 'yaml',
        'css', 'js', 'ts', 'html', 'htm', 'php', 'sql', 'sh', 'py', 'rb',
        'java', 'c', 'h', 'cpp', 'go', 'rs', 'env', 'conf', 'toml', 'svg',
    ), true);
}

/* ------------------------------------------------------------------ config */

function defaultConfig(): array
{
    return array(
        'title' => 'SimpleFiles',
        'password_hash' => '',
        'public_browse' => false,
        'max_upload_mb' => 512,
        'allow_executable' => false,
        'root_path' => '',
    );
}

function loadConfig(): array
{
    $config = defaultConfig();
    if (is_file(SF_CONFIG_FILE)) {
        $loaded = include SF_CONFIG_FILE;
        if (is_array($loaded)) {
            $config = array_merge($config, $loaded);
        }
    }
    return $config;
}

function saveConfig(array $config): bool
{
    if (!ensureDir(SF_DATA)) {
        return false;
    }
    $content = "<?php\n// SimpleFiles configuration. Direct web access runs this file and prints nothing.\nreturn "
        . var_export($config, true) . ";\n";
    $tmp = SF_CONFIG_FILE . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    return @rename($tmp, SF_CONFIG_FILE);
}

$config = loadConfig();

function filesRoot(array $config): string
{
    $root = trim((string)$config['root_path']);
    if ($root === '') {
        return SF_ROOT . DIRECTORY_SEPARATOR . 'files';
    }
    $isAbsolute = $root[0] === '/' || preg_match('/^[A-Za-z]:[\\\\\/]/', $root);
    return $isAbsolute ? $root : SF_ROOT . DIRECTORY_SEPARATOR . $root;
}

$FILES_ROOT = filesRoot($config);
ensureDir(SF_DATA);
ensureDir($FILES_ROOT);
$ROOT_REAL = realpath($FILES_ROOT);
if ($ROOT_REAL === false) {
    http_response_code(500);
    exit('SimpleFiles cannot create or read its files directory. Check folder permissions.');
}

/* -------------------------------------------------------------------- paths */

/**
 * Normalize a user-supplied relative path.
 * Returns '' for the root, a clean "a/b/c" path, or null when invalid.
 */
function cleanRelPath($path)
{
    if (!is_string($path)) {
        return null;
    }
    if (strpos($path, "\0") !== false) {
        return null;
    }
    $path = str_replace('\\', '/', trim($path));
    $path = trim($path, '/');
    if ($path === '' || $path === '.') {
        return '';
    }
    if (preg_match('/^[A-Za-z]:/', $path)) {
        return null;
    }
    $parts = array();
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            return null;
        }
        $parts[] = $part;
    }
    return implode('/', $parts);
}

/** Absolute path for an existing item, verified inside the root. Null if not. */
function existingAbs(string $rel)
{
    global $ROOT_REAL;
    if ($rel === '') {
        return $ROOT_REAL;
    }
    $real = realpath($ROOT_REAL . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel));
    if ($real === false) {
        return null;
    }
    if ($real !== $ROOT_REAL && !startsWith($real, $ROOT_REAL . DIRECTORY_SEPARATOR)) {
        return null;
    }
    return $real;
}

/** Absolute path for a new item whose parent must exist inside the root. */
function newAbs(string $rel)
{
    $pos = strrpos($rel, '/');
    $parentRel = $pos === false ? '' : substr($rel, 0, $pos);
    $name = $pos === false ? $rel : substr($rel, $pos + 1);
    if (!validName($name)) {
        return null;
    }
    $parent = existingAbs($parentRel);
    if ($parent === null || !is_dir($parent)) {
        return null;
    }
    return $parent . DIRECTORY_SEPARATOR . $name;
}

function validName(string $name): bool
{
    if ($name === '' || $name === '.' || $name === '..') {
        return false;
    }
    if (strpos($name, '/') !== false || strpos($name, '\\') !== false || strpos($name, "\0") !== false) {
        return false;
    }
    if (strlen($name) > 255) {
        return false;
    }
    return true;
}

function relOf(string $abs): string
{
    global $ROOT_REAL;
    if ($abs === $ROOT_REAL) {
        return '';
    }
    return str_replace(DIRECTORY_SEPARATOR, '/', substr($abs, strlen($ROOT_REAL) + 1));
}

function parentRel(string $rel): string
{
    $pos = strrpos($rel, '/');
    return $pos === false ? '' : substr($rel, 0, $pos);
}

function joinRel(string $dir, string $name): string
{
    return $dir === '' ? $name : $dir . '/' . $name;
}

function urlFor(array $params): string
{
    $base = strtok((string)($_SERVER['REQUEST_URI'] ?? 'index.php'), '?');
    return $base . '?' . http_build_query($params);
}

function deleteRecursive(string $abs): bool
{
    if (is_link($abs) || is_file($abs)) {
        return @unlink($abs);
    }
    if (!is_dir($abs)) {
        return false;
    }
    $items = @scandir($abs);
    if ($items === false) {
        return false;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        if (!deleteRecursive($abs . DIRECTORY_SEPARATOR . $item)) {
            return false;
        }
    }
    return @rmdir($abs);
}

function dirSize(string $abs, int $cap = 20000): array
{
    $size = 0;
    $count = 0;
    $stack = array($abs);
    while ($stack) {
        $dir = array_pop($stack);
        $items = @scandir($dir);
        if ($items === false) {
            continue;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $stack[] = $path;
            } else {
                $size += (int)@filesize($path);
                if (++$count >= $cap) {
                    return array($size, $count, true);
                }
            }
        }
    }
    return array($size, $count, false);
}

/* ------------------------------------------------------------------ session */

session_set_cookie_params(array(
    'lifetime' => 0,
    'path' => '/',
    'secure' => isHttps(),
    'httponly' => true,
    'samesite' => 'Lax',
));
session_start();

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$NONCE = bin2hex(random_bytes(16));

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'nonce-" . $NONCE
    . "'; style-src 'nonce-" . $NONCE . "'; img-src 'self' data:; media-src 'self'; "
    . "connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");

function isAdmin(): bool
{
    return !empty($_SESSION['sf_admin']);
}

function canBrowse(array $config): bool
{
    return isAdmin() || !empty($config['public_browse']);
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function checkCsrf(): bool
{
    return isset($_POST['csrf']) && is_string($_POST['csrf'])
        && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

function flash(string $message, string $type = 'ok'): void
{
    $_SESSION['sf_flash'] = array($message, $type);
}

function redirectTo(array $params): void
{
    header('Location: ' . urlFor($params));
    exit;
}

function jsonOut(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

/* ------------------------------------------------------------ login limits */

function loginState(): array
{
    if (is_file(SF_LOGIN_FILE)) {
        $data = json_decode((string)@file_get_contents(SF_LOGIN_FILE), true);
        if (is_array($data)) {
            return $data;
        }
    }
    return array();
}

function saveLoginState(array $state): void
{
    ensureDir(SF_DATA);
    @file_put_contents(SF_LOGIN_FILE, json_encode($state), LOCK_EX);
}

function loginKey(): string
{
    return hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

function loginLockedFor(): int
{
    $state = loginState();
    $entry = $state[loginKey()] ?? null;
    if ($entry && (int)($entry['locked_until'] ?? 0) > time()) {
        return (int)$entry['locked_until'] - time();
    }
    return 0;
}

function recordLoginFailure(): void
{
    $state = loginState();
    $key = loginKey();
    $entry = $state[$key] ?? array('count' => 0, 'first' => time(), 'locked_until' => 0);
    if (time() - (int)$entry['first'] > 900) {
        $entry = array('count' => 0, 'first' => time(), 'locked_until' => 0);
    }
    $entry['count'] = (int)$entry['count'] + 1;
    if ($entry['count'] >= 5) {
        $entry['locked_until'] = time() + 900;
        $entry['count'] = 0;
        $entry['first'] = time();
    }
    $state[$key] = $entry;
    // Keep the file small.
    if (count($state) > 200) {
        $state = array_slice($state, -200, null, true);
    }
    saveLoginState($state);
}

function clearLoginFailures(): void
{
    $state = loginState();
    unset($state[loginKey()]);
    saveLoginState($state);
}

/* -------------------------------------------------------------- zip helper */

/**
 * Build a ZIP of the given absolute paths (files or folders) in the system
 * temp dir and return its path, or null. Temp lifecycle is the fixed one:
 * stale sweep, ignore_user_abort, shutdown cleanup for the temp file and
 * its libzip .part sibling, so interrupted downloads orphan nothing.
 */
function makeZip(array $absPaths)
{
    if (!class_exists('ZipArchive')) {
        return null;
    }
    foreach (glob(sys_get_temp_dir() . '/zip_*') ?: array() as $stale) {
        if (is_file($stale) && filemtime($stale) < time() - 7200) {
            @unlink($stale);
        }
    }
    ignore_user_abort(true);
    $tempZip = tempnam(sys_get_temp_dir(), 'zip_');
    if ($tempZip === false) {
        return null;
    }
    register_shutdown_function(static function () use ($tempZip): void {
        if (is_file($tempZip)) {
            @unlink($tempZip);
        }
        foreach (glob($tempZip . '.*.part') ?: array() as $part) {
            if (is_file($part)) {
                @unlink($part);
            }
        }
    });

    $zip = new ZipArchive();
    if ($zip->open($tempZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return null;
    }
    foreach ($absPaths as $abs) {
        if (is_link($abs)) {
            continue;
        }
        if (is_file($abs)) {
            $zip->addFile($abs, basename($abs));
            continue;
        }
        if (!is_dir($abs)) {
            continue;
        }
        $base = basename($abs);
        $zip->addEmptyDir($base);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($abs, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isLink()) {
                continue;
            }
            $path = $item->getPathname();
            $relative = $base . '/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($abs) + 1));
            if ($item->isDir()) {
                $zip->addEmptyDir($relative);
            } else {
                $zip->addFile($path, $relative);
            }
        }
    }
    $zip->close();
    return $tempZip;
}

function streamFile(string $abs, string $downloadName, bool $inline): void
{
    $size = (int)filesize($abs);
    $mime = $inline ? mimeFor($abs) : 'application/octet-stream';
    $disposition = $inline ? 'inline' : 'attachment';
    $safeName = str_replace(array('"', "\r", "\n"), '', $downloadName);

    $start = 0;
    $end = $size - 1;
    $partial = false;
    if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] === '' && $m[2] !== '') {
            $start = max(0, $size - (int)$m[2]);
        } else {
            $start = (int)$m[1];
            if ($m[2] !== '') {
                $end = min($end, (int)$m[2]);
            }
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $partial = true;
    }

    ignore_user_abort(true);
    @set_time_limit(0);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($partial ? 206 : 200);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . ($end - $start + 1));
    if ($partial) {
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('X-Content-Type-Options: nosniff');
    if (($inline && preg_match('/\.(svg|html?|xml)$/i', $downloadName))) {
        header("Content-Security-Policy: sandbox");
    }

    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
        exit;
    }
    $handle = @fopen($abs, 'rb');
    if ($handle === false) {
        exit;
    }
    fseek($handle, $start);
    $remaining = $end - $start + 1;
    while ($remaining > 0 && !feof($handle)) {
        $chunk = fread($handle, (int)min(65536, $remaining));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        flush();
        $remaining -= strlen($chunk);
        if (connection_aborted()) {
            break;
        }
    }
    fclose($handle);
    exit;
}

/* ------------------------------------------------------------------- setup */

$needsSetup = empty($config['password_hash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!checkCsrf()) {
        if ($action === 'upload_chunk') {
            jsonOut(array('ok' => false, 'error' => 'Invalid CSRF token. Reload the page.'), 403);
        }
        flash('Invalid CSRF token. Reload the page and try again.', 'error');
        redirectTo(array());
    }

    /* First-run setup */
    if ($needsSetup && $action === 'setup') {
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm'] ?? '');
        if (strlen($password) < 10) {
            flash('Use a password of at least 10 characters.', 'error');
        } elseif (!hash_equals($password, $confirm)) {
            flash('Passwords do not match.', 'error');
        } else {
            $config['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $config['title'] = trim((string)($_POST['title'] ?? 'SimpleFiles')) ?: 'SimpleFiles';
            $config['public_browse'] = !empty($_POST['public_browse']);
            if (saveConfig($config)) {
                session_regenerate_id(true);
                $_SESSION['sf_admin'] = true;
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                flash('Setup complete. You are logged in as admin.');
                redirectTo(array());
            }
            flash('Could not write data/config.php. Make the data folder writable.', 'error');
        }
        redirectTo(array());
    }

    /* Login / logout */
    if (!$needsSetup && $action === 'login') {
        $locked = loginLockedFor();
        if ($locked > 0) {
            flash('Too many failed logins. Try again in ' . ceil($locked / 60) . ' minute(s).', 'error');
        } elseif (password_verify((string)($_POST['password'] ?? ''), (string)$config['password_hash'])) {
            clearLoginFailures();
            session_regenerate_id(true);
            $_SESSION['sf_admin'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            flash('Logged in.');
        } else {
            recordLoginFailure();
            flash('Wrong password.', 'error');
        }
        $dir = cleanRelPath($_POST['dir'] ?? '');
        redirectTo($dir ? array('dir' => $dir) : array());
    }
    if ($action === 'logout') {
        $_SESSION = array();
        session_destroy();
        redirectTo(array());
    }

    /* Everything below needs admin. */
    if (!isAdmin()) {
        if ($action === 'upload_chunk') {
            jsonOut(array('ok' => false, 'error' => 'Login required.'), 403);
        }
        flash('Login required.', 'error');
        redirectTo(array());
    }

    $dirRel = cleanRelPath($_POST['dir'] ?? '');
    if ($dirRel === null) {
        $dirRel = '';
    }
    $back = $dirRel === '' ? array() : array('dir' => $dirRel);
    $maxUploadBytes = (int)$config['max_upload_mb'] > 0
        ? (int)$config['max_upload_mb'] * 1024 * 1024
        : PHP_INT_MAX;

    $guardExecutable = static function (string $name) use ($config): bool {
        return !empty($config['allow_executable']) || !isExecutableName($name);
    };

    /* Chunked upload (JSON) */
    if ($action === 'upload_chunk') {
        $uploadId = (string)($_POST['upload_id'] ?? '');
        $fileName = basename((string)($_POST['filename'] ?? ''));
        $chunkIndex = (int)($_POST['chunk_index'] ?? -1);
        $totalChunks = (int)($_POST['total_chunks'] ?? 0);
        $totalSize = (int)($_POST['total_size'] ?? 0);
        $overwrite = !empty($_POST['overwrite']);

        $fail = static function (string $error, int $status = 400): void {
            jsonOut(array('ok' => false, 'error' => $error), $status);
        };

        if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            $fail('Bad upload id.');
        }
        if (!validName($fileName) || !$guardExecutable($fileName)) {
            $fail('That file name or type is not allowed.');
        }
        if ($totalChunks < 1 || $totalChunks > 100000 || $chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            $fail('Bad chunk numbers.');
        }
        if ($totalSize < 0 || $totalSize > $maxUploadBytes) {
            $fail('File is larger than the configured upload limit (' . humanSize($maxUploadBytes) . ').');
        }
        if (!isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
            $fail('Chunk upload failed on the server (PHP upload limit?).');
        }
        $targetDir = existingAbs($dirRel);
        if ($targetDir === null || !is_dir($targetDir)) {
            $fail('Target folder not found.');
        }
        $finalAbs = $targetDir . DIRECTORY_SEPARATOR . $fileName;
        if (file_exists($finalAbs) && !$overwrite) {
            $fail('A file with that name already exists.', 409);
        }

        ensureDir(SF_CHUNK_DIR);
        // Sweep abandoned chunk sessions older than a day.
        foreach (glob(SF_CHUNK_DIR . DIRECTORY_SEPARATOR . '*') ?: array() as $old) {
            if (is_dir($old) && filemtime($old) < time() - 86400) {
                deleteRecursive($old);
            }
        }
        $chunkDir = SF_CHUNK_DIR . DIRECTORY_SEPARATOR . $uploadId;
        ensureDir($chunkDir);
        $metaFile = $chunkDir . DIRECTORY_SEPARATOR . 'meta.json';
        $owner = hash('sha256', session_id());
        if (is_file($metaFile)) {
            $meta = json_decode((string)file_get_contents($metaFile), true);
            if (!is_array($meta) || ($meta['owner'] ?? '') !== $owner
                || ($meta['filename'] ?? '') !== $fileName
                || (int)($meta['total_chunks'] ?? 0) !== $totalChunks) {
                $fail('Upload session mismatch. Start the upload again.', 409);
            }
        } else {
            file_put_contents($metaFile, json_encode(array(
                'owner' => $owner,
                'filename' => $fileName,
                'dir' => $dirRel,
                'total_chunks' => $totalChunks,
                'total_size' => $totalSize,
                'created' => time(),
            )), LOCK_EX);
        }
        $part = $chunkDir . DIRECTORY_SEPARATOR . sprintf('part-%06d', $chunkIndex);
        if (!move_uploaded_file($_FILES['chunk']['tmp_name'], $part)) {
            $fail('Could not store chunk. Check data folder permissions.', 500);
        }
        if ($chunkIndex < $totalChunks - 1) {
            jsonOut(array('ok' => true, 'complete' => false, 'chunk' => $chunkIndex));
        }

        // Last chunk: verify completeness, then merge by streaming.
        $mergedSize = 0;
        for ($i = 0; $i < $totalChunks; $i++) {
            $p = $chunkDir . DIRECTORY_SEPARATOR . sprintf('part-%06d', $i);
            if (!is_file($p)) {
                $fail('Missing chunk ' . $i . '. Upload the file again.', 409);
            }
            $mergedSize += (int)filesize($p);
        }
        if ($totalSize > 0 && $mergedSize !== $totalSize) {
            deleteRecursive($chunkDir);
            $fail('Uploaded size does not match. Upload the file again.', 409);
        }
        if (file_exists($finalAbs) && !$overwrite) {
            deleteRecursive($chunkDir);
            $fail('A file with that name already exists.', 409);
        }
        $tmpFinal = $targetDir . DIRECTORY_SEPARATOR . '.simplefiles-' . bin2hex(random_bytes(6)) . '.tmp';
        $out = @fopen($tmpFinal, 'wb');
        if ($out === false) {
            $fail('Target folder is not writable.', 500);
        }
        for ($i = 0; $i < $totalChunks; $i++) {
            $in = fopen($chunkDir . DIRECTORY_SEPARATOR . sprintf('part-%06d', $i), 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        }
        fclose($out);
        if (!@rename($tmpFinal, $finalAbs)) {
            @unlink($tmpFinal);
            $fail('Could not move the finished file into place.', 500);
        }
        deleteRecursive($chunkDir);
        jsonOut(array('ok' => true, 'complete' => true, 'name' => $fileName));
    }

    /* Plain multi-file upload (no-JS fallback) */
    if ($action === 'upload') {
        $targetDir = existingAbs($dirRel);
        if ($targetDir === null || !is_dir($targetDir) || !isset($_FILES['files'])) {
            flash('Upload failed: target folder not found.', 'error');
            redirectTo($back);
        }
        $names = (array)$_FILES['files']['name'];
        $done = 0;
        $errors = array();
        foreach ($names as $i => $rawName) {
            $name = basename((string)$rawName);
            if (($_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $errors[] = $name . ': upload error';
                continue;
            }
            if (!validName($name) || !$guardExecutable($name)) {
                $errors[] = $name . ': type not allowed';
                continue;
            }
            if ((int)$_FILES['files']['size'][$i] > $maxUploadBytes) {
                $errors[] = $name . ': too large';
                continue;
            }
            $dest = $targetDir . DIRECTORY_SEPARATOR . $name;
            if (file_exists($dest) && empty($_POST['overwrite'])) {
                $errors[] = $name . ': already exists';
                continue;
            }
            if (move_uploaded_file($_FILES['files']['tmp_name'][$i], $dest)) {
                $done++;
            } else {
                $errors[] = $name . ': could not save';
            }
        }
        flash(
            $done . ' file(s) uploaded.' . ($errors ? ' Skipped: ' . implode('; ', $errors) : ''),
            $errors ? 'error' : 'ok'
        );
        redirectTo($back);
    }

    if ($action === 'mkdir' || $action === 'create_file') {
        $name = trim((string)($_POST['name'] ?? ''));
        $rel = joinRel($dirRel, $name);
        $abs = validName($name) ? newAbs($rel) : null;
        if ($abs === null) {
            flash('Invalid name.', 'error');
        } elseif (file_exists($abs)) {
            flash('That name already exists.', 'error');
        } elseif ($action === 'mkdir') {
            flash(@mkdir($abs, 0755) ? 'Folder created.' : 'Could not create folder.', @is_dir($abs) ? 'ok' : 'error');
        } elseif (!$guardExecutable($name)) {
            flash('That file type is not allowed.', 'error');
        } else {
            flash(@file_put_contents($abs, '') !== false ? 'File created.' : 'Could not create file.',
                is_file($abs) ? 'ok' : 'error');
        }
        redirectTo($back);
    }

    if ($action === 'rename') {
        $rel = cleanRelPath($_POST['path'] ?? '');
        $newName = trim((string)($_POST['new_name'] ?? ''));
        $abs = $rel ? existingAbs($rel) : null;
        if ($abs === null || $rel === '' || !validName($newName)) {
            flash('Rename failed: invalid path or name.', 'error');
        } elseif (is_file($abs) && !$guardExecutable($newName)) {
            flash('That file type is not allowed.', 'error');
        } else {
            $dest = dirname($abs) . DIRECTORY_SEPARATOR . $newName;
            if (file_exists($dest)) {
                flash('That name already exists.', 'error');
            } else {
                flash(@rename($abs, $dest) ? 'Renamed.' : 'Rename failed.',
                    file_exists($dest) ? 'ok' : 'error');
            }
        }
        redirectTo($back);
    }

    if ($action === 'delete') {
        $items = isset($_POST['items']) ? (array)$_POST['items'] : array($_POST['path'] ?? '');
        $deleted = 0;
        foreach ($items as $item) {
            $rel = cleanRelPath($item);
            if ($rel === null || $rel === '') {
                continue;
            }
            $abs = existingAbs($rel);
            if ($abs !== null && deleteRecursive($abs)) {
                $deleted++;
            }
        }
        flash($deleted . ' item(s) deleted.', $deleted ? 'ok' : 'error');
        redirectTo($back);
    }

    if ($action === 'move') {
        $destRel = cleanRelPath($_POST['dest'] ?? '');
        $destAbs = $destRel === null ? null : existingAbs($destRel);
        $items = isset($_POST['items']) ? (array)$_POST['items'] : array();
        if ($destAbs === null || !is_dir($destAbs)) {
            flash('Destination folder not found.', 'error');
            redirectTo($back);
        }
        $moved = 0;
        $skipped = 0;
        foreach ($items as $item) {
            $rel = cleanRelPath($item);
            if ($rel === null || $rel === '') {
                $skipped++;
                continue;
            }
            $abs = existingAbs($rel);
            if ($abs === null) {
                $skipped++;
                continue;
            }
            // Never move a folder into itself or its own subtree.
            if (is_dir($abs) && ($destAbs === $abs || startsWith($destAbs, $abs . DIRECTORY_SEPARATOR))) {
                $skipped++;
                continue;
            }
            $dest = $destAbs . DIRECTORY_SEPARATOR . basename($abs);
            if (file_exists($dest)) {
                $skipped++;
                continue;
            }
            if (@rename($abs, $dest)) {
                $moved++;
            } else {
                $skipped++;
            }
        }
        flash($moved . ' item(s) moved.' . ($skipped ? ' ' . $skipped . ' skipped.' : ''),
            $moved ? 'ok' : 'error');
        redirectTo($back);
    }

    if ($action === 'save_file') {
        $rel = cleanRelPath($_POST['path'] ?? '');
        $abs = $rel ? existingAbs($rel) : null;
        $content = (string)($_POST['content'] ?? '');
        if ($abs === null || !is_file($abs) || !isTextName(basename($abs))) {
            flash('That file cannot be edited here.', 'error');
        } elseif (strlen($content) > 1024 * 1024) {
            flash('File is larger than the 1 MB editor limit.', 'error');
        } else {
            $tmp = $abs . '.tmp-' . bin2hex(random_bytes(4));
            $ok = @file_put_contents($tmp, $content, LOCK_EX) !== false && @rename($tmp, $abs);
            if (!$ok) {
                @unlink($tmp);
            }
            flash($ok ? 'Saved.' : 'Save failed. Check permissions.', $ok ? 'ok' : 'error');
        }
        redirectTo(array('dir' => parentRel((string)$rel), 'edit' => (string)$rel));
    }

    if ($action === 'extract') {
        $rel = cleanRelPath($_POST['path'] ?? '');
        $abs = $rel ? existingAbs($rel) : null;
        if ($abs === null || !is_file($abs) || !class_exists('ZipArchive')) {
            flash('ZIP extraction is not available for that file.', 'error');
            redirectTo($back);
        }
        $zip = new ZipArchive();
        if ($zip->open($abs) !== true) {
            flash('Could not open that ZIP file.', 'error');
            redirectTo($back);
        }
        $targetDir = dirname($abs);
        $extracted = 0;
        $skipped = 0;
        $totalBytes = 0;
        for ($i = 0; $i < $zip->numFiles && $i < 10000; $i++) {
            $stat = $zip->statIndex($i);
            $entry = str_replace('\\', '/', (string)$stat['name']);
            $clean = cleanRelPath($entry);
            if ($clean === null || $clean === '' || endsWith($entry, '/')) {
                if ($clean !== null && $clean !== '') {
                    ensureDir($targetDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean));
                }
                continue;
            }
            // Skip symlink entries (unix file type 0120000).
            $opsys = 0;
            $attrs = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attrs) && $opsys === 3
                && (($attrs >> 16) & 0170000) === 0120000) {
                $skipped++;
                continue;
            }
            if (!$guardExecutable(basename($clean))) {
                $skipped++;
                continue;
            }
            $totalBytes += (int)$stat['size'];
            if ($totalBytes > 2 * 1024 * 1024 * 1024) {
                $skipped++;
                break;
            }
            $dest = $targetDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
            if (file_exists($dest)) {
                $skipped++;
                continue;
            }
            ensureDir(dirname($dest));
            $in = $zip->getStream($entry);
            if ($in === false) {
                $skipped++;
                continue;
            }
            $out = @fopen($dest, 'wb');
            if ($out === false) {
                fclose($in);
                $skipped++;
                continue;
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            $extracted++;
        }
        $zip->close();
        flash($extracted . ' file(s) extracted.' . ($skipped ? ' ' . $skipped . ' skipped (existing, unsafe, or blocked type).' : ''),
            $extracted ? 'ok' : 'error');
        redirectTo($back);
    }

    if ($action === 'settings') {
        $config['title'] = trim((string)($_POST['title'] ?? 'SimpleFiles')) ?: 'SimpleFiles';
        $config['public_browse'] = !empty($_POST['public_browse']);
        $config['allow_executable'] = !empty($_POST['allow_executable']);
        $config['max_upload_mb'] = max(0, (int)($_POST['max_upload_mb'] ?? 512));
        $saved = saveConfig($config);
        flash($saved ? 'Settings saved.' : 'Could not save settings.', $saved ? 'ok' : 'error');
        redirectTo(array('settings' => 1));
    }

    if ($action === 'change_password') {
        $current = (string)($_POST['current'] ?? '');
        $new = (string)($_POST['new'] ?? '');
        $confirm = (string)($_POST['confirm'] ?? '');
        if (!password_verify($current, (string)$config['password_hash'])) {
            flash('Current password is wrong.', 'error');
        } elseif (strlen($new) < 10) {
            flash('Use a password of at least 10 characters.', 'error');
        } elseif (!hash_equals($new, $confirm)) {
            flash('New passwords do not match.', 'error');
        } else {
            $config['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
            if (saveConfig($config)) {
                session_regenerate_id(true);
                flash('Password changed.');
            } else {
                flash('Could not save the new password.', 'error');
            }
        }
        redirectTo(array('settings' => 1));
    }

    redirectTo($back);
}

/* ---------------------------------------------------------------- GET files */

$getAction = (string)($_GET['action'] ?? '');
if (in_array($getAction, array('download', 'preview', 'zip'), true)) {
    if ($needsSetup || !canBrowse($config)) {
        http_response_code(403);
        exit('Login required.');
    }
    if ($getAction === 'zip') {
        $items = isset($_GET['items']) ? (array)$_GET['items'] : array($_GET['path'] ?? '');
        $absPaths = array();
        foreach ($items as $item) {
            $rel = cleanRelPath($item);
            if ($rel === null || $rel === '') {
                continue;
            }
            $abs = existingAbs($rel);
            if ($abs !== null) {
                $absPaths[] = $abs;
            }
        }
        if (!$absPaths) {
            http_response_code(404);
            exit('Nothing to zip.');
        }
        $tempZip = makeZip($absPaths);
        if ($tempZip === null) {
            http_response_code(500);
            exit('ZIP is not available on this server (ZipArchive missing).');
        }
        $name = count($absPaths) === 1 ? basename($absPaths[0]) . '.zip' : 'files.zip';
        streamFile($tempZip, $name, false);
    }

    $rel = cleanRelPath($_GET['path'] ?? '');
    $abs = $rel ? existingAbs($rel) : null;
    if ($abs === null || !is_file($abs)) {
        http_response_code(404);
        exit('File not found.');
    }
    if ($getAction === 'preview') {
        $mime = mimeFor($abs);
        $inlineOk = startsWith($mime, 'image/') && $mime !== 'image/svg+xml'
            || startsWith($mime, 'audio/') || startsWith($mime, 'video/')
            || $mime === 'application/pdf' || isTextName(basename($abs));
        if (!$inlineOk) {
            streamFile($abs, basename($abs), false);
        }
        if (isTextName(basename($abs)) && !startsWith($mime, 'image/')
            && !startsWith($mime, 'audio/') && !startsWith($mime, 'video/')
            && $mime !== 'application/pdf') {
            // Serve text/code as plain text so it can never execute as HTML.
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: inline; filename="'
                . str_replace(array('"', "\r", "\n"), '', basename($abs)) . '"');
            header('X-Content-Type-Options: nosniff');
            if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') {
                readfile($abs);
            }
            exit;
        }
        streamFile($abs, basename($abs), true);
    }
    streamFile($abs, basename($abs), false);
}

/* -------------------------------------------------------------------- page */

$dirRel = cleanRelPath($_GET['dir'] ?? '');
if ($dirRel === null) {
    $dirRel = '';
}
$dirAbs = existingAbs($dirRel);
if ($dirAbs === null || !is_dir($dirAbs)) {
    $dirRel = '';
    $dirAbs = $ROOT_REAL;
}
$search = trim((string)($_GET['q'] ?? ''));
$sort = in_array(($_GET['sort'] ?? ''), array('name', 'size', 'date'), true) ? $_GET['sort'] : 'name';
$showSettings = isAdmin() && isset($_GET['settings']);
$editRel = isset($_GET['edit']) ? cleanRelPath($_GET['edit']) : null;
$editAbs = ($editRel && isAdmin()) ? existingAbs($editRel) : null;
$flash = $_SESSION['sf_flash'] ?? null;
unset($_SESSION['sf_flash']);

function listEntries(string $dirAbs, string $dirRel, string $search, bool $admin): array
{
    $entries = array();
    $add = static function (string $abs, string $rel) use (&$entries, $admin): void {
        $name = basename($abs);
        if (!$admin && $name !== '' && $name[0] === '.') {
            return;
        }
        $isDir = is_dir($abs) && !is_link($abs);
        $entries[] = array(
            'name' => $name,
            'rel' => $rel,
            'dir' => $isDir,
            'link' => is_link($abs),
            'size' => $isDir ? null : (int)@filesize($abs),
            'mtime' => (int)@filemtime($abs),
        );
    };
    if ($search !== '') {
        $stack = array(array($dirAbs, $dirRel));
        while ($stack && count($entries) < 500) {
            list($dir, $rel) = array_pop($stack);
            foreach (@scandir($dir) ?: array() as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $abs = $dir . DIRECTORY_SEPARATOR . $item;
                $itemRel = joinRel($rel, $item);
                if (is_dir($abs) && !is_link($abs)) {
                    $stack[] = array($abs, $itemRel);
                }
                if (stripos($item, $search) !== false) {
                    $add($abs, $itemRel);
                }
            }
        }
        return $entries;
    }
    foreach (@scandir($dirAbs) ?: array() as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $add($dirAbs . DIRECTORY_SEPARATOR . $item, joinRel($dirRel, $item));
    }
    return $entries;
}

function allFolders(string $rootAbs, int $cap = 300): array
{
    $folders = array('');
    $stack = array(array($rootAbs, ''));
    while ($stack && count($folders) < $cap) {
        list($dir, $rel) = array_pop($stack);
        foreach (@scandir($dir) ?: array() as $item) {
            if ($item === '.' || $item === '..' || $item[0] === '.') {
                continue;
            }
            $abs = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($abs) && !is_link($abs)) {
                $itemRel = joinRel($rel, $item);
                $folders[] = $itemRel;
                $stack[] = array($abs, $itemRel);
            }
        }
    }
    sort($folders, SORT_NATURAL | SORT_FLAG_CASE);
    return $folders;
}

function iconFor(array $entry): string
{
    if ($entry['dir']) {
        return '📁';
    }
    $ext = strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION));
    if (in_array($ext, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'avif'), true)) return '🖼️';
    if (in_array($ext, array('mp3', 'ogg', 'wav', 'm4a', 'flac'), true)) return '🎵';
    if (in_array($ext, array('mp4', 'webm', 'mov', 'mkv', 'avi'), true)) return '🎬';
    if (in_array($ext, array('zip', 'rar', '7z', 'tar', 'gz'), true)) return '🗜️';
    if ($ext === 'pdf') return '📕';
    if (isTextName($entry['name'])) return '📄';
    return '📦';
}

$entries = array();
if (!$needsSetup && canBrowse($config) && !$showSettings && $editAbs === null) {
    $entries = listEntries($dirAbs, $dirRel, $search, isAdmin());
    usort($entries, static function ($a, $b) use ($sort) {
        if ($a['dir'] !== $b['dir']) {
            return $a['dir'] ? -1 : 1;
        }
        if ($sort === 'size') {
            return ($b['size'] ?? 0) <=> ($a['size'] ?? 0);
        }
        if ($sort === 'date') {
            return $b['mtime'] <=> $a['mtime'];
        }
        return strnatcasecmp($a['name'], $b['name']);
    });
}
$folders = isAdmin() ? allFolders($ROOT_REAL) : array();
$freeSpace = @disk_free_space($ROOT_REAL);
$totalSpace = @disk_total_space($ROOT_REAL);
$zipAvailable = class_exists('ZipArchive');

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($config['title']) ?></title>
<style nonce="<?= h($NONCE) ?>">
/* IBM Carbon Design System tokens: Gray 10 (light) / Gray 100 (dark).
   No webfont download; IBM Plex Sans is used when locally available. */
:root{--bg:#f4f4f4;--layer:#ffffff;--layer-hover:#e8e8e8;--field:#f4f4f4;--text:#161616;--text-secondary:#525252;--text-helper:#6f6f6f;--border:#e0e0e0;--border-strong:#8d8d8d;--interactive:#0f62fe;--interactive-hover:#0353e9;--button-secondary:#393939;--button-secondary-hover:#4c4c4c;--danger:#da1e28;--danger-hover:#ba1b23;--success:#198038;--focus:#0f62fe;--header:#161616;--header-text:#f4f4f4}
html[data-theme="dark"]{--bg:#161616;--layer:#262626;--layer-hover:#333333;--field:#262626;--text:#f4f4f4;--text-secondary:#c6c6c6;--text-helper:#a8a8a8;--border:#393939;--border-strong:#6f6f6f;--interactive:#78a9ff;--interactive-hover:#a6c8ff;--button-secondary:#6f6f6f;--button-secondary-hover:#5e5e5e;--danger:#ff8389;--danger-hover:#ffb3b8;--success:#42be65;--focus:#ffffff;--header:#161616;--header-text:#f4f4f4}
*{box-sizing:border-box}
body{margin:0;font:14px/1.43 "IBM Plex Sans",system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;background:var(--bg);color:var(--text);letter-spacing:.16px}
a{color:var(--interactive);text-decoration:none}
a:hover{text-decoration:underline}
:focus-visible{outline:2px solid var(--focus);outline-offset:-2px}
.wrap{max-width:1152px;margin:0 auto;padding:0 16px 64px}
header.top{display:flex;align-items:center;gap:0;flex-wrap:wrap;background:var(--header);color:var(--header-text);margin:0 -16px 24px;padding:0 16px;min-height:48px}
header.top h1{font-size:14px;font-weight:600;margin:0;flex:1;padding:14px 0}
header.top .btn{background:transparent;border:0;color:var(--header-text);padding:14px 16px}
header.top .btn:hover{background:#353535;text-decoration:none}
.card{background:var(--layer);border:1px solid var(--border);padding:24px}
.flash{padding:12px 16px;margin-bottom:16px;border-left:3px solid var(--success);background:var(--layer);color:var(--text)}
.flash.error{border-left-color:var(--danger)}
.btn{display:inline-flex;align-items:center;gap:8px;min-height:40px;padding:11px 16px;border:1px solid transparent;background:var(--button-secondary);color:#fff;cursor:pointer;font:inherit;font-size:14px;border-radius:0}
.btn:hover{background:var(--button-secondary-hover);text-decoration:none}
.btn.primary{background:#0f62fe;color:#fff}
.btn.primary:hover{background:var(--interactive-hover)}
html[data-theme="dark"] .btn.primary:hover{background:#0353e9}
.btn.danger{background:transparent;color:var(--danger);border-color:var(--danger)}
.btn.danger:hover{background:var(--danger);color:#fff}
.btn.small{min-height:32px;padding:6px 12px;font-size:13px}
td.actions .btn{background:transparent;color:var(--interactive);border:0;padding:6px 8px;min-height:32px}
td.actions .btn:hover{background:var(--layer-hover);text-decoration:none}
td.actions .btn.danger{color:var(--danger)}
td.actions .btn.danger:hover{background:var(--danger);color:#fff}
input[type=text],input[type=password],input[type=search],input[type=number],select,textarea{padding:11px 16px;border:0;border-bottom:1px solid var(--border-strong);background:var(--field);color:var(--text);font:inherit;border-radius:0;min-height:40px}
.card input[type=text],.card input[type=password],.card input[type=number]{background:var(--bg)}
html[data-theme="dark"] .card input{background:#393939}
input:focus,select:focus,textarea:focus{outline:2px solid var(--focus);outline-offset:-2px}
label{display:block;margin:16px 0 8px;font-size:12px;color:var(--text-secondary)}
.crumbs{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 16px;color:var(--text-secondary);font-size:14px}
.toolbar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:16px}
.toolbar form{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.spacer{flex:1}
table{width:100%;border-collapse:collapse;background:var(--layer)}
th,td{padding:11px 16px;border-bottom:1px solid var(--border);text-align:left;vertical-align:middle}
th{background:var(--border);color:var(--text);font-weight:600;font-size:14px;border-bottom:0}
html[data-theme="dark"] th{background:#393939}
tbody tr:hover td{background:var(--layer-hover)}
td.actions{white-space:nowrap;text-align:right}
.muted{color:var(--text-helper);font-size:12px}
details.panel{border:1px solid var(--border);background:var(--layer);padding:16px;margin-bottom:16px}
details.panel summary{cursor:pointer;font-weight:600}
progress{width:100%;height:8px;accent-color:#0f62fe}
textarea.editor{width:100%;height:65vh;font-family:"IBM Plex Mono",ui-monospace,Consolas,monospace;font-size:13px;background:var(--bg)}
.center{max-width:448px;margin:48px auto}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
h2{font-size:20px;font-weight:400;margin:0 0 16px}
h3{font-size:16px;font-weight:600}
hr{border:0;border-top:1px solid var(--border);margin:24px 0}
@media(max-width:640px){th.size,td.size,th.date,td.date{display:none}td.actions{white-space:normal}}
</style>
<script nonce="<?= h($NONCE) ?>">
(function(){try{var t=localStorage.getItem('sf-theme');if(t){document.documentElement.dataset.theme=t;}
else if(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches){document.documentElement.dataset.theme='dark';}}catch(e){}})();
</script>
</head>
<body>
<div class="wrap">
<header class="top">
  <h1><?= h($config['title']) ?></h1>
  <?php if (isAdmin()): ?>
    <a class="btn" href="<?= h(urlFor(array())) ?>">Files</a>
    <a class="btn" href="<?= h(urlFor(array('settings' => 1))) ?>">Settings</a>
    <form method="post" style="display:inline"><?= csrfField() ?>
      <input type="hidden" name="action" value="logout">
      <button class="btn" type="submit">Log out</button>
    </form>
  <?php endif; ?>
  <button class="btn" id="themeToggle" type="button" aria-label="Toggle theme">◐</button>
</header>

<?php if ($flash): ?>
  <div class="flash <?= h($flash[1]) ?>"><?= h($flash[0]) ?></div>
<?php endif; ?>

<?php if ($needsSetup): ?>
  <div class="card center">
    <h2>First-run setup</h2>
    <p class="muted">Create the admin password. It is stored only as a hash in <code>data/config.php</code>.</p>
    <form method="post">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="setup">
      <label for="title">Site title</label>
      <input id="title" type="text" name="title" value="SimpleFiles" style="width:100%">
      <label for="password">Admin password (10+ characters)</label>
      <input id="password" type="password" name="password" required autocomplete="new-password" style="width:100%">
      <label for="confirm">Confirm password</label>
      <input id="confirm" type="password" name="confirm" required autocomplete="new-password" style="width:100%">
      <label style="font-weight:400"><input type="checkbox" name="public_browse" value="1">
        Allow public read-only browsing and downloads</label>
      <p><button class="btn primary" type="submit">Create admin</button></p>
    </form>
  </div>

<?php elseif (!canBrowse($config)): ?>
  <div class="card center">
    <h2>Login</h2>
    <form method="post">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="login">
      <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
      <label for="password">Admin password</label>
      <input id="password" type="password" name="password" required autofocus autocomplete="current-password" style="width:100%">
      <p><button class="btn primary" type="submit">Log in</button></p>
    </form>
  </div>

<?php elseif ($showSettings): ?>
  <div class="card">
    <h2>Settings</h2>
    <form method="post">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="settings">
      <label for="title">Site title</label>
      <input id="title" type="text" name="title" value="<?= h($config['title']) ?>" style="width:100%">
      <label style="font-weight:400"><input type="checkbox" name="public_browse" value="1" <?= !empty($config['public_browse']) ? 'checked' : '' ?>>
        Public read-only browsing and downloads</label>
      <label for="max_upload_mb">Max upload size (MB, 0 = server limit only)</label>
      <input id="max_upload_mb" type="number" name="max_upload_mb" min="0" value="<?= h($config['max_upload_mb']) ?>">
      <label style="font-weight:400"><input type="checkbox" name="allow_executable" value="1" <?= !empty($config['allow_executable']) ? 'checked' : '' ?>>
        Allow uploading server-executable files (.php etc.) — risky, leave off unless you need it</label>
      <p><button class="btn primary" type="submit">Save settings</button></p>
    </form>
    <hr>
    <h3>Change password</h3>
    <form method="post">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="change_password">
      <label for="current">Current password</label>
      <input id="current" type="password" name="current" required autocomplete="current-password" style="width:100%">
      <label for="new">New password (10+ characters)</label>
      <input id="new" type="password" name="new" required autocomplete="new-password" style="width:100%">
      <label for="confirm2">Confirm new password</label>
      <input id="confirm2" type="password" name="confirm" required autocomplete="new-password" style="width:100%">
      <p><button class="btn primary" type="submit">Change password</button></p>
    </form>
    <p class="muted">SimpleFiles <?= h(SF_VERSION) ?> · PHP <?= h(PHP_VERSION) ?> ·
      ZIP <?= $zipAvailable ? 'available' : 'not available (ZipArchive missing)' ?> ·
      Files root: <code><?= h($ROOT_REAL) ?></code></p>
  </div>

<?php elseif ($editAbs !== null): ?>
  <div class="card">
    <h2>Edit <?= h(basename($editAbs)) ?></h2>
    <?php if (!is_file($editAbs) || !isTextName(basename($editAbs)) || filesize($editAbs) > 1024 * 1024): ?>
      <p>This file cannot be edited here (not text, or larger than 1 MB).</p>
    <?php else: ?>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_file">
        <input type="hidden" name="path" value="<?= h($editRel) ?>">
        <textarea class="editor" name="content" spellcheck="false"><?= h(file_get_contents($editAbs)) ?></textarea>
        <p class="row">
          <button class="btn primary" type="submit">Save</button>
          <a class="btn" href="<?= h(urlFor(array('dir' => parentRel((string)$editRel)))) ?>">Back</a>
        </p>
      </form>
    <?php endif; ?>
  </div>

<?php else: ?>
  <nav class="crumbs">
    <a href="<?= h(urlFor(array())) ?>">Home</a>
    <?php
    $crumb = '';
    foreach ($dirRel === '' ? array() : explode('/', $dirRel) as $part) {
        $crumb = joinRel($crumb, $part);
        echo '<span>/</span><a href="' . h(urlFor(array('dir' => $crumb))) . '">' . h($part) . '</a>';
    }
    ?>
    <span class="spacer"></span>
    <?php if ($freeSpace !== false && $totalSpace): ?>
      <span class="muted"><?= h(humanSize($freeSpace)) ?> free of <?= h(humanSize($totalSpace)) ?></span>
    <?php endif; ?>
  </nav>

  <div class="toolbar">
    <form method="get">
      <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
      <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search this folder and below">
      <button class="btn" type="submit">Search</button>
      <?php if ($search !== ''): ?><a class="btn" href="<?= h(urlFor(array('dir' => $dirRel))) ?>">Clear</a><?php endif; ?>
    </form>
    <span class="spacer"></span>
    <span class="muted">Sort:</span>
    <?php foreach (array('name', 'size', 'date') as $option): ?>
      <a class="btn small" href="<?= h(urlFor(array('dir' => $dirRel, 'q' => $search, 'sort' => $option))) ?>"><?= h(ucfirst($option)) ?></a>
    <?php endforeach; ?>
    <?php if (!isAdmin()): ?>
      <details>
        <summary class="btn">Admin login</summary>
        <form method="post" style="margin-top:8px">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="login">
          <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
          <input type="password" name="password" required placeholder="Admin password" autocomplete="current-password">
          <button class="btn primary" type="submit">Log in</button>
        </form>
      </details>
    <?php endif; ?>
  </div>

  <?php if (isAdmin()): ?>
  <details class="panel" id="uploadPanel">
    <summary>Upload files</summary>
    <p class="muted">Large files upload in 2 MB chunks, so shared-hosting limits rarely bite.
      Limit: <?= (int)$config['max_upload_mb'] > 0 ? h(humanSize((int)$config['max_upload_mb'] * 1024 * 1024)) : 'server limit' ?> per file.</p>
    <div class="row">
      <input type="file" id="chunkFiles" multiple>
      <label style="margin:0;font-weight:400"><input type="checkbox" id="overwrite"> Overwrite existing</label>
      <button class="btn primary" type="button" id="startUpload">Upload</button>
    </div>
    <p id="uploadStatus" class="muted"></p>
    <progress id="uploadProgress" value="0" max="100" hidden></progress>
    <details style="margin-top:10px">
      <summary class="muted">No-JavaScript upload</summary>
      <form method="post" enctype="multipart/form-data" style="margin-top:8px">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="upload">
        <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
        <input type="file" name="files[]" multiple required>
        <label style="font-weight:400"><input type="checkbox" name="overwrite" value="1"> Overwrite</label>
        <button class="btn" type="submit">Upload</button>
      </form>
    </details>
  </details>

  <details class="panel">
    <summary>New folder / file</summary>
    <div class="row" style="margin-top:10px">
      <form method="post" class="row">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="mkdir">
        <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
        <input type="text" name="name" required placeholder="Folder name">
        <button class="btn" type="submit">Create folder</button>
      </form>
      <form method="post" class="row">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_file">
        <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
        <input type="text" name="name" required placeholder="file.txt">
        <button class="btn" type="submit">Create file</button>
      </form>
    </div>
  </details>
  <?php endif; ?>

  <form method="post" id="bulkForm">
    <?= csrfField() ?>
    <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
    <div class="card" style="padding:4px 8px">
    <table>
      <thead><tr>
        <?php if (isAdmin()): ?><th style="width:28px"></th><?php endif; ?>
        <th>Name</th><th class="size">Size</th><th class="date">Modified</th><th></th>
      </tr></thead>
      <tbody>
      <?php if ($dirRel !== '' && $search === ''): ?>
        <tr>
          <?php if (isAdmin()): ?><td></td><?php endif; ?>
          <td><a href="<?= h(urlFor(array('dir' => parentRel($dirRel)))) ?>">⬆️ ..</a></td>
          <td class="size"></td><td class="date"></td><td></td>
        </tr>
      <?php endif; ?>
      <?php foreach ($entries as $entry): ?>
        <tr>
          <?php if (isAdmin()): ?>
            <td><input type="checkbox" name="items[]" value="<?= h($entry['rel']) ?>"></td>
          <?php endif; ?>
          <td>
            <?= iconFor($entry) ?>
            <?php if ($entry['dir']): ?>
              <a href="<?= h(urlFor(array('dir' => $entry['rel']))) ?>"><?= h($entry['name']) ?></a>
            <?php else: ?>
              <a href="<?= h(urlFor(array('action' => 'preview', 'path' => $entry['rel']))) ?>"><?= h($entry['name']) ?></a>
            <?php endif; ?>
            <?php if ($entry['link']): ?><span class="muted">(link)</span><?php endif; ?>
            <?php if ($search !== ''): ?><div class="muted"><?= h(parentRel($entry['rel']) ?: '/') ?></div><?php endif; ?>
          </td>
          <td class="size muted"><?= $entry['dir'] ? '—' : h(humanSize($entry['size'])) ?></td>
          <td class="date muted"><?= $entry['mtime'] ? h(date('Y-m-d H:i', $entry['mtime'])) : '' ?></td>
          <td class="actions">
            <?php if (!$entry['dir']): ?>
              <a class="btn small" href="<?= h(urlFor(array('action' => 'download', 'path' => $entry['rel']))) ?>">Download</a>
            <?php elseif ($zipAvailable): ?>
              <a class="btn small" href="<?= h(urlFor(array('action' => 'zip', 'path' => $entry['rel']))) ?>">ZIP</a>
            <?php endif; ?>
            <?php if (isAdmin()): ?>
              <?php if (!$entry['dir'] && isTextName($entry['name']) && $entry['size'] <= 1024 * 1024): ?>
                <a class="btn small" href="<?= h(urlFor(array('dir' => $dirRel, 'edit' => $entry['rel']))) ?>">Edit</a>
              <?php endif; ?>
              <?php if (!$entry['dir'] && strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION)) === 'zip' && $zipAvailable): ?>
                <button class="btn small" type="button" data-single="extract" data-path="<?= h($entry['rel']) ?>">Extract</button>
              <?php endif; ?>
              <button class="btn small" type="button" data-rename="<?= h($entry['rel']) ?>" data-name="<?= h($entry['name']) ?>">Rename</button>
              <button class="btn small danger" type="button" data-single="delete" data-path="<?= h($entry['rel']) ?>" data-name="<?= h($entry['name']) ?>">Delete</button>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$entries): ?>
        <tr><td colspan="5" class="muted" style="padding:18px 10px">
          <?= $search !== '' ? 'Nothing matches that search.' : 'This folder is empty.' ?>
        </td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    </div>
    <input type="hidden" name="path" value="">
    <input type="hidden" name="action" id="bulkAction" value="">
    <?php if (isAdmin() && $entries): ?>
      <div class="toolbar" style="margin-top:12px">
        <span class="muted">Selected:</span>
        <button class="btn" type="submit" name="action" value="delete"
          onclick="return confirm('Delete selected items?')">Delete</button>
        <select name="dest" aria-label="Move destination">
          <?php foreach ($folders as $folder): ?>
            <option value="<?= h($folder) ?>"><?= h($folder === '' ? '/ (root)' : $folder) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn" type="submit" name="action" value="move">Move</button>
        <?php if ($zipAvailable): ?>
          <button class="btn" type="button" id="zipSelected">Download ZIP</button>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </form>

  <?php if (isAdmin()): ?>
  <form method="post" id="renameForm" hidden>
    <?= csrfField() ?>
    <input type="hidden" name="action" value="rename">
    <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
    <input type="hidden" name="path" id="renamePath">
    <input type="hidden" name="new_name" id="renameName">
  </form>
  <?php endif; ?>
<?php endif; ?>

<p class="muted" style="margin-top:24px">SimpleFiles <?= h(SF_VERSION) ?></p>
</div>

<script nonce="<?= h($NONCE) ?>">
(function () {
  var toggle = document.getElementById('themeToggle');
  toggle.addEventListener('click', function () {
    var next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = next;
    try { localStorage.setItem('sf-theme', next); } catch (e) {}
  });

  document.querySelectorAll('[data-rename]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var name = prompt('New name:', btn.dataset.name);
      if (!name || name === btn.dataset.name) return;
      document.getElementById('renamePath').value = btn.dataset.rename;
      document.getElementById('renameName').value = name;
      document.getElementById('renameForm').submit();
    });
  });

  document.querySelectorAll('[data-single]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (btn.dataset.single === 'delete' && !confirm('Delete ' + btn.dataset.name + '?')) return;
      var form = document.getElementById('bulkForm');
      form.querySelector('[name=path]').value = btn.dataset.path;
      document.getElementById('bulkAction').value = btn.dataset.single;
      form.submit();
    });
  });

  var zipBtn = document.getElementById('zipSelected');
  if (zipBtn) {
    zipBtn.addEventListener('click', function () {
      var checked = document.querySelectorAll('input[name="items[]"]:checked');
      if (!checked.length) { alert('Select at least one item.'); return; }
      var params = new URLSearchParams();
      params.set('action', 'zip');
      checked.forEach(function (box) { params.append('items[]', box.value); });
      window.location = window.location.pathname + '?' + params.toString();
    });
  }

  var startBtn = document.getElementById('startUpload');
  if (!startBtn) return;
  var CHUNK = 2 * 1024 * 1024;
  var csrf = <?= json_encode($_SESSION['csrf']) ?>;
  var dir = <?= json_encode($dirRel) ?>;

  function randomId() {
    var bytes = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(bytes);
    return Array.from(bytes).map(function (b) { return b.toString(16).padStart(2, '0'); }).join('');
  }

  async function uploadFile(file, overwrite, onProgress) {
    var totalChunks = Math.max(1, Math.ceil(file.size / CHUNK));
    var uploadId = randomId();
    for (var i = 0; i < totalChunks; i++) {
      var form = new FormData();
      form.append('action', 'upload_chunk');
      form.append('csrf', csrf);
      form.append('dir', dir);
      form.append('upload_id', uploadId);
      form.append('filename', file.name);
      form.append('chunk_index', i);
      form.append('total_chunks', totalChunks);
      form.append('total_size', file.size);
      if (overwrite) form.append('overwrite', '1');
      form.append('chunk', file.slice(i * CHUNK, Math.min(file.size, (i + 1) * CHUNK)));
      var response = await fetch(window.location.pathname, { method: 'POST', body: form });
      var data = await response.json().catch(function () { return { ok: false, error: 'Server error ' + response.status }; });
      if (!data.ok) throw new Error(file.name + ': ' + (data.error || 'upload failed'));
      onProgress((i + 1) / totalChunks);
    }
  }

  startBtn.addEventListener('click', async function () {
    var input = document.getElementById('chunkFiles');
    var status = document.getElementById('uploadStatus');
    var bar = document.getElementById('uploadProgress');
    var overwrite = document.getElementById('overwrite').checked;
    if (!input.files.length) { status.textContent = 'Choose at least one file.'; return; }
    startBtn.disabled = true;
    bar.hidden = false;
    try {
      for (var f = 0; f < input.files.length; f++) {
        var file = input.files[f];
        status.textContent = 'Uploading ' + file.name + ' (' + (f + 1) + '/' + input.files.length + ')';
        await uploadFile(file, overwrite, function (fraction) {
          bar.value = Math.round(((f + fraction) / input.files.length) * 100);
        });
      }
      status.textContent = 'Upload complete. Reloading…';
      window.location.reload();
    } catch (error) {
      status.textContent = error.message;
      startBtn.disabled = false;
    }
  });
})();
</script>
</body>
</html>
