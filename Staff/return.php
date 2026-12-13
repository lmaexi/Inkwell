<?php
require __DIR__ . '/../includes/bootstrap.php';

$user    = require_role($pdo, STAFF_ROLES);
$meId    = (int)$user['id'];
$isAdmin = in_array($user['role'], ADMIN_ROLES, true);
expire_reservations($pdo);

$rules = shop_rules($pdo);
$LATE  = $rules['late_fee'];   // pesos per day after the due date

$status = $_GET['status'] ?? 'all';
if (!in_array($status, ['all', 'overdue', 'today'], true)) $status = 'all';
$q = trim($_GET['q'] ?? '');

// "days late" is always worked out by the database from date_borrowed + days
const DUE_SQL  = "DATE_ADD(r.date_borrowed, INTERVAL r.days DAY)";
const LATE_SQL = "GREATEST(0, DATEDIFF(CURDATE(), DATE_ADD(r.date_borrowed, INTERVAL r.days DAY)))";

// ---------- Mark returned ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $rid     = (int)($_POST['id'] ?? 0);
    $cond    = $_POST['condition'] ?? 'good';
    $extra   = round((float)($_POST['extra_charge'] ?? 0), 2);
    $method  = $_POST['method'] ?? 'cash';
    $collect = !empty($_POST['collect_now']);
    $back    = 'return.php' . ($status !== 'all' ? '?status=' . $status : '');

    $stop = function (string $msg) use ($pdo, $back) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_set('error', $msg);
        redirect($back);
    };

    if (!in_array($cond, ['good', 'damaged', 'lost'], true))  $stop('Choose the condition of the book.');
    if ($cond === 'good') $extra = 0.0;
    elseif ($extra <= 0 || $extra > 100000)                  $stop('Enter the charge for the ' . $cond . ' copy.');
    if (!in_array($method, ['cash', 'gcash'], true))          $stop('Choose a payment method.');

    $pdo->beginTransaction();
    try {
        // lock the rental, so it cannot be returned twice
        $l = $pdo->prepare(
            "SELECT r.rental_id AS id, r.book_id, r.deposit, " . LATE_SQL . " AS days_late,
                    u.first_name, u.middle_name, u.last_name, b.title
             FROM rentals r
             JOIN users u ON u.user_id = r.customer_id
             JOIN books b ON b.book_id = r.book_id
             WHERE r.rental_id = ? AND r.date_returned IS NULL FOR UPDATE"
        );
        $l->execute([$rid]);
        $r = $l->fetch();

        if (!$r) $stop('That rental was already returned or could not be found.');

        // everything is worked out here, never taken from the form (except the damage charge)
        $lateFee = round((int)$r['days_late'] * $LATE, 2);
        $charges = round($lateFee + $extra, 2);
        $deposit = (float)$r['deposit'];
        $refund  = max(0, round($deposit - $charges, 2));   // deposit left over goes back
        $owed    = max(0, round($charges - $deposit, 2));   // charges the deposit could not cover
        $settled = ($owed == 0.0) || $collect;

        $pdo->prepare("UPDATE rentals SET date_returned = CURDATE() WHERE rental_id = ?")->execute([$rid]);

        $pen = $pdo->prepare("INSERT INTO penalties (rental_id, penalty_type, amount, status, notes) VALUES (?,?,?,?,?)");
        $penStatus = $settled ? 'paid' : 'unpaid';
        if ($lateFee > 0) $pen->execute([$rid, 'late', $lateFee, $penStatus, (int)$r['days_late'] . ' day(s) late']);
        if ($extra > 0)   $pen->execute([$rid, $cond, $extra, $penStatus, ucfirst($cond) . ' copy']);

        $pay = $pdo->prepare("INSERT INTO payments (rental_id, purpose, amount, method, received_by) VALUES (?,?,?,?,?)");
        if ($refund > 0)             $pay->execute([$rid, 'deposit_refund', $refund, $method, $meId]);
        if ($owed > 0 && $collect)   $pay->execute([$rid, 'penalty', $owed, $method, $meId]);

        // the copy goes back on the shelf, unless it was lost
        $holdNote = '';
        if ($cond === 'good') {
            $pdo->prepare("UPDATE books SET stock = stock + 1 WHERE book_id = ?")->execute([$r['book_id']]);

            // first come, first served: set the copy aside for the oldest waiting reservation
            $stock = (int)$pdo->query("SELECT stock FROM books WHERE book_id = " . (int)$r['book_id'])->fetchColumn();
            if ($stock - held_copies($pdo, (int)$r['book_id'], 0) > 0) {
                $w = $pdo->prepare("SELECT rv.reservation_id AS id, u.first_name, u.middle_name, u.last_name
                                    FROM reservations rv
                                    JOIN users u ON u.user_id = rv.user_id
                                    WHERE rv.book_id = ? AND rv.status = 'pending'
                                    ORDER BY rv.created_at, rv.reservation_id LIMIT 1 FOR UPDATE");
                $w->execute([$r['book_id']]);
                if ($next = $w->fetch()) {
                    $pdo->prepare("UPDATE reservations SET status = 'ready', handled_by = ?,
                                          expires_at = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE reservation_id = ?")
                        ->execute([$meId, $rules['hold_days'], $next['id']]);
                    $holdNote = ' Keep it aside for ' . full_name($next) . ', who reserved it (held ' . $rules['hold_days'] . ' days).';
                }
            }
        }

        log_activity($pdo, $meId, 'rental_returned', 'rental', $rid,
            full_name($r) . ': ' . $r['title'] . ($cond !== 'good' ? ' (' . $cond . ')' : '') . ($charges ? ' (charges ' . peso($charges) . ')' : ''));
        $pdo->commit();

        $msg = ref_code('R', $rid) . ' returned: "' . $r['title'] . '"'
            . ($cond === 'good' ? ' is back on the shelf.' : ' was reported ' . $cond . ' and was not put back in stock.');
        if ($lateFee > 0) $msg .= ' Late fee ' . peso($lateFee) . '.';
        if ($extra > 0)   $msg .= ' ' . ucfirst($cond) . ' copy charge ' . peso($extra) . '.';
        if ($owed > 0)    $msg .= $collect ? ' Collected ' . peso($owed) . ' on top of the deposit.'
                                           : ' The customer still owes ' . peso($owed) . ' (recorded as unpaid, so they cannot rent until it is settled).';
        elseif ($deposit > 0) $msg .= ' Refund the deposit: ' . peso($refund) . '.';
        flash_set('success', $msg . $holdNote);
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }

    redirect($back);
}

// ---------- Numbers (all active rentals) ----------
$n = $pdo->query(
    "SELECT COUNT(*) active,
            COALESCE(SUM(" . DUE_SQL . " = CURDATE()), 0) today,
            COALESCE(SUM(" . DUE_SQL . " < CURDATE()), 0) overdue,
            COALESCE(SUM(" . LATE_SQL . "), 0) late_days
     FROM rentals r WHERE r.date_returned IS NULL"
)->fetch();
$n = array_map('intval', $n);
$accrued = $n['late_days'] * $LATE;

// ---------- The list ----------
$where  = ["r.date_returned IS NULL"];
$params = [];
if ($status === 'overdue') $where[] = DUE_SQL . " < CURDATE()";
if ($status === 'today')   $where[] = DUE_SQL . " = CURDATE()";
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[] = "(CONCAT(u.first_name,' ',u.last_name) LIKE :a OR b.title LIKE :b OR LPAD(r.rental_id,4,'0') LIKE :c)";
    $params[':a'] = $params[':b'] = $params[':c'] = $like;
}

