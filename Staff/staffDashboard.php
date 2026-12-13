<?php
require __DIR__ . '/../includes/bootstrap.php';

if (!function_exists('e')) {
    function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
}

// ---------- Who is signed in? ----------
$user = require_role($pdo, STAFF_ROLES);

$roleLabel = $user['role'] === 'superadmin' ? 'Superadmin' : ($user['role'] === 'admin' ? 'Admin' : 'Staff');
$isAdmin   = in_array($user['role'], ADMIN_ROLES, true);

// ---------- Where the "On your radar" items and stat cards link to. Change to your real page names. ----------
$links = [
    'books'        => 'books.php',
    'customers'    => 'Customer.php',
    'returns'      => 'return.php',
    'verification' => 'verification.php',
    'reports'      => 'reports.php',
    'sell'         => 'sellSales.php',
    'rent'         => 'rent.php',
];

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

function tableColumns(PDO $pdo, string $table): array {
    try {
        return $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $ex) {
        return [];
    }
}

// Finds the first column that exists in a table (so the page works with your own column names)
function pickColumn(PDO $pdo, string $table, array $candidates): ?string {
    $cols = tableColumns($pdo, $table);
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

// Empty day buckets between two dates
function dayBuckets(string $from, string $to): array {
    $out = [];
    for ($t = strtotime($from); $t <= strtotime($to); $t = strtotime('+1 day', $t)) {
        $out[date('Y-m-d', $t)] = ['sales' => 0.0, 'rental' => 0.0, 'penalty' => 0.0];
    }
    return $out;
}

// "Today, 2:56 PM" / "Yesterday" / "Mon 07 Dec"
function whenLabel(int $ts, bool $hasTime): string {
    $day = date('Y-m-d', $ts);
    if ($day === date('Y-m-d'))                        $lbl = 'Today';
    elseif ($day === date('Y-m-d', strtotime('-1 day'))) $lbl = 'Yesterday';
    else                                                 $lbl = date('D d M', $ts);
    return $hasTime ? $lbl . ', ' . date('g:i A', $ts) : $lbl;
}

$RENTALS = 'rentals';
$SALES   = 'sales';

$today      = date('Y-m-d');
$feePerDay  = (float)setting($pdo, 'late_fee', '5.00');
$grace      = (int)setting($pdo, 'grace_days', '0');

// ---------- Date range for the income chart: ?range=7 | 30 | month ----------
$range = $_GET['range'] ?? '7';
if (!in_array($range, ['7', '30', 'month'], true)) $range = '7';

if ($range === 'month') {
    $from = date('Y-m-01');
} else {
    $from = date('Y-m-d', strtotime('-' . ((int)$range - 1) . ' days'));
}
$nDays    = (int)round((strtotime($today) - strtotime($from)) / 86400) + 1;
$prevTo   = date('Y-m-d', strtotime($from . ' -1 day'));
$prevFrom = date('Y-m-d', strtotime($prevTo . ' -' . ($nDays - 1) . ' days'));

$periodName = ['7' => 'last 7 days', '30' => 'last 30 days', 'month' => 'this month'][$range];
$prevName   = ['7' => 'the 7 days before', '30' => 'the 30 days before', 'month' => 'the period before'][$range];

// ---------- Sales: find where the amount / date / customer live ----------
// Works with a total column on sales (or v_sales), or builds the total from sale_items (qty x price).
$amountCandidates = ['total_amount', 'total', 'amount', 'total_price', 'grand_total', 'sale_total', 'net_total', 'subtotal'];
$dateCandidates   = ['sold_at', 'sale_date', 'date_sold', 'sale_datetime', 'created_at', 'date', 'sold_on', 'transaction_date', 'datetime'];

$salesMode = null; $salesTable = $SALES;
$saleAmount = $saleDate = $iQty = $iPrice = $iFk = null;

$a = pickColumn($pdo, $SALES, $amountCandidates);
$d = pickColumn($pdo, $SALES, $dateCandidates);
if ($a && $d) {
    $salesMode = 'direct'; $saleAmount = $a; $saleDate = $d;
} else {
    $dBase  = pickColumn($pdo, 'sales', $dateCandidates);
    $iQty   = pickColumn($pdo, 'sale_items', ['quantity', 'qty']);
    $iPrice = pickColumn($pdo, 'sale_items', ['unit_price', 'price', 'price_each', 'selling_price', 'sale_price']);
    $iFk    = pickColumn($pdo, 'sale_items', ['sale_id']);
    if ($dBase && $iQty && $iPrice && $iFk) {
        $salesMode = 'items'; $salesTable = 'sales'; $saleDate = $dBase;
    }
}
$salesOk  = $salesMode !== null;
$saleCust = $salesOk ? pickColumn($pdo, $salesTable, ['customer_id']) : null;

// Sales totals per day between two dates
$salesByDay = function (string $f, string $t) use ($pdo, $salesMode, $SALES, $saleAmount, $saleDate, $iQty, $iPrice, $iFk): array {
    if ($salesMode === 'direct') {
        return rows($pdo, "SELECT DATE(`$saleDate`) AS d, SUM(`$saleAmount`) AS t FROM {$SALES}
                           WHERE DATE(`$saleDate`) BETWEEN ? AND ? GROUP BY DATE(`$saleDate`)", [$f, $t]);
    }
    if ($salesMode === 'items') {
        return rows($pdo, "SELECT DATE(s.`$saleDate`) AS d, SUM(si.`$iQty` * si.`$iPrice`) AS t
                           FROM sale_items si JOIN sales s ON s.sales_id = si.`$iFk`
                           WHERE DATE(s.`$saleDate`) BETWEEN ? AND ? GROUP BY DATE(s.`$saleDate`)", [$f, $t]);
    }
    return [];
};

// Income per day: sales on the sale date, rental fee on the day borrowed, late fee on the day returned.
// (Deposits are NOT income.)
$incomeByDay = function (string $f, string $t) use ($pdo, $RENTALS, $salesByDay): array {
    $days = dayBuckets($f, $t);
    foreach ($salesByDay($f, $t) as $r) {
        if (isset($days[$r['d']])) $days[$r['d']]['sales'] = (float)$r['t'];
    }
    foreach (rows($pdo, "SELECT date_borrowed AS d, SUM(days * daily_rate) AS t FROM {$RENTALS}
                         WHERE date_borrowed BETWEEN ? AND ? GROUP BY date_borrowed", [$f, $t]) as $r) {
        if (isset($days[$r['d']])) $days[$r['d']]['rental'] = (float)$r['t'];
    }
    foreach (rows($pdo, "SELECT DATE(p.paid_at) AS d, SUM(p.amount) AS t FROM payments p
                         WHERE p.purpose = 'penalty' AND DATE(p.paid_at) BETWEEN ? AND ? GROUP BY DATE(p.paid_at)", [$f, $t]) as $r) {
        if (isset($days[$r['d']])) $days[$r['d']]['penalty'] = (float)$r['t'];
    }
    return $days;
};

// ---------- Stat cards ----------
$bookTitles      = scalar($pdo, "SELECT COUNT(*) FROM books");
$customers       = scalar($pdo, "SELECT COUNT(*) FROM users WHERE role = 'customer'");
$activeCustomers = scalar($pdo, "SELECT COUNT(*) FROM users WHERE role = 'customer' AND status = 'active'");
$outOnRent       = scalar($pdo, "SELECT COUNT(*) FROM {$RENTALS} WHERE date_returned IS NULL");
$dueToday        = scalar($pdo, "SELECT COUNT(*) FROM {$RENTALS}
                                 WHERE date_returned IS NULL AND DATE_ADD(date_borrowed, INTERVAL days DAY) = ?", [$today]);
$overdue         = scalar($pdo, "SELECT COUNT(*) FROM {$RENTALS}
                                 WHERE date_returned IS NULL AND DATE_ADD(date_borrowed, INTERVAL days DAY) < ?", [$today]);
$lateFees        = $feePerDay * scalar($pdo,
    "SELECT COALESCE(SUM(GREATEST(DATEDIFF(?, DATE_ADD(date_borrowed, INTERVAL days DAY)) - ?, 0)), 0)
     FROM {$RENTALS} WHERE date_returned IS NULL AND DATE_ADD(date_borrowed, INTERVAL days DAY) < ?", [$today, $grace, $today]);

$stockCol = pickColumn($pdo, 'books', ['stock', 'copies_available', 'copies', 'quantity']);
$lowStock = $stockCol ? (int)scalar($pdo, "SELECT COUNT(*) FROM books WHERE `$stockCol` <= 2") : 0;

// ---------- Income for the chosen range (and the period before it, for comparison) ----------
$days      = $incomeByDay($from, $today);
$prevDays  = $incomeByDay($prevFrom, $prevTo);

$periodTotal = 0.0; $maxDay = 0.0;
foreach ($days as &$x) {
    $x['total'] = $x['sales'] + $x['rental'] + $x['penalty'];
    $periodTotal += $x['total'];
    $maxDay = max($maxDay, $x['total']);
}
unset($x);

$prevTotal = 0.0;
foreach ($prevDays as $x) $prevTotal += $x['sales'] + $x['rental'] + $x['penalty'];

$delta = $prevTotal > 0 ? (int)round(($periodTotal - $prevTotal) / $prevTotal * 100) : null;

$t = $days[$today];   // today's register (today is always inside the range)

// ---------- Recent transactions (last 7 days) ----------
$txFrom = date('Y-m-d', strtotime('-6 days'));
$tx = [];

if ($salesOk) {
    $join    = $saleCust ? "LEFT JOIN users u ON u.user_id = s.`$saleCust`" : "";
    $nameSel = $saleCust ? "u.first_name AS fn, u.last_name AS ln" : "NULL AS fn, NULL AS ln";

    if ($salesMode === 'direct') {
        $saleRows = rows($pdo, "SELECT s.`$saleAmount` AS amt, s.`$saleDate` AS ts, $nameSel FROM {$SALES} s $join
                                WHERE DATE(s.`$saleDate`) >= ? ORDER BY s.`$saleDate` DESC LIMIT 8", [$txFrom]);
    } else {
        $groupName = $saleCust ? ", u.first_name, u.last_name" : "";
        $saleRows = rows($pdo, "SELECT s.sales_id AS id, s.`$saleDate` AS ts, SUM(si.`$iQty` * si.`$iPrice`) AS amt, $nameSel
                                FROM sales s JOIN sale_items si ON si.`$iFk` = s.sales_id $join
                                WHERE DATE(s.`$saleDate`) >= ? GROUP BY s.sales_id, s.`$saleDate`$groupName
                                ORDER BY s.`$saleDate` DESC LIMIT 8", [$txFrom]);
    }
    foreach ($saleRows as $r) {
        $stamp = strtotime($r['ts']);
        $tx[] = ['name' => trim(($r['fn'] ?? '') . ' ' . ($r['ln'] ?? '')) ?: 'Walk-in customer',
                 'type' => 'Book Sale', 'cls' => 'tag-sale',
                 'when' => whenLabel($stamp, strlen((string)$r['ts']) > 10),
                 'amt' => (float)$r['amt'], 'sort' => $stamp];
    }
}

foreach (rows($pdo, "SELECT r.rental_id AS id, r.date_borrowed AS d, r.days * r.daily_rate AS rental_fee,
                            u.first_name AS fn, u.last_name AS ln
                     FROM {$RENTALS} r JOIN users u ON u.user_id = r.customer_id
                     WHERE r.date_borrowed >= ? ORDER BY r.date_borrowed DESC, r.rental_id DESC LIMIT 8", [$txFrom]) as $r) {
    $tx[] = ['name' => trim($r['fn'] . ' ' . $r['ln']), 'type' => 'Rental', 'cls' => 'tag-rental',
             'when' => whenLabel(strtotime($r['d']), false),
             'amt' => (float)$r['rental_fee'], 'sort' => strtotime($r['d']) + (int)$r['id']];
}

foreach (rows($pdo, "SELECT r.rental_id AS id, r.date_returned AS d, SUM(p.amount) AS late_fee,
                            u.first_name AS fn, u.last_name AS ln
                     FROM {$RENTALS} r
                     JOIN users u ON u.user_id = r.customer_id
                     JOIN penalties p ON p.rental_id = r.rental_id AND p.penalty_type = 'late'
                     WHERE r.date_returned >= ?
                     GROUP BY r.rental_id, r.date_returned, u.first_name, u.last_name
                     ORDER BY r.date_returned DESC, r.rental_id DESC LIMIT 8", [$txFrom]) as $r) {
    $tx[] = ['name' => trim($r['fn'] . ' ' . $r['ln']), 'type' => 'Late fee', 'cls' => 'tag-late',
             'when' => whenLabel(strtotime($r['d']), false),
             'amt' => (float)$r['late_fee'], 'sort' => strtotime($r['d']) + (int)$r['id']];
}

usort($tx, fn($a, $b) => $b['sort'] <=> $a['sort']);
$tx = array_slice($tx, 0, 8);

// ---------- On your radar: [tone, icon, title, subtitle, link] ----------
$radar = [];

$overdueRows = rows($pdo, "SELECT u.first_name AS fn, u.last_name AS ln FROM {$RENTALS} r
                           JOIN users u ON u.user_id = r.customer_id
                           WHERE r.date_returned IS NULL AND DATE_ADD(r.date_borrowed, INTERVAL r.days DAY) < ?
                           ORDER BY DATE_ADD(r.date_borrowed, INTERVAL r.days DAY)", [$today]);
if ($overdueRows) {
    $radar[] = ['danger', 'bx-time-five', plural(count($overdueRows), 'overdue rental'),
                nameList(array_map(fn($r) => trim($r['fn'] . ' ' . $r['ln']), $overdueRows)), $links['returns']];
}

$dueRows = rows($pdo, "SELECT u.first_name AS fn, u.last_name AS ln FROM {$RENTALS} r
                       JOIN users u ON u.user_id = r.customer_id
                       WHERE r.date_returned IS NULL AND DATE_ADD(r.date_borrowed, INTERVAL r.days DAY) = ?", [$today]);
if ($dueRows) {
    $radar[] = ['', 'bx-calendar', plural(count($dueRows), 'return') . ' due today',
                nameList(array_map(fn($r) => trim($r['fn'] . ' ' . $r['ln']), $dueRows)), $links['returns']];
}

$pendingRentRes = (int)scalar($pdo, "SELECT COUNT(*) FROM reservations WHERE type = 'rent' AND status IN ('pending','ready')");
if ($pendingRentRes) {
    $radar[] = ['', 'bx-bookmark', plural($pendingRentRes, 'rental reservation'), 'Waiting or ready to be fulfilled at the shop', $links['rent']];
}

$pendingBuyRes = (int)scalar($pdo, "SELECT COUNT(*) FROM reservations WHERE type = 'buy' AND status IN ('pending','ready')");
if ($pendingBuyRes) {
    $radar[] = ['', 'bx-bookmark', plural($pendingBuyRes, 'purchase reservation'), 'Waiting or ready to be fulfilled at the shop', $links['sell']];
}

if ($lowStock) {
    $radar[] = ['', 'bx-layer', plural($lowStock, 'low-stock title'), '2 copies or fewer available', $links['books']];
}

if ($isAdmin) {
    $pendingIds = (int)scalar($pdo, "SELECT COUNT(*) FROM customer_verifications cv
                                     JOIN users u ON u.user_id = cv.customer_id
                                     WHERE cv.status = 'pending' AND cv.reviewed_at IS NULL AND u.role = 'customer'");
    if ($pendingIds) $radar[] = ['', 'bx-id-card', plural($pendingIds, 'ID') . ' to verify', 'Readers waiting for approval', $links['verification']];
}

// ---------- Greeting ----------
$hour      = (int)date('G');
$greeting  = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$firstName = trim(explode(' ', trim($me['name'] ?? ''))[0] ?? '') ?: $roleLabel;

// ---------- Chart geometry ----------
$chartMax   = 150;                              // tallest bar in px
$labelEvery = $nDays <= 10 ? 1 : ($nDays <= 16 ? 2 : 5);
$showVals   = $nDays <= 7;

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
                    <h1><?= e($greeting) ?>, <?= e($firstName) ?></h1>
                    <p class="sub">Here's what's happening at Inkwell today.
                        <span class="updated">Updated <?= e(date('g:i A')) ?> · <a href="?range=<?= e($range) ?>">Refresh</a></span>
                    </p>
                </div>
                <a class="btn btn-outline" href="<?= e($links['reports']) ?>">View Reports</a>
            </div>

            <section class="stats">
                <a class="panel stat stat-link" href="<?= e($links['books']) ?>">
                    <span class="stat-icon"><i class="bx bx-book"></i></span>
                    <div class="stat-top">Book Titles</div>
                    <div class="stat-value"><?= number_format($bookTitles) ?>
                        <?php if ($lowStock) : ?><small><?= number_format($lowStock) ?> low stock</small><?php endif; ?>
                    </div>
                </a>
                <a class="panel stat stat-link" href="<?= e($links['customers']) ?>">
                    <span class="stat-icon"><i class="bx bx-group"></i></span>
                    <div class="stat-top">Customers</div>
                    <div class="stat-value"><?= number_format($customers) ?> <small><?= number_format($activeCustomers) ?> Active</small></div>
                </a>
                <a class="panel stat stat-link" href="<?= e($links['returns']) ?>">
                    <span class="stat-icon"><i class="bx bx-library"></i></span>
                    <div class="stat-top">Books Out on Rent</div>
                    <div class="stat-value"><?= number_format($outOnRent) ?> <small><?= number_format($dueToday) ?> due today</small></div>
                </a>
                <a class="panel stat stat-link<?= $overdue > 0 ? ' alert' : '' ?>" href="<?= e($links['returns']) ?>">
                    <span class="stat-icon"><i class="bx bx-error-circle"></i></span>
                    <div class="stat-top">Overdue</div>
                    <div class="stat-value"><?= number_format($overdue) ?> <small><?= peso($lateFees) ?> in late fees</small></div>
                </a>
            </section>

            <section class="grid">
                <!-- Income chart -->
                <div class="panel pad">
                    <div class="incomeHead">
                        <div>
                            <h2 class="panel-title">Income</h2>
                            <p class="panel-sub"><?= e(date('d M', strtotime($from))) ?> – <?= e(date('d M Y')) ?> · Sales, rentals and paid penalties</p>
                        </div>
                        <nav class="range-tabs" aria-label="Date range">
                            <a href="?range=7"     <?= $range === '7'     ? 'class="active" aria-current="true"' : '' ?>>7 days</a>
                            <a href="?range=30"    <?= $range === '30'    ? 'class="active" aria-current="true"' : '' ?>>30 days</a>
                            <a href="?range=month" <?= $range === 'month' ? 'class="active" aria-current="true"' : '' ?>>This month</a>
                        </nav>
                    </div>

                    <div class="incomeTotal">
                        <?= peso($periodTotal) ?>
                        <small><?= peso($t['total']) ?> today</small>
                        <?php if ($delta !== null) : ?>
                            <span class="delta <?= $delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'flat') ?>"
                                  title="Compared with <?= e($prevName) ?> (<?= peso($prevTotal) ?>)">
                                <i class="bx <?= $delta > 0 ? 'bx-trending-up' : ($delta < 0 ? 'bx-trending-down' : 'bx-minus') ?>"></i>
                                <?= abs($delta) ?>% vs <?= e($prevName) ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="legend" aria-hidden="true">
                        <span><i class="dot sales"></i>Sales</span>
                        <span><i class="dot rental"></i>Rentals</span>
                        <span><i class="dot penalty"></i>Penalties</span>
                    </div>

                    <div class="chart" style="--n: <?= (int)$nDays ?>" role="img"
                         aria-label="Income for the <?= e($periodName) ?>: <?= peso($periodTotal) ?> in total">
                        <?php $i = 0; foreach ($days as $d => $x) :
                            $barH = $maxDay > 0 ? (int)round($x['total'] / $maxDay * $chartMax) : 0;
                            $showLabel = ($i % $labelEvery === 0) || $d === $today;
                            $labelText = $nDays <= 7 ? date('D d', strtotime($d)) : date('j', strtotime($d));
                            $tip = date('D d M', strtotime($d)) . ' — Sales ' . peso($x['sales']) . ', Rentals ' . peso($x['rental'])
                                 . ', Penalties ' . peso($x['penalty']) . ' (Total ' . peso($x['total']) . ')';
                        ?>
                            <div class="col<?= $d === $today ? ' today' : '' ?>" title="<?= e($tip) ?>">
                                <span class="col-val"><?= ($showVals && $x['total'] > 0) ? peso($x['total']) : '' ?></span>
                                <div class="stack">
                                    <?php foreach (['sales', 'rental', 'penalty'] as $k) :
                                        if ($x[$k] <= 0 || $x['total'] <= 0) continue;
                                        $px = max(3, (int)round($x[$k] / $x['total'] * $barH)); ?>
                                        <span class="seg <?= $k ?>" style="height: <?= $px ?>px"></span>
                                    <?php endforeach; ?>
                                </div>
                                <span class="col-label"><?= $showLabel ? e($labelText) : '&nbsp;' ?></span>
                            </div>
                        <?php $i++; endforeach; ?>

                        <?php if ($periodTotal <= 0) : ?>
                            <div class="chart-empty">
                                <i class="bx bx-bar-chart-alt-2"></i>
                                <strong>No income recorded yet</strong>
                                <span>Sales, rentals and late fees will show up here as they happen.</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!$salesOk) : ?>
                        <?php if ($isAdmin) :
                            $found = tableColumns($pdo, $SALES); ?>
                            <p class="note diag">Sales aren't in this chart yet. The page couldn't find an amount and a date column in
                                <code><?= e($SALES) ?></code><?= $found ? ' (columns found: ' . e(implode(', ', $found)) . ')' : ' (table not found)' ?>.
                                Add your column names to <code>$amountCandidates</code> / <code>$dateCandidates</code> in this file.</p>
                        <?php else : ?>
                            <p class="note">Sales aren't included in this chart yet.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <!-- Today's register -->
                <div class="panel pad">
                    <h2 class="panel-title">Today's Register</h2>
                    <p class="panel-sub"><?= e(date('l, d F')) ?></p>

                    <div class="line"><span>Book Sales</span><strong><?= peso($t['sales']) ?></strong></div>
                    <div class="line"><span>Rental Income</span><strong><?= peso($t['rental']) ?></strong></div>
                    <div class="line"><span>Penalties Collected</span><strong><?= peso($t['penalty']) ?></strong></div>
                    <div class="line line-total"><span>Total today</span><strong><?= peso($t['total']) ?></strong></div>

                    <div class="btn-row">
                        <a class="btn btn-primary btn-full" href="<?= e($links['sell']) ?>">+ New Sale</a>
                        <a class="btn btn-primary btn-full" href="<?= e($links['rent']) ?>">+ New Rental</a>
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
                            <p class="panel-sub">Latest activity from the last 7 days</p>
                        </div>
                        <a href="<?= e($links['reports']) ?>" class="link">View All</a>
                    </div>

                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>CUSTOMER</th>
                                    <th>TRANSACTION</th>
                                    <th>WHEN</th>
                                    <th>AMOUNT</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$tx) : ?>
                                <tr><td colspan="4" class="empty-note">No transactions in the last 7 days.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($tx as $r) : ?>
                                <tr>
                                    <td><?= e($r['name']) ?></td>
                                    <td><span class="badge tag <?= e($r['cls']) ?>"><?= e($r['type']) ?></span></td>
                                    <td><?= e($r['when']) ?></td>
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
                        <div class="empty-state">
                            <i class="bx bx-check-circle"></i>
                            <strong>All caught up</strong>
                            <span>Nothing needs follow-up right now.</span>
                        </div>
                    <?php endif; ?>
                    <?php foreach ($radar as [$tone, $icon, $title, $sub, $href]) : ?>
                        <a class="item" href="<?= e($href) ?>">
                            <div class="icons <?= e($tone === 'danger' ? 'danger' : 'soft') ?>"><i class="bx <?= e($icon) ?>"></i></div>
                            <div><strong><?= e($title) ?></strong><span><?= e($sub) ?></span></div>
                            <i class="bx bx-chevron-right item-go"></i>
                        </a>
                    <?php endforeach; ?>

                    <a href="<?= e($links['returns']) ?>" class="btn btn-outline btn-full">Manage Returns</a>
                </div>
            </section>
        </main>
    </div>
</div>