<?php
session_start();
require '../../database/connection.php';

// ---------- Must be logged in ----------
$sess = $_SESSION['user'] ?? null;
if (!$sess) {
    header('Location: ../login.php');
    exit;
}
$uid = (int)$sess['id'];

$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }

$filters = ['all', 'pending', 'ready', 'fulfilled', 'cancelled', 'expired'];
$filter  = $_GET['status'] ?? 'all';
if (!in_array($filter, $filters, true)) $filter = 'all';

// ---------- Cancel (pending only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $stmt = $pdo->prepare(
        "UPDATE reservations SET status = 'cancelled', closed_at = NOW()
         WHERE reservation_id = ? AND user_id = ? AND status = 'pending'"
    );
    $stmt->execute([(int)($_POST['id'] ?? 0), $uid]);

    $_SESSION['flash'] = $stmt->rowCount()
        ? ['success', 'Reservation cancelled.']
        : ['error', 'That reservation can no longer be cancelled.'];

    header('Location: myreservation.php' . ($filter !== 'all' ? '?status=' . $filter : ''));
    exit;
}

// ---------- Counts for the tabs ----------
$counts = ['pending' => 0, 'ready' => 0, 'fulfilled' => 0, 'cancelled' => 0, 'expired' => 0];
$q = $pdo->prepare("SELECT status, COUNT(*) FROM reservations WHERE user_id = ? GROUP BY status");
$q->execute([$uid]);
foreach ($q->fetchAll(PDO::FETCH_KEY_PAIR) as $st => $n) {
    $counts[$st] = (int)$n;
}
$total = array_sum($counts);

// ---------- The list ----------
$sql = "SELECT r.*, r.reservation_id AS id, b.title, a.name AS author, b.stock
        FROM reservations r
        JOIN books b ON b.book_id = r.book_id
        LEFT JOIN authors a ON a.author_id = b.author_id
        WHERE r.user_id = ?";
$params = [$uid];
if ($filter !== 'all') {
    $sql .= " AND r.status = ?";
    $params[] = $filter;
}
$sql .= " ORDER BY r.created_at DESC, r.reservation_id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$tabs = [
    'all'       => ['All reservations', $total],
    'pending'   => ['Pending',          $counts['pending']],
    'ready'     => ['Ready',            $counts['ready']],
    'fulfilled' => ['Fulfilled',        $counts['fulfilled']],
    'cancelled' => ['Cancelled',        $counts['cancelled']],
    'expired'   => ['Expired',          $counts['expired']],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Reservations | Inkwell</title>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Nunito:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../../Styles/shared/base.css">
    <link rel="stylesheet" href="../../Styles/user/myreservation.css">
</head>
<body>
    <div class="page">

        <?php include '../../includes/readerbar.php'; ?>

        <main class="content container">
            <div class="page-head">
                <div>
                    <h1>My Reservations</h1>
                    <p class="sub">Good stories are worth the wait. Follow the books you've saved for later.</p>
                </div>
                <time class="today" datetime="<?= date('Y-m-d') ?>"><?= date('l, d M Y') ?></time>
            </div>

            <?php if ($flash) : ?>
                <p class="res-alert <?= e($flash[0]) ?>" role="status"><?= e($flash[1]) ?></p>
            <?php endif; ?>

            <div class="toolbar">
                <form method="get" action="myreservation.php" class="tabs" role="group" aria-label="Filter reservations">
                    <?php foreach ($tabs as $key => [$label, $n]) : ?>
                        <button type="submit" name="status" value="<?= $key ?>" class="tab"
                                aria-pressed="<?= $filter === $key ? 'true' : 'false' ?>"><?= $label ?> · <?= $n ?></button>
                    <?php endforeach; ?>
                </form>
                <a href="browse.php" class="btn btn-outline">Browse Books</a>
            </div>

            <section class="panel">
                <div class="panel-head">
                    <div>
                        <h2 class="panel-title">Your reserved reads</h2>
                        <p class="panel-sub"><?= $counts['pending'] ?> pending request<?= $counts['pending'] === 1 ? '' : 's' ?> · You can cancel a reservation while it is pending.</p>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="reservations">
                        <thead>
                            <tr>
                                <th>Book</th>
                                <th>Reservation date</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$rows) : ?>
                            <tr>
                                <td colspan="4" class="res-empty">
                                    <?= $total ? 'No reservations in this view.' : 'You have no reservations yet. Browse the shelves and reserve a book you like.' ?>
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php foreach ($rows as $r) :
                            $closed = $r['closed_at'] ? date('d M Y', strtotime($r['closed_at'])) : '';
                        ?>
                            <tr>
                                <td>
                                    <span class="res-title"><?= e($r['title']) ?></span>
                                    <span class="res-sub"><?= e($r['author']) ?> · <?= $r['type'] === 'buy' ? 'To buy' : 'To rent' ?></span>
                                </td>
                                <td><?= date('d M Y', strtotime($r['created_at'])) ?></td>
                                <td>
                                    <?php if ($r['status'] === 'pending') : ?>
                                        <span class="chip warn">Pending</span>
                                        <span class="status-note"><?= (int)$r['stock'] > 0 ? 'A copy is available. Visit the shop.' : 'Waiting for a copy' ?></span>
                                    <?php elseif ($r['status'] === 'fulfilled') : ?>
                                        <span class="chip">Fulfilled</span>
                                        <span class="status-note"><?= $closed ? 'Collected ' . $closed : 'Collected' ?></span>
                                    <?php elseif ($r['status'] === 'ready') : ?>
                                        <span class="chip">Ready</span>
                                        <span class="status-note"><?= $r['expires_at'] ? 'Hold expires ' . date('d M Y', strtotime($r['expires_at'])) : 'Ready for collection' ?></span>
                                    <?php elseif ($r['status'] === 'expired') : ?>
                                        <span class="chip neutral">Expired</span>
                                        <span class="status-note">The hold period ended</span>
                                    <?php else : ?>
                                        <span class="chip neutral">Cancelled</span>
                                        <span class="status-note"><?= $closed ? 'Cancelled ' . $closed : 'Cancelled' ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($r['status'] === 'pending') : ?>
                                        <form method="post" action="myreservation.php<?= $filter !== 'all' ? '?status=' . e($filter) : '' ?>" class="res-cancel"
                                              onsubmit="return confirm('Cancel your reservation for <?= e(addslashes($r['title'])) ?>?')">
                                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="action" value="cancel">
                                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                            <button type="submit" class="btn btn-outline btn-sm">Cancel</button>
                                        </form>
                                    <?php else : ?>
                                        <span class="dash">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="table-foot">
                    <span>Showing <?= count($rows) ?> of <?= $total ?> reservation<?= $total === 1 ? '' : 's' ?></span>
                </div>
            </section>

            <div class="info">
                <section class="panel info-card">
                    <i class="bx bx-bookmark"></i>
                    <div>
                        <strong>Pending means we're waiting, too.</strong>
                        <p>Your request stays pending until a copy is available and your reservation can be fulfilled.</p>
                    </div>
                </section>
                <section class="panel info-card">
                    <i class="bx bx-check-square"></i>
                    <div>
                        <strong>Collected a reserved book?</strong>
                        <p>Fulfilled rentals appear in My Rentals. Completed purchases are saved in My History.</p>
                    </div>
                </section>
            </div>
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