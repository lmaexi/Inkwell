<?php
session_start();
require '../../database/connection.php';

// ---------- Must be logged in ----------
$sess = $_SESSION['user'] ?? null;
if (!$sess) {
    header('Location: ../login.php');
    exit;
}

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function peso($n) {
    $n = (float)$n;
    return '₱' . number_format($n, $n == floor($n) ? 0 : 2);
}

$cid = (int)$sess['id'];

// ---------- Filters ----------
$type  = $_GET['type'] ?? 'all';       // all | purchase | rental
$range = $_GET['range'] ?? 'all';      // all | 30d | 3m
if (!in_array($type, ['all', 'purchase', 'rental'], true)) $type = 'all';
if (!in_array($range, ['all', '30d', '3m'], true)) $range = 'all';

$since = ['all' => null, '30d' => date('Y-m-d', strtotime('-30 days')), '3m' => date('Y-m-d', strtotime('-3 months'))][$range];

// ---------- Numbers for the top cards (always all time) ----------
$s = $pdo->prepare(
    "SELECT COALESCE(SUM(si.quantity),0) books,
            COALESCE(SUM(si.quantity * si.unit_price),0) paid,
            COUNT(DISTINCT s.sales_id) n, MIN(s.sold_at) first
     FROM sales s JOIN sale_items si ON si.sale_id = s.sales_id
     WHERE s.customer_id = ?"
);
$s->execute([$cid]);
$sum = $s->fetch();

$r = $pdo->prepare(
    "SELECT COUNT(DISTINCT r.rental_id) n,
            COALESCE(SUM(r.days * r.daily_rate + COALESCE(p.amount,0)),0) paid,
            MIN(r.date_borrowed) first
     FROM rentals r
     LEFT JOIN (
        SELECT rental_id, SUM(amount) AS amount FROM penalties WHERE status = 'paid' GROUP BY rental_id
     ) p ON p.rental_id = r.rental_id
     WHERE r.customer_id = ? AND r.date_returned IS NOT NULL"
);
$r->execute([$cid]);
$rsum = $r->fetch();

$txCount = (int)$sum['n'] + (int)$rsum['n'];
$firstDates = array_filter([$sum['first'], $rsum['first']]);
$since_txt = $firstDates ? date('F Y', strtotime(min($firstDates))) : null;

// ---------- The list ----------
$rows = [];

if ($type !== 'rental') {
    $q = "SELECT s.sales_id AS id, si.quantity, si.quantity * si.unit_price AS total,
                 s.sold_at AS d, b.title, a.name AS author
          FROM sales s
          JOIN sale_items si ON si.sale_id = s.sales_id
          JOIN books b ON b.book_id = si.book_id
          LEFT JOIN authors a ON a.author_id = b.author_id
          WHERE s.customer_id = ?" . ($since ? " AND DATE(s.sold_at) >= ?" : "") . " ORDER BY s.sold_at DESC LIMIT 200";
    $st = $pdo->prepare($q);
    $st->execute($since ? [$cid, $since] : [$cid]);
    foreach ($st as $x) {
        $rows[] = [
            'ts'     => strtotime($x['d']),
            'ref'    => 'S-' . str_pad($x['id'], 4, '0', STR_PAD_LEFT),
            'title'  => $x['title'],
            'meta'   => $x['author'] . ' · ' . (int)$x['quantity'] . ((int)$x['quantity'] === 1 ? ' copy' : ' copies'),
            'kind'   => 'Purchase',
            'amount' => (float)$x['total'],
            'status' => 'Completed',
        ];
    }
}

if ($type !== 'purchase') {
    $q = "SELECT r.rental_id AS id, r.days, r.days * r.daily_rate AS rental_fee,
                 COALESCE(SUM(CASE WHEN p.status = 'paid' THEN p.amount ELSE 0 END),0) AS penalties_paid,
                 r.date_borrowed, r.date_returned, b.title
          FROM rentals r
          JOIN books b ON b.book_id = r.book_id
          LEFT JOIN penalties p ON p.rental_id = r.rental_id
          WHERE r.customer_id = ? AND r.date_returned IS NOT NULL"
          . ($since ? " AND r.date_returned >= ?" : "")
          . " GROUP BY r.rental_id, r.days, r.daily_rate, r.date_borrowed, r.date_returned, b.title
             ORDER BY r.date_returned DESC LIMIT 200";
    $st = $pdo->prepare($q);
    $st->execute($since ? [$cid, $since] : [$cid]);
    foreach ($st as $x) {
        $days = (int)$x['days'];
        $meta = date('d M', strtotime($x['date_borrowed'])) . '–' . date('d M', strtotime($x['date_returned']))
              . ' · ' . $days . ' day' . ($days === 1 ? '' : 's');
        if ($days > 0 && (float)$x['rental_fee'] > 0) {
            $meta .= ' × ' . peso($x['rental_fee'] / $days);
        }
        if ((float)$x['penalties_paid'] > 0) {
            $meta .= ' + ' . peso($x['penalties_paid']) . ' paid penalties';
        }
        $rows[] = [
            'ts'     => strtotime($x['date_returned']),
            'ref'    => 'R-' . str_pad($x['id'], 4, '0', STR_PAD_LEFT),
            'title'  => $x['title'],
            'meta'   => $meta,
            'kind'   => 'Rental',
            'amount' => (float)$x['rental_fee'] + (float)$x['penalties_paid'],
            'status' => (float)$x['penalties_paid'] > 0 ? 'Returned with charges' : 'Returned',
        ];
    }
}

