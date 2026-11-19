<?php
session_start();
require '../database/connection.php';   // gives $pdo
date_default_timezone_set('Asia/Manila');

if (!function_exists('e')) {
    function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
}

// Shop settings (late fee per day, grace days). Falls back to defaults if the helper isn't there.
$settingsFile = __DIR__ . '/../includes/settings.php';
if (is_file($settingsFile)) require_once $settingsFile;
if (!function_exists('setting')) {
    function setting($pdo, $key, $default = null) { return $default; }
}

// ---------- Who is signed in? ----------
$me = $_SESSION['user'] ?? null;
$user = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status FROM users WHERE id = ?");
    $s->execute([(int)$me['id']]);
    $user = $s->fetch();
}

// Only active admins and staff can see this page
if (!$user || $user['status'] !== 'active' || !in_array($user['role'], ['admin', 'staff'], true)) {
    header('Location: ../pages/login.php');   // adjust to your login page
    exit;
}

$roleLabel = $user['role'] === 'admin' ? 'Admin' : 'Staff';
$isAdmin   = $user['role'] === 'admin';

// ---------- Small helpers (a missing table or column never crashes the page) ----------
function scalar(PDO $pdo, string $sql, array $params = []) {
    try {
        $s = $pdo->prepare($sql);
        $s->execute($params);
        return (float)$s->fetchColumn();
    } catch (PDOException $ex) {
        error_log($ex->getMessage());
        return 0;
    }
}

function rows(PDO $pdo, string $sql, array $params = []): array {
    try {
        $s = $pdo->prepare($sql);
        $s->execute($params);
        return $s->fetchAll();
    } catch (PDOException $ex) {
        error_log($ex->getMessage());
        return [];
    }
}

// Finds the first column that exists in a table (so the page works with your own column names)
function pickColumn(PDO $pdo, string $table, array $candidates): ?string {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $ex) {
        return null;
    }
    foreach ($candidates as $c) {
        if (in_array($c, $cols, true)) return $c;
    }
    return null;
}

function peso($n, int $dec = 0): string { return '₱' . number_format((float)$n, $dec); }
function plural(int $n, string $word): string { return $n . ' ' . $word . ($n === 1 ? '' : 's'); }
function nameList(array $names, int $show = 2): string {
    $names = array_values(array_unique($names));
    $out = implode(', ', array_slice($names, 0, $show));
    return count($names) > $show ? $out . ' +' . (count($names) - $show) . ' more' : $out;
}

// After the 3NF change, totals / due dates / rental fees come from the views v_sales and v_rentals.
// Before the change (or if a view is missing) the plain tables are used, so the page works either way.
function source(PDO $pdo, string $preferred, string $fallback): string {
    try { $pdo->query("SELECT 1 FROM `$preferred` LIMIT 1"); return $preferred; }
    catch (PDOException $ex) { return $fallback; }
}
$RENTALS = source($pdo, 'v_rentals', 'rentals');
$SALES   = source($pdo, 'v_sales', 'sales');

$today      = date('Y-m-d');
$feePerDay  = (float)setting($pdo, 'late_fee', '5.00');
$grace      = (int)setting($pdo, 'grace_days', '0');

// ---------- Sales table: find the amount / date / customer columns ----------
// Looks for these names in the "sales" table. Add yours to a list if it isn't found.
$saleAmount = pickColumn($pdo, $SALES, ['total_amount', 'total', 'amount', 'total_price', 'grand_total']);
$saleDate   = pickColumn($pdo, $SALES, ['sold_at', 'sale_date', 'date_sold', 'created_at', 'date']);
$saleCust   = pickColumn($pdo, $SALES, ['customer_id']);
$salesOk    = $saleAmount && $saleDate;

