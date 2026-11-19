<?php
session_start();
require '../../database/connection.php';          // gives $pdo
date_default_timezone_set('Asia/Manila');

// Shop settings (late fee, grace period, books per reader). Falls back to defaults if the helper isn't there.
$settingsFile = __DIR__ . '/../../includes/settings.php';
if (is_file($settingsFile)) require_once $settingsFile;
if (!function_exists('setting')) {
    function setting($pdo, $key, $default = null) { return $default; }
}
if (!function_exists('e')) {
    function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
}

// ---------- Readers only ----------
$me = $_SESSION['user'] ?? null;
$db = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status, session_version FROM users WHERE id = ?");
    $s->execute([$me['id']]);
    $db = $s->fetch();
}
if (!$me || !$db || $db['role'] !== 'customer' || $db['status'] !== 'active'
    || (isset($me['version']) && (int)$me['version'] !== (int)$db['session_version'])) {
    header('Location: /BookStore/pages/login.php');   // adjust to your login page
    exit;
}
$userId = (int)$me['id'];

// ---------- Settings ----------
$feePerDay = (float)setting($pdo, 'late_fee', '5.00');
$grace     = (int)setting($pdo, 'grace_days', '0');
$maxBooks  = max(1, (int)setting($pdo, 'books_per_reader', '3'));

function peso($n) { return '₱' . rtrim(rtrim(number_format((float)$n, 2), '0'), '.'); }

// ---------- This reader's active rentals ----------
// rentals(id, customer_id, book_id, days, date_borrowed, due_date, date_returned, deposit, rental_fee, late_fee, ...)
// customers(id, user_id)    books(id, title, author, ...)
// The daily rate is worked out from the rental itself (rental_fee / days).
$rows = [];
$dbError = false;
try {
    $q = $pdo->prepare(
        "SELECT r.id, r.date_borrowed, r.due_date, b.title, b.author,
                ROUND(r.rental_fee / NULLIF(r.days, 0), 2) AS rate
         FROM rentals r
         JOIN customers c ON c.id = r.customer_id
         JOIN books b     ON b.id = r.book_id
         WHERE c.user_id = ? AND r.date_returned IS NULL
         ORDER BY r.due_date ASC"
    );
    $q->execute([$userId]);
    $rows = $q->fetchAll();
} catch (PDOException $ex) {
    error_log($ex->getMessage());
    $dbError = true;
}

// ---------- Work out status and late fee for each rental ----------
$today = new DateTimeImmutable('today');
$items = [];
$totalFee = 0;
$dueToday = [];
$overdue  = [];
$covers   = ['dark', 'soft', ''];

foreach ($rows as $i => $r) {
    $due  = (new DateTimeImmutable($r['due_date']))->setTime(0, 0);
    $diff = (int)$today->diff($due)->format('%r%a');       // days until due (negative = past due)

    $daysPast = $diff < 0 ? -$diff : 0;
    $lateDays = max(0, $daysPast - $grace);
    $fee      = $lateDays * $feePerDay;
    $totalFee += $fee;

    if ($daysPast > 0) {
        $chip = ['danger', 'Overdue'];
        $note = $daysPast . ' day' . ($daysPast === 1 ? '' : 's') . ' late';
        $noteClass = 'late';
        $overdue[] = $r['title'];
    } elseif ($diff === 0) {
        $chip = ['warn', 'Due soon'];  $note = 'Due today';    $noteClass = 'today-warn';
        $dueToday[] = $r['title'];
    } elseif ($diff === 1) {
        $chip = ['warn', 'Due soon'];  $note = 'Due tomorrow'; $noteClass = 'today-warn';
    } else {
        $chip = ['', 'On time'];       $note = $diff . ' days remaining'; $noteClass = '';
    }

    $items[] = [
        'title'    => $r['title'],
        'author'   => $r['author'],
        'rate'     => $r['rate'] ?? 0,
        'borrowed' => date('d M Y', strtotime($r['date_borrowed'])),
        'due'      => $due->format('d M Y'),
        'chip'     => $chip,
        'note'     => $note,
        'noteClass'=> $noteClass,
        'fee'      => $fee,
        'cover'    => $covers[$i % count($covers)],
    ];
}

$count = count($items);
$room  = max(0, $maxBooks - $count);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Rentals</title>
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../../Styles/shared/base.css">
    <link rel="stylesheet" href="../../Styles/user/myrentals.css">
