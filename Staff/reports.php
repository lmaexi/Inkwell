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

// ---------- Admin and staff only ----------
$me = $_SESSION['user'] ?? null;
$user = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status FROM users WHERE id = ?");
    $s->execute([(int)$me['id']]);
    $user = $s->fetch();
}
if (!$user || $user['status'] !== 'active' || !in_array($user['role'], ['admin', 'staff'], true)) {
    header('Location: ../pages/login.php');   // adjust to your login page
    exit;
}
$isAdmin = $user['role'] === 'admin';

// ---------- Helpers (a missing table or column never crashes the page) ----------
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

function scalar(PDO $pdo, string $sql, array $params = []): float {
    $r = rows($pdo, $sql, $params);
    return $r ? (float)array_values($r[0])[0] : 0.0;
}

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

// After the 3NF change, totals / due dates / rental fees come from the views v_sales and v_rentals.
// Before the change (or if a view is missing) the plain tables are used, so the page works either way.
function source(PDO $pdo, string $preferred, string $fallback): string {
    try { $pdo->query("SELECT 1 FROM `$preferred` LIMIT 1"); return $preferred; }
    catch (PDOException $ex) { return $fallback; }
}
$RENTALS = source($pdo, 'v_rentals', 'rentals');
$SALES   = source($pdo, 'v_sales', 'sales');

$today     = date('Y-m-d');
$feePerDay = (float)setting($pdo, 'late_fee', '5.00');
$grace     = (int)setting($pdo, 'grace_days', '0');

// ---------- Sales table: find the columns (add your names to a list if not found) ----------
$saleAmount = pickColumn($pdo, $SALES, ['total_amount', 'total', 'amount', 'total_price', 'grand_total']);
$saleDate   = pickColumn($pdo, $SALES, ['sold_at', 'sale_date', 'date_sold', 'created_at', 'date']);
$saleBook   = pickColumn($pdo, $SALES, ['book_id']);
$saleQty    = pickColumn($pdo, $SALES, ['quantity', 'qty', 'copies']);
$salesOk    = $saleAmount && $saleDate;

$authorCol  = pickColumn($pdo, 'books', ['author', 'author_name']);
$stockCol   = pickColumn($pdo, 'books', ['stock', 'copies_available', 'copies', 'quantity']);

// ---------- Report period: this month and the 5 months before it ----------
$months = [];
for ($i = 5; $i >= 0; $i--) {
    $ts = strtotime(date('Y-m-01') . " -$i month");
    $months[date('Y-m', $ts)] = ['label' => date('M', $ts), 'full' => date('F', $ts), 'year' => date('Y', $ts),
                                 'sales' => 0.0, 'rental' => 0.0, 'penalty' => 0.0, 'total' => 0.0];
}
$start    = array_key_first($months) . '-01';
$curKey   = date('Y-m');
$firstM   = reset($months);
$lastM    = end($months);
$periodLabel = $firstM['year'] === $lastM['year']
    ? $firstM['full'] . ' – ' . $lastM['full'] . ' ' . $lastM['year']
    : $firstM['full'] . ' ' . $firstM['year'] . ' – ' . $lastM['full'] . ' ' . $lastM['year'];