// ---------- Stat cards ----------
$bookTitles      = scalar($pdo, "SELECT COUNT(*) FROM books");
$customers       = scalar($pdo, "SELECT COUNT(*) FROM users WHERE role = 'customer'");
$activeCustomers = scalar($pdo, "SELECT COUNT(*) FROM users WHERE role = 'customer' AND status = 'active'");
$outOnRent       = scalar($pdo, "SELECT COUNT(*) FROM {$RENTALS} WHERE date_returned IS NULL");
$dueToday        = scalar($pdo, "SELECT COUNT(*) FROM {$RENTALS} WHERE date_returned IS NULL AND due_date = ?", [$today]);
$overdue         = scalar($pdo, "SELECT COUNT(*) FROM {$RENTALS} WHERE date_returned IS NULL AND due_date < ?", [$today]);
$lateFees        = $feePerDay * scalar($pdo,
    "SELECT COALESCE(SUM(GREATEST(DATEDIFF(?, due_date) - ?, 0)), 0)
     FROM {$RENTALS} WHERE date_returned IS NULL AND due_date < ?", [$today, $grace, $today]);

// ---------- Income for the last 7 days ----------
// Sales: sale total on the sale date.  Rentals: rental fee on the day borrowed.
// Penalties: late fee on the day the book was returned.  (Deposits are NOT income.)
$from = date('Y-m-d', strtotime('-6 days'));

$days = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $days[$d] = ['label' => date('D d', strtotime($d)), 'sales' => 0.0, 'rental' => 0.0, 'penalty' => 0.0];
}