usort($rows, fn($a, $b) => $b['ts'] <=> $a['ts']);
$shownTotal = array_sum(array_column($rows, 'amount'));

$tabs = ['all' => 'All transactions', 'purchase' => 'Purchases', 'rental' => 'Rentals'];
$ranges = ['all' => 'All dates', '30d' => 'Last 30 days', '3m' => 'Last 3 months'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My History | Inkwell</title>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Nunito:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../../Styles/shared/base.css">
    <link rel="stylesheet" href="../../Styles/user/myhistory.css">
</head>
<body>
    <div class="page">

        <?php include '../../includes/readerbar.php'; ?>

        <main class="content container">
            <div class="page-head">
                <div>
                    <h1>My History</h1>
                    <p class="sub">The chapters you've finished. Revisit your past purchases and returned rentals.</p>
                </div>
                <time class="today" datetime="<?= date('Y-m-d') ?>"><?= date('l, d M Y') ?></time>
            </div>

            <!-- Summary -->
            <div class="stats">
                <section class="panel stat">
                    <i class="bx bx-shopping-bag"></i>
                    <div>
                        <span class="stat-label">Past purchases</span>
                        <strong class="stat-value"><?= (int)$sum['books'] ?> book<?= (int)$sum['books'] === 1 ? '' : 's' ?></strong>
                        <small><?= peso($sum['paid']) ?> in purchases</small>
                    </div>
                </section>
                <section class="panel stat">
                    <i class="bx bx-check-square"></i>
                    <div>
                        <span class="stat-label">Returned rentals</span>
                        <strong class="stat-value"><?= (int)$rsum['n'] ?> book<?= (int)$rsum['n'] === 1 ? '' : 's' ?></strong>
                        <small><?= peso($rsum['paid']) ?> in rental fees</small>
                    </div>
                </section>
                <section class="panel stat">
                    <i class="bx bx-history"></i>
                    <div>
                        <span class="stat-label">Your reading journey</span>
                        <strong class="stat-value"><?= $txCount ?> transaction<?= $txCount === 1 ? '' : 's' ?></strong>
                        <small><?= $since_txt ? 'Since ' . e($since_txt) : 'Your first chapter awaits' ?></small>
                    </div>
                </section>
            </div>

            <!-- Filters -->
            <form class="toolbar" method="get" action="myhistory.php">
                <input type="hidden" name="type" value="<?= e($type) ?>">

                <div class="tabs" role="group" aria-label="Filter transactions">
                    <?php foreach ($tabs as $key => $label) : ?>
                        <button type="submit" name="type" value="<?= $key ?>" class="tab"
                                aria-pressed="<?= $type === $key ? 'true' : 'false' ?>"><?= $label ?></button>
                    <?php endforeach; ?>
                </div>

                <select class="date-select" name="range" aria-label="Date range" onchange="this.form.submit()">
                    <?php foreach ($ranges as $key => $label) : ?>
                        <option value="<?= $key ?>"<?= $range === $key ? ' selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </form>

            <!-- History table -->
            <section class="panel">
                <div class="panel-head">
                    <div>
                        <h2 class="panel-title">Past purchases &amp; rentals</h2>
                        <p class="panel-sub">Completed transactions only. Your current books are in My Rentals.</p>
                    </div>
                    <span class="sort-note">Most recent first</span>
                </div>

                <div class="table-wrap">
                    <table class="history">
                        <thead>
                            <tr>
                                <th>Date / Reference</th>
                                <th>Book</th>
                                <th>Type</th>
                                <th>Amount</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$rows) : ?>
                            <tr>
                                <td colspan="5" class="hist-empty">
                                    <?= $txCount ? 'No transactions in this view.' : 'Nothing here yet. Your finished purchases and returned rentals will appear here.' ?>
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php foreach ($rows as $x) : ?>
                            <tr>
                                <td><span class="tx-date"><?= date('d M Y', $x['ts']) ?></span><span class="tx-ref"><?= e($x['ref']) ?></span></td>
                                <td><span class="tx-title"><?= e($x['title']) ?></span><span class="tx-meta"><?= e($x['meta']) ?></span></td>
                                <td><span class="chip<?= $x['kind'] === 'Rental' ? ' neutral' : '' ?>"><?= $x['kind'] ?></span></td>
                                <td><?= peso($x['amount']) ?></td>
                                <td><?= e($x['status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="table-foot">
                    <span>Showing <?= count($rows) ?> of <?= $txCount ?> transaction<?= $txCount === 1 ? '' : 's' ?></span>
                    <strong>Total paid: <?= peso($shownTotal) ?></strong>
                </div>
            </section>

            <p class="footnote"><i class="bx bx-info-circle"></i> Rental amounts show paid rental fees and any late fees. Refundable deposits are not included.</p>
        </main>

        <footer class="site-foot">
            <div class="container">
                <span>© <?= date('Y') ?> Inkwell. All rights reserved.</span>
                <span>Need a hand? Visit the Inkwell main shop.</span>
            </div>
        </footer>
    </div>
</body>
</html>