<?php
session_start();
require '../database/connection.php';   // gives $pdo
date_default_timezone_set('Asia/Manila');

if (!function_exists('e')) {
    function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
}

// ---------- Admin and staff only ----------
$me = $_SESSION['user'] ?? null;
$user = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status FROM users WHERE user_id = ?");
    $s->execute([(int)$me['id']]);
    $user = $s->fetch();
}
if (!$user || $user['status'] !== 'active' || !in_array($user['role'], ['admin', 'staff'], true)) {
    header('Location: ../pages/login.php');   // adjust to your login page
    exit;
}
$userId  = (int)$me['id'];
$isAdmin = $user['role'] === 'admin';

$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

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

function peso($n): string { return '₱' . number_format((float)$n, 2); }

// ---------- Which columns do your tables use? (add your names to a list if not found) ----------
$priceCol  = pickColumn($pdo, 'books', ['price', 'sale_price', 'selling_price', 'buy_price', 'unit_price']);
$stockCol  = pickColumn($pdo, 'books', ['stock', 'copies_available', 'copies', 'quantity']);
$isbnCol   = pickColumn($pdo, 'books', ['isbn']);
$typeCol   = pickColumn($pdo, 'books', ['type', 'book_type', 'availability']);

$S = [   // sales table: what we save  =>  the column it goes into
    'book_id'         => pickColumn($pdo, 'sales', ['book_id']),
    'customer_id'     => pickColumn($pdo, 'sales', ['customer_id']),
    'quantity'        => pickColumn($pdo, 'sales', ['quantity', 'qty', 'copies']),
    'unit_price'      => pickColumn($pdo, 'sales', ['unit_price', 'price']),
    'total'           => pickColumn($pdo, 'sales', ['total_amount', 'total', 'amount', 'total_price', 'grand_total']),
    'amount_received' => pickColumn($pdo, 'sales', ['amount_received', 'received', 'cash_received']),
    'change_given'    => pickColumn($pdo, 'sales', ['change_given', 'change_amount', 'change']),
    'sold_by'         => pickColumn($pdo, 'sales', ['sold_by', 'staff_id', 'created_by']),
    'date'            => pickColumn($pdo, 'sales', ['sold_at', 'sale_date', 'date_sold', 'created_at', 'date']),
];

// walk-in sales are saved with no customer, so customer_id must allow empty values
$custNullable = true;
if ($S['customer_id']) {
    try {
        foreach ($pdo->query("SHOW COLUMNS FROM sales") as $c) {
            if ($c['Field'] === $S['customer_id']) $custNullable = ($c['Null'] === 'YES');
        }
    } catch (PDOException $ex) { /* keep default */ }
}
$walkInFix = 'ALTER TABLE sales MODIFY customer_id INT NULL;';

$booksReady = $priceCol && $stockCol;
// items live in sale_items; sales only holds the header (customer, staff, date)
$itemCols = [];
try {
    $itemCols = $pdo->query("SHOW COLUMNS FROM sale_items")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $ex) { /* table missing */ }
$salesReady = $S['date'] && !array_diff(['sale_id', 'book_id', 'quantity', 'unit_price'], $itemCols);
$ready      = $booksReady && $salesReady;