// ---------- Income per month ----------
// Sales: on the sale date.  Rentals: rental fee on the day borrowed.
// Penalties: late fee on the day the book was returned.  Deposits are NOT income.
if ($salesOk) {
    foreach (rows($pdo, "SELECT DATE_FORMAT(`$saleDate`, '%Y-%m') AS ym, SUM(`$saleAmount`) AS t
                         FROM {$SALES} WHERE DATE(`$saleDate`) >= ? GROUP BY ym", [$start]) as $r) {
        if (isset($months[$r['ym']])) $months[$r['ym']]['sales'] = (float)$r['t'];
    }
}
foreach (rows($pdo, "SELECT DATE_FORMAT(date_borrowed, '%Y-%m') AS ym, SUM(rental_fee) AS t
                     FROM {$RENTALS} WHERE date_borrowed >= ? GROUP BY ym", [$start]) as $r) {
    if (isset($months[$r['ym']])) $months[$r['ym']]['rental'] = (float)$r['t'];
}
foreach (rows($pdo, "SELECT DATE_FORMAT(date_returned, '%Y-%m') AS ym, SUM(late_fee) AS t
                     FROM {$RENTALS} WHERE date_returned >= ? GROUP BY ym", [$start]) as $r) {
    if (isset($months[$r['ym']])) $months[$r['ym']]['penalty'] = (float)$r['t'];
}

$maxMonth = 0.0;
foreach ($months as $k => &$m) {
    $m['total'] = $m['sales'] + $m['rental'] + $m['penalty'];
    $maxMonth = max($maxMonth, $m['total']);
}
unset($m);
$cur = $months[$curKey];

// ---------- Overdue rentals (late fee = days late after grace x fee per day) ----------
$overdue = [];
$totalPenalty = 0.0;
foreach (rows($pdo,
    "SELECT r.id, r.customer_id, r.due_date, DATEDIFF(?, r.due_date) AS past,
            u.first_name AS fn, u.last_name AS ln, b.title
     FROM {$RENTALS} r
     JOIN customers c ON c.id = r.customer_id
     JOIN users u     ON u.id = c.user_id
     JOIN books b     ON b.id = r.book_id
     WHERE r.date_returned IS NULL AND r.due_date < ?
     ORDER BY r.due_date ASC, r.id ASC", [$today, $today]) as $r) {
    $past = (int)$r['past'];
    $late = max(0, $past - $grace);
    $fee  = $late * $feePerDay;
    $totalPenalty += $fee;
    $overdue[] = [
        'id'    => (int)$r['id'],
        'cust'  => (int)$r['customer_id'],
        'name'  => trim($r['fn'] . ' ' . $r['ln']),
        'title' => $r['title'],
        'due'   => date('d M Y', strtotime($r['due_date'])),
        'past'  => $past,
        'late'  => $late,
        'fee'   => $fee,
    ];
}
$overdueAccounts = count(array_unique(array_column($overdue, 'cust')));

// ---------- Most rented / best sellers / low stock ----------
$authorSel = $authorCol ? "b.`$authorCol`" : "''";
$mostRented = rows($pdo,
    "SELECT b.title, $authorSel AS author, COUNT(*) AS n
     FROM {$RENTALS} r JOIN books b ON b.id = r.book_id
     WHERE r.date_borrowed >= ?
     GROUP BY r.book_id, b.title, $authorSel
     ORDER BY n DESC, b.title ASC LIMIT 5", [$start]);

$bestSellers = [];
if ($salesOk && $saleBook) {
    $qtyExpr = $saleQty ? "SUM(s.`$saleQty`)" : "COUNT(*)";
    $bestSellers = rows($pdo,
        "SELECT b.title, $qtyExpr AS sold, SUM(s.`$saleAmount`) AS rev
         FROM {$SALES} s JOIN books b ON b.id = s.`$saleBook`
         WHERE DATE(s.`$saleDate`) >= ?
         GROUP BY s.`$saleBook`, b.title
         ORDER BY sold DESC, b.title ASC LIMIT 5", [$start]);
}

$lowStock = [];
$lowCount = 0;
if ($stockCol) {
    $lowStock = rows($pdo, "SELECT title, `$stockCol` AS stock FROM books WHERE `$stockCol` <= 2 ORDER BY `$stockCol` ASC, title ASC LIMIT 6");
    $lowCount = (int)scalar($pdo, "SELECT COUNT(*) FROM books WHERE `$stockCol` <= 2");
}

// ---------- Export (CSV) ----------
if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bookstore-report-' . $today . '.csv"');
    $out = fopen('php://output', 'w');
    $safe = fn($v) => preg_match('/^[=+\-@]/', (string)$v) ? "'" . $v : $v;   // stops spreadsheet formulas

    fputcsv($out, ['Income per month (' . $periodLabel . ')']);
    fputcsv($out, ['Month', 'Book sales', 'Rental income', 'Paid penalties', 'Total']);
    foreach ($months as $m) fputcsv($out, [$m['full'] . ' ' . $m['year'], $m['sales'], $m['rental'], $m['penalty'], $m['total']]);

    fputcsv($out, []);
    fputcsv($out, ['Unpaid penalties as of ' . $today]);
    fputcsv($out, ['Customer', 'Book', 'Due date', 'Days late', 'Late fee']);
    foreach ($overdue as $o) fputcsv($out, array_map($safe, [$o['name'], $o['title'], $o['due'], $o['past'], $o['fee']]));

    fputcsv($out, []);
    fputcsv($out, ['Most rented books']);
    fputcsv($out, ['Book', 'Author', 'Rentals']);
    foreach ($mostRented as $r) fputcsv($out, array_map($safe, [$r['title'], $r['author'], $r['n']]));

    fputcsv($out, []);
    fputcsv($out, ['Best sellers']);
    fputcsv($out, ['Book', 'Sold', 'Sales']);
    foreach ($bestSellers as $r) fputcsv($out, array_map($safe, [$r['title'], $r['sold'], $r['rev']]));
    exit;
}

$currentPage = 'reports';
$pageTitle   = 'Reports';
$extraCss    = '../Styles/staff/reports.css';
include '../includes/header.php';
?>

<div class="layout">

    <?php include '../includes/sidebar.php'; ?>

    <div class="main">

        <?php include '../includes/topbar.php'; ?>

        <main class="content reports">
            <div class="card-head">
                <div>
                    <h1>Reports</h1>
                    <p class="sub">A clear view of income, popular reads and what needs your attention.</p>
                </div>
                <a class="btn btn-outline" href="reports.php?export=1"><i class="bx bx-download"></i> Export report</a>
            </div>

            <div class="period">
                <div class="period-left">
                    <i class="bx bx-calendar"></i>
                    <strong><?= e($periodLabel) ?></strong>
                    <span class="badge"><?= e($cur['full']) ?> is month to date</span>
                </div>
                <span>Updated <?= e(date('d M Y, g:i A')) ?></span>
            </div>

            <!-- KPIs -->
            <div class="kpis">
                <section class="panel kpi">
                    <span class="tile"><i class="bx bx-wallet"></i></span>
                    <div>
                        <span class="kpi-label"><?= e($cur['full']) ?> income</span>
                        <strong class="kpi-value"><?= peso($cur['total']) ?></strong>
                        <small>Excludes refundable deposits.</small>
                    </div>
                </section>
                <section class="panel kpi<?= $totalPenalty > 0 ? ' alert' : '' ?>">
                    <span class="tile"><i class="bx bx-receipt"></i></span>
                    <div>
                        <span class="kpi-label">Outstanding penalties</span>
                        <strong class="kpi-value"><?= peso($totalPenalty) ?></strong>
                        <small><?= plural($overdueAccounts, 'overdue rental account') ?></small>
                    </div>
                </section>
                <section class="panel kpi">
                    <span class="tile"><i class="bx bx-layer"></i></span>
                    <div>
                        <span class="kpi-label">Low-stock titles</span>
                        <strong class="kpi-value"><?= $lowCount ?></strong>
                        <small>2 copies or fewer available</small>
                    </div>
                </section>
            </div>

            <!-- Chart + overdue -->
            <div class="rep-split">
                <section class="panel pad rep-chart">
                    <h2 class="panel-title">Income per Month</h2>
                    <p class="panel-sub">Collected sales, rental fees and paid penalties · <?= e($lastM['year']) ?></p>

                    <div class="bars">
                        <?php foreach ($months as $key => $m) :
                            $h = $maxMonth > 0 ? max(6, (int)round($m['total'] / $maxMonth * 150)) : 6; ?>
                            <div class="bar-col<?= $key === $curKey ? ' today' : '' ?>">
                                <span class="bar-val"><?= $m['total'] > 0 ? peso($m['total']) : '' ?></span>
                                <div class="bar" style="height: <?= $h ?>px"></div>
                                <span><?= e($m['label']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="chart-totals">
                        <div><span>Book sales</span><strong><?= peso($cur['sales']) ?></strong></div>
                        <div><span>Rental income</span><strong><?= peso($cur['rental']) ?></strong></div>
                        <div><span>Paid penalties</span><strong><?= peso($cur['penalty']) ?></strong></div>
                    </div>

                    <?php if (!$salesOk) : ?>
                        <p class="rep-note">Sales aren't included yet: the "sales" table needs an amount column (like total or amount) and a date column.</p>
                    <?php endif; ?>
                </section>

                <section class="panel pad">
                    <div class="panel-head">
                        <div>
                            <h2 class="panel-title">Overdue Rentals</h2>
                            <p class="panel-sub">As of <?= e(date('d M')) ?> · <?= e(peso($feePerDay)) ?> per late day</p>
                        </div>
                        <?php if ($overdue) : ?>
                            <span class="badge danger"><?= count($overdue) ?> overdue</span>
                        <?php else : ?>
                            <span class="badge">All clear</span>
                        <?php endif; ?>
                    </div>

                    <div class="overdue">
                        <?php if (!$overdue) : ?>
                            <p class="od-title">No overdue rentals right now.</p>
                        <?php endif; ?>
                        <?php foreach (array_slice($overdue, 0, 4) as $o) : ?>
                            <div class="od-item">
                                <div class="od-top"><strong><?= e($o['name']) ?></strong><span class="od-fee"><?= peso($o['fee']) ?></span></div>
                                <p class="od-title"><?= e($o['title']) ?></p>
                                <div class="od-due">
                                    <span>Due <?= e($o['due']) ?></span>
                                    <span class="badge danger"><?= plural($o['past'], 'day') ?> late</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <a href="return.php" class="btn btn-outline btn-block">Manage returns <i class="bx bx-right-arrow-alt"></i></a>
                </section>
            </div>

            <!-- Most rented + best sellers -->
            <div class="rep-duo">
                <section class="panel">
                    <div class="tableHead">
                        <div>
                            <h2 class="panel-title">Most Rented Books</h2>
                            <p class="panel-sub"><?= e($periodLabel) ?> · Completed and active rentals</p>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="rep-table">
                            <thead><tr><th>Book</th><th>Author</th><th class="num">Rentals</th></tr></thead>
                            <tbody>
                            <?php if (!$mostRented) : ?>
                                <tr><td colspan="3" class="muted">No rentals in this period yet.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($mostRented as $r) : ?>
                                <tr><td><?= e($r['title']) ?></td><td class="muted"><?= e($r['author']) ?></td><td class="num"><?= (int)$r['n'] ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="panel">
                    <div class="tableHead">
                        <div>
                            <h2 class="panel-title">Best Sellers</h2>
                            <p class="panel-sub"><?= e($periodLabel) ?> · Ranked by copies sold</p>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="rep-table">
                            <thead><tr><th>Book</th><th class="num">Sold</th><th class="num">Sales</th></tr></thead>
                            <tbody>
                            <?php if (!$bestSellers) : ?>
                                <tr><td colspan="3" class="muted"><?= ($salesOk && $saleBook) ? 'No sales in this period yet.' : 'Needs a book_id column in the sales table.' ?></td></tr>
                            <?php endif; ?>
                            <?php foreach ($bestSellers as $r) : ?>
                                <tr><td><?= e($r['title']) ?></td><td class="num"><?= (int)$r['sold'] ?></td><td class="num"><?= peso($r['rev']) ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <!-- Low stock + unpaid penalties -->
            <div class="rep-duo">
                <section class="panel">
                    <div class="tableHead">
                        <div>
                            <h2 class="panel-title">Low Stock</h2>
                            <p class="panel-sub">Reorder alert · 2 copies or fewer available</p>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="rep-table">
                            <thead><tr><th>Book</th><th class="num">Stock</th><th>Status</th></tr></thead>
                            <tbody>
                            <?php if (!$lowStock) : ?>
                                <tr><td colspan="3" class="muted"><?= $stockCol ? 'Every title has more than 2 copies.' : 'Needs a stock column in the books table.' ?></td></tr>
                            <?php endif; ?>
                            <?php foreach ($lowStock as $r) : ?>
                                <tr>
                                    <td><?= e($r['title']) ?></td>
                                    <td class="num"><?= (int)$r['stock'] ?></td>
                                    <td><span class="badge<?= (int)$r['stock'] === 0 ? ' neutral' : '' ?>"><?= (int)$r['stock'] === 0 ? 'Sold Out' : 'Available' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="panel">
                    <div class="tableHead">
                        <div>
                            <h2 class="panel-title">Unpaid Penalties</h2>
                            <p class="panel-sub">Accrued through <?= e(date('d M Y')) ?> · Total outstanding: <?= peso($totalPenalty) ?></p>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="rep-table">
                            <thead><tr><th>Customer</th><th class="num">Late fee</th><th class="num">Action</th></tr></thead>
                            <tbody>
                            <?php if (!$overdue) : ?>
                                <tr><td colspan="3" class="muted">No unpaid penalties.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($overdue as $o) : ?>
                                <tr>
                                    <td><?= e($o['name']) ?><span class="cust-ref">BH-R<?= str_pad((string)$o['id'], 4, '0', STR_PAD_LEFT) ?> · <?= $o['late'] ?> day<?= $o['late'] === 1 ? '' : 's' ?> × <?= e(peso($feePerDay)) ?></span></td>
                                    <td class="num fee"><?= peso($o['fee'], 2) ?></td>
                                    <td class="num"><a href="return.php" class="btn btn-outline btn-sm">Settle</a></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="rep-note">Late fees are collected when the book is returned. Use Settle to open Returns.</p>
                </section>
            </div>

            <p class="footnote"><i class="bx bx-shield-quarter"></i> Income excludes refundable deposits. <?= e($cur['full']) ?> totals cover 01–<?= e(date('d M')) ?>; inventory reflects current available stock.</p>
        </main>
    </div>
</div>