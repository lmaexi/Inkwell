<?php
session_start();
require '../database/connection.php';          // gives $pdo
date_default_timezone_set('Asia/Manila');

// ---------- Admin only ----------
$me = $_SESSION['user'] ?? null;
$db = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status, session_version FROM users WHERE user_id = ?");
    $s->execute([$me['id']]);
    $db = $s->fetch();
}
if (!$me || !$db || $db['role'] !== 'admin' || $db['status'] !== 'active'
    || (isset($me['version']) && (int)$me['version'] !== (int)$db['session_version'])) {
    header('Location: ../pages/login.php');    // adjust to your login page
    exit;
}

if (!function_exists('e')) {
    function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
}

$meId = (int)$me['id'];
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ---------- What can be set ----------
$DEFAULTS = [
    'require_verification' => '1', 'notify_readers' => '1', 'review_method' => 'manual',
    'retention_days' => '30', 'accepted_docs' => 'philsys,umid,drivers_license,passport',
    'require_2fa' => '1', 'restrict_invites' => '1', 'idle_minutes' => '30',
    'failed_limit' => '5', 'lockout_minutes' => '15',
    'rental_days' => '14', 'books_per_reader' => '3', 'renewals' => '1',
    'late_fee' => '10.00', 'deposit' => '200.00', 'grace_days' => '0', 'block_overdue' => '1',
];

$BOOLS = ['require_verification', 'notify_readers', 'require_2fa', 'restrict_invites', 'block_overdue'];

$OPT = [
    'review_method'   => ['manual' => 'Manual admin review'],
    'retention_days'  => [7 => '7 days', 30 => '30 days', 60 => '60 days', 90 => '90 days'],
    'idle_minutes'    => [15 => '15 minutes', 30 => '30 minutes', 60 => '1 hour', 120 => '2 hours'],
    'failed_limit'    => [3 => '3 attempts', 5 => '5 attempts', 10 => '10 attempts'],
    'lockout_minutes' => [5 => '5 minutes', 15 => '15 minutes', 30 => '30 minutes', 60 => '1 hour'],
    'renewals'        => [0 => 'No renewals', 1 => '1 renewal', 2 => '2 renewals', 3 => '3 renewals'],
];

$INTS  = ['rental_days' => [1, 60], 'books_per_reader' => [1, 20], 'grace_days' => [0, 14]];
$MONEY = ['late_fee' => [0, 1000], 'deposit' => [0, 100000]];

$DOCS = [
    'philsys' => 'PhilSys', 'umid' => 'UMID', 'drivers_license' => "Driver's license",
    'passport' => 'Passport', 'postal_id' => 'Postal ID', 'student_id' => 'Student ID',
];

$LABELS = [
    'require_verification' => 'Require verification before renting', 'notify_readers' => 'Notify readers of review decisions',
    'review_method' => 'Review method', 'retention_days' => 'Document retention', 'accepted_docs' => 'Accepted documents',
    'require_2fa' => 'Two-step verification', 'restrict_invites' => 'Restrict team invitations',
    'idle_minutes' => 'Idle timeout (min)', 'failed_limit' => 'Failed sign-in limit', 'lockout_minutes' => 'Lockout (min)',
    'rental_days' => 'Default rental days', 'books_per_reader' => 'Books per reader', 'renewals' => 'Renewals',
    'late_fee' => 'Late fee', 'deposit' => 'Deposit', 'grace_days' => 'Grace days', 'block_overdue' => 'Block overdue readers',
];

// ---------- Read current values ----------
$cfg = $DEFAULTS;
$tableOk = true;
$lastSaved = null;
try {
    foreach ($pdo->query("SELECT setting_key, setting_value FROM settings") as $r) {
        if (array_key_exists($r['setting_key'], $DEFAULTS)) $cfg[$r['setting_key']] = (string)$r['setting_value'];
    }
    $lastSaved = $pdo->query(
        "SELECT s.updated_at, u.first_name, u.last_name
         FROM settings s LEFT JOIN users u ON u.user_id = s.updated_by
         ORDER BY s.updated_at DESC LIMIT 1"
    )->fetch() ?: null;
} catch (PDOException $ex) {
    error_log($ex->getMessage());
    $tableOk = false;
}

