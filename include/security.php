<?php
/**
 * MyEvent - Security helpers
 * --------------------------
 * Loaded by config.php. Provides output escaping, CSRF protection,
 * access-control guards, safe image uploads and flash messages.
 */

/* ------------------------------------------------------------------ */
/* Output escaping                                                     */
/* ------------------------------------------------------------------ */

/** Escape a value for safe output in HTML text or attributes. */
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Render a notification message safely.
 * Messages are stored as plain text that may contain <strong> markers.
 * Everything is escaped, then only the exact <strong>/</strong> tags are restored.
 */
function render_message(?string $message): string
{
    $safe = e($message);
    $safe = str_replace(['&lt;strong&gt;', '&lt;/strong&gt;'], ['<strong>', '</strong>'], $safe);
    return nl2br($safe);
}

/** Escape a value for use inside a JavaScript string literal. */
function js($value): string
{
    return json_encode((string) $value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
}

/* ------------------------------------------------------------------ */
/* CSRF protection                                                     */
/* ------------------------------------------------------------------ */

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Hidden input to place inside every POST form. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Reject any POST request without a valid CSRF token.
 * Called automatically from config.php for every POST request.
 */
function csrf_verify(): void
{
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        http_response_code(403);
        render_error_page(
            __('Session expired'),
            __('Your form session has expired or the request could not be verified. Please go back, refresh the page and try again.')
        );
    }
}

/* ------------------------------------------------------------------ */
/* Authentication & authorisation guards                               */
/* ------------------------------------------------------------------ */

function is_logged_in(): bool
{
    return !empty($_SESSION['loggedin']) && isset($_SESSION['user_id']);
}

function is_admin(): bool
{
    return is_logged_in() && ($_SESSION['role'] ?? '') === 'Admin';
}

function current_user_id(): ?int
{
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}

/** Redirect to the login page unless a user is logged in; they come back here afterwards. */
function require_login(): void
{
    if (!is_logged_in()) {
        remember_current_page();
        redirect('auth/login.php');
    }
}

/**
 * A page inside the app to return to after logging in, or null when $path is not one.
 * Only plain relative paths such as "event_detail.php?id=4" pass, so the value can never
 * send someone to another site ("//evil.test", "https://...") or back to the sign-in pages.
 */
function safe_return_path(?string $path): ?string
{
    $path = trim((string) $path);
    if (!preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*\.php(\?[A-Za-z0-9_=&%.\-]*)?$#', $path)
        || str_starts_with($path, 'auth/')) {
        return null;
    }
    return $path;
}

/** Remember $path (see safe_return_path) as the page to open after logging in. */
function remember_return_path(?string $path): void
{
    if ($path = safe_return_path($path)) {
        $_SESSION['after_login'] = $path;
    }
}

/** Remember the page being requested now (GET only), relative to the app root. */
function remember_current_page(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    $base = (string) parse_url(BASE_URL, PHP_URL_PATH);
    $uri  = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if ($base !== '' && str_starts_with($uri, $base)) {
        remember_return_path(substr($uri, strlen($base)));
    }
}

/** Allow only administrators. */
function require_admin(): void
{
    require_login();
    if (!is_admin()) {
        http_response_code(403);
        render_error_page(__('Access denied'), __('You do not have permission to view this page.'));
    }
}

/** Only accept POST requests (state-changing endpoints). */
function require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        render_error_page(__('Method not allowed'), __('This action must be submitted from a form.'));
    }
}

/** End the current session completely (data, cookie and ID). */
function end_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000, 'path' => $p['path'], 'domain' => $p['domain'],
            'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}

/**
 * Sign $user in: new session ID (prevents fixation) and fresh session data.
 * $user needs user_id, name, email, role and locale. Returns the page to land on: the page
 * they were trying to open before logging in, otherwise their dashboard.
 */
function login_start_session(mysqli $conn, array $user): string
{
    $next = safe_return_path($_SESSION['after_login'] ?? null);
    session_regenerate_id(true);
    $_SESSION = [
        'loggedin'      => true,
        'user_id'       => (int) $user['user_id'],
        'id'            => (int) $user['user_id'], // legacy key still read by some pages
        'email'         => $user['email'],
        'name'          => $user['name'],
        'role'          => trim($user['role']),
        'last_activity' => time(),
        // The account's language wins; an account without one adopts the language in use now.
        'locale'        => isset(LOCALES[$user['locale'] ?? '']) ? $user['locale'] : current_locale(),
    ];
    if (($user['locale'] ?? null) !== $_SESSION['locale']) {
        $up = $conn->prepare('UPDATE users SET locale = ? WHERE user_id = ?');
        $up->bind_param('si', $_SESSION['locale'], $_SESSION['user_id']);
        $up->execute();
        $up->close();
    }
    return $next ?? ($_SESSION['role'] === 'Admin' ? 'admin/index.php' : 'users/dashboard.php');
}

