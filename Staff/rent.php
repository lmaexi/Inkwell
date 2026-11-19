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

// ---------- Shop rules ----------
const MAX_BOOKS       = 3;     // books out per customer
const DEFAULT_DAYS    = 7;
const MAX_DAYS        = 30;
const DEFAULT_DEPOSIT = 300;
const LATE_FEE        = 5;     // per day, used on the Return page

$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function peso($n) { return '₱' . number_format((float)$n, 2); }

// ---------- Customers (with the reason when they cannot rent) ----------
function loadCustomers(PDO $pdo) {
    $rows = $pdo->query(
        "SELECT c.id, c.first_name, c.middle_name, c.last_name, c.phone, c.verification, u.status AS ustatus,
                (SELECT COUNT(*) FROM rentals r WHERE r.customer_id = c.id AND r.date_returned IS NULL) AS borrowed
         FROM customers c JOIN users u ON u.id = c.user_id
         WHERE u.role = 'customer'
         ORDER BY c.first_name, c.last_name"
    )->fetchAll();

    $out = [];
    foreach ($rows as $r) {
        $reason = '';
        if ($r['ustatus'] !== 'active')            $reason = 'account suspended';
        elseif ($r['verification'] !== 'verified') $reason = 'ID not verified';
        elseif ((int)$r['borrowed'] >= MAX_BOOKS)  $reason = 'borrowing limit reached';

        $out[$r['id']] = [
            'id'       => (int)$r['id'],
            'name'     => trim(preg_replace('/\s+/', ' ', $r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name'])),
            'phone'    => $r['phone'] ?: 'No phone',
            'borrowed' => (int)$r['borrowed'],
            'reason'   => $reason,
            'reserved' => [],
        ];
    }
    return $out;
}

$customers = loadCustomers($pdo);

// books each customer has reserved to rent
foreach ($pdo->query("SELECT customer_id, book_id FROM reservations WHERE status = 'pending' AND type = 'rent'") as $x) {
    if (isset($customers[$x['customer_id']])) $customers[$x['customer_id']]['reserved'][] = (int)$x['book_id'];
}

// ---------- Books that can be rented ----------
$books = [];
foreach ($pdo->query(
    "SELECT id, title, author, isbn, stock, rental_per_day FROM books
     WHERE type IN ('rent','both') AND rental_per_day > 0 ORDER BY title"
) as $b) {
    $books[$b['id']] = [
        'id' => (int)$b['id'], 'title' => $b['title'], 'author' => $b['author'],
        'isbn' => $b['isbn'] ?: '—', 'stock' => (int)$b['stock'], 'rate' => (float)$b['rental_per_day'],
    ];
}

// ---------- Confirm rental ----------
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $cid     = (int)($_POST['customer'] ?? 0);
    $bid     = (int)($_POST['book'] ?? 0);
    $days    = (int)($_POST['days'] ?? 0);
    $deposit = round((float)($_POST['deposit'] ?? 0), 2);
    $method  = $_POST['method'] ?? '';

    $cust = $customers[$cid] ?? null;
    $book = $books[$bid] ?? null;

    if (!$cust)                              $error = 'Choose a customer.';
    elseif ($cust['reason'] !== '')          $error = $cust['name'] . ' cannot rent right now: ' . $cust['reason'] . '.';
    elseif (!$book)                          $error = 'Choose a book that is available for rent.';
    elseif ($days < 1 || $days > MAX_DAYS)   $error = 'Rental days must be between 1 and ' . MAX_DAYS . '.';
    elseif ($deposit < 0 || $deposit > 10000) $error = 'Enter a valid deposit amount.';
    elseif (!in_array($method, ['cash', 'gcash'], true)) $error = 'Choose a payment method.';
    else {
        $pdo->beginTransaction();
        try {
            // lock the book row so two staff cannot take the last copy at once
            $l = $pdo->prepare("SELECT stock, rental_per_day FROM books WHERE id = ? FOR UPDATE");
            $l->execute([$bid]);
            $fresh = $l->fetch();

            if (!$fresh || (int)$fresh['stock'] < 1) {
                $pdo->rollBack();
                $error = 'No copies of "' . $book['title'] . '" are left.';
            } else {
                $rate  = (float)$fresh['rental_per_day'];       // never trust a price from the form
                $fee   = round($rate * $days, 2);
                $start = date('Y-m-d');
                $due   = date('Y-m-d', strtotime("+$days days"));

                // 3NF: no due_date or rental_fee column. Both are worked out from date_borrowed, days and daily_rate.
                $pdo->prepare(
                    "INSERT INTO rentals (customer_id, book_id, days, daily_rate, date_borrowed, deposit, payment_method)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                )->execute([$cid, $bid, $days, $rate, $start, $deposit, $method]);
                $rentalId = (int)$pdo->lastInsertId();

                $pdo->prepare("UPDATE books SET stock = stock - 1 WHERE id = ?")->execute([$bid]);

                // if this customer reserved the book, that reservation is now fulfilled
                $pdo->prepare(
                    "UPDATE reservations SET status = 'fulfilled', closed_at = NOW()
                     WHERE customer_id = ? AND book_id = ? AND type = 'rent' AND status = 'pending' LIMIT 1"
                )->execute([$cid, $bid]);

                $pdo->prepare("INSERT INTO activity_log (actor_id, action, target_id, details) VALUES (?,?,?,?)")
                    ->execute([$meId, 'rental_created', $rentalId, $cust['name'] . ': ' . $book['title']]);

                $pdo->commit();

                $_SESSION['flash'] = ['success', 'Rental R-' . str_pad($rentalId, 4, '0', STR_PAD_LEFT) . ' confirmed for ' . $cust['name']
                    . '. "' . $book['title'] . '" is due ' . date('d M Y', strtotime($due))
                    . '. Collect ' . peso($fee + $deposit) . '.'];
                header('Location: rent.php');
                exit;
            }
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }
    }
}

// what the form shows first (or again after an error)
$init = [
    'customer' => (int)($_POST['customer'] ?? 0),
    'book'     => (int)($_POST['book'] ?? 0),
    'days'     => (int)($_POST['days'] ?? DEFAULT_DAYS) ?: DEFAULT_DAYS,
    'deposit'  => $_POST['deposit'] ?? DEFAULT_DEPOSIT,
    'method'   => $_POST['method'] ?? 'cash',
];

$isAdmin     = true;
$currentPage = 'rent';
$pageTitle   = 'Rent';
$extraCss    = '../Styles/staff/rent.css';
include '../includes/header.php';
?>

<div class="layout">
    <?php include '../includes/sidebar.php'; ?>

    <div class="main">
        <?php include '../includes/topbar.php'; ?>

        <main class="content">
            <div class="card-head">
                <div>
                    <h1>New rental</h1>
                    <p class="sub">Help the next story find its reader. Set up a book rental.</p>
                </div>
                <span class="badge">Draft rental</span>
            </div>

            <?php if ($flash) : ?>
                <p class="rt-alert <?= e($flash[0]) ?>" role="status"><?= e($flash[1]) ?></p>
            <?php endif; ?>
            <?php if ($error) : ?>
                <p class="rt-alert error" role="alert"><?= e($error) ?></p>
            <?php endif; ?>

            <form class="form-grid" method="post" action="rent.php" id="rentForm">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

                <div class="col-main">

                    <!-- Customer & book -->
                    <section class="panel pad">
                        <h2 class="panel-title">Customer &amp; book</h2>
                        <p class="panel-sub">One copy per rental. Check the customer's borrowing limit.</p>

                        <div class="field">
                            <label for="customer">Customer</label>
                            <select id="customer" name="customer" required></select>
                            <p class="help" id="custHelp"></p>
                        </div>

                        <div class="field">
                            <label for="book">Book</label>
                            <select id="book" name="book" required></select>
                            <p class="help" id="bookHelp"></p>
                        </div>

                        <div class="row">
                            <div class="field">
                                <label for="days">Number of days</label>
                                <input type="number" id="days" name="days" value="<?= (int)$init['days'] ?>" min="1" max="<?= MAX_DAYS ?>" required>
                                <p class="help">Default rental period: <?= DEFAULT_DAYS ?> days. Up to <?= MAX_DAYS ?>.</p>
                            </div>
                            <div class="field">
                                <label for="borrowed">Date borrowed</label>
                                <div class="input-icon">
                                    <i class="bx bx-calendar"></i>
                                    <input type="text" id="borrowed" value="<?= date('d M Y') ?>" readonly>
                                </div>
                                <p class="help">Rental starts today</p>
                            </div>
                        </div>
                    </section>

                    <!-- Deposit & payment -->
                    <section class="panel pad">
                        <h2 class="panel-title">Deposit &amp; payment</h2>
                        <p class="panel-sub">Deposits are refundable and recorded separately from rental income.</p>

                        <div class="field">
                            <label for="deposit">Deposit (₱)</label>
                            <input type="number" id="deposit" name="deposit" value="<?= e($init['deposit']) ?>" min="0" max="10000" step="0.01" required>
                            <p class="help">Returned after the book is checked in, less any unpaid charges.</p>
                        </div>

                        <div class="field">
                            <span class="label">Payment method</span>
                            <div class="methods">
                                <label class="method">
                                    <input type="radio" name="method" value="cash" <?= $init['method'] !== 'gcash' ? 'checked' : '' ?>>
                                    <span class="pay-dot"></span> Cash
                                </label>
                                <label class="method">
                                    <input type="radio" name="method" value="gcash" <?= $init['method'] === 'gcash' ? 'checked' : '' ?>>
                                    <span class="pay-dot"></span> GCash
                                </label>
                            </div>
                        </div>
                    </section>

                    <p class="notice"><i class="bx bx-info-circle"></i> Late fee: ₱<?= LATE_FEE ?> per day. Max <?= MAX_BOOKS ?> books per customer. Only verified readers can rent.</p>
                </div>

                <!-- Summary -->
                <aside class="col-side">
                    <section class="panel pad summary">
                        <h2 class="panel-title">Rental summary</h2>
                        <p class="panel-sub" id="sumSub">1 book</p>

                        <div class="book-line">
                            <strong id="sumTitle">—</strong>
                            <small id="sumWho">—</small>
                        </div>

                        <div class="return-box">
                            <span class="return-label"><i class="bx bx-calendar-check"></i> Return by</span>
                            <strong id="sumDue">—</strong>
                            <small id="sumDueNote">—</small>
                        </div>

                        <dl class="lines">
                            <div><dt>Rental rate</dt><dd id="sumRate">—</dd></div>
                            <div><dt id="sumFeeLabel">Rental fee</dt><dd id="sumFee">—</dd></div>
                            <div><dt>Refundable deposit</dt><dd id="sumDeposit">—</dd></div>
                        </dl>

                        <div class="total">
                            <span>Amount to collect</span>
                            <strong id="sumTotal">₱0.00</strong>
                        </div>

                        <dl class="lines">
                            <div><dt>Payment method</dt><dd id="sumMethod">Cash</dd></div>
                        </dl>

                        <button type="submit" class="btn btn-primary btn-full btn-lg" id="confirmBtn"><i class="bx bx-check"></i> Confirm Rental</button>
                        <p class="fine">Confirm once the payment has been received.</p>
                    </section>

                    <p class="eligible" id="eligible"><i class="bx bx-shield-check"></i> <span></span></p>
                </aside>
            </form>
        </main>
    </div>
</div>

<script>
const CUSTOMERS = <?= json_encode(array_values($customers), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const BOOKS     = <?= json_encode(array_values($books), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const INIT      = <?= json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const MAX_BOOKS = <?= MAX_BOOKS ?>;
const TODAY     = '<?= date('Y-m-d') ?>';

const $ = id => document.getElementById(id);
const money = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = d => d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
const custOf = id => CUSTOMERS.find(c => c.id === Number(id));
const bookOf = id => BOOKS.find(b => b.id === Number(id));

// ---------- fill the dropdowns ----------
function fillCustomers() {
    const sel = $('customer');
    sel.innerHTML = '';
    CUSTOMERS.forEach(c => {
        const o = document.createElement('option');
        o.value = c.id;
        o.textContent = c.reason ? c.name + ' (' + c.reason + ')' : c.name;
        o.disabled = !!c.reason;
        sel.appendChild(o);
    });
    const pick = custOf(INIT.customer && !custOf(INIT.customer).reason ? INIT.customer : 0)
              || CUSTOMERS.find(c => !c.reason);
    if (pick) sel.value = pick.id;
}

function fillBooks() {
    const sel = $('book');
    const keep = sel.value || INIT.book;
    const c = custOf($('customer').value);
    sel.innerHTML = '';
    BOOKS.forEach(b => {
        const o = document.createElement('option');
        o.value = b.id;
        let label = b.title + ' — ' + b.author;
        if (b.stock < 1) label += ' (no copies)';
        else if (c && c.reserved.includes(b.id)) label += ' (reserved)';
        o.textContent = label;
        o.disabled = b.stock < 1;
        sel.appendChild(o);
    });
    const ok = bookOf(keep) && bookOf(keep).stock > 0 ? keep : (BOOKS.find(b => b.stock > 0) || {}).id;
    if (ok) sel.value = ok;
}

// ---------- live summary ----------
function update() {
    const c = custOf($('customer').value);
    const b = bookOf($('book').value);
    const days = Math.max(1, Math.min(<?= MAX_DAYS ?>, parseInt($('days').value, 10) || 1));
    const deposit = Math.max(0, parseFloat($('deposit').value) || 0);
    const method = document.querySelector('input[name="method"]:checked');

    $('custHelp').textContent = c
        ? c.phone + ' · Active customer · ' + c.borrowed + ' of ' + MAX_BOOKS + ' books currently borrowed'
        : 'No customers available yet.';
    $('bookHelp').textContent = b
        ? 'ISBN ' + b.isbn + ' · ' + b.stock + (b.stock === 1 ? ' copy' : ' copies') + ' available · ' + money(b.rate) + ' per day'
        : 'No books are available for rent.';

    const due = new Date(TODAY + 'T00:00:00');
    due.setDate(due.getDate() + days);
    const fee = b ? b.rate * days : 0;

    $('sumSub').textContent = '1 book · ' + days + (days === 1 ? ' day' : ' days');
    $('sumTitle').textContent = b ? b.title : '—';
    $('sumWho').textContent = (b ? b.author : '—') + ' · Borrower: ' + (c ? c.name : '—');
    $('sumDue').textContent = fmtDate(due);
    $('sumDueNote').textContent = due.toLocaleDateString('en-US', { weekday: 'long' }) + ' · ' + days + (days === 1 ? ' day' : ' days') + ' from today';
    $('sumRate').textContent = b ? money(b.rate) + ' / day' : '—';
    $('sumFeeLabel').textContent = 'Rental fee (' + days + ' × ' + (b ? money(b.rate).replace('.00', '') : '₱0') + ')';
    $('sumFee').textContent = money(fee);
    $('sumDeposit').textContent = money(deposit);
    $('sumTotal').textContent = money(fee + deposit);
    $('sumMethod').textContent = method && method.value === 'gcash' ? 'GCash' : 'Cash';

    const ready = c && !c.reason && b && b.stock > 0;
    $('confirmBtn').disabled = !ready;
    $('eligible').querySelector('span').textContent = !c
        ? 'Choose a customer to check eligibility.'
        : (c.reserved.includes(b && b.id) ? c.name + ' reserved this book. The reservation will be marked fulfilled.'
                                          : c.name + ' is eligible to borrow this book.');
}

fillCustomers();
fillBooks();
update();

$('customer').addEventListener('change', () => { fillBooks(); update(); });
['book', 'days', 'deposit'].forEach(id => $(id).addEventListener('input', update));
document.querySelectorAll('input[name="method"]').forEach(r => r.addEventListener('change', update));
</script>

<?php include '../includes/footer.php'; ?>