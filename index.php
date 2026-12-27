<?php
/**
 * NeonIndex - a small PHP file manager that works on most hosting.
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
    exit('NeonIndex needs PHP 7.4 or newer. This server runs PHP ' . PHP_VERSION . '.');
}

define('SF_VERSION', '3.0.0');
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

function isPreviewable(string $name): bool
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return isTextName($name) || in_array($ext, array(
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'avif', 'pdf',
        'mp3', 'ogg', 'wav', 'm4a', 'flac', 'mp4', 'webm', 'mov',
    ), true);
}

/* ------------------------------------------------------------------ config */

function defaultConfig(): array
{
    return array(
        'title' => 'NeonIndex',
        'password_hash' => '',
        'public_browse' => false,
        'max_upload_mb' => 512,
        'allow_executable' => false,
        'root_path' => '',
        'readme_position' => 'bottom',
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
    $content = "<?php\n// NeonIndex configuration. Direct web access runs this file and prints nothing.\nreturn "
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
    exit('NeonIndex cannot create or read its files directory. Check folder permissions.');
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
    . "'; style-src 'nonce-" . $NONCE . "'; img-src 'self' data: https:; media-src 'self'; "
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


/* ------------------------------------------------------- markdown (README) */

/**
 * Small safe Markdown renderer for README cards and .md preview.
 * Raw HTML is reduced to safe images/links/text; everything else is escaped.
 * Supports headings, lists, task lists, tables, blockquotes, code, images,
 * links, bold/italic/strike, and horizontal rules, like the original
 * NeonIndex README display.
 */
function mdSafeUrl(string $url, bool $image = false)
{
    $url = trim(html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
    if ($url === '' || preg_match('/[\s"\'<>]/', $url)) {
        return null;
    }
    if (preg_match('#^(https?://|mailto:)#i', $url)) {
        return $image && stripos($url, 'mailto:') === 0 ? null : $url;
    }
    if ($url[0] === '#' || $url[0] === '/' || preg_match('#^[A-Za-z0-9._~!$&()*+,;=:@%/-]+$#', $url)) {
        return $url;
    }
    return null;
}

function mdInline(string $text): string
{
    $codeSpans = array();
    $text = preg_replace_callback('/`([^`\n]+)`/', static function ($m) use (&$codeSpans) {
        $key = "\x01" . count($codeSpans) . "\x02";
        $codeSpans[$key] = '<code>' . h($m[1]) . '</code>';
        return $key;
    }, $text);

    $text = h($text);

    // Images, then links. URLs were escaped with the text; validate decoded.
    $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)(?:\s+&quot;[^&]*&quot;)?\)/',
        static function ($m) {
            $url = mdSafeUrl(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'), true);
            if ($url === null) {
                return $m[1];
            }
            return '<img src="' . h($url) . '" alt="' . $m[1] . '" loading="lazy">';
        }, $text);
    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)(?:\s+&quot;[^&]*&quot;)?\)/',
        static function ($m) {
            $url = mdSafeUrl(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
            if ($url === null) {
                return $m[1];
            }
            $external = preg_match('#^https?://#i', $url);
            return '<a href="' . h($url) . '"'
                . ($external ? ' target="_blank" rel="noopener noreferrer"' : '')
                . '>' . $m[1] . '</a>';
        }, $text);
    // Bare URLs
    $text = preg_replace_callback('#(?<!["\'>=])(https?://[^\s<]+)#', static function ($m) {
        $url = rtrim($m[1], '.,;:!?)');
        return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>'
            . substr($m[1], strlen($url));
    }, $text);

    $text = preg_replace('/(\*\*|__)(.+?)\1/', '<strong>$2</strong>', $text);
    $text = preg_replace('/~~(.+?)~~/', '<del>$1</del>', $text);
    $text = preg_replace('/(?<!\w)\*([^*\n]+?)\*(?!\w)/', '<em>$1</em>', $text);
    $text = preg_replace('/(?<!\w)_([^_\n]+?)_(?!\w)/', '<em>$1</em>', $text);

    return strtr($text, $codeSpans);
}

