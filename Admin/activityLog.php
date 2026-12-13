<?php
session_start();
require '../database/connection.php';          // gives $pdo
date_default_timezone_set('Asia/Manila');

// ---------- Admin only (same check as users.php) ----------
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

$roleLabels = ['admin' => 'Admin', 'staff' => 'Staff', 'customer' => 'Reader'];

// action name saved by logAction()  =>  [title shown, category, result]
// Add more rows here whenever another page starts logging a new action.
$KNOWN = [
    'role_changed'          => ['Updated account role',        'Access',       'success'],
    'suspend'               => ['Suspended account access',    'Accounts',     'success'],
    'restore'               => ['Restored account access',     'Accounts',     'success'],
    'password_reset'        => ['Reset account password',      'Security',     'success'],
    'sessions_revoked'      => ['Revoked all sessions',        'Security',     'success'],
    'staff_invited'         => ['Invited staff account',       'Accounts',     'success'],
    'login'                 => ['Signed in',                   'Security',     'success'],
    'login_failed'          => ['Rejected sign-in attempt',    'Security',     'failed'],
    'login_blocked'         => ['Sign-in blocked',             'Security',     'blocked'],
    'verification_approved' => ['Approved reader verification','Verification', 'success'],
    'verification_changes_requested' => ['Requested verification changes','Verification', 'success'],
    'verification_rejected' => ['Rejected reader verification','Verification', 'success'],
    'settings_changed'      => ['Updated shop settings',       'Settings',     'success'],

    // logged by the staff pages
    'sale_completed'        => ['Completed a sale',            'Sales',        'success'],
    'rental_created'        => ['Created a rental',            'Rentals',      'success'],
    'customer_registered'   => ['Registered a walk-in customer','Accounts',    'success'],
    'reservation_ready'     => ['Set a reservation aside',     'Reservations', 'success'],
    'reservation_cancelled' => ['Cancelled a reservation',     'Reservations', 'success'],
    'reservation_extended'  => ['Extended a reservation hold', 'Reservations', 'success'],
];

// ---------- Which day? ----------
$today = date('Y-m-d');
$date  = $_GET['date'] ?? $today;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) $date = $today;
if ($date > $today) $date = $today;
$isToday = ($date === $today);

// ---------- Read the log ----------
// Reads activity_log(activity_log_id, user_id, action, target_type, target_id, details, created_at).
// Optional extra columns are used if they exist: ip_address, result
$stmt = $pdo->prepare(
    "SELECT l.*, l.activity_log_id AS id, l.user_id AS actor_id,
            a.first_name AS a_first, a.last_name AS a_last, a.role AS a_role,
            t.first_name AS t_first, t.last_name AS t_last
     FROM activity_log l
     LEFT JOIN users a ON a.user_id = l.user_id
     LEFT JOIN users t ON t.user_id = l.target_id AND l.target_type = 'user'
     WHERE DATE(l.created_at) = ?
     ORDER BY l.created_at DESC, l.activity_log_id DESC
     LIMIT 500"
);
$stmt->execute([$date]);

$log = [];
foreach ($stmt->fetchAll() as $r) {
    $key = (string)$r['action'];
    [$title, $cat, $result] = $KNOWN[$key] ?? [ucfirst(str_replace('_', ' ', $key)), 'General', 'success'];
    if (!empty($r['result']) && in_array($r['result'], ['success', 'blocked', 'failed'], true)) {
        $result = $r['result'];
    }

    if ($r['a_first'] !== null) {
        $actor     = trim($r['a_first'] . ' ' . $r['a_last']);
        $actorRole = $roleLabels[$r['a_role']] ?? ucfirst((string)$r['a_role']);
        $actorKey  = (string)$r['actor_id'];
    } else {
        $actor = 'System'; $actorRole = 'Security service'; $actorKey = 'system';
    }

    $target  = $r['t_first'] !== null ? trim($r['t_first'] . ' ' . $r['t_last']) : '';
    $details = trim(str_replace('->', '→', (string)($r['details'] ?? '')));
    $sub     = $details !== '' ? $details : ($target !== '' ? $target : '—');
    $change  = ($key === 'role_changed' && $details !== '') ? preg_replace('/^[^:]+:\s*/', '', $details) : '—';
    $ts      = strtotime($r['created_at']);

    $log[] = [
        'id'      => (int)$r['id'],
        'ref'     => 'EV-' . (int)$r['id'],
        'time'    => date('g:i:s A', $ts),
        'day'     => date('d M Y', $ts) . ' · PHT',
        'full'    => date('d M Y, g:i:s A', $ts),
        'actor'   => $actor,
        'role'    => $actorRole,
        'akey'    => $actorKey,
        'title'   => $title,
        'sub'     => $sub,
        'cat'     => $cat,
        'result'  => $result,
        'target'  => $target !== '' ? $target : '—',
        'change'  => $change,
        'source'  => !empty($r['ip_address']) ? $r['ip_address'] : 'Not recorded',
    ];
}