/** Log out and send to the login page, e.g. when the signed-in account no longer exists. */
function force_logout(?string $message = null): void
{
    $message ??= __('Please log in again.');
    end_session();
    session_start();
    flash('info', $message);
    redirect('auth/login.php');
}

/** Redirect to a path relative to the application root and stop. */
function redirect(string $path): void
{
    header('Location: ' . BASE_URL . ltrim($path, '/'));
    exit;
}

/* ------------------------------------------------------------------ */
/* Flash messages                                                      */
/* ------------------------------------------------------------------ */

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** Returns and clears pending flash messages. */
function get_flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

/* ------------------------------------------------------------------ */
/* Safe image uploads                                                  */
/* ------------------------------------------------------------------ */

const ALLOWED_IMAGE_TYPES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
];

/**
 * Validate and store an uploaded image.
 *
 * The file type is detected from the file contents (not the name or the
 * browser-supplied MIME), the image must be decodable, and the stored
 * name is random with an extension derived from the detected type.
 *
 * @param array|null $file      Entry from $_FILES
 * @param string     $subdir    Directory relative to PUBLIC_PATH (e.g. POSTER_DIR)
 * @param string     $prefix    File name prefix
 * @param int        $maxBytes  Maximum size in bytes
 * @return array{0: ?string, 1: ?string} [stored file name, error message]
 *         Both null when no file was submitted.
 */
function upload_image(?array $file, string $subdir, string $prefix = 'img', int $maxBytes = 5 * 1024 * 1024): array
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return [null, __('The file could not be uploaded. Please try again.')];
    }
    if ($file['size'] > $maxBytes) {
        return [null, __('The image must be smaller than {n} MB.', ['n' => round($maxBytes / 1048576)])];
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return [null, __('Invalid upload.')];
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(ALLOWED_IMAGE_TYPES[$mime]) || @getimagesize($file['tmp_name']) === false) {
        return [null, __('Only JPG, PNG, GIF or WEBP images are allowed.')];
    }

    $dir = PUBLIC_PATH . '/' . trim($subdir, '/');
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        return [null, __('Upload folder is not available.')];
    }

    $name = $prefix . '_' . bin2hex(random_bytes(12)) . '.' . ALLOWED_IMAGE_TYPES[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        return [null, __('The file could not be saved.')];
    }
    return [$name, null];
}

/** Delete a previously uploaded file, guarding against path traversal. */
function delete_upload(?string $name, string $subdir): void
{
    if (!$name || basename($name) !== $name) {
        return;
    }
    $path = PUBLIC_PATH . '/' . trim($subdir, '/') . '/' . $name;
    if (is_file($path)) {
        @unlink($path);
    }
}

/* ------------------------------------------------------------------ */
/* Login throttling                                                    */
/* ------------------------------------------------------------------ */

const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_WINDOW_MINUTES = 15;

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/** True when this email or IP has too many recent failed logins. */
function login_is_throttled(mysqli $conn, string $email): bool
{
    $stmt = $conn->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE (email = ? OR ip_address = ?)
           AND attempted_at > (NOW() - INTERVAL ' . LOGIN_WINDOW_MINUTES . ' MINUTE)'
    );
    $ip = client_ip();
    $stmt->bind_param('ss', $email, $ip);
    $stmt->execute();
    $stmt->bind_result($count);
    $stmt->fetch();
    $stmt->close();
    return $count >= LOGIN_MAX_ATTEMPTS;
}

function login_record_failure(mysqli $conn, string $email): void
{
    $stmt = $conn->prepare('INSERT INTO login_attempts (email, ip_address) VALUES (?, ?)');
    $ip = client_ip();
    $stmt->bind_param('ss', $email, $ip);
    $stmt->execute();
    $stmt->close();
}