// ---------- Save ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $new = [];
    $errors = [];

    foreach ($BOOLS as $k) $new[$k] = isset($_POST[$k]) ? '1' : '0';

    foreach ($OPT as $k => $list) {
        $v = (string)($_POST[$k] ?? '');
        if (array_key_exists($v, $list)) $new[$k] = $v; else $errors[] = $LABELS[$k];
    }

    foreach ($INTS as $k => [$min, $max]) {
        $v = filter_var($_POST[$k] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($v === false) $errors[] = $LABELS[$k] . " ($min – $max)"; else $new[$k] = (string)$v;
    }

    foreach ($MONEY as $k => [$min, $max]) {
        $raw = $_POST[$k] ?? '';
        if (is_numeric($raw) && $raw >= $min && $raw <= $max) $new[$k] = number_format((float)$raw, 2, '.', '');
        else $errors[] = $LABELS[$k];
    }

    $docs = array_values(array_intersect(array_keys($DOCS), (array)($_POST['docs'] ?? [])));
    if (!$docs) $errors[] = 'Accepted documents (pick at least one)';
    $new['accepted_docs'] = implode(',', $docs);

    if ($errors) {
        $_SESSION['flash'] = ['type' => 'error', 'text' => 'Please check: ' . implode(', ', $errors) . '.'];
    } elseif (!$tableOk) {
        $_SESSION['flash'] = ['type' => 'error', 'text' => 'The settings table is missing. Run database/settings.sql first.'];
    } else {
        $changes = [];
        foreach ($new as $k => $v) {
            if ($cfg[$k] !== $v) $changes[$k] = [$cfg[$k], $v];
        }

        if (!$changes) {
            $_SESSION['flash'] = ['type' => 'success', 'text' => 'No changes to save.'];
        } else {
            $up = $pdo->prepare(
                "INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)"
            );
            $pdo->beginTransaction();
            foreach ($changes as $k => [$old, $val]) $up->execute([$k, $val, $meId]);

            $parts = [];
            foreach ($changes as $k => [$old, $val]) $parts[] = $LABELS[$k] . ': ' . $old . ' → ' . $val;
            $pdo->prepare("INSERT INTO activity_log (user_id, action, target_type, target_id, details) VALUES (?, 'settings_changed', 'settings', NULL, ?)")
                ->execute([$meId, mb_substr(implode('; ', $parts), 0, 240)]);
            $pdo->commit();

            $_SESSION['flash'] = ['type' => 'success', 'text' => 'Settings saved (' . count($changes) . ' change' . (count($changes) === 1 ? '' : 's') . ').'];
        }
    }
    header('Location: adminSettings.php');
    exit;
}

// ---------- Small helpers for the form ----------
function st_toggle($key, $title, $sub, $cfg) {
    $on = $cfg[$key] === '1';
    echo '<label class="st-toggle"><span class="st-toggle-text"><strong>' . e($title) . '</strong><small>' . e($sub) . '</small></span>'
       . '<span class="st-switch"><span class="st-state">' . ($on ? 'On' : 'Off') . '</span>'
       . '<input type="checkbox" name="' . e($key) . '" value="1"' . ($on ? ' checked' : '') . '><i></i></span></label>';
}

function st_select($key, $label, $opts, $cfg) {
    echo '<div class="st-field"><label for="' . e($key) . '">' . e($label) . '</label><select id="' . e($key) . '" name="' . e($key) . '">';
    foreach ($opts as $val => $text) {
        echo '<option value="' . e($val) . '"' . ((string)$val === $cfg[$key] ? ' selected' : '') . '>' . e($text) . '</option>';
    }
    echo '</select></div>';
}

function st_number($key, $label, $suffix, $min, $max, $cfg) {
    echo '<div class="st-field"><label for="' . e($key) . '">' . e($label) . '</label><div class="st-input">'
       . '<input type="number" id="' . e($key) . '" name="' . e($key) . '" value="' . e($cfg[$key]) . '" min="' . $min . '" max="' . $max . '">'
       . '<span class="st-suffix">' . e($suffix) . '</span></div></div>';
}

function st_money($key, $label, $max, $cfg) {
    echo '<div class="st-field"><label for="' . e($key) . '">' . e($label) . '</label><div class="st-input">'
       . '<span class="st-prefix">₱</span>'
       . '<input type="number" id="' . e($key) . '" name="' . e($key) . '" value="' . e($cfg[$key]) . '" min="0" max="' . $max . '" step="0.01" class="has-prefix">'
       . '</div></div>';
}

$activeDocs = array_filter(explode(',', $cfg['accepted_docs']));

if ($lastSaved) {
    $ts = strtotime($lastSaved['updated_at']);
    $when = date('Y-m-d', $ts) === date('Y-m-d') ? 'Today, ' . date('g:i A', $ts) : date('d M Y, g:i A', $ts);
    $who  = trim(($lastSaved['first_name'] ?? '') . ' ' . ($lastSaved['last_name'] ?? ''));
    $savedText = 'Last saved' . ($who !== '' ? ' by ' . $who : '') . ' · ' . $when;
} else {
    $savedText = 'No changes saved yet.';
}

$isAdmin     = true;
$currentPage = 'settings';
$pageTitle   = 'Admin settings';
$extraCss    = '../Styles/Admin/settings.css';
include '../includes/header.php';
?>