$stmt = $pdo->prepare(
    "SELECT r.rental_id AS id, r.deposit, r.date_borrowed, " . DUE_SQL . " AS due_date,
            u.first_name, u.middle_name, u.last_name, b.title, " . LATE_SQL . " AS days_late
     FROM rentals r
     JOIN users u ON u.user_id = r.customer_id
     JOIN books b ON b.book_id = r.book_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY " . DUE_SQL . " ASC, r.rental_id ASC"
);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$tabs  = ['all' => ['All rentals', $n['active']], 'overdue' => ['Overdue', $n['overdue']], 'today' => ['Due today', $n['today']]];
$flash = flash_get();

$currentPage = 'return';
$pageTitle   = 'Return';
$extraCss    = '../Styles/staff/return.css';
include __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="../Styles/staff/extra.css">

<div class="layout">

    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <div class="main">

        <?php include __DIR__ . '/../includes/topbar.php'; ?>

        <main class="content returns">
                <div class="card-head">
                    <div>
                        <h1>Book returns</h1>
                        <p class="sub">Welcome books back, settle late fees and keep your shelves ready.</p>
                    </div>
                    <span class="badge">As of <?= date('d M Y') ?></span>
                </div>

                <?php if ($flash) : ?>
                    <p class="ret-alert <?= e($flash['type']) ?>" role="status"><?= e($flash['text']) ?></p>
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
                            <p class="panel-sub">Late fees are calculated at <?= peso($LATE) ?> per day after the due date.</p>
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
                                    <th>Deposit</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$rows) : ?>
                                <tr><td colspan="8" class="ret-empty">
                                    <?= $n['active'] ? 'No rentals match this view.' : 'No books are out on rent right now.' ?>
                                </td></tr>
                            <?php endif; ?>

                            <?php foreach ($rows as $r) :
                                $late = (int)$r['days_late'];
                                $fee  = $late * $LATE;
                                $info = ['id' => (int)$r['id'], 'ref' => ref_code('R', (int)$r['id']), 'name' => full_name($r),
                                         'title' => $r['title'], 'lateDays' => $late, 'lateFee' => $fee, 'deposit' => (float)$r['deposit']];
                            ?>
                            <tr class="<?= $late ? 'late' : '' ?>">
                                <td><span class="ret-name"><?= e(full_name($r)) ?></span><span class="ret-ref"><?= ref_code('R', (int)$r['id']) ?></span></td>
                                <td>
                                    <span class="ret-book"><?= e($r['title']) ?></span>
                                    <?php if ($r['due_date'] === date('Y-m-d')) : ?><span class="badge">Due today</span><?php endif; ?>
                                </td>
                                <td><?= date('d M Y', strtotime($r['date_borrowed'])) ?></td>
                                <td><?= date('d M Y', strtotime($r['due_date'])) ?></td>
                                <td><span class="<?= $late ? 'late-text' : '' ?>"><?= $late ?> day<?= $late === 1 ? '' : 's' ?></span></td>
                                <td><span class="<?= $late ? 'late-text' : '' ?>"><?= peso($fee) ?></span></td>
                                <td><?= peso($r['deposit']) ?></td>
                                <td>
                                    <button type="button" class="btn btn-outline btn-sm js-return" data-info="<?= e(json_encode($info)) ?>">Mark Returned</button>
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
                                <p>Mark Returned restores one available copy, only if the book is in good condition.</p>
                            </div>
                        </div>
                    </div>
                </section>
            </main>
    </div>