// ---------- Complete the sale ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $fail = function (string $msg) {
        $_SESSION['flash'] = ['type' => 'error', 'text' => $msg];
        header('Location: sellSales.php');
        exit;
    };

    if (!$ready) $fail('The sale could not be saved: the tables are not set up yet.');

    $bookId   = (int)($_POST['book'] ?? 0);
    $qty      = (int)($_POST['qty'] ?? 0);
    $custId   = (int)($_POST['customer'] ?? 0);
    $method   = $_POST['method'] ?? '';
    $received = round((float)($_POST['received'] ?? 0), 2);

    if ($bookId < 1 || $qty < 1) $fail('Choose a book and a quantity of at least 1.');
    if (!in_array($method, ['cash', 'gcash'], true)) $fail('Choose a payment method.');

    try {
        $pdo->beginTransaction();

        // lock the book row so two sales can't sell the same last copy
        $s = $pdo->prepare("SELECT book_id AS id, title, `$priceCol` AS price, `$stockCol` AS stock FROM books WHERE book_id = ? FOR UPDATE");
        $s->execute([$bookId]);
        $book = $s->fetch();

        if (!$book)                    { $pdo->rollBack(); $fail('That book no longer exists.'); }
        if ((int)$book['stock'] < $qty) { $pdo->rollBack(); $fail('Only ' . (int)$book['stock'] . ' cop' . ((int)$book['stock'] === 1 ? 'y is' : 'ies are') . ' available for "' . $book['title'] . '".'); }

        // price always comes from the database, never from the form
        $price = (float)$book['price'];
        $total = round($price * $qty, 2);

        if ($method === 'cash') {
            if ($received < $total) { $pdo->rollBack(); $fail('The amount received is less than the total (' . peso($total) . ').'); }
            $change = round($received - $total, 2);
        } else {
            $received = $total;
            $change   = 0.0;
        }

        // registered customer (0 = walk-in)
        $customer = null;
        if ($custId > 0) {
            $s = $pdo->prepare("SELECT user_id FROM users WHERE user_id = ? AND role = 'customer' AND status = 'active'");
            $s->execute([$custId]);
            $customer = $s->fetchColumn() ?: null;
            if ($customer === null) { $pdo->rollBack(); $fail('That customer is not available.'); }
        }

        $reservationId = null;
        if ($customer !== null) {
            $s = $pdo->prepare("SELECT reservation_id FROM reservations
                                WHERE user_id = ? AND book_id = ? AND type = 'buy' AND status IN ('pending','ready')
                                ORDER BY created_at, reservation_id LIMIT 1 FOR UPDATE");
            $s->execute([$customer, $bookId]);
            $reservationId = $s->fetchColumn() ?: null;
        }

        $pdo->prepare(
            "INSERT INTO sales (customer_id, staff_id, sold_at, reservation_id)
             VALUES (?, ?, NOW(), ?)"
        )->execute([$customer, $userId, $reservationId]);
        $saleId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO sale_items (sale_id, book_id, quantity, unit_price) VALUES (?, ?, ?, ?)")
            ->execute([$saleId, $bookId, $qty, $price]);
        $pdo->prepare("INSERT INTO payments (sale_id, purpose, amount, method, received_by) VALUES (?, 'sale', ?, ?, ?)")
            ->execute([$saleId, $total, $method, $userId]);

        // take the copies out of stock
        $u = $pdo->prepare("UPDATE books SET `$stockCol` = `$stockCol` - ? WHERE book_id = ? AND `$stockCol` >= ?");
        $u->execute([$qty, $bookId, $qty]);
        if ($u->rowCount() !== 1) { $pdo->rollBack(); $fail('Stock changed while saving. Please try again.'); }

        if ($reservationId) {
            $pdo->prepare("UPDATE reservations SET status = 'fulfilled', closed_at = NOW(), handled_by = ?
                           WHERE reservation_id = ?")
                ->execute([$userId, $reservationId]);
        }

        // activity log
        $pdo->prepare("INSERT INTO activity_log (user_id, action, target_type, target_id, details) VALUES (?, 'sale_completed', 'sale', ?, ?)")
            ->execute([$userId, $saleId, mb_substr($book['title'] . ' × ' . $qty . ' · ' . peso($total) . ' · ' . $method, 0, 240)]);

        $pdo->commit();

        $_SESSION['flash'] = ['type' => 'success', 'text' => 'Sale recorded: ' . $book['title'] . ' × ' . $qty . ' for ' . peso($total)
            . ($method === 'cash' ? '. Change to give: ' . peso($change) : ' (GCash)') . '.'];
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($ex->getMessage());
        $_SESSION['flash'] = ['type' => 'error', 'text' => 'Something went wrong while saving the sale. Nothing was changed.'];
    }
    header('Location: sellSales.php');
    exit;
}

// ---------- Data for the form ----------
$books = [];
$customers = [];
if ($booksReady) {
    $sel = "b.book_id AS id, b.title, COALESCE(a.name, '') AS author, b.`$priceCol` AS price, b.`$stockCol` AS stock, "
         . ($isbnCol ? "`$isbnCol` AS isbn" : "'' AS isbn");
    $where = "WHERE b.`$priceCol` > 0" . ($typeCol ? " AND LOWER(b.`$typeCol`) <> 'rent'" : '');
    try {
        $books = $pdo->query("SELECT $sel FROM books b LEFT JOIN authors a ON a.author_id = b.author_id $where ORDER BY b.title ASC")->fetchAll();
    } catch (PDOException $ex) { error_log($ex->getMessage()); }
}
try {
    $customers = $pdo->query("SELECT user_id AS id, first_name, last_name FROM users
                              WHERE role = 'customer' AND status = 'active' ORDER BY first_name, last_name")->fetchAll();
} catch (PDOException $ex) { error_log($ex->getMessage()); }

$isAdmin     = $user['role'] === 'admin';
$currentPage = 'sellSales';
$pageTitle   = 'Sell Sales';
$extraCss    = '../Styles/staff/sell.css';
include '../includes/header.php';
?>

<div class="layout">

    <?php include '../includes/sidebar.php'; ?>

    <div class="main">

        <?php include '../includes/topbar.php'; ?>

        <main class="content">
            <div class="card-head">
                <div>
                    <h1>New sale</h1>
                    <p class="sub">A great book, a happy reader. Record a sale in a few steps.</p>
                </div>
                <span class="badge">Draft sale</span>
            </div>

            <?php if ($flash) : ?>
                <p class="sell-alert <?= e($flash['type']) ?>"><?= e($flash['text']) ?></p>
            <?php endif; ?>

            <?php if (!$booksReady) : ?>
                <p class="sell-alert error">The books table needs a price column and a stock column (looked for: price, sale_price, stock, copies, quantity).</p>
            <?php elseif (!$salesReady) : ?>
                <p class="sell-alert error">The sales tables are not set up: sale_items needs sale_id, book_id, quantity and unit_price, and sales needs sold_at.</p>
            <?php elseif (!$custNullable) : ?>
                <p class="sell-alert error">Walk-in sales can't be saved yet. Run this once in phpMyAdmin (SQL tab): <strong><?= e($walkInFix) ?></strong></p>
            <?php elseif (!$books) : ?>
                <p class="sell-alert error">No books are available for sale yet. Add a book with a price first.</p>
            <?php endif; ?>

            <form class="sell-grid" method="post" action="sellSales.php" id="saleForm">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

                <div class="col-main">

                    <!-- Sale details -->
                    <section class="panel pad">
                        <h2 class="panel-title">Sale details</h2>
                        <p class="panel-sub">Select a book and the customer making the purchase.</p>

                        <div class="field">
                            <label for="book">Book</label>
                            <select id="book" name="book" required>
                                <?php foreach ($books as $b) : ?>
                                    <option value="<?= (int)$b['id'] ?>"
                                            data-title="<?= e($b['title']) ?>"
                                            data-price="<?= e($b['price']) ?>"
                                            data-stock="<?= (int)$b['stock'] ?>"
                                            data-isbn="<?= e($b['isbn']) ?>"
                                            <?= (int)$b['stock'] < 1 ? 'disabled' : '' ?>>
                                        <?= e($b['title']) ?><?= $b['author'] !== '' ? ' — ' . e($b['author']) : '' ?><?= (int)$b['stock'] < 1 ? ' (out of stock)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="help" id="bookHelp"></p>
                        </div>

                        <div class="row">
                            <div class="field">
                                <label for="qty">Quantity</label>
                                <input type="number" id="qty" name="qty" value="1" min="1" required>
                                <p class="help" id="qtyHelp"></p>
                            </div>
                            <div class="field">
                                <label for="price">Unit price</label>
                                <input type="text" id="price" value="" readonly>
                                <p class="help">Price per copy</p>
                            </div>
                        </div>

                        <hr>

                        <div class="field">
                            <label for="customer">Customer</label>
                            <select id="customer" name="customer">
                                <option value="0" selected>Walk-in customer</option>
                                <?php foreach ($customers as $c) : ?>
                                    <option value="<?= (int)$c['id'] ?>"><?= e(trim($c['first_name'] . ' ' . $c['last_name'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="help">Choose a registered customer or continue as a walk-in.</p>
                        </div>
                    </section>

                    <!-- Payment -->
                    <section class="panel pad">
                        <h2 class="panel-title">Payment</h2>
                        <p class="panel-sub">Choose how the customer is paying.</p>

                        <div class="field">
                            <span class="label">Payment method</span>
                            <div class="methods">
                                <label class="method">
                                    <input type="radio" name="method" value="cash" checked>
                                    <span class="pay-icon"><i class="bx bx-money"></i></span>
                                    <span class="pay-text"><strong>Cash</strong><small>Paid at the counter</small></span>
                                    <span class="pay-dot"></span>
                                </label>
                                <label class="method">
                                    <input type="radio" name="method" value="gcash">
                                    <span class="pay-icon"><i class="bx bx-mobile-alt"></i></span>
                                    <span class="pay-text"><strong>GCash</strong><small>Mobile wallet</small></span>
                                    <span class="pay-dot"></span>
                                </label>
                            </div>
                        </div>

                        <div class="row cash-row" id="cashRow">
                            <div class="field">
                                <label for="received">Amount received</label>
                                <div class="money-input">
                                    <span>₱</span>
                                    <input type="number" id="received" name="received" min="0" step="0.01" value="">
                                </div>
                            </div>
                            <div class="change" id="changeBox">
                                <span id="changeLabel">Change to give</span>
                                <strong id="change">₱0.00</strong>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- Summary -->
                <aside class="col-side">
                    <section class="panel pad summary">
                        <h2 class="panel-title">Sale summary</h2>
                        <p class="panel-sub"><?= e(date('d M Y')) ?> · Main shop</p>

                        <div class="sale-item">
                            <span class="tile"><i class="bx bx-book-open"></i></span>
                            <div>
                                <strong id="sTitle">—</strong>
                                <small id="sLine"></small>
                            </div>
                        </div>

                        <dl class="lines">
                            <div><dt>Subtotal</dt><dd id="sSubtotal">₱0.00</dd></div>
                            <div><dt>Additional charges</dt><dd>₱0.00</dd></div>
                        </dl>

                        <div class="total">
                            <span>Total amount</span>
                            <strong id="sTotal">₱0.00</strong>
                        </div>

                        <dl class="lines">
                            <div><dt>Payment method</dt><dd id="sMethod">Cash</dd></div>
                            <div><dt>Customer</dt><dd id="sCustomer">Walk-in customer</dd></div>
                        </dl>

                        <button type="submit" class="btn btn-primary btn-full sell-complete" id="submitBtn"<?= $ready && $books ? '' : ' disabled' ?>><i class="bx bx-check"></i> Complete Sale</button>
                        <p class="fine">Stock updates when the sale is completed.</p>
                    </section>

                    <p class="notice"><i class="bx bx-info-circle"></i> Please verify the quantity and payment before completing this sale.</p>
                </aside>
            </form>
        </main>
    </div>
</div>

<script>
(() => {
    const $ = id => document.getElementById(id);
    const book = $('book'), qty = $('qty'), received = $('received'), customer = $('customer');
    const money = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    let touched = false;   // staff typed their own "amount received"

    const method = () => document.querySelector('input[name="method"]:checked').value;

    function update() {
        const opt = book.selectedOptions[0];
        if (!opt) { $('submitBtn').disabled = true; return; }   // no book can be sold

        const price = parseFloat(opt.dataset.price) || 0;
        const stock = parseInt(opt.dataset.stock, 10) || 0;
        const q = Math.max(0, parseInt(qty.value, 10) || 0);
        const total = price * q;

        $('bookHelp').textContent = (opt.dataset.isbn ? 'ISBN ' + opt.dataset.isbn + ' · ' : '') + stock + ' cop' + (stock === 1 ? 'y' : 'ies') + ' available for sale';
        $('qtyHelp').textContent = 'Maximum available: ' + stock;
        qty.max = Math.max(stock, 1);
        $('price').value = money(price);

        $('sTitle').textContent = opt.dataset.title;
        $('sLine').textContent = q + ' cop' + (q === 1 ? 'y' : 'ies') + ' × ' + money(price);
        $('sSubtotal').textContent = money(total);
        $('sTotal').textContent = money(total);
        $('sMethod').textContent = method() === 'cash' ? 'Cash' : 'GCash';
        $('sCustomer').textContent = customer.selectedOptions[0].textContent.trim();

        const cash = method() === 'cash';
        $('cashRow').hidden = !cash;
        if (cash && !touched) received.value = total ? total.toFixed(2) : '';

        const recv = parseFloat(received.value) || 0;
        const short = cash && recv < total;
        $('change').textContent = money(cash ? Math.max(0, recv - total) : 0);
        $('changeLabel').textContent = short ? 'Still short by' : 'Change to give';
        if (short) $('change').textContent = money(total - recv);
        $('changeBox').classList.toggle('short', short);

        const ok = stock >= 1 && q >= 1 && q <= stock && !short;
        $('submitBtn').disabled = !ok || <?= $ready && $books ? 'false' : 'true' ?>;
    }

    book.addEventListener('change', () => { touched = false; update(); });
    qty.addEventListener('input', () => { touched = false; update(); });
    customer.addEventListener('change', update);
    received.addEventListener('input', () => { touched = true; update(); });
    document.querySelectorAll('input[name="method"]').forEach(r => r.addEventListener('change', update));
    update();
})();
</script>