<div class="layout">
    <?php include '../includes/sidebar.php'; ?>

    <div class="main">
        <?php include '../includes/topbar.php'; ?>

        <main class="content st">
            <div class="card-head">
                <div>
                    <h1>Admin settings</h1>
                    <p class="sub">Set the guardrails for a safe, welcoming BookStore experience.</p>
                </div>
                <span class="badge">BookStore · Main shop</span>
            </div>

            <?php if ($flash) : ?>
                <p class="st-alert <?= e($flash['type']) ?>"><?= e($flash['text']) ?></p>
            <?php endif; ?>
            <?php if (!$tableOk) : ?>
                <p class="st-alert error">The settings table was not found, so default values are shown. Run <strong>database/settings.sql</strong> once, then reload.</p>
            <?php endif; ?>

            <div class="panel st-defaults">
                <span class="st-defaults-title"><i class="bx bx-store-alt"></i> Shop-wide defaults</span>
                <span>Currency: PHP (₱)</span>
                <span>Time zone: Asia/Manila (UTC+8)</span>
                <span class="st-defaults-right">Admin access only</span>
            </div>

            <form method="post" action="adminSettings.php" id="settingsForm">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

                <!-- Account verification -->
                <section class="panel st-section">
                    <div class="st-side">
                        <span class="st-icon"><i class="bx bx-id-card"></i></span>
                        <h2>Account verification</h2>
                        <p>Decide how reader identities are reviewed before they can rent a book.</p>
                    </div>
                    <div class="st-body">
                        <?php st_toggle('require_verification', 'Require verification before renting', 'Readers can browse, but rentals need an approved identity.', $cfg); ?>
                        <?php st_toggle('notify_readers', 'Notify readers of review decisions', 'Email approval, requested changes and rejection reasons.', $cfg); ?>
                        <hr>
                        <div class="st-grid-2">
                            <?php st_select('review_method', 'Review method', $OPT['review_method'], $cfg); ?>
                            <?php st_select('retention_days', 'Document retention after review', $OPT['retention_days'], $cfg); ?>
                        </div>
                        <div class="st-field">
                            <span class="st-label">Accepted identity documents</span>
                            <div class="st-chips">
                                <?php foreach ($DOCS as $slug => $text) : ?>
                                    <label class="st-chip">
                                        <input type="checkbox" name="docs[]" value="<?= e($slug) ?>"<?= in_array($slug, $activeDocs, true) ? ' checked' : '' ?>>
                                        <span><?= e($text) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Access & security -->
                <section class="panel st-section">
                    <div class="st-side">
                        <span class="st-icon"><i class="bx bx-shield-quarter"></i></span>
                        <h2>Access &amp; security</h2>
                        <p>Protect shop accounts and keep administrative permissions in the right hands.</p>
                    </div>
                    <div class="st-body">
                        <?php st_toggle('require_2fa', 'Require two-step verification for admins and staff', 'Ask for a second verification step when signing in.', $cfg); ?>
                        <?php st_toggle('restrict_invites', 'Restrict team invitations to admins', 'Staff cannot invite users or change account roles.', $cfg); ?>
                        <hr>
                        <div class="st-grid-3">
                            <?php st_select('idle_minutes', 'Workspace idle timeout', $OPT['idle_minutes'], $cfg); ?>
                            <?php st_select('failed_limit', 'Failed sign-in limit', $OPT['failed_limit'], $cfg); ?>
                            <?php st_select('lockout_minutes', 'Temporary lockout', $OPT['lockout_minutes'], $cfg); ?>
                        </div>
                        <p class="st-note"><i class="bx bx-shield-quarter"></i> Security changes apply on the next sign-in. Existing sessions can be revoked in Users &amp; access.</p>
                    </div>
                </section>

                <!-- Rental policy -->
                <section class="panel st-section">
                    <div class="st-side">
                        <span class="st-icon"><i class="bx bx-book-open"></i></span>
                        <h2>Rental policy</h2>
                        <p>Set consistent borrowing limits, deposits and late fees for the main shop.</p>
                    </div>
                    <div class="st-body">
                        <div class="st-grid-3">
                            <?php st_number('rental_days', 'Default rental period', 'days', 1, 60, $cfg); ?>
                            <?php st_number('books_per_reader', 'Books per reader', 'books', 1, 20, $cfg); ?>
                            <?php st_select('renewals', 'Renewal allowance', $OPT['renewals'], $cfg); ?>
                            <?php st_money('late_fee', 'Late fee per book / day', 1000, $cfg); ?>
                            <?php st_money('deposit', 'Default security deposit', 100000, $cfg); ?>
                            <?php st_number('grace_days', 'Grace period', 'days', 0, 14, $cfg); ?>
                        </div>
                        <hr>
                        <?php st_toggle('block_overdue', 'Block new rentals when a reader has overdue books', 'Existing rentals remain visible and can still be returned.', $cfg); ?>
                        <p class="st-fine">New defaults apply to future rentals only. Existing due dates, fees and deposits stay unchanged.</p>
                    </div>
                </section>

                <!-- Save bar -->
                <div class="panel st-savebar">
                    <div>
                        <strong>Changes are recorded in the activity log.</strong>
                        <small><?= e($savedText) ?></small>
                    </div>
                    <div class="st-save-actions">
                        <a href="settings.php" class="btn btn-outline">Cancel</a>
                        <button type="submit" class="btn btn-primary">Save changes</button>
                    </div>
                </div>
            </form>
        </main>
    </div>
</div>

<script>
// keep the "On / Off" text next to each switch in sync
document.querySelectorAll('.st-switch input').forEach(box => {
    const label = box.parentElement.querySelector('.st-state');
    box.addEventListener('change', () => { label.textContent = box.checked ? 'On' : 'Off'; });
});
</script>

<?php include '../includes/footer.php'; ?>