if ($salesOk) {
    foreach (rows($pdo, "SELECT DATE(`$saleDate`) AS d, SUM(`$saleAmount`) AS t FROM {$SALES}
                         WHERE DATE(`$saleDate`) BETWEEN ? AND ? GROUP BY DATE(`$saleDate`)", [$from, $today]) as $r) {
        if (isset($days[$r['d']])) $days[$r['d']]['sales'] = (float)$r['t'];
    }
}
foreach (rows($pdo, "SELECT date_borrowed AS d, SUM(rental_fee) AS t FROM {$RENTALS}
                     WHERE date_borrowed BETWEEN ? AND ? GROUP BY date_borrowed", [$from, $today]) as $r) {
    if (isset($days[$r['d']])) $days[$r['d']]['rental'] = (float)$r['t'];
}
foreach (rows($pdo, "SELECT date_returned AS d, SUM(late_fee) AS t FROM {$RENTALS}
                     WHERE date_returned BETWEEN ? AND ? GROUP BY date_returned", [$from, $today]) as $r) {
    if (isset($days[$r['d']])) $days[$r['d']]['penalty'] = (float)$r['t'];
}

$weekTotal = 0.0;
$maxDay    = 0.0;
foreach ($days as $d => &$x) {
    $x['total'] = $x['sales'] + $x['rental'] + $x['penalty'];
    $weekTotal += $x['total'];
    $maxDay = max($maxDay, $x['total']);
}
unset($x);

$t = $days[$today];   // today's register

// ---------- Recent transactions (today) ----------
$tx = [];

if ($salesOk) {
    $join = $saleCust ? "LEFT JOIN customers c ON c.id = s.`$saleCust` LEFT JOIN users u ON u.id = c.user_id" : "";
    $nameSel = $saleCust ? "u.first_name AS fn, u.last_name AS ln" : "NULL AS fn, NULL AS ln";
    foreach (rows($pdo, "SELECT s.`$saleAmount` AS amt, s.`$saleDate` AS ts, $nameSel FROM {$SALES} s $join
                         WHERE DATE(s.`$saleDate`) = ? ORDER BY s.`$saleDate` DESC LIMIT 6", [$today]) as $r) {
        $stamp = strtotime($r['ts']);
        $hasTime = strlen((string)$r['ts']) > 10;
        $tx[] = ['name' => trim(($r['fn'] ?? '') . ' ' . ($r['ln'] ?? '')) ?: 'Walk-in customer',
                 'type' => 'Book Sale', 'time' => $hasTime ? date('g:i A', $stamp) : 'Today',
                 'amt' => (float)$r['amt'], 'sort' => $stamp];
    }
}

foreach (rows($pdo, "SELECT r.id, r.rental_fee, u.first_name AS fn, u.last_name AS ln
                     FROM {$RENTALS} r JOIN customers c ON c.id = r.customer_id JOIN users u ON u.id = c.user_id
                     WHERE r.date_borrowed = ? ORDER BY r.id DESC LIMIT 6", [$today]) as $r) {
    $tx[] = ['name' => trim($r['fn'] . ' ' . $r['ln']), 'type' => 'Rental', 'time' => 'Today',
             'amt' => (float)$r['rental_fee'], 'sort' => strtotime($today) + (int)$r['id']];
}

foreach (rows($pdo, "SELECT r.id, r.late_fee, u.first_name AS fn, u.last_name AS ln
                     FROM {$RENTALS} r JOIN customers c ON c.id = r.customer_id JOIN users u ON u.id = c.user_id
                     WHERE r.date_returned = ? AND r.late_fee > 0 ORDER BY r.id DESC LIMIT 6", [$today]) as $r) {
    $tx[] = ['name' => trim($r['fn'] . ' ' . $r['ln']), 'type' => 'Late fee', 'time' => 'Today',
             'amt' => (float)$r['late_fee'], 'sort' => strtotime($today) + (int)$r['id']];
}

usort($tx, fn($a, $b) => $b['sort'] <=> $a['sort']);
$tx = array_slice($tx, 0, 6);

// ---------- On your radar ----------
$radar = [];

$overdueRows = rows($pdo, "SELECT u.first_name AS fn, u.last_name AS ln FROM {$RENTALS} r
                           JOIN customers c ON c.id = r.customer_id JOIN users u ON u.id = c.user_id
                           WHERE r.date_returned IS NULL AND r.due_date < ? ORDER BY r.due_date", [$today]);
if ($overdueRows) {
    $radar[] = ['danger', 'bx-time-five', plural(count($overdueRows), 'overdue rental'),
                nameList(array_map(fn($r) => trim($r['fn'] . ' ' . $r['ln']), $overdueRows))];
}

$dueRows = rows($pdo, "SELECT u.first_name AS fn, u.last_name AS ln FROM {$RENTALS} r
                       JOIN customers c ON c.id = r.customer_id JOIN users u ON u.id = c.user_id
                       WHERE r.date_returned IS NULL AND r.due_date = ?", [$today]);
if ($dueRows) {
    $radar[] = ['', 'bx-calendar', plural(count($dueRows), 'return') . ' due today',
                nameList(array_map(fn($r) => trim($r['fn'] . ' ' . $r['ln']), $dueRows))];
}

$pendingRes = (int)scalar($pdo, "SELECT COUNT(*) FROM reservations WHERE status = 'pending'");
if ($pendingRes) {
    $radar[] = ['', 'bx-bookmark', plural($pendingRes, 'pending reservation'), 'Waiting to be fulfilled at the shop'];
}

$stockCol = pickColumn($pdo, 'books', ['stock', 'copies_available', 'copies', 'quantity']);
if ($stockCol) {
    $low = (int)scalar($pdo, "SELECT COUNT(*) FROM books WHERE `$stockCol` <= 2");
    if ($low) $radar[] = ['', 'bx-layer', plural($low, 'low-stock title'), '2 copies or fewer available'];
}

if ($isAdmin) {
    $pendingIds = (int)scalar($pdo, "SELECT COUNT(*) FROM customers WHERE verification = 'pending'");
    if ($pendingIds) $radar[] = ['', 'bx-id-card', plural($pendingIds, 'ID') . ' to verify', 'Readers waiting for approval'];
}

// ---------- Page ----------
$currentPage = 'staffDashboard';
$pageTitle   = $roleLabel . ' Dashboard';
$extraCss    = '../Styles/staff/dashboard.css';
include '../includes/header.php';
?>

<div class="layout">

    <?php include '../includes/sidebar.php'; ?>

    <div class="main">

        <?php include '../includes/topbar.php'; ?>

        <main class="content">
            <div class="card-head">
                <div>
                    <h1>Welcome to the <?= e($roleLabel) ?> Dashboard</h1>
                    <p class="sub">Here's what's happening at BookStore today.</p>
                </div>
                <a class="btn btn-outline" href="reports.php">View Reports</a>
            </div>

            <section class="stats">
                <div class="panel stat">
                    <div class="stat-top">Book Titles</div>
                    <div class="stat-value"><?= number_format($bookTitles) ?></div>
                </div>
                <div class="panel stat">
                    <div class="stat-top">Customers</div>
                    <div class="stat-value"><?= number_format($customers) ?> <small><?= number_format($activeCustomers) ?> Active</small></div>
                </div>
                <div class="panel stat">
                    <div class="stat-top">Books Out on Rent</div>
                    <div class="stat-value"><?= number_format($outOnRent) ?> <small><?= number_format($dueToday) ?> due today</small></div>
                </div>
                <div class="panel stat<?= $overdue > 0 ? ' alert' : '' ?>">
                    <div class="stat-top">Overdue</div>
                    <div class="stat-value"><?= number_format($overdue) ?> <small><?= peso($lateFees) ?> in late fees</small></div>
                </div>
            </section>

            <section class="grid">
                <!-- Income chart -->
                <div class="panel pad">
                    <div class="incomeHead">
                        <div>
                            <h2 class="panel-title">This week's income</h2>
                            <p class="panel-sub"><?= e(date('d M', strtotime($from))) ?> – <?= e(date('d M Y')) ?> · Sales, rentals and paid penalties</p>
                        </div>
                        <span class="badge">Last 7 days</span>
                    </div>

                    <div class="incomeTotal"><?= peso($weekTotal) ?> <small><?= peso($t['total']) ?> today</small></div>

                    <div class="bars">
                        <?php foreach ($days as $d => $x) :
                            $h = $maxDay > 0 ? max(6, (int)round($x['total'] / $maxDay * 130)) : 6; ?>
                            <div class="bar-col<?= $d === $today ? ' today' : '' ?>">
                                <span class="bar-val"><?= $x['total'] > 0 ? peso($x['total']) : '' ?></span>
                                <div class="bar" style="height: <?= $h ?>px"></div>
                                <span><?= e($x['label']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if (!$salesOk) : ?>
                        <p class="note">Sales aren't included yet: the "sales" table needs an amount column (like total or amount) and a date column.</p>
                    <?php endif; ?>
                </div>

                <!-- Today's register -->
                <div class="panel pad">
                    <h2 class="panel-title">Today's Register</h2>
                    <p class="panel-sub"><?= e(date('l, d F')) ?></p>

                    <div class="line"><span>Book Sales</span><strong><?= peso($t['sales']) ?></strong></div>
                    <div class="line"><span>Rental Income</span><strong><?= peso($t['rental']) ?></strong></div>
                    <div class="line"><span>Penalties Collected</span><strong><?= peso($t['penalty']) ?></strong></div>

                    <div class="btn-row">
                        <a class="btn btn-primary btn-full" href="sellSales.php">+ New Sale</a>
                        <a class="btn btn-primary btn-full" href="rent.php">+ New Rental</a>
                    </div>
                    <p class="note">Deposits are held separately from income.</p>
                </div>
            </section>

            <section class="grid">
                <!-- Recent transactions -->
                <div class="panel">
                    <div class="tableHead">
                        <div>
                            <h2 class="panel-title">Recent Transactions</h2>
                            <p class="panel-sub">Latest activity from today's register</p>
                        </div>
                        <a href="reports.php" class="link">View All</a>
                    </div>

                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>CUSTOMER</th>
                                    <th>TRANSACTION</th>
                                    <th>TIME</th>
                                    <th>AMOUNT</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$tx) : ?>
                                <tr><td colspan="4" class="empty-note">No transactions yet today.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($tx as $r) : ?>
                                <tr>
                                    <td><?= e($r['name']) ?></td>
                                    <td><span class="badge"><?= e($r['type']) ?></span></td>
                                    <td><?= e($r['time']) ?></td>
                                    <td><?= peso($r['amt'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- On your radar -->
                <div class="panel pad">
                    <h2 class="panel-title">On Your Radar</h2>
                    <p class="panel-sub">A little follow-up goes a long way</p>

                    <?php if (!$radar) : ?>
                        <p class="empty-note">All caught up. Nothing needs follow-up right now.</p>
                    <?php endif; ?>
                    <?php foreach ($radar as [$tone, $icon, $title, $sub]) : ?>
                        <div class="item">
                            <div class="icons <?= e($tone === 'danger' ? 'danger' : 'soft') ?>"><i class="bx <?= e($icon) ?>"></i></div>
                            <div><strong><?= e($title) ?></strong><span><?= e($sub) ?></span></div>
                        </div>
                    <?php endforeach; ?>

                    <a href="return.php" class="btn btn-outline btn-full">Manage Returns</a>
                </div>
            </section>
        </main>
    </div>
</div>