// ---------- Export (CSV) ----------
if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="activity-log-' . $date . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Reference', 'Time', 'Actor', 'Actor role', 'Action', 'Details', 'Category', 'Result', 'Source']);
    $safe = fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : $v;   // stops spreadsheet formulas
    foreach ($log as $x) {
        fputcsv($out, array_map($safe, [$x['ref'], $x['full'], $x['actor'], $x['role'], $x['title'], $x['sub'], $x['cat'], ucfirst($x['result']), $x['source']]));
    }
    exit;
}

// ---------- Summary numbers + filter lists ----------
$total   = count($log);
$alerts  = count(array_filter($log, fn($x) => $x['result'] !== 'success'));
$named   = count(array_unique(array_column(array_filter($log, fn($x) => $x['akey'] !== 'system'), 'akey')));
$hasSys  = (bool)array_filter($log, fn($x) => $x['akey'] === 'system');

$cats = array_values(array_unique(array_column($log, 'cat')));
sort($cats);
$actors = [];
foreach ($log as $x) $actors[$x['akey']] = $x['actor'];

$dateLabel = date('d M Y', strtotime($date));

$isAdmin     = true;
$currentPage = 'activity';
$pageTitle   = 'Activity log';
$extraCss    = '../Styles/Admin/activity.css';
include '../includes/header.php';
?>

<div class="layout">
    <?php include '../includes/sidebar.php'; ?>

    <div class="main">
        <?php include '../includes/topbar.php'; ?>

        <main class="content log">
            <div class="card-head">
                <div>
                    <h1>Activity log</h1>
                    <p class="sub">A clear record of account, verification and security activity across the shop.</p>
                </div>
                <a class="btn btn-outline" href="activity.php?export=1&amp;date=<?= e($date) ?>"><i class="bx bx-download"></i> Export log</a>
            </div>

            <!-- Summary -->
            <section class="log-kpis">
                <div class="panel log-kpi">
                    <div class="log-kpi-top"><span><?= $isToday ? 'Events today' : 'Events this day' ?></span><i class="bx bx-time-five"></i></div>
                    <div class="log-kpi-value"><?= $total ?> <small>all categories</small></div>
                </div>
                <div class="panel log-kpi">
                    <div class="log-kpi-top"><span>Security alerts</span><i class="bx bx-error-circle"></i></div>
                    <div class="log-kpi-value"><?= $alerts ?> <small>blocked or failed</small></div>
                </div>
                <div class="panel log-kpi">
                    <div class="log-kpi-top"><span>Named actors</span><i class="bx bx-user"></i></div>
                    <div class="log-kpi-value"><?= $named ?> <small><?= $hasSys ? '+ system events' : 'signed-in staff' ?></small></div>
                </div>
                <div class="panel log-kpi">
                    <div class="log-kpi-top"><span>Log retention</span><i class="bx bx-archive"></i></div>
                    <div class="log-kpi-value">90 <small>days · read-only</small></div>
                </div>
            </section>

            <!-- Events -->
            <section class="panel log-events">
                <div class="log-head">
                    <h2 class="panel-title">Administrative events</h2>
                    <p class="panel-sub"><?= $isToday ? 'Today' : 'Selected day' ?> · <?= e($dateLabel) ?> · All times in Philippine Standard Time (UTC+8)</p>
                </div>

                <form class="log-filters" method="get" action="activity.php" onsubmit="return false">
                    <div class="log-row-1">
                        <label class="log-search">
                            <i class="bx bx-search"></i>
                            <input type="search" id="fSearch" placeholder="Search actor, action or event ID">
                        </label>
                        <label class="log-date">
                            <i class="bx bx-calendar"></i>
                            <input type="date" id="fDate" value="<?= e($date) ?>" max="<?= e($today) ?>" aria-label="Date">
                        </label>
                    </div>
                    <div class="log-row-2">
                        <select id="fCat" aria-label="Category">
                            <option value="">All categories</option>
                            <?php foreach ($cats as $c) : ?><option value="<?= e($c) ?>"><?= e($c) ?></option><?php endforeach; ?>
                        </select>
                        <select id="fActor" aria-label="Actor">
                            <option value="">All actors</option>
                            <?php foreach ($actors as $k => $n) : ?><option value="<?= e($k) ?>"><?= e($n) ?></option><?php endforeach; ?>
                        </select>
                        <select id="fResult" aria-label="Result">
                            <option value="">All results</option>
                            <option value="success">Success</option>
                            <option value="blocked">Blocked</option>
                            <option value="failed">Failed</option>
                        </select>
                        <button type="button" class="link log-reset" id="fReset">Reset filters</button>
                    </div>
                </form>

                <div class="table-wrap">
                    <table class="log-table">
                        <thead>
                            <tr>
                                <th>Time</th><th>Actor</th><th>Action / Target</th><th>Category</th><th>Result</th><th></th>
                            </tr>
                        </thead>
                        <tbody id="logBody">
                        <?php if (!$log) : ?>
                            <tr class="log-none"><td colspan="6">No events were recorded on this day.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($log as $i => $x) : ?>
                            <tr class="log-item<?= $i === 0 ? ' selected' : '' ?>" tabindex="0"
                                data-id="<?= $x['id'] ?>"
                                data-actor="<?= e($x['akey']) ?>"
                                data-cat="<?= e($x['cat']) ?>"
                                data-result="<?= e($x['result']) ?>"
                                data-search="<?= e(mb_strtolower($x['ref'] . ' ' . $x['actor'] . ' ' . $x['title'] . ' ' . $x['sub'] . ' ' . $x['cat'])) ?>">
                                <td><strong class="log-main"><?= e($x['time']) ?></strong><span class="log-sub"><?= e($x['day']) ?></span></td>
                                <td><strong class="log-main"><?= e($x['actor']) ?></strong><span class="log-sub"><?= e($x['role']) ?></span></td>
                                <td><strong class="log-main"><?= e($x['title']) ?></strong><span class="log-sub"><?= e($x['sub']) ?></span></td>
                                <td><?= e($x['cat']) ?></td>
                                <td><span class="log-pill <?= e($x['result']) ?>"><?= e(ucfirst($x['result'])) ?></span></td>
                                <td class="log-go"><i class="bx bx-chevron-right"></i></td>
                            </tr>
                        <?php endforeach; ?>
                            <tr class="log-none" id="logEmpty" hidden><td colspan="6">No events match these filters.</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="panel-foot">
                    <p id="logCount">Showing <?= $total ? '1–' . $total : '0' ?> of <?= $total ?> event<?= $total === 1 ? '' : 's' ?></p>
                    <div class="pager">
                        <button type="button" disabled aria-label="Previous page"><i class="bx bx-chevron-left"></i></button>
                        <button type="button" class="current" aria-current="page">1</button>
                        <button type="button" disabled aria-label="Next page"><i class="bx bx-chevron-right"></i></button>
                    </div>
                </div>
            </section>

            <!-- Event details -->
            <section class="panel pad log-detail" id="logDetail"<?= $log ? '' : ' hidden' ?>>
                <div class="log-detail-head">
                    <div>
                        <h2 class="panel-title">Event details · <span id="dRef"></span></h2>
                        <p class="panel-sub"><span id="dTitle"></span> · <span id="dTime"></span></p>
                    </div>
                    <span class="log-pill success" id="dResult">Success</span>
                </div>
                <dl class="log-detail-grid">
                    <div><dt>Performed by</dt><dd id="dActor"></dd></div>
                    <div><dt>Affected account</dt><dd id="dTarget"></dd></div>
                    <div><dt>Change recorded</dt><dd id="dChange"></dd></div>
                    <div><dt>Source</dt><dd id="dSource"></dd></div>
                </dl>
            </section>

            <p class="log-note"><i class="bx bx-lock-alt"></i> Activity records cannot be edited or deleted.</p>
        </main>
    </div>
