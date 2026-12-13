<?php
/**
 * includes/bootstrap.php
 * Loaded first by every staff page. One place for: the session, the database,
 * the login check, CSRF, flash messages, shop rules and small helpers.
 */
const APP_DEBUG = false;   // set to true on your own computer to see error details

date_default_timezone_set('Asia/Manila');
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../database/connection.php';   // creates $pdo

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec("SET time_zone = '+08:00'");   // PHP and MySQL must agree on what "today" is

const STAFF_ROLES = ['staff', 'admin', 'superadmin'];
const ADMIN_ROLES = ['admin', 'superadmin'];

// A friendly error page instead of a raw PHP error
set_exception_handler(function (Throwable $ex) {
    error_log((string)$ex);
    http_response_code(500);
    echo '<!doctype html><meta charset="utf-8"><title>Something went wrong</title>'
       . '<body style="font-family:sans-serif;max-width:520px;margin:15vh auto;padding:0 20px;color:#1B1528">'
       . '<h1>Something went wrong</h1><p>The page could not be loaded. Nothing was lost. '
       . 'Please go back and try again.</p>'
       . (APP_DEBUG ? '<pre style="white-space:pre-wrap">' . htmlspecialchars($ex->getMessage()) . '</pre>' : '')
       . '</body>';
    exit;
});

// ---------- Small helpers ----------
if (!function_exists('e')) {
    function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES); }
}
if (!function_exists('peso')) {
    function peso($n): string { return '₱' . number_format((float)$n, 2); }
}

function full_name(array $r): string {
    return trim(preg_replace('/\s+/', ' ', ($r['first_name'] ?? '') . ' ' . ($r['middle_name'] ?? '') . ' ' . ($r['last_name'] ?? '')));
}

function ref_code(string $prefix, int $id): string {
    return $prefix . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

function redirect(string $url) {
    header('Location: ' . $url);
    exit;
}

// ---------- Flash messages (shown once after a redirect) ----------
function flash_set(string $type, string $text): void {
    $_SESSION['flash'] = ['type' => $type, 'text' => $text];
}

function flash_get(): ?array {
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($f) && isset($f['type'], $f['text']) ? $f : null;
}

// ---------- CSRF: every form that changes data carries this token ----------
function csrf_token(): string {
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid request. Please go back, refresh the page and try again.');
    }
}

// ---------- Login check (re-reads the account every time) ----------
function require_role(PDO $pdo, array $roles): array {
    $me  = $_SESSION['user'] ?? null;
    $row = null;
    if ($me) {
        $s = $pdo->prepare("SELECT user_id AS id, first_name, middle_name, last_name, role, status, session_version FROM users WHERE user_id = ?");
        $s->execute([(int)$me['id']]);
        $row = $s->fetch();
    }
    if (!$me || !$row || $row['status'] !== 'active' || !in_array($row['role'], $roles, true)
        || (isset($me['version']) && (int)$me['version'] !== (int)$row['session_version'])) {
        redirect('../pages/login.php');
    }
    return $row;
}

// ---------- Shop rules (live in the settings table, so the admin can change them) ----------
function setting(PDO $pdo, string $key, $default) {
    static $all = null;
    if ($all === null) {
        try {
            $all = $pdo->query("SELECT setting_key, setting_value FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $ex) {
            $all = [];
        }
    }
    return $all[$key] ?? $default;
}

function shop_rules(PDO $pdo): array {
    return [
        'late_fee'        => (float)setting($pdo, 'late_fee', 10),
        'max_books'       => (int)setting($pdo, 'books_per_reader', 3),
        'default_days'    => (int)setting($pdo, 'rental_days', 14),
        'max_days'        => (int)setting($pdo, 'max_rental_days', 30),
        'default_deposit' => (float)setting($pdo, 'deposit', 200),
        'hold_days'       => (int)setting($pdo, 'reservation_hold_days', 3),
    ];
}

// ---------- Activity log ----------
function log_activity(PDO $pdo, int $actor, string $action, ?string $targetType, ?int $targetId, string $details = ''): void {
    $details = mb_substr($details, 0, 240);
    $pdo->prepare("INSERT INTO activity_log (user_id, action, target_type, target_id, details) VALUES (?,?,?,?,?)")
        ->execute([$actor, $action, $targetType, $targetId, $details]);
}

// ---------- Reservations that hold a copy ----------
// A reservation marked 'ready' keeps one copy aside until it expires.
function expire_reservations(PDO $pdo): void {
    $pdo->exec("UPDATE reservations SET status = 'expired', closed_at = NOW()
                WHERE status = 'ready' AND expires_at IS NOT NULL AND expires_at < NOW()");
}

// How many copies of a book are held for readers other than $exceptCustomerId.
function held_copies(PDO $pdo, int $bookId, int $exceptCustomerId = 0): int {
    $s = $pdo->prepare("SELECT COUNT(*) FROM reservations
                        WHERE book_id = ? AND status = 'ready' AND user_id <> ?
                          AND (expires_at IS NULL OR expires_at > NOW())");
    $s->execute([$bookId, $exceptCustomerId]);
    return (int)$s->fetchColumn();
}

// When a copy comes free, set it aside for the oldest waiting reservation.
// Returns the reader's name if one was set aside, otherwise null.
function promote_next_reservation(PDO $pdo, int $bookId, int $staffId, int $holdDays): ?string {
    $stock = (int)$pdo->query("SELECT stock FROM books WHERE book_id = " . (int)$bookId)->fetchColumn();
    if ($stock - held_copies($pdo, $bookId, 0) < 1) return null;

    $w = $pdo->prepare("SELECT rv.reservation_id AS id, u.first_name, u.middle_name, u.last_name
                        FROM reservations rv
                        JOIN users u ON u.user_id = rv.user_id
                        WHERE rv.book_id = ? AND rv.status = 'pending'
                        ORDER BY rv.created_at, rv.reservation_id LIMIT 1 FOR UPDATE");
    $w->execute([$bookId]);
    $next = $w->fetch();
    if (!$next) return null;

    $pdo->prepare("UPDATE reservations SET status = 'ready', handled_by = ?,
                          expires_at = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE reservation_id = ?")
        ->execute([$staffId, $holdDays, $next['id']]);
    return full_name($next);
}