</div>

<!-- Return dialog -->
<div class="x-modal" id="returnModal" hidden>
    <div class="x-modal-box" role="dialog" aria-modal="true" aria-labelledby="retTitle">
        <div class="x-modal-head">
            <h2 id="retTitle">Return book</h2>
            <button type="button" class="x-modal-close" data-close aria-label="Close"><i class="bx bx-x"></i></button>
        </div>

        <form method="post" action="return.php<?= $status !== 'all' ? '?status=' . e($status) : '' ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="r-id">

            <p class="x-who"><strong id="r-name"></strong><span id="r-book"></span></p>

            <div class="x-two">
                <div class="x-f">
                    <label for="r-cond">Condition</label>
                    <select name="condition" id="r-cond">
                        <option value="good">Good</option>
                        <option value="damaged">Damaged</option>
                        <option value="lost">Lost</option>
                    </select>
                </div>
                <div class="x-f" id="r-extraWrap" hidden>
                    <label for="r-extra">Charge (₱)</label>
                    <input type="number" name="extra_charge" id="r-extra" min="0" step="0.01" value="">
                </div>
            </div>

            <dl class="x-lines">
                <div><dt>Late fee (<span id="r-days">0</span> days)</dt><dd id="r-late">₱0.00</dd></div>
                <div id="r-extraRow" hidden><dt>Damage / loss charge</dt><dd id="r-extraAmt">₱0.00</dd></div>
                <div><dt>Deposit held</dt><dd id="r-deposit">₱0.00</dd></div>
                <div class="x-total"><dt id="r-resultLabel">Refund to customer</dt><dd id="r-result">₱0.00</dd></div>
            </dl>

            <div class="x-f">
                <label for="r-method" id="r-methodLabel">Refund by</label>
                <select name="method" id="r-method">
                    <option value="cash">Cash</option>
                    <option value="gcash">GCash</option>
                </select>
            </div>

            <label class="x-check" id="r-collectWrap" hidden>
                <input type="checkbox" name="collect_now" id="r-collect" value="1" checked>
                <span>The customer pays the remaining amount now. Untick to record it as unpaid.</span>
            </label>

            <div class="x-modal-foot">
                <button type="button" class="btn btn-outline" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="bx bx-check"></i> Confirm return</button>
            </div>
        </form>
    </div>
</div>

<script>
(() => {
    const $ = id => document.getElementById(id);
    const modal = $('returnModal');
    const money = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    let info = null;

    function recalc() {
        const cond  = $('r-cond').value;
        const extra = cond === 'good' ? 0 : Math.max(0, parseFloat($('r-extra').value) || 0);
        const total = info.lateFee + extra;
        const diff  = info.deposit - total;
        $('r-extraWrap').hidden = cond === 'good';
        $('r-extra').required   = cond !== 'good';
        $('r-extraRow').hidden  = extra <= 0;
        $('r-extraAmt').textContent = money(extra);
        $('r-late').textContent = money(info.lateFee);
        $('r-days').textContent = info.lateDays;
        $('r-deposit').textContent = money(info.deposit);
        $('r-resultLabel').textContent = diff >= 0 ? 'Refund to customer' : 'Customer still owes';
        $('r-result').textContent = money(Math.abs(diff));
        $('r-methodLabel').textContent = diff >= 0 ? 'Refund by' : 'Payment method';
        $('r-collectWrap').hidden = diff >= 0;
    }

    function open(data) {
        info = data;
        $('r-id').value = data.id;
        $('retTitle').textContent = 'Return ' + data.ref;
        $('r-name').textContent = data.name;
        $('r-book').textContent = data.title;
        $('r-cond').value = 'good';
        $('r-extra').value = '';
        $('r-collect').checked = true;
        recalc();
        modal.hidden = false;
        $('r-cond').focus();
    }
    const close = () => { modal.hidden = true; };

    document.querySelectorAll('.js-return').forEach(b => b.addEventListener('click', () => open(JSON.parse(b.dataset.info))));
    modal.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', close));
    modal.addEventListener('click', e => { if (e.target === modal) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
    $('r-cond').addEventListener('change', recalc);
    $('r-extra').addEventListener('input', recalc);
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>