function renderMarkdown(string $markdown): string
{
    // Drop dangerous raw blocks entirely.
    $markdown = preg_replace('#<(script|style|iframe|object|embed|form|button|input|textarea|select)\b[^>]*>.*?</\1>#is', '', $markdown);
    $markdown = preg_replace('#<(script|style|iframe|object|embed|form|input)[^>]*/?>#is', '', $markdown);

    // Convert common raw HTML used in profile READMEs to Markdown first.
    $imgPlaceholders = array();
    $markdown = preg_replace_callback('/<img\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*>/i',
        static function ($m) use (&$imgPlaceholders) {
            $url = mdSafeUrl(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
            if ($url === null) {
                return '';
            }
            $alt = '';
            if (preg_match('/\balt=["\']([^"\']*)["\']/i', $m[0], $a)) {
                $alt = $a[1];
            }
            $attrs = '';
            foreach (array('width', 'height') as $attr) {
                if (preg_match('/\b' . $attr . '=["\']?([0-9]{1,4}%?)["\']?/i', $m[0], $a)) {
                    $attrs .= ' ' . $attr . '="' . h($a[1]) . '"';
                }
            }
            $key = "\x01IMG" . count($imgPlaceholders) . "\x02";
            $imgPlaceholders[$key] = '<img src="' . h($url) . '" alt="' . h($alt) . '"'
                . $attrs . ' loading="lazy">';
            return $key;
        }, $markdown);
    $markdown = preg_replace_callback('/<a\b[^>]*\bhref=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', static function ($m) {
        $label = trim(strip_tags($m[2]));
        if ($label === '') {
            return '';
        }
        // Keep badge images inside links working: label may be markdown image.
        if (strpos($m[2], '![') !== false) {
            $label = trim($m[2]);
        }
        return '[' . $label . '](' . html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') . ')';
    }, $markdown);
    $markdown = preg_replace('/<br\s*\/?>/i', "\n", $markdown);
    $markdown = preg_replace('/<hr\s*\/?>/i', "\n---\n", $markdown);
    // Block tags with align="center" become :::center markers, with a stack
    // so nested div/p/heading/center blocks close in the right place.
    $alignStack = array();
    $markdown = preg_replace_callback('/<(\/?)(p|div|h[1-6]|center)\b([^>]*)>/i',
        static function ($m) use (&$alignStack) {
            $closing = $m[1] === '/';
            $tag = strtolower($m[2]);
            if (!$closing) {
                $centered = $tag === 'center'
                    || preg_match('/\balign=["\']?center["\']?/i', $m[3])
                    || preg_match('/text-align\s*:\s*center/i', $m[3]);
                $alignStack[] = array($tag, $centered);
                $out = $centered ? "\n:::center\n" : "\n";
                if (preg_match('/^h([1-6])$/', $tag, $h)) {
                    $out .= str_repeat('#', (int)$h[1]) . ' ';
                }
                return $out;
            }
            // Pop up to the matching open tag.
            $out = "\n";
            for ($i = count($alignStack) - 1; $i >= 0; $i--) {
                $entry = array_pop($alignStack);
                if ($entry[1]) {
                    $out .= ":::\n";
                }
                if ($entry[0] === $tag) {
                    break;
                }
            }
            return $out;
        }, $markdown);
    $markdown = preg_replace('/<(strong|b)\b[^>]*>(.*?)<\/\1>/is', '**$2**', $markdown);
    $markdown = preg_replace('/<(em|i)\b[^>]*>(.*?)<\/\1>/is', '*$2*', $markdown);
    $markdown = preg_replace('/<code\b[^>]*>(.*?)<\/code>/is', '`$1`', $markdown);
    $markdown = preg_replace('/<\/?(span|section|article|header|footer|main|figure|figcaption)\b[^>]*>/i', "\n", $markdown);
    // Preserve borderless layout tables (profile README two-column header).
    $markdown = preg_replace_callback('/<(\/?)(table|tr|td|th)\b([^>]*)>/i',
        static function ($m) {
            $closing = $m[1] === '/';
            $tag = strtolower($m[2]);
            if ($closing) {
                return "\n::: /" . $tag . "\n";
            }
            if ($tag === 'table' || $tag === 'tr') {
                return "\n::: " . $tag . "\n";
            }
            $width = '';
            if (preg_match('/\bwidth=["\']?([0-9]{1,4}%?)["\']?/i', $m[3], $a)) {
                $width = $a[1];
            }
            $align = 'left';
            if (preg_match('/\balign=["\']?(left|center|right)["\']?/i', $m[3], $a)) {
                $align = strtolower($a[1]);
            }
            $valign = 'top';
            if (preg_match('/\bvalign=["\']?(top|middle|center|bottom)["\']?/i', $m[3], $a)) {
                $valign = strtolower($a[1]) === 'center' ? 'middle' : strtolower($a[1]);
            }
            return "\n::: " . $tag . ':' . $width . ':' . $align . ':' . $valign . "\n";
        }, $markdown);
    $markdown = strip_tags($markdown);

    $lines = preg_split('/\r\n|\r|\n/', $markdown);
    $html = array();
    $paragraph = array();
    $listType = null;
    $inCode = false;
    $codeLines = array();
    $quoteLines = array();
    $tableRows = array();

    $flushParagraph = static function () use (&$html, &$paragraph): void {
        if ($paragraph) {
            $html[] = '<p>' . mdInline(implode("\n", $paragraph)) . '</p>';
            $paragraph = array();
        }
    };
    $flushList = static function () use (&$html, &$listType): void {
        if ($listType !== null) {
            $html[] = '</' . $listType . '>';
            $listType = null;
        }
    };
    $flushQuote = static function () use (&$html, &$quoteLines): void {
        if ($quoteLines) {
            $html[] = '<blockquote>' . mdInline(implode("\n", $quoteLines)) . '</blockquote>';
            $quoteLines = array();
        }
    };
    $flushTable = static function () use (&$html, &$tableRows): void {
        if (count($tableRows) >= 2) {
            $out = '<div class="md-table"><table><thead><tr>';
            foreach ($tableRows[0] as $cell) {
                $out .= '<th>' . mdInline(trim($cell)) . '</th>';
            }
            $out .= '</tr></thead><tbody>';
            for ($i = 2; $i < count($tableRows); $i++) {
                $out .= '<tr>';
                foreach ($tableRows[$i] as $cell) {
                    $out .= '<td>' . mdInline(trim($cell)) . '</td>';
                }
                $out .= '</tr>';
            }
            $html[] = $out . '</tbody></table></div>';
        }
        $tableRows = array();
    };
    $flushAll = static function () use ($flushParagraph, $flushList, $flushQuote, $flushTable): void {
        $flushParagraph();
        $flushList();
        $flushQuote();
        $flushTable();
    };

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (preg_match('/^```/', $trimmed)) {
            if ($inCode) {
                $html[] = '<pre><code>' . h(implode("\n", $codeLines)) . '</code></pre>';
                $codeLines = array();
                $inCode = false;
            } else {
                $flushAll();
                $inCode = true;
            }
            continue;
        }
        if ($inCode) {
            $codeLines[] = $line;
            continue;
        }
        if ($trimmed === '') {
            $flushAll();
            continue;
        }
        if (preg_match('/^::: (table|tr|\/table|\/tr|\/td|\/th)$/', $trimmed, $m)) {
            $flushAll();
            $html[] = $m[1] === 'table' ? '<table class="layout">'
                : ($m[1] === 'tr' ? '<tr>' : '</' . substr($m[1], 1) . '>');
            continue;
        }
        if (preg_match('/^::: (td|th):([0-9]{0,4}%?):(left|center|right):(top|middle|bottom)$/', $trimmed, $m)) {
            $flushAll();
            $style = 'text-align:' . $m[3] . ';vertical-align:' . $m[4];
            if ($m[2] !== '') {
                $style .= ';width:' . $m[2] . (strpos($m[2], '%') === false ? 'px' : '');
            }
            $html[] = '<' . $m[1] . ' style="' . $style . '">';
            continue;
        }
        if ($trimmed === ':::center') {
            $flushAll();
            $html[] = '<div style="text-align:center">';
            continue;
        }
        if ($trimmed === ':::') {
            $flushAll();
            $html[] = '</div>';
            continue;
        }
        if (preg_match('/^(#{1,6})\s+(.+)$/', $trimmed, $m)) {
            $flushAll();
            $level = strlen($m[1]);
            $html[] = '<h' . $level . '>' . mdInline(trim($m[2], " #")) . '</h' . $level . '>';
            continue;
        }
        if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $trimmed)) {
            $flushAll();
            $html[] = '<hr>';
            continue;
        }
        if (preg_match('/^>\s?(.*)$/', $trimmed, $m)) {
            $flushParagraph();
            $flushList();
            $flushTable();
            $quoteLines[] = $m[1];
            continue;
        }
        if (strpos($trimmed, '|') !== false && substr_count($trimmed, '|') >= 2) {
            $flushParagraph();
            $flushList();
            $flushQuote();
            $cells = explode('|', trim($trimmed, '|'));
            $tableRows[] = $cells;
            continue;
        }
        if ($tableRows) {
            $flushTable();
        }
        if (preg_match('/^[-*+]\s+(.*)$/', $trimmed, $m)) {
            $flushParagraph();
            $flushQuote();
            if ($listType !== 'ul') {
                $flushList();
                $html[] = '<ul>';
                $listType = 'ul';
            }
            $item = $m[1];
            if (preg_match('/^\[( |x|X)\]\s+(.*)$/', $item, $task)) {
                $checked = strtolower($task[1]) === 'x' ? ' checked' : '';
                $html[] = '<li class="task"><input type="checkbox" disabled' . $checked . '> '
                    . mdInline($task[2]) . '</li>';
            } else {
                $html[] = '<li>' . mdInline($item) . '</li>';
            }
            continue;
        }
        if (preg_match('/^\d+[.)]\s+(.*)$/', $trimmed, $m)) {
            $flushParagraph();
            $flushQuote();
            if ($listType !== 'ol') {
                $flushList();
                $html[] = '<ol>';
                $listType = 'ol';
            }
            $html[] = '<li>' . mdInline($m[1]) . '</li>';
            continue;
        }
        $flushList();
        $flushQuote();
        $paragraph[] = $trimmed;
    }
    if ($inCode) {
        $html[] = '<pre><code>' . h(implode("\n", $codeLines)) . '</code></pre>';
    }
    $flushAll();
    return strtr(implode("\n", $html), $imgPlaceholders);
}