</div>

<script>
const EVENTS = <?= json_encode(array_column($log, null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

const $ = id => document.getElementById(id);
const rows = [...document.querySelectorAll('.log-item')];

function showDetail(id) {
    const x = EVENTS[id];
    if (!x) return;
    $('dRef').textContent = x.ref;
    $('dTitle').textContent = x.title;
    $('dTime').textContent = x.full;
    $('dActor').textContent = x.actor + ' · ' + x.role;
    $('dTarget').textContent = x.target;
    $('dChange').textContent = x.change;
    $('dSource').textContent = x.source;
    const p = $('dResult');
    p.className = 'log-pill ' + x.result;
    p.textContent = x.result.charAt(0).toUpperCase() + x.result.slice(1);
    rows.forEach(r => r.classList.toggle('selected', r.dataset.id === String(id)));
}

rows.forEach(r => {
    r.addEventListener('click', () => showDetail(r.dataset.id));
    r.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); showDetail(r.dataset.id); } });
});
if (rows[0]) showDetail(rows[0].dataset.id);

// ---------- filters ----------
const fSearch = $('fSearch'), fCat = $('fCat'), fActor = $('fActor'), fResult = $('fResult');

function applyFilters() {
    const q = fSearch.value.trim().toLowerCase();
    let shown = 0;
    rows.forEach(r => {
        const ok = (!q || r.dataset.search.includes(q))
            && (!fCat.value || r.dataset.cat === fCat.value)
            && (!fActor.value || r.dataset.actor === fActor.value)
            && (!fResult.value || r.dataset.result === fResult.value);
        r.hidden = !ok;
        if (ok) shown++;
    });
    const empty = $('logEmpty');
    if (empty) empty.hidden = !(rows.length && shown === 0);
    $('logCount').textContent = 'Showing ' + (shown ? '1–' + shown : '0') + ' of ' + rows.length + ' event' + (rows.length === 1 ? '' : 's');
}

[fSearch, fCat, fActor, fResult].forEach(el => el.addEventListener('input', applyFilters));
$('fReset').addEventListener('click', () => {
    fSearch.value = ''; fCat.value = ''; fActor.value = ''; fResult.value = '';
    applyFilters();
});

// changing the date loads that day from the database
$('fDate').addEventListener('change', e => {
    if (e.target.value) location.href = 'activity.php?date=' + encodeURIComponent(e.target.value);
});
</script>

<?php include '../includes/footer.php'; ?>