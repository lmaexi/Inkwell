<?php
session_start();
require '../database/connection.php';

// ---------- Staff or admin only ----------
$me = $_SESSION['user'] ?? null;
$db = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status, session_version FROM users WHERE id = ?");
    $s->execute([$me['id']]);
    $db = $s->fetch();
}
if (!$me || !$db || !in_array($db['role'], ['staff', 'admin'], true) || $db['status'] !== 'active'
    || (isset($me['version']) && (int)$me['version'] !== (int)$db['session_version'])) {
    header('Location: ../pages/login.php');
    exit;
}
$meId = (int)$me['id'];

const LATE_FEE = 5;   // pesos per day after the due date

$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function peso($n) { return '₱' . number_format((float)$n, 2); }
function fullName($r) { return trim(preg_replace('/\s+/', ' ', $r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name'])); }
function ref($id) { return 'R-' . str_pad($id, 4, '0', STR_PAD_LEFT); }

$status = $_GET['status'] ?? 'all';
if (!in_array($status, ['all', 'overdue', 'today'], true)) $status = 'all';
$q = trim($_GET['q'] ?? '');

// ---------- Mark returned ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $rid = (int)($_POST['id'] ?? 0);

    $pdo->beginTransaction();
    try {
        // lock the rental so it cannot be returned twice
        $l = $pdo->prepare(
            "SELECT r.*, c.first_name, c.middle_name, c.last_name, b.title,
                    GREATEST(0, DATEDIFF(CURDATE(), DATE_ADD(r.date_borrowed, INTERVAL r.days DAY))) AS days_late
             FROM rentals r
             JOIN customers c ON c.id = r.customer_id
             JOIN books b ON b.id = r.book_id
             WHERE r.id = ? AND r.date_returned IS NULL FOR UPDATE"
        );
        $l->execute([$rid]);
        $r = $l->fetch();

        if (!$r) {
            $pdo->rollBack();
            $_SESSION['flash'] = ['error', 'That rental was already returned or could not be found.'];
        } else {
            $fee     = (int)$r['days_late'] * LATE_FEE;     // worked out here, never taken from the form
            $deposit = (float)$r['deposit'];
            $refund  = max(0, $deposit - $fee);
            $owed    = max(0, $fee - $deposit);

            $pdo->prepare("UPDATE rentals SET date_returned = CURDATE(), late_fee = ? WHERE id = ?")
                ->execute([$fee, $rid]);
            $pdo->prepare("UPDATE books SET stock = stock + 1 WHERE id = ?")
                ->execute([$r['book_id']]);
            $pdo->prepare("INSERT INTO activity_log (actor_id, action, target_id, details) VALUES (?,?,?,?)")
                ->execute([$meId, 'rental_returned', $rid, fullName($r) . ': ' . $r['title'] . ($fee ? ' (late fee ' . peso($fee) . ')' : '')]);

            $pdo->commit();

            $msg = ref($rid) . ' returned: "' . $r['title'] . '" is back on the shelf.';
            if ($fee > 0) $msg .= ' Late fee ' . peso($fee) . '.';
            $msg .= $owed > 0
                ? ' Collect ' . peso($owed) . ' more from the customer (the late fee is more than the deposit).'
                : ' Refund the deposit: ' . peso($refund) . '.';
            $_SESSION['flash'] = ['success', $msg];
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }

    header('Location: return.php' . ($status !== 'all' ? '?status=' . $status : ''));
    exit;
}

// ---------- Numbers (all active rentals) ----------
$n = $pdo->query(
    "SELECT COUNT(*) active,
            SUM(DATE_ADD(date_borrowed, INTERVAL days DAY) = CURDATE()) today,
            SUM(DATE_ADD(date_borrowed, INTERVAL days DAY) < CURDATE()) overdue,
            COALESCE(SUM(GREATEST(0, DATEDIFF(CURDATE(), DATE_ADD(date_borrowed, INTERVAL days DAY)))), 0) late_days
     FROM rentals WHERE date_returned IS NULL"
)->fetch();
$n = array_map('intval', $n);
$accrued = $n['late_days'] * LATE_FEE;

// ---------- The list ----------
$where  = ["r.date_returned IS NULL"];
$params = [];
if ($status === 'overdue') $where[] = "DATE_ADD(r.date_borrowed, INTERVAL r.days DAY) < CURDATE()";
if ($status === 'today')   $where[] = "DATE_ADD(r.date_borrowed, INTERVAL r.days DAY) = CURDATE()";
if ($q !== '') {
    $where[] = "(CONCAT(c.first_name,' ',c.last_name) LIKE :a OR b.title LIKE :b OR LPAD(r.id,4,'0') LIKE :c)";
    $params[':a'] = $params[':b'] = $params[':c'] = "%$q%";
}

$stmt = $pdo->prepare(
    "SELECT r.*, DATE_ADD(r.date_borrowed, INTERVAL r.days DAY) AS due_date, c.first_name, c.middle_name, c.last_name, b.title,
            GREATEST(0, DATEDIFF(CURDATE(), DATE_ADD(r.date_borrowed, INTERVAL r.days DAY))) AS days_late
     FROM rentals r
     JOIN customers c ON c.id = r.customer_id
     JOIN books b ON b.id = r.book_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY DATE_ADD(r.date_borrowed, INTERVAL r.days DAY) ASC, r.id ASC"
);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$tabs = ['all' => ['All rentals', $n['active']], 'overdue' => ['Overdue', $n['overdue']], 'today' => ['Due today', $n['today']]];

$isAdmin     = true;
$currentPage = 'return';
$pageTitle   = 'Return';
$extraCss    = '../Styles/staff/return.css';
include '../includes/header.php';
?>

<div class="layout">

    <?php include '../includes/sidebar.php'; ?>

    <div class="main">

        <?php include '../includes/topbar.php'; ?>

        <main class="content returns">
                <div class="card-head">
                    <div>
                        <h1>Book returns</h1>
                        <p class="sub">Welcome books back, settle late fees and keep your shelves ready.</p>
                    </div>
                    <span class="badge">As of <?= date('d M Y') ?></span>
                </div>

                <?php if ($flash) : ?>
                    <p class="ret-alert <?= e($flash[0]) ?>" role="status"><?= e($flash[1]) ?></p>
                <?php endif; ?>

                <!-- Summary -->
                <div class="stats">
                    <section class="panel ret-stat">
                        <i class="bx bx-book-open"></i>
                        <div><span class="ret-label">Active rentals</span><strong class="ret-value"><?= $n['active'] ?></strong></div>
                    </section>
                    <section class="panel ret-stat">
                        <i class="bx bx-calendar"></i>
                        <div><span class="ret-label">Due today</span><strong class="ret-value"><?= $n['today'] ?></strong></div>
                    </section>
                    <section class="panel ret-stat">
                        <i class="bx bx-time-five"></i>
                        <div><span class="ret-label">Overdue rentals</span><strong class="ret-value"><?= $n['overdue'] ?></strong></div>
                    </section>
                    <section class="panel ret-stat">
                        <i class="bx bx-receipt"></i>
                        <div><span class="ret-label">Accrued late fees</span><strong class="ret-value">₱<?= number_format($accrued) ?></strong></div>
                    </section>
                </div>

                <!-- Filters -->
                <form class="toolbar" method="get" action="return.php">
                    <input type="hidden" name="status" value="<?= e($status) ?>">

                    <div class="tabs" role="group" aria-label="Filter rentals">
                        <?php foreach ($tabs as $key => [$label, $count]) : ?>
                            <button type="submit" name="status" value="<?= $key ?>" class="tab"
                                    aria-pressed="<?= $status === $key ? 'true' : 'false' ?>"><?= $label ?> · <?= $count ?></button>
                        <?php endforeach; ?>
                    </div>

                    <label class="search-box">
                        <i class="bx bx-search"></i>
                        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search customer or book">
                    </label>
                </form>

                <!-- Table -->
                <section class="panel rented">
                    <div class="tableHead">
                        <div>
                            <h2 class="panel-title">Rented books</h2>
                            <p class="panel-sub">Late fees are calculated at ₱<?= LATE_FEE ?> per day after the due date.</p>
                        </div>
                    </div>

                    <div class="table-wrap">
                        <table class="ret-table">
                            <thead>
                                <tr>
                                    <th>Customer</th>
                                    <th>Book</th>
                                    <th>Date borrowed</th>
                                    <th>Due date</th>
                                    <th>Days late</th>
                                    <th>Late fee</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$rows) : ?>
                                <tr><td colspan="7" class="ret-empty">
                                    <?= $n['active'] ? 'No rentals match this view.' : 'No books are out on rent right now.' ?>
                                </td></tr>
                            <?php endif; ?>

                            <?php foreach ($rows as $r) :
                                $late = (int)$r['days_late'];
                                $fee  = $late * LATE_FEE;
                                $dep  = (float)$r['deposit'];
                                $ask  = 'Mark ' . ref($r['id']) . ' as returned?' . "\n\n"
                                      . fullName($r) . ' · ' . $r['title'] . "\n"
                                      . 'Late fee: ' . peso($fee) . "\n"
                                      . ($fee > $dep
                                          ? 'Collect ' . peso($fee - $dep) . ' more (late fee is above the deposit).'
                                          : 'Refund the deposit: ' . peso($dep - $fee) . '.');
                            ?>
                            <tr class="<?= $late ? 'late' : '' ?>">
                                <td><span class="ret-name"><?= e(fullName($r)) ?></span><span class="ret-ref"><?= ref($r['id']) ?></span></td>
                                <td>
                                    <span class="ret-book"><?= e($r['title']) ?></span>
                                    <?php if ($r['due_date'] === date('Y-m-d')) : ?><span class="badge">Due today</span><?php endif; ?>
                                </td>
                                <td><?= date('d M Y', strtotime($r['date_borrowed'])) ?></td>
                                <td><?= date('d M Y', strtotime($r['due_date'])) ?></td>
                                <td><span class="<?= $late ? 'late-text' : '' ?>"><?= $late ?> day<?= $late === 1 ? '' : 's' ?></span></td>
                                <td><span class="<?= $late ? 'late-text' : '' ?>"><?= peso($fee) ?></span></td>
                                <td>
                                    <form method="post" action="return.php<?= $status !== 'all' ? '?status=' . e($status) : '' ?>" class="ret-form"
                                          data-msg="<?= e($ask) ?>" onsubmit="return confirm(this.dataset.msg)">
                                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                        <button type="submit" class="btn btn-outline btn-sm">Mark Returned</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="panel-foot">
                        <p>Showing <?= count($rows) ?> of <?= $n['active'] ?> active rental<?= $n['active'] === 1 ? '' : 's' ?></p>
                    </div>
                </section>

                <!-- Tips -->
                <section class="panel tips">
                    <h2>A smooth return, every time</h2>
                    <div class="tip-grid">
                        <div class="tip">
                            <i class="bx bx-check-square"></i>
                            <div>
                                <strong>Check the book</strong>
                                <p>Review its condition with the customer before accepting the return.</p>
                            </div>
                        </div>
                        <div class="tip">
                            <i class="bx bx-receipt"></i>
                            <div>
                                <strong>Settle any late fees</strong>
                                <p>Collect unpaid penalties, then release the remaining deposit.</p>
                            </div>
                        </div>
                        <div class="tip">
                            <i class="bx bx-library"></i>
                            <div>
                                <strong>Back on the shelf</strong>
                                <p>Mark Returned restores one available copy to your inventory.</p>
                            </div>
                        </div>
                    </div>
                </section>
            </main>
    </div>
</div>

<?php include '../includes/footer.php'; ?>