function login_clear_failures(mysqli $conn, string $email): void
{
    $stmt = $conn->prepare('DELETE FROM login_attempts WHERE email = ? OR attempted_at < (NOW() - INTERVAL 1 DAY)');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $stmt->close();
}

/* ------------------------------------------------------------------ */
/* Error page                                                          */
/* ------------------------------------------------------------------ */

/**
 * Show a minimal, self-contained error page and stop.
 * It uses the app's colours and follows the light/dark choice (stored theme, else the system setting).
 */
function render_error_page(string $title, string $message): void
{
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    $home = defined('BASE_URL') ? BASE_URL : '/';
    // "Go back" is a real link to the previous page on this site (CSP blocks javascript: links).
    $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $refHost = (string) parse_url($back, PHP_URL_HOST) . (($p = parse_url($back, PHP_URL_PORT)) ? ':' . $p : '');
    $sameSite = $back !== '' && $host !== '' && strcasecmp($refHost, $host) === 0
        && in_array(parse_url($back, PHP_URL_SCHEME), ['http', 'https'], true)
        && $back !== ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . $host . ($_SERVER['REQUEST_URI'] ?? ''));
    $nonce = defined('CSP_NONCE') ? ' nonce="' . e(CSP_NONCE) . '"' : '';
    $light = '--paper:#f4f6fb;--surface:#fff;--ink:#10162f;--text:#4a5372;--line:#e3e7f0;--red:#d93a2f;--primary:#2b44e0;--on-primary:#fff;--ghost:#eef1ff;--ghost-text:#2b44e0';
    $dark  = '--paper:#0b0f1e;--surface:#131a2e;--ink:#eef1fb;--text:#c9cfe2;--line:#253050;--red:#ff8e85;--primary:#4357ea;--on-primary:#fff;--ghost:#1c2350;--ghost-text:#b0b9ff';
    echo '<!DOCTYPE html><html lang="' . e(function_exists('html_lang') ? html_lang() : 'en') . '"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark">'
        . '<title>' . e($title) . ' | ' . e(defined('APP_NAME') ? APP_NAME : 'MyEvent') . '</title>'
        . '<script' . $nonce . '>try{var t=localStorage.getItem("myevent-theme");if(t==="light"||t==="dark")document.documentElement.setAttribute("data-theme",t)}catch(e){}</script>'
        . '<style>:root{' . $light . ';color-scheme:light}:root[data-theme="dark"]{' . $dark . ';color-scheme:dark}'
        . '@media (prefers-color-scheme:dark){:root:not([data-theme="light"]){' . $dark . ';color-scheme:dark}}'
        . 'body{font-family:Geist,system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--paper);color:var(--text);display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px;box-sizing:border-box}'
        . '.card{background:var(--surface);padding:40px;border-radius:16px;border:1px solid var(--line);border-top:4px solid var(--red);max-width:440px;text-align:center;box-shadow:0 14px 36px -16px rgba(0,0,0,.35)}'
        . 'h1{font-size:1.4rem;margin:0 0 12px;color:var(--ink)}p{line-height:1.6;margin:0}'
        . '.actions{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin-top:24px}'
        . 'a{display:inline-block;padding:10px 22px;border-radius:10px;text-decoration:none;font-weight:600;background:var(--ghost);color:var(--ghost-text)}'
        . 'a.primary{background:var(--primary);color:var(--on-primary)}a:focus-visible{outline:3px solid var(--ghost-text);outline-offset:2px}</style>'
        . '</head><body><main class="card"><h1>' . e($title) . '</h1><p>' . e($message) . '</p><div class="actions">'
        . ($sameSite ? '<a href="' . e($back) . '">' . e(__('Go back')) . '</a>' : '')
        . '<a class="primary" href="' . e($home) . '">' . e(__('Home')) . '</a></div></main></body></html>';
    exit;
}
/* ------------------------------------------------------------------ */
/* CSV export helpers                                                  */
/* ------------------------------------------------------------------ */

/** Safe file name for Content-Disposition (no quotes, slashes or newlines). */
function safe_filename(string $name, string $ext = 'csv'): string
{
    $name = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $name);
    $name = trim($name, '_') ?: 'export';
    return substr($name, 0, 80) . '.' . $ext;
}

/** Prevent CSV/formula injection when the file is opened in Excel. */
function csv_row(array $row): array
{
    return array_map(static function ($v) {
        $v = (string) ($v ?? '');
        return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
    }, array_values($row));
}
