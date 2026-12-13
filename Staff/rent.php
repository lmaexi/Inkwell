<?php
require __DIR__ . '/../includes/bootstrap.php';

$user    = require_role($pdo, STAFF_ROLES);
$meId    = (int)$user['id'];
$isAdmin = in_array($user['role'], ADMIN_ROLES, true);
expire_reservations($pdo);

$rules = shop_rules($pdo);   // late fee, borrow limit, days, deposit: all from the settings table

/** Why a customer cannot rent right now ('' means they can). */
function rent_block_reason(array $r, array $rules): string {
    if ($r['ustatus'] !== 'active')            return 'account suspended';
    if ($r['verification'] !== 'approved')     return 'ID not verified';
    if ((int)$r['unpaid'] > 0)                 return 'unpaid penalties';
    if ((int)$r['borrowed'] >= $rules['max_books']) return 'borrowing limit reached';
    return '';
}

const CUSTOMER_SQL =
    "SELECT u.user_id AS id, u.first_name, u.middle_name, u.last_name, u.phone, u.status AS ustatus,
            cv.status AS verification,
            (SELECT COUNT(*) FROM rentals r WHERE r.customer_id = u.user_id AND r.date_returned IS NULL) AS borrowed,
            (SELECT COUNT(*) FROM penalties p JOIN rentals r2 ON r2.rental_id = p.rental_id
              WHERE r2.customer_id = u.user_id AND p.status = 'unpaid') AS unpaid
     FROM users u
     LEFT JOIN customer_verifications cv ON cv.verification_id = (
        SELECT MAX(cv2.verification_id) FROM customer_verifications cv2 WHERE cv2.customer_id = u.user_id
     )";