function readmeHtml(string $dirAbs)
{
    foreach (array('README.md', 'readme.md', 'Readme.md') as $name) {
        $path = $dirAbs . DIRECTORY_SEPARATOR . $name;
        if (is_file($path) && !is_link($path) && filesize($path) <= 512 * 1024) {
            return array($name, renderMarkdown((string)file_get_contents($path)));
        }
    }
    return null;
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
        if (strlen($password) < 8) {
            flash('Use a password of at least 8 characters.', 'error');
        } elseif (!hash_equals($password, $confirm)) {
            flash('Passwords do not match.', 'error');
        } else {
            $config['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $config['title'] = trim((string)($_POST['title'] ?? 'NeonIndex')) ?: 'NeonIndex';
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
        $tmpFinal = $targetDir . DIRECTORY_SEPARATOR . '.neonindex-' . bin2hex(random_bytes(6)) . '.tmp';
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
        $config['title'] = trim((string)($_POST['title'] ?? 'NeonIndex')) ?: 'NeonIndex';
        $config['public_browse'] = !empty($_POST['public_browse']);
        $config['allow_executable'] = !empty($_POST['allow_executable']);
        $config['max_upload_mb'] = max(0, (int)($_POST['max_upload_mb'] ?? 512));
        $readmePosition = (string)($_POST['readme_position'] ?? 'bottom');
        $config['readme_position'] = in_array($readmePosition, array('top', 'bottom', 'none'), true)
            ? $readmePosition : 'bottom';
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
        } elseif (strlen($new) < 8) {
            flash('Use a password of at least 8 characters.', 'error');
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
        // Preview renders in our own modal iframe: allow same-origin framing
        // only, overriding the global deny headers.
        header('X-Frame-Options: SAMEORIGIN');
        header("Content-Security-Policy: default-src 'none'; img-src 'self' data: https:; "
            . "media-src 'self'; object-src 'self'; style-src 'unsafe-inline'; script-src 'none'; "
            . "frame-ancestors 'self'; base-uri 'none'");
        if (strtolower(pathinfo($abs, PATHINFO_EXTENSION)) === 'pdf'
            && ($_GET['raw'] ?? '') !== '1') {
            $nonce = bin2hex(random_bytes(16));
            header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-" . $nonce . "'; "
                . "worker-src 'self' blob:; connect-src 'self'; img-src data: blob:; "
                . "style-src 'unsafe-inline'; frame-ancestors 'self'");
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store, private');
            $rawUrl = urlFor(array('action' => 'preview', 'path' => $rel, 'raw' => '1'));
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<title>' . h(basename($abs)) . '</title><style>'
                . 'html,body{margin:0;height:100%;background:#2a2a2e;color:#ececf1;'
                . 'font:14px Inter,system-ui,sans-serif}'
                . '.bar{position:sticky;top:0;display:flex;gap:8px;align-items:center;'
                . 'padding:8px 12px;background:#1a1a1f;z-index:2}'
                . '.bar button{border:1px solid #444;border-radius:7px;background:#2a2a2e;'
                . 'color:#ececf1;padding:5px 12px;cursor:pointer;font:inherit}'
                . '#pages{padding:16px;display:flex;flex-direction:column;align-items:center;gap:16px}'
                . '#pages canvas{max-width:100%;height:auto;background:#fff;'
                . 'border-radius:4px;box-shadow:0 4px 24px rgba(0,0,0,.45)}'
                . '#status{padding:24px;text-align:center;color:#b9b9c4}'
                . '</style></head><body>'
                . '<div class="bar"><strong>' . h(basename($abs)) . '</strong>'
                . '<span id="pageInfo"></span><span style="flex:1"></span>'
                . '<button id="zoomOut" type="button">-</button>'
                . '<button id="zoomIn" type="button">+</button></div>'
                . '<div id="status">Loading PDF...</div><div id="pages"></div>'
                . '<script type="module" nonce="' . $nonce . '">'
                . 'import * as pdfjsLib from "./assets/pdf.min.mjs";'
                . 'pdfjsLib.GlobalWorkerOptions.workerSrc = "./assets/pdf.worker.min.mjs";'
                . 'const url = ' . json_encode($rawUrl) . ';'
                . 'const pagesEl = document.getElementById("pages");'
                . 'const statusEl = document.getElementById("status");'
                . 'let pdf = null; let zoom = 1;'
                . 'async function render() {'
                . '  pagesEl.innerHTML = "";'
                . '  const width = Math.min(pagesEl.clientWidth - 32, 1100);'
                . '  for (let n = 1; n <= pdf.numPages; n++) {'
                . '    const page = await pdf.getPage(n);'
                . '    const base = page.getViewport({ scale: 1 });'
                . '    const scale = (width / base.width) * zoom;'
                . '    const viewport = page.getViewport({ scale });'
                . '    const canvas = document.createElement("canvas");'
                . '    const dpr = Math.min(window.devicePixelRatio || 1, 2);'
                . '    canvas.width = Math.floor(viewport.width * dpr);'
                . '    canvas.height = Math.floor(viewport.height * dpr);'
                . '    canvas.style.width = Math.floor(viewport.width) + "px";'
                . '    const ctx = canvas.getContext("2d");'
                . '    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);'
                . '    pagesEl.appendChild(canvas);'
                . '    await page.render({ canvasContext: ctx, viewport }).promise;'
                . '  }'
                . '}'
                . 'document.getElementById("zoomIn").addEventListener("click", () => { zoom = Math.min(zoom * 1.25, 4); render(); });'
                . 'document.getElementById("zoomOut").addEventListener("click", () => { zoom = Math.max(zoom / 1.25, 0.4); render(); });'
                . 'try {'
                . '  pdf = await pdfjsLib.getDocument(url).promise;'
                . '  document.getElementById("pageInfo").textContent = pdf.numPages + " page(s)";'
                . '  statusEl.remove();'
                . '  await render();'
                . '} catch (err) {'
                . '  statusEl.textContent = "Could not render this PDF. Use Download instead.";'
                . '}'
                . '</script></body></html>';
            exit;
        }

        $previewExt = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        $isRaw = ($_GET['raw'] ?? '') === '1';
        if (!$isRaw && $previewExt !== 'md' && $previewExt !== 'pdf') {
            $rawUrl = urlFor(array('action' => 'preview', 'path' => $rel, 'raw' => '1'));
            $mediaHtml = null;
            if (in_array($previewExt, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'avif'), true)) {
                $mediaHtml = '<img src="' . h($rawUrl) . '" alt="' . h(basename($abs)) . '">';
            } elseif ($previewExt === 'pdf') {
                $mediaHtml = '<embed src="' . h($rawUrl) . '" type="application/pdf">';
            } elseif (in_array($previewExt, array('mp4', 'webm', 'mov'), true)) {
                $mediaHtml = '<video src="' . h($rawUrl) . '" controls></video>';
            } elseif (in_array($previewExt, array('mp3', 'ogg', 'wav', 'm4a', 'flac'), true)) {
                $mediaHtml = '<audio src="' . h($rawUrl) . '" controls></audio>';
            } elseif (isTextName($abs) && filesize($abs) <= 1024 * 1024) {
                $mediaHtml = '<pre>' . h((string)file_get_contents($abs)) . '</pre>';
            }
            if ($mediaHtml !== null) {
                header('Content-Type: text/html; charset=utf-8');
                header('Cache-Control: no-store, private');
                echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
                    . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                    . '<title>' . h(basename($abs)) . '</title><style>'
                    . 'html,body{height:100%;margin:0;background:#111114}'
                    . 'body{display:flex;align-items:center;justify-content:center;padding:12px;box-sizing:border-box}'
                    . 'img,video{max-width:100%;max-height:100%;width:auto;height:auto;object-fit:contain;border-radius:8px}'
                    . 'embed{width:100%;height:100%;border:0;border-radius:8px;background:#fff}'
                    . 'audio{width:min(560px,100%)}'
                    . 'pre{max-width:100%;max-height:100%;overflow:auto;margin:0;padding:18px;box-sizing:border-box;'
                    . 'background:#1a1a1f;color:#ececf1;border-radius:10px;font:13.5px/1.6 ui-monospace,Consolas,monospace;'
                    . 'white-space:pre-wrap;overflow-wrap:anywhere;width:100%;align-self:stretch}'
                    . '</style></head><body>' . $mediaHtml . '</body></html>';
                exit;
            }
        }
        if (strtolower(pathinfo($abs, PATHINFO_EXTENSION)) === 'md'
            && filesize($abs) <= 512 * 1024) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store, private');
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<title>' . h(basename($abs)) . '</title>'
                . '<style>body{margin:0;font:15px/1.65 Inter,system-ui,sans-serif;background:#f7f7f8;color:#101014}'
                . '.wrap{max-width:860px;margin:32px auto;padding:0 20px}.card{background:#fff;border:1px solid #e6e6eb;'
                . 'border-radius:12px;padding:28px}img{max-width:100%;height:auto}a{color:#5e6ad2}'
                . 'pre{overflow:auto;background:#f4f4f6;padding:14px;border-radius:8px}code{font-family:ui-monospace,monospace}'
                . 'blockquote{border-left:3px solid #5e6ad2;margin:0;padding:4px 16px;color:#5c5c66}'
                . 'table{border-collapse:collapse}th,td{border:1px solid #e6e6eb;padding:7px 10px}
</style></head>'
                . '<body><div class="wrap"><div class="card"><div class="readme">'
                . renderMarkdown((string)file_get_contents($abs))
                . '</div></div></div></body></html>';
            exit;
        }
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
        // Shipped guard files in the root are plumbing, not user files.
        if (strpos($rel, '/') === false
            && in_array(strtolower($name), array('.htaccess', 'web.config', 'index.html'), true)) {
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

function relativeTime(int $mtime): string
{
    if (!$mtime) return '';
    $diff = time() - $mtime;
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 86400 * 30) return floor($diff / 86400) . 'd ago';
    return date('Y-m-d', $mtime);
}