</head>
<body>
    <div class="page">

        <?php $readerPage = 'rentals'; include '../../includes/readerbar.php'; ?>

        <main class="content container">
            <div class="page-head">
                <div>
                    <h1>My Rentals</h1>
                    <p class="sub">A little reading, a little time. Keep track of the stories you've borrowed.</p>
                </div>
                <time class="today" datetime="<?= date('Y-m-d') ?>"><?= date('l, d M Y') ?></time>
            </div>

            <?php if ($dbError) : ?>
                <div class="notice danger">
                    <i class="bx bx-error-circle"></i>
                    <div><strong>We couldn't load your rentals.</strong><p>Please try again in a moment.</p></div>
                </div>
            <?php endif; ?>

            <!-- Summary -->
            <div class="summary">
                <section class="panel pad">
                    <div class="sum-head">
                        <h2>Books out: <?= $count ?> of <?= $maxBooks ?></h2>
                        <i class="bx bx-book-open"></i>
                    </div>
                    <div class="progress" aria-hidden="true" style="grid-template-columns: repeat(<?= min($maxBooks, 8) ?>, 1fr)">
                        <?php for ($n = 1; $n <= min($maxBooks, 8); $n++) : ?>
                            <span<?= $n <= $count ? ' class="on"' : '' ?>></span>
                        <?php endfor; ?>
                    </div>
                    <p class="sum-note">
                        <?php if ($room > 0) : ?>
                            You have room for <?= $room === 1 ? 'one more book' : $room . ' more books' ?>.
                        <?php else : ?>
                            You've reached the limit. Return a book to borrow another.
                        <?php endif; ?>
                    </p>
                </section>

                <section class="panel pad">
                    <div class="sum-head">
                        <h2>Unpaid penalties: <?= peso($totalFee) ?></h2>
                        <i class="bx bx-receipt"></i>
                    </div>
                    <?php if ($totalFee > 0 || $overdue) : ?>
                        <span class="chip danger">Action needed</span>
                        <p class="sum-note">Late fees are collected when you return the book at the main shop.</p>
                    <?php else : ?>
                        <span class="chip">All clear</span>
                        <p class="sum-note">No late fees on your current rentals.</p>
                    <?php endif; ?>
                </section>
            </div>

            <!-- Reading pile -->
            <section class="panel">
                <div class="panel-head">
                    <div>
                        <h2 class="panel-title">Currently on your reading pile</h2>
                        <p class="panel-sub"><?= $count ?> active rental<?= $count === 1 ? '' : 's' ?> · Return books at the main shop by their due date.</p>
                    </div>
                    <a href="browse.php" class="btn btn-outline">Browse Books</a>
                </div>

                <div class="table-wrap">
                    <table class="rentals">
                        <thead>
                            <tr>
                                <th>Book</th>
                                <th>Date borrowed</th>
                                <th>Due date</th>
                                <th>Status</th>
                                <th>Late fee</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$items) : ?>
                            <tr class="empty-row"><td colspan="5">You have no active rentals. <a href="browse.php">Browse books</a> to start your next story.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($items as $x) : ?>
                            <tr>
                                <td>
                                    <div class="book-cell">
                                        <span class="cover <?= e($x['cover']) ?>"></span>
                                        <div>
                                            <strong><?= e($x['title']) ?></strong>
                                            <small><?= e($x['author']) ?> · <?= e(peso($x['rate'])) ?>/day</small>
                                        </div>
                                    </div>
                                </td>
                                <td><?= e($x['borrowed']) ?></td>
                                <td class="due">
                                    <strong><?= e($x['due']) ?></strong>
                                    <small class="<?= e($x['noteClass']) ?>"><?= e($x['note']) ?></small>
                                </td>
                                <td><span class="chip <?= e($x['chip'][0]) ?>"><?= e($x['chip'][1]) ?></span></td>
                                <td><?= e(peso($x['fee'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="table-foot">
                    <span>Showing <?= $count ?> of <?= $count ?> current rental<?= $count === 1 ? '' : 's' ?></span>
                    <span>Maximum <?= $maxBooks ?> book<?= $maxBooks === 1 ? '' : 's' ?> per customer</span>
                </div>
            </section>

            <!-- Overdue notice -->
            <?php if ($overdue) : ?>
                <div class="notice danger">
                    <i class="bx bx-error-circle"></i>
                    <div>
                        <strong><?= count($overdue) === 1 ? 'One book is overdue.' : count($overdue) . ' books are overdue.' ?></strong>
                        <p>Please bring <?= e(implode(', ', $overdue)) ?> back to the main shop as soon as you can. Late fees are <?= e(peso($feePerDay)) ?>/day after the due date.</p>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Due today notice -->
            <?php if ($dueToday) : ?>
                <div class="notice">
                    <i class="bx bx-calendar-exclamation"></i>
                    <div>
                        <strong><?= count($dueToday) === 1 ? 'One book is due today.' : count($dueToday) . ' books are due today.' ?></strong>
                        <p>Bring <?= e(implode(', ', $dueToday)) ?> back to the main shop today to avoid a late fee. Late fees are <?= e(peso($feePerDay)) ?>/day after the due date.</p>
                    </div>
                </div>
            <?php endif; ?>
        </main>

        <footer class="site-foot">
            <div class="container">
                <span>© <?= date('Y') ?> BookStore. All rights reserved.</span>
                <span>Need a hand? Visit the BookStore main shop.</span>
            </div>
        </footer>
    </div>
</body>
</html>