// ---------- Confirm rental ----------
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $cid     = (int)($_POST['customer'] ?? 0);
    $bid     = (int)($_POST['book'] ?? 0);
    $days    = (int)($_POST['days'] ?? 0);
    $deposit = round((float)($_POST['deposit'] ?? 0), 2);
    $method  = $_POST['method'] ?? '';

    if ($cid < 1)                                       $error = 'Choose a customer.';
    elseif ($bid < 1)                                   $error = 'Choose a book that is available for rent.';
    elseif ($days < 1 || $days > $rules['max_days'])    $error = 'Rental days must be between 1 and ' . $rules['max_days'] . '.';
    elseif ($deposit < 0 || $deposit > 10000)           $error = 'Enter a valid deposit amount.';
    elseif (!in_array($method, ['cash', 'gcash'], true)) $error = 'Choose a payment method.';
    else {
        $pdo->beginTransaction();
        try {
            // lock the customer, so two staff cannot both give a reader the last allowed book
            $s = $pdo->prepare(CUSTOMER_SQL . " WHERE u.user_id = ? AND u.role = 'customer' FOR UPDATE");
            $s->execute([$cid]);
            $cust = $s->fetch();

            // lock the book, so two staff cannot take the last copy at once
            $s = $pdo->prepare("SELECT book_id AS id, title, stock, rental_per_day FROM books
                                WHERE book_id = ? AND type IN ('rent','both') AND rental_per_day > 0 FOR UPDATE");
            $s->execute([$bid]);
            $book = $s->fetch();

            if (!$cust) {
                $error = 'That customer was not found.';
            } elseif (($why = rent_block_reason($cust, $rules)) !== '') {
                $error = full_name($cust) . ' cannot rent right now: ' . $why . '.';
            } elseif (!$book) {
                $error = 'That book is not available for rent.';
            } elseif ((int)$book['stock'] - held_copies($pdo, $bid, $cid) < 1) {
                $error = 'No copies of "' . $book['title'] . '" are free right now (some may be held for other readers).';
            }

            if ($error !== '') {
                $pdo->rollBack();
            } else {
                $rate = (float)$book['rental_per_day'];      // the price always comes from the database
                $fee  = round($rate * $days, 2);

                // does this reader have a reservation for this book? Use it up.
                $s = $pdo->prepare("SELECT reservation_id FROM reservations
                                    WHERE user_id = ? AND book_id = ? AND type = 'rent' AND status IN ('ready','pending')
                                    ORDER BY (status = 'ready') DESC, reservation_id ASC LIMIT 1 FOR UPDATE");
                $s->execute([$cid, $bid]);
                $reservationId = $s->fetchColumn() ?: null;

                // no due_date or fee column: both are worked out from date_borrowed, days and daily_rate
                $pdo->prepare("INSERT INTO rentals (customer_id, staff_id, book_id, days, daily_rate, date_borrowed, deposit, reservation_id)
                               VALUES (?, ?, ?, ?, ?, CURDATE(), ?, ?)")
                    ->execute([$cid, $meId, $bid, $days, $rate, $deposit, $reservationId]);
                $rentalId = (int)$pdo->lastInsertId();

                $pay = $pdo->prepare("INSERT INTO payments (rental_id, purpose, amount, method, received_by) VALUES (?,?,?,?,?)");
                $pay->execute([$rentalId, 'rental_fee', $fee, $method, $meId]);
                if ($deposit > 0) $pay->execute([$rentalId, 'deposit', $deposit, $method, $meId]);

                $pdo->prepare("UPDATE books SET stock = stock - 1 WHERE book_id = ?")->execute([$bid]);

                if ($reservationId) {
                    $pdo->prepare("UPDATE reservations SET status = 'fulfilled', closed_at = NOW(), handled_by = COALESCE(handled_by, ?) WHERE reservation_id = ?")
                        ->execute([$meId, $reservationId]);
                }

                log_activity($pdo, $meId, 'rental_created', 'rental', $rentalId, full_name($cust) . ': ' . $book['title']);
                $pdo->commit();

                $due = date('d M Y', strtotime("+$days days"));
                flash_set('success', ref_code('R', $rentalId) . ' confirmed for ' . full_name($cust) . '. "' . $book['title']
                    . '" is due ' . $due . '. Collect ' . peso($fee + $deposit) . '.');
                redirect('rent.php');
            }
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $ex;
        }
    }
}

// ---------- Data for the form ----------
$customers = [];
foreach ($pdo->query(CUSTOMER_SQL . " WHERE u.role = 'customer' ORDER BY u.first_name, u.last_name") as $r) {
    $customers[$r['id']] = [
        'id'       => (int)$r['id'],
        'name'     => full_name($r),
        'phone'    => $r['phone'] ?: 'No phone',
        'borrowed' => (int)$r['borrowed'],
        'reason'   => rent_block_reason($r, $rules),
        'reserved' => [],
    ];
}
// books each reader has reserved to rent
foreach ($pdo->query("SELECT user_id, book_id FROM reservations WHERE type = 'rent' AND status IN ('pending','ready')") as $x) {
    if (isset($customers[$x['user_id']])) $customers[$x['user_id']]['reserved'][] = (int)$x['book_id'];
}

// readers who have a copy set aside, per book
$heldBy = [];
foreach ($pdo->query("SELECT book_id, user_id FROM reservations
                      WHERE status = 'ready' AND (expires_at IS NULL OR expires_at > NOW())") as $x) {
    $heldBy[(int)$x['book_id']][] = (int)$x['user_id'];
}

$books = [];
foreach ($pdo->query(
    "SELECT b.book_id AS id, b.title, b.isbn, b.stock, b.rental_per_day, COALESCE(a.name, '') AS author
     FROM books b LEFT JOIN authors a ON a.author_id = b.author_id
     WHERE b.type IN ('rent','both') AND b.rental_per_day > 0 ORDER BY b.title"
) as $b) {
    $books[] = [
        'id' => (int)$b['id'], 'title' => $b['title'], 'author' => $b['author'],
        'isbn' => $b['isbn'] ?: '—', 'stock' => (int)$b['stock'], 'rate' => (float)$b['rental_per_day'],
        'heldBy' => $heldBy[(int)$b['id']] ?? [],
    ];
}

$init = [
    'customer' => (int)($_POST['customer'] ?? $_GET['customer'] ?? 0),
    'book'     => (int)($_POST['book'] ?? $_GET['book'] ?? 0),
    'days'     => (int)($_POST['days'] ?? $rules['default_days']) ?: $rules['default_days'],
    'deposit'  => $_POST['deposit'] ?? $rules['default_deposit'],
    'method'   => $_POST['method'] ?? 'cash',
];
$flash = flash_get();

$currentPage = 'rent';
$pageTitle   = 'Rent';
$extraCss    = '../Styles/staff/rent.css';
include __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="../Styles/staff/extra.css">

<div class="layout">
    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <div class="main">
        <?php include __DIR__ . '/../includes/topbar.php'; ?>

        <main class="content">
            <div class="card-head">
                <div>
                    <h1>New rental</h1>
                    <p class="sub">Help the next story find its reader. Set up a book rental.</p>
                </div>
                <span class="badge">Draft rental</span>
            </div>

            <?php if ($flash) : ?>
                <p class="rt-alert <?= e($flash['type']) ?>" role="status"><?= e($flash['text']) ?></p>
            <?php endif; ?>
            <?php if ($error) : ?>
                <p class="rt-alert error" role="alert"><?= e($error) ?></p>
            <?php endif; ?>

            <form class="form-grid" method="post" action="rent.php" id="rentForm">
                <?= csrf_field() ?>

                <div class="col-main">

                    <!-- Customer & book -->
                    <section class="panel pad">
                        <h2 class="panel-title">Customer &amp; book</h2>
                        <p class="panel-sub">One copy per rental. Check the customer's borrowing limit.</p>

                        <div class="field">
                            <label for="custFilter">Customer</label>
                            <input type="search" id="custFilter" class="x-filter" placeholder="Type a name or phone number to narrow the list" autocomplete="off">
                            <select id="customer" name="customer" required aria-label="Customer"></select>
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
                                <input type="number" id="days" name="days" value="<?= (int)$init['days'] ?>" min="1" max="<?= $rules['max_days'] ?>" required>
                                <p class="help">Default rental period: <?= $rules['default_days'] ?> days. Up to <?= $rules['max_days'] ?>.</p>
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
                            <label for="deposit">Deposit</label>
                            <div class="money-input">
                                <span>₱</span>
                                <input type="number" id="deposit" name="deposit" value="<?= e($init['deposit']) ?>" min="0" max="10000" step="0.01" required>
                            </div>
                            <p class="help">Returned after the book is checked in, less any unpaid charges.</p>
                        </div>

                        <div class="field">
                            <span class="label">Payment method</span>
                            <div class="methods">
                                <label class="method">
                                    <input type="radio" name="method" value="cash" <?= $init['method'] !== 'gcash' ? 'checked' : '' ?>>
                                    <span class="pay-icon"><i class="bx bx-money"></i></span>
                                    <span class="pay-text"><strong>Cash</strong><small>Paid at the counter</small></span>
                                    <span class="pay-dot"></span>
                                </label>
                                <label class="method">
                                    <input type="radio" name="method" value="gcash" <?= $init['method'] === 'gcash' ? 'checked' : '' ?>>
                                    <span class="pay-icon"><i class="bx bx-mobile-alt"></i></span>
                                    <span class="pay-text"><strong>GCash</strong><small>Mobile wallet</small></span>
                                    <span class="pay-dot"></span>
                                </label>
                            </div>
                        </div>
                    </section>

                    <p class="notice"><i class="bx bx-info-circle"></i> Late fee: <?= peso($rules['late_fee']) ?> per day. Max <?= $rules['max_books'] ?> books per customer. Only verified readers with no unpaid penalties can rent.</p>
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
const BOOKS     = <?= json_encode($books, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const INIT      = <?= json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const MAX_BOOKS = <?= (int)$rules['max_books'] ?>;
const MAX_DAYS  = <?= (int)$rules['max_days'] ?>;
const TODAY     = '<?= date('Y-m-d') ?>';

const $ = id => document.getElementById(id);
const money = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = d => d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
const custOf = id => CUSTOMERS.find(c => c.id === Number(id));
const bookOf = id => BOOKS.find(b => b.id === Number(id));
// copies this reader could take: stock minus copies held for other readers
const freeFor = (b, c) => b.stock - b.heldBy.filter(id => !c || id !== c.id).length;

function fillCustomers() {
    const sel = $('customer');
    const text = $('custFilter').value.trim().toLowerCase();
    const keep = sel.value || INIT.customer;
    sel.innerHTML = '';
    CUSTOMERS.filter(c => !text || (c.name + ' ' + c.phone).toLowerCase().includes(text)).forEach(c => {
        const o = document.createElement('option');
        o.value = c.id;
        o.textContent = c.reason ? c.name + ' (' + c.reason + ')' : c.name;
        o.disabled = !!c.reason;
        sel.appendChild(o);
    });
    const kept = [...sel.options].find(o => Number(o.value) === Number(keep) && !o.disabled);
    const first = [...sel.options].find(o => !o.disabled);
    if (kept) sel.value = kept.value; else if (first) sel.value = first.value;
}

function fillBooks() {
    const sel = $('book');
    const keep = sel.value || INIT.book;
    const c = custOf($('customer').value);
    sel.innerHTML = '';
    BOOKS.forEach(b => {
        const o = document.createElement('option');
        const free = freeFor(b, c);
        o.value = b.id;
        let label = b.title + (b.author ? ' — ' + b.author : '');
        if (free < 1) label += ' (no free copies)';
        else if (c && c.reserved.includes(b.id)) label += ' (reserved)';
        o.textContent = label;
        o.disabled = free < 1;
        sel.appendChild(o);
    });
    const kept = [...sel.options].find(o => Number(o.value) === Number(keep) && !o.disabled);
    const first = [...sel.options].find(o => !o.disabled);
    if (kept) sel.value = kept.value; else if (first) sel.value = first.value;
}

function update() {
    const c = custOf($('customer').value);
    const b = bookOf($('book').value);
    const days = Math.max(1, Math.min(MAX_DAYS, parseInt($('days').value, 10) || 1));
    const deposit = Math.max(0, parseFloat($('deposit').value) || 0);
    const method = document.querySelector('input[name="method"]:checked');
    const free = b ? freeFor(b, c) : 0;

    $('custHelp').textContent = c
        ? c.phone + ' · ' + c.borrowed + ' of ' + MAX_BOOKS + ' books currently borrowed'
        : 'No customers match.';
    $('bookHelp').textContent = b
        ? 'ISBN ' + b.isbn + ' · ' + free + (free === 1 ? ' copy' : ' copies') + ' free · ' + money(b.rate) + ' per day'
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

    const ready = c && !c.reason && b && free > 0;
    $('confirmBtn').disabled = !ready;
    $('eligible').querySelector('span').textContent = !c
        ? 'Choose a customer to check eligibility.'
        : (b && c.reserved.includes(b.id) ? c.name + ' reserved this book. The reservation will be marked fulfilled.'
                                          : c.name + ' is eligible to borrow this book.');
}

fillCustomers();
fillBooks();
update();

$('custFilter').addEventListener('input', () => { fillCustomers(); fillBooks(); update(); });
$('customer').addEventListener('change', () => { fillBooks(); update(); });
['book', 'days', 'deposit'].forEach(id => $(id).addEventListener('input', update));
document.querySelectorAll('input[name="method"]').forEach(r => r.addEventListener('change', update));
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>