function folderCount(string $abs): int
{
    $items = @scandir($abs);
    return $items === false ? 0 : max(0, count($items) - 2);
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
$readme = (!$needsSetup && canBrowse($config) && !$showSettings && $editAbs === null
    && ($config['readme_position'] ?? 'bottom') !== 'none' && $search === '')
    ? readmeHtml($dirAbs) : null;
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
<link rel="icon" href="favicon.svg" type="image/svg+xml">
<meta name="description" content="NeonIndex file manager">
<style nonce="<?= h($NONCE) ?>">
/* Modern SaaS theme (Linear/Vercel-style): neutral surfaces, one indigo
   accent, soft borders, rounded cards. No webfont or CDN downloads. */
:root{--bg:#f7f7f8;--card:#ffffff;--card-hover:#f4f4f6;--field:#ffffff;--text:#101014;--text-2:#5c5c66;--text-3:#8a8a94;--border:#e6e6eb;--border-strong:#d4d4dc;--accent:#5e6ad2;--accent-hover:#4c58c4;--accent-soft:#eef0fd;--danger:#dc2626;--danger-soft:#fef2f2;--success:#16a34a;--success-soft:#f0fdf4;--shadow:0 1px 2px rgba(16,16,20,.05),0 8px 24px -12px rgba(16,16,20,.12);--radius:12px}
html[data-theme="dark"]{--bg:#0b0b0f;--card:#14141a;--card-hover:#1b1b22;--field:#1b1b22;--text:#f4f4f5;--text-2:#b6b6c0;--text-3:#7d7d88;--border:#23232c;--border-strong:#32323e;--accent:#7c86e8;--accent-hover:#98a1ee;--accent-soft:#1e2038;--danger:#f87171;--danger-soft:#2a1517;--success:#4ade80;--success-soft:#12241a;--shadow:0 1px 2px rgba(0,0,0,.4),0 12px 32px -12px rgba(0,0,0,.6)}
*{box-sizing:border-box}
[hidden]{display:none!important}
body{margin:0;font:14px/1.55 Inter,system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;background:var(--bg);color:var(--text);-webkit-font-smoothing:antialiased}
a{color:var(--accent);text-decoration:none}
a:hover{text-decoration:underline}
:focus-visible{outline:2px solid var(--accent);outline-offset:2px;border-radius:6px}
.wrap{max-width:1120px;margin:0 auto;padding:0 20px 64px}
header.top{position:sticky;top:0;z-index:20;display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0 -20px 28px;padding:12px 20px;background:color-mix(in srgb,var(--bg) 82%,transparent);backdrop-filter:blur(12px);border-bottom:1px solid var(--border)}
header.top h1{font-size:15px;font-weight:650;margin:0;flex:1;display:flex;align-items:center;gap:10px;letter-spacing:-.01em}
.logo{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:8px;background:linear-gradient(135deg,#5e6ad2,#8b5cf6);color:#fff;font-size:13px;font-weight:700;box-shadow:var(--shadow)}
.card{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:24px;box-shadow:var(--shadow)}
.flash{position:fixed;top:68px;right:20px;z-index:50;max-width:min(420px,90vw);padding:12px 16px;border-radius:10px;border:1px solid var(--border);background:var(--card);color:var(--text);box-shadow:var(--shadow);transition:opacity .3s,transform .3s}
.flash.error{border-color:var(--danger);background:var(--danger-soft)}
.flash.hide{opacity:0;transform:translateY(-6px);pointer-events:none}
.btn{display:inline-flex;align-items:center;gap:7px;min-height:36px;padding:8px 14px;border:1px solid var(--border-strong);border-radius:8px;background:var(--card);color:var(--text);cursor:pointer;font:inherit;font-size:13.5px;font-weight:550;transition:background .15s,border-color .15s}
.btn:hover{background:var(--card-hover);text-decoration:none}
.btn.primary{background:var(--accent);border-color:var(--accent);color:#fff}
.btn.primary:hover{background:var(--accent-hover)}
.btn.danger{color:var(--danger);border-color:var(--border-strong);background:var(--card)}
.btn.danger:hover{background:var(--danger-soft)}
.btn.small{min-height:30px;padding:5px 10px;font-size:12.5px;border-radius:7px}
td.actions .btn{border-color:transparent;background:transparent;color:var(--text-2)}
td.actions .btn:hover{background:var(--card-hover);color:var(--text)}
td.actions .btn.danger{color:var(--danger)}
td.actions .btn.danger:hover{background:var(--danger-soft)}
input[type=text],input[type=password],input[type=search],input[type=number],select,textarea{padding:9px 12px;border:1px solid var(--border-strong);border-radius:8px;background:var(--field);color:var(--text);font:inherit;min-height:36px;transition:border-color .15s,box-shadow .15s}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--accent);box-shadow:0 0 0 3px var(--accent-soft)}
label{display:block;margin:16px 0 6px;font-size:13px;font-weight:550;color:var(--text-2)}
.hero{display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;margin-bottom:20px}
.hero h2{font-size:26px;font-weight:700;letter-spacing:-.02em;margin:0}
.hero .sub{color:var(--text-2);margin-top:4px}
.chips{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto}
.chip{display:inline-flex;align-items:center;gap:6px;padding:6px 11px;border:1px solid var(--border);border-radius:999px;background:var(--card);color:var(--text-2);font-size:12.5px}
.chip strong{color:var(--text);font-weight:650}
.storage{height:6px;border-radius:999px;background:var(--border);overflow:hidden;margin-top:10px;max-width:320px}
.storage i{display:block;height:100%;background:linear-gradient(90deg,#5e6ad2,#8b5cf6);border-radius:999px}
.crumbs{display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin:0 0 14px;color:var(--text-3);font-size:13.5px}
.crumbs a{color:var(--text-2);padding:3px 7px;border-radius:6px}
.crumbs a:hover{background:var(--card-hover);text-decoration:none;color:var(--text)}
.toolbar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:14px}
.toolbar form{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.toolbar input[type=search]{min-width:240px;border-radius:999px;padding-left:16px}
.spacer{flex:1}
.table-card{padding:6px;overflow-x:auto}
table{width:100%;border-collapse:collapse}
th,td{padding:10px 12px;border-bottom:1px solid var(--border);text-align:left;vertical-align:middle}
th{color:var(--text-3);font-weight:600;font-size:11.5px;text-transform:uppercase;letter-spacing:.06em}
tbody tr{transition:background .12s}
tbody tr:hover td{background:var(--card-hover)}
tbody tr:last-child td{border-bottom:0}
td.actions{white-space:nowrap;text-align:right}
.file-cell{display:flex;align-items:center;gap:12px;min-width:0}
.file-icon{display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;flex:none;border-radius:9px;background:var(--accent-soft);font-size:17px}
.file-name{font-weight:550;color:var(--text);overflow-wrap:anywhere}
.file-name:hover{color:var(--accent)}
.muted{color:var(--text-3);font-size:12.5px}
details.panel{border:1px solid var(--border);border-radius:var(--radius);background:var(--card);padding:16px 18px;margin-bottom:14px;box-shadow:var(--shadow)}
details.panel summary{cursor:pointer;font-weight:600;list-style:none}
details.panel summary::-webkit-details-marker{display:none}
.dropzone{margin-top:14px;border:1.5px dashed var(--border-strong);border-radius:var(--radius);padding:26px 18px;text-align:center;color:var(--text-2);transition:border-color .15s,background .15s}
.dropzone.over{border-color:var(--accent);background:var(--accent-soft)}
.dropzone strong{color:var(--text)}
progress{width:100%;height:8px;accent-color:var(--accent);border-radius:999px}
textarea.editor{width:100%;height:65vh;font-family:ui-monospace,"SF Mono",Consolas,monospace;font-size:13px;background:var(--bg)}
.center{max-width:420px;margin:7vh auto}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
h2{font-size:20px;font-weight:700;letter-spacing:-.01em;margin:0 0 14px}
h3{font-size:15px;font-weight:650}
hr{border:0;border-top:1px solid var(--border);margin:24px 0}
.grid-view{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:14px}
.grid-card{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);padding:18px;box-shadow:var(--shadow);display:flex;flex-direction:column;gap:8px;min-width:0}
.grid-card .file-icon{width:44px;height:44px;font-size:21px;border-radius:11px}
.grid-card .actions{margin-top:auto;display:flex;gap:6px;flex-wrap:wrap}
.modal-backdrop{position:fixed;inset:0;z-index:60;background:rgba(10,10,15,.45);backdrop-filter:blur(3px);display:none;align-items:center;justify-content:center;padding:20px}
.modal-backdrop.open{display:flex}
.modal{background:var(--card);border:1px solid var(--border);border-radius:16px;box-shadow:var(--shadow);padding:24px;width:min(420px,100%)}
.modal h3{margin:0 0 8px;font-size:16px}
.modal .row{justify-content:flex-end;margin-top:20px}
.empty{padding:44px 20px;text-align:center;color:var(--text-2)}
.empty .big{font-size:34px;margin-bottom:8px}
@media(max-width:640px){th.size,td.size,th.date,td.date{display:none}td.actions{white-space:normal}.hero h2{font-size:22px}.toolbar input[type=search]{min-width:0;flex:1}}

.hero-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:16px}
.segmented{display:inline-flex;border:1px solid var(--border-strong);border-radius:8px;overflow:hidden;background:var(--card)}
.segmented a,.segmented button{border:0;border-radius:0;background:transparent;padding:7px 12px;font:inherit;font-size:12.5px;color:var(--text-2);cursor:pointer}
.segmented a:hover{background:var(--card-hover);text-decoration:none}
.segmented .active{background:var(--accent-soft);color:var(--accent);font-weight:650}
.bulk-bar{position:sticky;bottom:16px;z-index:15;background:var(--card);border:1px solid var(--border);border-radius:12px;box-shadow:var(--shadow);padding:10px 14px;margin-top:14px}
.drag-overlay{position:fixed;inset:0;z-index:70;display:none;align-items:center;justify-content:center;background:rgba(94,106,210,.14);backdrop-filter:blur(2px);pointer-events:none}
.drag-overlay.open{display:flex}
.drag-overlay .box{border:2px dashed var(--accent);border-radius:16px;background:var(--card);padding:36px 48px;font-size:17px;font-weight:650;box-shadow:var(--shadow)}
.preview-frame{width:100%;height:62vh;border:1px solid var(--border);border-radius:10px;background:#fff}
.modal.wide{width:min(860px,100%)}
.palette-list{display:flex;flex-direction:column;gap:4px;margin-top:14px;max-height:46vh;overflow:auto}
.palette-list button{text-align:left;border:0;background:transparent;padding:10px 12px;border-radius:8px;font:inherit;color:var(--text);cursor:pointer}
.palette-list button:hover{background:var(--card-hover)}
.kbd{font:11px ui-monospace,monospace;border:1px solid var(--border-strong);border-bottom-width:2px;border-radius:5px;padding:1px 5px;color:var(--text-2);background:var(--card)}

.readme-card{margin:18px 0}
.readme-card .readme-head{display:flex;align-items:center;gap:8px;font-weight:650;margin-bottom:14px}
.readme{line-height:1.65;overflow-wrap:anywhere}
.readme h1{font-size:26px;margin:.4em 0 .5em;letter-spacing:-.02em}
.readme h2{font-size:20px;margin:1em 0 .45em;padding-bottom:.3em;border-bottom:1px solid var(--border)}
.readme h3{font-size:16px;margin:1em 0 .4em}
.readme p{margin:.65em 0}
.readme img{max-width:100%;height:auto;border-radius:8px;vertical-align:middle}
.readme a{color:var(--accent)}
.readme ul,.readme ol{padding-left:1.5em;margin:.6em 0}
.readme li{margin:.3em 0}
.readme li.task{list-style:none;margin-left:-1.4em}
.readme blockquote{border-left:3px solid var(--accent);margin:.8em 0;padding:4px 16px;color:var(--text-2);background:var(--accent-soft);border-radius:0 8px 8px 0}
.readme code{font-family:ui-monospace,Consolas,monospace;font-size:.88em;background:var(--card-hover);padding:2px 6px;border-radius:6px}
.readme pre{overflow:auto;background:var(--bg);border:1px solid var(--border);padding:14px;border-radius:10px}
.readme pre code{background:transparent;padding:0}
.readme hr{border:0;border-top:1px solid var(--border);margin:20px 0}
.readme .md-table{overflow-x:auto}
.readme table{width:100%}
.readme table.layout{border-collapse:collapse}
.readme table.layout td,.readme table.layout th{border:0;padding:6px 10px}
@media(max-width:700px){.readme table.layout,.readme table.layout tr,.readme table.layout td{display:block;width:auto!important}}

</style>
<script nonce="<?= h($NONCE) ?>">
(function(){try{var t=localStorage.getItem('sf-theme');if(t){document.documentElement.dataset.theme=t;}
else if(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches){document.documentElement.dataset.theme='dark';}}catch(e){}})();
</script>
</head>
<body>
<div class="wrap">
<header class="top">
  <h1><span class="logo">N</span><?= h($config['title']) ?></h1>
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
      <input id="title" type="text" name="title" value="NeonIndex" style="width:100%">
      <label for="password">Admin password (8+ characters)</label>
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
      <label for="readme_position">README.md display</label>
      <select id="readme_position" name="readme_position">
        <option value="bottom" <?= ($config['readme_position'] ?? 'bottom') === 'bottom' ? 'selected' : '' ?>>Bottom of listing (original NeonIndex)</option>
        <option value="top" <?= ($config['readme_position'] ?? '') === 'top' ? 'selected' : '' ?>>Top of listing</option>
        <option value="none" <?= ($config['readme_position'] ?? '') === 'none' ? 'selected' : '' ?>>Hidden</option>
      </select>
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
      <label for="new">New password (8+ characters)</label>
      <input id="new" type="password" name="new" required autocomplete="new-password" style="width:100%">
      <label for="confirm2">Confirm new password</label>
      <input id="confirm2" type="password" name="confirm" required autocomplete="new-password" style="width:100%">
      <p><button class="btn primary" type="submit">Change password</button></p>
    </form>
    <p class="muted">NeonIndex <?= h(SF_VERSION) ?> · PHP <?= h(PHP_VERSION) ?> ·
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
  <?php
    $totalBytes = 0;
    foreach ($entries as $e) { $totalBytes += (int)($e['size'] ?? 0); }
  ?>
  <?php if ($readme !== null && ($config['readme_position'] ?? 'bottom') === 'top'): ?>
  <section class="card readme-card">
    <div class="readme-head">📄 <?= h($readme[0]) ?></div>
    <div class="readme"><?= $readme[1] ?></div>
  </section>
  <?php endif; ?>

  <div class="hero">
    <div>
      <h2><?= h($dirRel === '' ? 'Files' : basename($dirRel)) ?></h2>
      <?php $hasFolders = false; foreach ($entries as $e) { if ($e['dir']) { $hasFolders = true; break; } } ?>
      <div class="sub"><?= count($entries) ?> item<?= count($entries) === 1 ? '' : 's' ?><?= $hasFolders ? '' : ' · ' . h(humanSize($totalBytes)) ?><?= $search !== '' ? ' · search results' : '' ?></div>
    </div>
    <?php if (isAdmin()): ?>
    <div class="hero-actions" style="flex-basis:100%">
      <button class="btn primary" type="button" id="heroUpload">⬆ Upload files</button>
      <button class="btn" type="button" id="heroNewFolder">New folder</button>
      <button class="btn" type="button" id="heroNewFile">New file</button>
      <span class="muted" style="align-self:center"><span class="kbd">Ctrl</span> + <span class="kbd">K</span> quick actions · <span class="kbd">/</span> search</span>
    </div>
    <?php endif; ?>
    <div class="chips">
      <span class="chip"><?= !empty($config['public_browse']) ? 'Public read-only on' : 'Private' ?></span>
      <?php if (isAdmin()): ?><span class="chip"><strong>Admin</strong></span><?php endif; ?>
    </div>
  </div>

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
  </nav>

  <div class="toolbar">
    <form method="get">
      <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
      <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search this folder and below">
      <button class="btn" type="submit">Search</button>
      <?php if ($search !== ''): ?><a class="btn" href="<?= h(urlFor(array('dir' => $dirRel))) ?>">Clear</a><?php endif; ?>
    </form>
    <span class="spacer"></span>
    <button class="btn small" type="button" id="viewToggle">Grid view</button>
    <span class="segmented" role="group" aria-label="Sort">
    <?php foreach (array('name', 'size', 'date') as $option): ?>
      <a class="<?= $sort === $option ? 'active' : '' ?>" href="<?= h(urlFor(array('dir' => $dirRel, 'q' => $search, 'sort' => $option))) ?>"><?= h(ucfirst($option)) ?></a>
    <?php endforeach; ?>
    </span>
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
    <div class="dropzone" id="dropZone">
      <strong>Drag and drop files here</strong><br>
      <span class="muted">or choose files below. Large files upload in 2 MB chunks.</span>
    </div>
    <div class="row" style="margin-top:14px">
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

  <details class="panel" id="newPanel">
    <summary>New folder / file</summary>
    <div class="row" style="margin-top:10px">
      <form method="post" class="row">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="mkdir">
        <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
        <input type="text" name="name" id="newFolderName" required placeholder="Folder name">
        <button class="btn" type="submit">Create folder</button>
      </form>
      <form method="post" class="row">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_file">
        <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
        <input type="text" name="name" id="newFileName" required placeholder="file.txt">
        <button class="btn" type="submit">Create file</button>
      </form>
    </div>
  </details>
  <?php endif; ?>

  <form method="post" id="bulkForm">
    <?= csrfField() ?>
    <input type="hidden" name="dir" value="<?= h($dirRel) ?>">
    <div class="card table-card" id="tableCard">
    <table>
      <thead><tr>
        <?php if (isAdmin()): ?><th style="width:36px"><input type="checkbox" id="selectAll" aria-label="Select all"></th><?php endif; ?>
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
            <div class="file-cell">
            <span class="file-icon"><?= iconFor($entry) ?></span>
            <span>
            <?php if ($entry['dir']): ?>
              <a class="file-name" href="<?= h(urlFor(array('dir' => $entry['rel']))) ?>"><?= h($entry['name']) ?></a>
            <?php else: ?>
              <?php if (isPreviewable($entry['name'])): ?>
              <a class="file-name" data-preview="<?= h(urlFor(array('action' => 'preview', 'path' => $entry['rel']))) ?>" data-download="<?= h(urlFor(array('action' => 'download', 'path' => $entry['rel']))) ?>" data-name="<?= h($entry['name']) ?>" href="<?= h(urlFor(array('action' => 'preview', 'path' => $entry['rel']))) ?>"><?= h($entry['name']) ?></a>
            <?php else: ?>
              <a class="file-name" title="Download <?= h($entry['name']) ?>" href="<?= h(urlFor(array('action' => 'download', 'path' => $entry['rel']))) ?>"><?= h($entry['name']) ?></a>
            <?php endif; ?>
            <?php endif; ?>
            <?php if ($entry['link']): ?><span class="muted">(link)</span><?php endif; ?>
            <?php if ($entry['dir']): ?><div class="muted"><?= folderCount(existingAbs($entry['rel']) ?: $dirAbs) ?> item(s)</div><?php endif; ?>
            <?php if ($search !== ''): ?><div class="muted"><?= h(parentRel($entry['rel']) ?: '/') ?></div><?php endif; ?>
            </span>
            </div>
          </td>
          <td class="size muted"><?= $entry['dir'] ? '—' : h(humanSize($entry['size'])) ?></td>
          <td class="date muted" title="<?= $entry['mtime'] ? h(date('Y-m-d H:i', $entry['mtime'])) : '' ?>"><?= h(relativeTime($entry['mtime'])) ?></td>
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
        <tr><td colspan="5"><div class="empty"><div class="big">📂</div>
          <?= $search !== '' ? 'Nothing matches that search.' : 'This folder is empty.' ?>
          <?php if (isAdmin() && $search === ''): ?>
            <div style="margin-top:14px"><button class="btn primary" type="button" data-open-upload>Upload your first file</button></div>
          <?php endif; ?>
        </div></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
    </div>

    <div class="grid-view" id="gridView" hidden>
      <?php foreach ($entries as $entry): ?>
        <div class="grid-card">
          <span class="file-icon"><?= iconFor($entry) ?></span>
          <?php if ($entry['dir']): ?>
            <a class="file-name" href="<?= h(urlFor(array('dir' => $entry['rel']))) ?>"><?= h($entry['name']) ?></a>
          <?php else: ?>
            <?php if (isPreviewable($entry['name'])): ?>
              <a class="file-name" data-preview="<?= h(urlFor(array('action' => 'preview', 'path' => $entry['rel']))) ?>" data-download="<?= h(urlFor(array('action' => 'download', 'path' => $entry['rel']))) ?>" data-name="<?= h($entry['name']) ?>" href="<?= h(urlFor(array('action' => 'preview', 'path' => $entry['rel']))) ?>"><?= h($entry['name']) ?></a>
            <?php else: ?>
              <a class="file-name" title="Download <?= h($entry['name']) ?>" href="<?= h(urlFor(array('action' => 'download', 'path' => $entry['rel']))) ?>"><?= h($entry['name']) ?></a>
            <?php endif; ?>
          <?php endif; ?>
          <span class="muted"><?= $entry['dir'] ? 'Folder' : h(humanSize($entry['size'])) ?> · <?= h(relativeTime($entry['mtime'])) ?></span>
          <span class="actions">
            <?php if (!$entry['dir']): ?>
              <a class="btn small" href="<?= h(urlFor(array('action' => 'download', 'path' => $entry['rel']))) ?>">Download</a>
            <?php elseif ($zipAvailable): ?>
              <a class="btn small" href="<?= h(urlFor(array('action' => 'zip', 'path' => $entry['rel']))) ?>">ZIP</a>
            <?php endif; ?>
            <?php if (isAdmin()): ?>
              <button class="btn small" type="button" data-rename="<?= h($entry['rel']) ?>" data-name="<?= h($entry['name']) ?>">Rename</button>
            <?php endif; ?>
          </span>
        </div>
      <?php endforeach; ?>
    </div>
    <input type="hidden" name="path" value="">
    <input type="hidden" name="action" id="bulkAction" value="">
    <?php if (isAdmin() && $entries): ?>
      <div class="toolbar bulk-bar">
        <span class="muted" id="selectedCount">Selected: 0</span>
        <button class="btn danger" type="button" id="bulkDelete">Delete</button>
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


<div class="modal-backdrop" id="modalBackdrop" role="dialog" aria-modal="true">
  <div class="modal">
    <h3 id="modalTitle">Rename</h3>
    <p class="muted" id="modalText"></p>
    <input type="text" id="modalInput" style="width:100%">
    <div class="row">
      <button class="btn" type="button" id="modalCancel">Cancel</button>
      <button class="btn primary" type="button" id="modalOk">Save</button>
    </div>
  </div>
</div>

<div class="modal-backdrop" id="previewBackdrop" role="dialog" aria-modal="true">
  <div class="modal wide">
    <h3 id="previewTitle">Preview</h3>
    <iframe class="preview-frame" id="previewFrame" title="File preview"></iframe>
    <div class="row">
      <a class="btn" id="previewDownload" href="#">Download</a>
      <button class="btn primary" type="button" id="previewClose">Close</button>
    </div>
  </div>
</div>
<div class="modal-backdrop" id="paletteBackdrop" role="dialog" aria-modal="true">
  <div class="modal">
    <h3>Quick actions</h3>
    <input type="text" id="paletteInput" placeholder="Type to filter actions and files" style="width:100%">
    <div class="palette-list" id="paletteList"></div>
  </div>
</div>
<div class="drag-overlay" id="dragOverlay"><div class="box">Drop files to upload</div></div>
  <?php if ($readme !== null && ($config['readme_position'] ?? 'bottom') === 'bottom'): ?>
  <section class="card readme-card">
    <div class="readme-head">📄 <?= h($readme[0]) ?></div>
    <div class="readme"><?= $readme[1] ?></div>
  </section>
  <?php endif; ?>

<p class="muted" style="margin-top:24px">NeonIndex <?= h(SF_VERSION) ?></p>
</div>

<script nonce="<?= h($NONCE) ?>">
(function () {
  var toggle = document.getElementById('themeToggle');
  toggle.addEventListener('click', function () {
    var next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = next;
    try { localStorage.setItem('sf-theme', next); } catch (e) {}
  });

  var flash = document.querySelector('.flash');
  if (flash) setTimeout(function () { flash.classList.add('hide'); }, 4200);

  var backdrop = document.getElementById('modalBackdrop');
  var modalTitle = document.getElementById('modalTitle');
  var modalText = document.getElementById('modalText');
  var modalInput = document.getElementById('modalInput');
  var modalOk = document.getElementById('modalOk');
  var modalAction = null;
  function openModal(title, text, value, okLabel, danger, action) {
    modalTitle.textContent = title;
    modalText.textContent = text;
    modalInput.value = value || '';
    modalInput.style.display = value === null ? 'none' : '';
    modalOk.textContent = okLabel;
    modalOk.className = 'btn ' + (danger ? 'danger' : 'primary');
    modalAction = action;
    backdrop.classList.add('open');
    if (value !== null) { modalInput.focus(); modalInput.select(); }
  }
  function closeModal() { backdrop.classList.remove('open'); modalAction = null; }
  document.getElementById('modalCancel').addEventListener('click', closeModal);
  backdrop.addEventListener('click', function (e) { if (e.target === backdrop) closeModal(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeModal();
    if (e.key === 'Enter' && backdrop.classList.contains('open') && modalAction) modalOk.click();
    if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) {
      var search = document.querySelector('input[type=search]');
      if (search) { e.preventDefault(); search.focus(); }
    }
  });
  modalOk.addEventListener('click', function () {
    if (modalAction) modalAction(modalInput.value.trim());
    closeModal();
  });

  document.querySelectorAll('[data-rename]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      openModal('Rename', 'Enter a new name for this item.', btn.dataset.name, 'Rename', false, function (name) {
        if (!name || name === btn.dataset.name) return;
        document.getElementById('renamePath').value = btn.dataset.rename;
        document.getElementById('renameName').value = name;
        document.getElementById('renameForm').submit();
      });
    });
  });

  var selectAll = document.getElementById('selectAll');
  var selectedCount = document.getElementById('selectedCount');
  function refreshSelected() {
    var boxes = document.querySelectorAll('input[name="items[]"]');
    var checked = document.querySelectorAll('input[name="items[]"]:checked');
    if (selectedCount) selectedCount.textContent = 'Selected: ' + checked.length;
    if (selectAll) selectAll.checked = boxes.length > 0 && checked.length === boxes.length;
  }
  if (selectAll) {
    selectAll.addEventListener('change', function () {
      document.querySelectorAll('input[name="items[]"]').forEach(function (box) {
        box.checked = selectAll.checked;
      });
      refreshSelected();
    });
    document.querySelectorAll('input[name="items[]"]').forEach(function (box) {
      box.addEventListener('change', refreshSelected);
    });
    refreshSelected();
  }

  var viewToggle = document.getElementById('viewToggle');
  var gridView = document.getElementById('gridView');
  var tableCard = document.getElementById('tableCard');
  function setView(grid) {
    if (!gridView || !tableCard) return;
    gridView.hidden = !grid;
    tableCard.hidden = grid;
    viewToggle.textContent = grid ? 'List view' : 'Grid view';
    try { localStorage.setItem('sf-view', grid ? 'grid' : 'list'); } catch (e) {}
  }
  if (viewToggle) {
    var savedView = 'list';
    try { savedView = localStorage.getItem('sf-view') || 'list'; } catch (e) {}
    setView(savedView === 'grid');
    viewToggle.addEventListener('click', function () { setView(gridView.hidden); });
  }

  document.querySelectorAll('[data-single]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var form = document.getElementById('bulkForm');
      var submitSingle = function () {
        form.querySelector('[name=path]').value = btn.dataset.path;
        document.getElementById('bulkAction').value = btn.dataset.single;
        form.submit();
      };
      if (btn.dataset.single === 'delete') {
        openModal('Delete item', 'Delete "' + btn.dataset.name + '"? This cannot be undone.', null, 'Delete', true, submitSingle);
        return;
      }
      submitSingle();
    });
  });

  var bulkDelete = document.getElementById('bulkDelete');
  if (bulkDelete) {
    bulkDelete.addEventListener('click', function () {
      var checked = document.querySelectorAll('input[name="items[]"]:checked');
      if (!checked.length) { alert('Select at least one item.'); return; }
      openModal('Delete items', 'Delete ' + checked.length + ' selected item(s)? This cannot be undone.', null, 'Delete', true, function () {
        document.getElementById('bulkAction').value = 'delete';
        document.getElementById('bulkForm').submit();
      });
    });
  }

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


  function openUploadPanel() {
    var panel = document.getElementById('uploadPanel');
    if (panel) { panel.open = true; panel.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
  }
  var heroUpload = document.getElementById('heroUpload');
  if (heroUpload) heroUpload.addEventListener('click', openUploadPanel);
  document.querySelectorAll('[data-open-upload]').forEach(function (btn) {
    btn.addEventListener('click', openUploadPanel);
  });
  function openNewPanel(inputId) {
    var panel = document.getElementById('newPanel');
    if (panel) {
      panel.open = true;
      panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      var input = document.getElementById(inputId);
      if (input) setTimeout(function () { input.focus(); }, 250);
    }
  }
  var heroNewFolder = document.getElementById('heroNewFolder');
  if (heroNewFolder) heroNewFolder.addEventListener('click', function () { openNewPanel('newFolderName'); });
  var heroNewFile = document.getElementById('heroNewFile');
  if (heroNewFile) heroNewFile.addEventListener('click', function () { openNewPanel('newFileName'); });

  // Preview modal
  var previewBackdrop = document.getElementById('previewBackdrop');
  var previewFrame = document.getElementById('previewFrame');
  document.querySelectorAll('[data-preview]').forEach(function (link) {
    link.addEventListener('click', function (e) {
      if (e.metaKey || e.ctrlKey || e.shiftKey) return;
      e.preventDefault();
      document.getElementById('previewTitle').textContent = link.dataset.name;
      document.getElementById('previewDownload').href = link.dataset.download;
      previewFrame.src = link.dataset.preview;
      previewBackdrop.classList.add('open');
    });
  });
  function closePreview() {
    previewBackdrop.classList.remove('open');
    previewFrame.src = 'about:blank';
  }
  document.getElementById('previewClose').addEventListener('click', closePreview);
  previewBackdrop.addEventListener('click', function (e) { if (e.target === previewBackdrop) closePreview(); });

  // Drag anywhere to upload (admin only: upload panel exists)
  var dragOverlay = document.getElementById('dragOverlay');
  var dragDepth = 0;
  if (document.getElementById('uploadPanel')) {
    window.addEventListener('dragenter', function (e) {
      e.preventDefault();
      dragDepth++;
      dragOverlay.classList.add('open');
    });
    window.addEventListener('dragleave', function (e) {
      e.preventDefault();
      dragDepth = Math.max(0, dragDepth - 1);
      if (!dragDepth) dragOverlay.classList.remove('open');
    });
    window.addEventListener('dragover', function (e) { e.preventDefault(); });
    window.addEventListener('drop', function (e) {
      e.preventDefault();
      dragDepth = 0;
      dragOverlay.classList.remove('open');
      var input = document.getElementById('chunkFiles');
      if (input && e.dataTransfer && e.dataTransfer.files.length) {
        input.files = e.dataTransfer.files;
        openUploadPanel();
        document.getElementById('uploadStatus').textContent =
          e.dataTransfer.files.length + ' file(s) ready. Click Upload.';
      }
    });
  }

  // Command palette (Ctrl/Cmd+K)
  var paletteBackdrop = document.getElementById('paletteBackdrop');
  var paletteInput = document.getElementById('paletteInput');
  var paletteList = document.getElementById('paletteList');
  var paletteItems = [];
  if (document.getElementById('uploadPanel')) {
    paletteItems.push({ label: 'Upload files', run: openUploadPanel });
    paletteItems.push({ label: 'New folder', run: function () { openNewPanel('newFolderName'); } });
    paletteItems.push({ label: 'New file', run: function () { openNewPanel('newFileName'); } });
    paletteItems.push({ label: 'Settings', run: function () { window.location = window.location.pathname + '?settings=1'; } });
  }
  paletteItems.push({ label: 'Toggle theme', run: function () { document.getElementById('themeToggle').click(); } });
  paletteItems.push({ label: 'Go to root folder', run: function () { window.location = window.location.pathname; } });
  document.querySelectorAll('.file-name').forEach(function (link) {
    paletteItems.push({ label: 'Open ' + link.textContent.trim(), run: function () { link.click(); } });
  });
  function renderPalette(filter) {
    paletteList.innerHTML = '';
    paletteItems.filter(function (item) {
      return item.label.toLowerCase().indexOf(filter.toLowerCase()) !== -1;
    }).slice(0, 12).forEach(function (item) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.textContent = item.label;
      btn.addEventListener('click', function () {
        paletteBackdrop.classList.remove('open');
        item.run();
      });
      paletteList.appendChild(btn);
    });
  }
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      paletteBackdrop.classList.add('open');
      paletteInput.value = '';
      renderPalette('');
      paletteInput.focus();
    }
    if (e.key === 'Escape') {
      paletteBackdrop.classList.remove('open');
      closePreview();
    }
  });
  paletteInput.addEventListener('input', function () { renderPalette(paletteInput.value); });
  paletteBackdrop.addEventListener('click', function (e) {
    if (e.target === paletteBackdrop) paletteBackdrop.classList.remove('open');
  });

  // Loading state on form submits
  document.querySelectorAll('form').forEach(function (form) {
    form.addEventListener('submit', function () {
      var btn = form.querySelector('button[type=submit].primary, button.primary');
      if (btn && !btn.disabled) {
        btn.disabled = true;
        btn.dataset.label = btn.textContent;
        btn.textContent = 'Working…';
        setTimeout(function () {
          btn.disabled = false;
          btn.textContent = btn.dataset.label;
        }, 8000);
      }
    });
  });

  var startBtn = document.getElementById('startUpload');
  var dropZone = document.getElementById('dropZone');
  var chunkInput = document.getElementById('chunkFiles');
  if (dropZone && chunkInput) {
    ['dragenter', 'dragover'].forEach(function (eventName) {
      dropZone.addEventListener(eventName, function (e) {
        e.preventDefault();
        dropZone.classList.add('over');
      });
    });
    ['dragleave', 'drop'].forEach(function (eventName) {
      dropZone.addEventListener(eventName, function (e) {
        e.preventDefault();
        dropZone.classList.remove('over');
      });
    });
    dropZone.addEventListener('drop', function (e) {
      if (e.dataTransfer && e.dataTransfer.files.length) {
        chunkInput.files = e.dataTransfer.files;
        document.getElementById('uploadStatus').textContent =
          e.dataTransfer.files.length + ' file(s) ready. Click Upload.';
      }
    });
    dropZone.addEventListener('click', function () { chunkInput.click(); });
  }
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
