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

const MAX_BOOKS = 3;
const PER_PAGE  = 10;
$idTypes = ['National ID (PhilSys)', "Driver's License", 'Passport', 'UMID', 'Postal ID', 'Student ID'];
$idShort = ['National ID (PhilSys)' => 'PhilSys', "Driver's License" => "Driver's license"];

$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function fullName($r) { return trim(preg_replace('/\s+/', ' ', $r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name'])); }

// ---------- Register a walk-in customer ----------
$error = '';
$old = ['first_name' => '', 'middle_name' => '', 'last_name' => '', 'contact' => '', 'address' => '', 'id_type' => '', 'id_number' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }
    foreach ($old as $k => $_) $old[$k] = trim($_POST[$k] ?? '');

    $digits = preg_replace('/\D/', '', $old['contact']);

    if ($old['first_name'] === '' || $old['last_name'] === '') {
        $error = 'First name and last name are required.';
    } elseif (strlen($digits) < 7 || strlen($digits) > 13) {
        $error = 'Enter a valid contact number.';
    } elseif ($old['address'] === '') {
        $error = 'Address is required.';
    } elseif (!in_array($old['id_type'], $idTypes, true)) {
        $error = 'Choose the type of ID you checked.';
    } elseif (strlen(preg_replace('/\s/', '', $old['id_number'])) < 4) {
        $error = 'Enter the ID number (at least 4 characters).';
    } else {
        $dupe = $pdo->prepare("SELECT 1 FROM customers WHERE REPLACE(REPLACE(phone,' ',''),'-','') = ?");
        $dupe->execute([preg_replace('/[\s-]/', '', $old['contact'])]);

        if ($dupe->fetchColumn()) {
            $error = 'A customer with this contact number already exists.';
        } else {
            $last4 = substr(preg_replace('/\s/', '', $old['id_number']), -4);

            $pdo->beginTransaction();
            try {
                // staff checked the ID in person, so the customer starts as verified
                $pdo->prepare(
                    "INSERT INTO customers (user_id, first_name, middle_name, last_name, phone, address, id_type, id_last4,
                                            verification, verified_by, verified_at)
                     VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, 'verified', ?, NOW())"
                )->execute([
                    $old['first_name'], $old['middle_name'] !== '' ? $old['middle_name'] : null, $old['last_name'],
                    $old['contact'], $old['address'], $old['id_type'], $last4, $meId,
                ]);
                $newId = (int)$pdo->lastInsertId();

                $pdo->prepare("INSERT INTO activity_log (actor_id, action, target_id, details) VALUES (?,?,?,?)")
                    ->execute([$meId, 'customer_registered', $newId, trim($old['first_name'] . ' ' . $old['last_name'])]);
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $ex;
            }

            $_SESSION['flash'] = ['success', trim($old['first_name'] . ' ' . $old['last_name']) . ' is registered as C-' . str_pad($newId, 4, '0', STR_PAD_LEFT) . ' and can rent now.'];
            header('Location: Customer.php');
            exit;
        }
    }
}

// ---------- Numbers ----------
$n = $pdo->query(
    "SELECT COUNT(*) total, SUM(status = 'active') active, SUM(status = 'blocked') blocked FROM customers"
)->fetch();
$n = array_map('intval', $n);
$booksOut = (int)$pdo->query("SELECT COUNT(*) FROM rentals WHERE date_returned IS NULL")->fetchColumn();

// ---------- Directory ----------
$q    = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));

$where = '';
$bind  = [];
if ($q !== '') {
    $where = "WHERE (CONCAT(c.first_name,' ',c.last_name) LIKE :a OR c.phone LIKE :b OR LPAD(c.id,4,'0') LIKE :c)";
    $bind  = [':a' => "%$q%", ':b' => "%$q%", ':c' => "%$q%"];
}

$cnt = $pdo->prepare("SELECT COUNT(*) FROM customers c $where");
$cnt->execute($bind);
$matched = (int)$cnt->fetchColumn();
$pages   = max(1, (int)ceil($matched / PER_PAGE));
$page    = min($page, $pages);

$stmt = $pdo->prepare(
    "SELECT c.*,
            (SELECT COUNT(*) FROM rentals r WHERE r.customer_id = c.id AND r.date_returned IS NULL) AS borrowed
     FROM customers c $where
     ORDER BY c.first_name, c.last_name
     LIMIT :lim OFFSET :off"
);
foreach ($bind as $k => $v) $stmt->bindValue($k, $v);
$stmt->bindValue(':lim', PER_PAGE, PDO::PARAM_INT);
$stmt->bindValue(':off', ($page - 1) * PER_PAGE, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();
$from = $matched ? ($page - 1) * PER_PAGE + 1 : 0;
$to   = $from + count($rows) - 1;

$isAdmin     = true;
$currentPage = 'Customers';
$pageTitle   = 'Customers';
$extraCss    = '../Styles/staff/customers.css';
include '../includes/header.php';
?>

<div class="layout">

    <?php include '../includes/sidebar.php'; ?>

    <div class="main">

        <?php include '../includes/topbar.php'; ?>

        <main class="content customers">
            <div class="card-head">
                <div>
                    <h1>Customers</h1>
                    <p class="sub">Good stories start with good relationships. Manage your reader community.</p>
                </div>
                <span class="badge"><?= $n['total'] ?> registered customer<?= $n['total'] === 1 ? '' : 's' ?></span>
            </div>

            <?php if ($flash) : ?>
                <p class="cu-alert <?= e($flash[0]) ?>" role="status"><?= e($flash[1]) ?></p>
            <?php endif; ?>
            <?php if ($error) : ?>
                <p class="cu-alert error" role="alert"><?= e($error) ?></p>
            <?php endif; ?>

            <!-- Register -->
            <section class="panel pad cust-register">
                <h2 class="panel-title">Register a customer</h2>
                <p class="panel-sub">Add the details below to create a customer record and enable rentals.</p>

                <form class="form-fields" method="post" action="Customer.php">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

                    <div class="row cu-r3">
                        <div class="field">
                            <label for="first_name">First name</label>
                            <input type="text" id="first_name" name="first_name" value="<?= e($old['first_name']) ?>" placeholder="First name" required>
                        </div>
                        <div class="field">
                            <label for="middle_name">Middle name <small>(optional)</small></label>
                            <input type="text" id="middle_name" name="middle_name" value="<?= e($old['middle_name']) ?>" placeholder="Middle name">
                        </div>
                        <div class="field">
                            <label for="last_name">Last name</label>
                            <input type="text" id="last_name" name="last_name" value="<?= e($old['last_name']) ?>" placeholder="Last name" required>
                        </div>
                    </div>

                    <div class="row cu-r3">
                        <div class="field">
                            <label for="contact">Contact</label>
                            <input type="text" id="contact" name="contact" value="<?= e($old['contact']) ?>" placeholder="09XX XXX XXXX" required>
                        </div>
                        <div class="field">
                            <label for="address">Address</label>
                            <input type="text" id="address" name="address" value="<?= e($old['address']) ?>" placeholder="Street, barangay, city" required>
                        </div>
                        <div class="field">
                            <label for="id_type">Valid ID</label>
                            <select id="id_type" name="id_type" required>
                                <option value="">Select ID type</option>
                                <?php foreach ($idTypes as $t) : ?>
                                    <option value="<?= e($t) ?>"<?= $old['id_type'] === $t ? ' selected' : '' ?>><?= e($t) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row cu-r3">
                        <div class="field">
                            <label for="id_number">ID number</label>
                            <div class="input-icon">
                                <i class="bx bx-id-card"></i>
                                <input type="text" id="id_number" name="id_number" value="<?= e($old['id_number']) ?>" placeholder="ID number" autocomplete="off" required>
                            </div>
                            <p class="help">Only the last 4 characters are saved.</p>
                        </div>
                    </div>

                    <hr>

                    <div class="form-foot">
                        <p class="verify"><i class="bx bx-shield-quarter"></i> Verify the customer's valid ID before registration.</p>
                        <button type="submit" class="btn btn-primary btn-lg"><i class="bx bx-user-plus"></i> Register Customer</button>
                    </div>
                </form>
            </section>

            <!-- Directory -->
            <section class="panel cust-dir">
                <div class="tableHead">
                    <div>
                        <h2 class="panel-title">Customer directory</h2>
                        <p class="panel-sub"><?= $n['active'] ?> active · <?= $n['blocked'] ?> blocked · <?= $booksOut ?> book<?= $booksOut === 1 ? '' : 's' ?> currently borrowed</p>
                    </div>
                    <form method="get" action="Customer.php" class="cu-searchform">
                        <label class="cust-search">
                            <i class="bx bx-search"></i>
                            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search name or contact">
                        </label>
                    </form>
                </div>

                <div class="table-wrap">
                    <table class="cust-table">
                        <thead>
                            <tr>
                                <th>Customer</th>
                                <th>Contact</th>
                                <th>Address</th>
                                <th>Valid ID</th>
                                <th>Books out</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$rows) : ?>
                            <tr><td colspan="6" class="cu-empty"><?= $q !== '' ? 'No customers match your search.' : 'No customers yet. Register the first one above.' ?></td></tr>
                        <?php endif; ?>

                        <?php foreach ($rows as $r) : ?>
                            <tr>
                                <td>
                                    <span class="cust-name"><?= e(fullName($r)) ?></span>
                                    <span class="cust-code">C-<?= str_pad($r['id'], 4, '0', STR_PAD_LEFT) ?><?= $r['user_id'] ? ' · Online account' : '' ?></span>
                                </td>
                                <td><?= e($r['phone'] ?: '—') ?></td>
                                <td><?= e($r['address'] ?: '—') ?></td>
                                <td><?= $r['id_type'] ? e($idShort[$r['id_type']] ?? $r['id_type']) . ($r['id_last4'] ? ' · ' . e($r['id_last4']) : '') : '—' ?></td>
                                <td><?= (int)$r['borrowed'] ?> / <?= MAX_BOOKS ?></td>
                                <td><span class="badge<?= $r['status'] === 'blocked' ? ' blocked' : '' ?>"><?= ucfirst($r['status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="dir-foot">
                    <p>Showing <?= $from ?>–<?= max($from, $to) ?> of <?= $matched ?> customer<?= $matched === 1 ? '' : 's' ?></p>
                    <form method="get" action="Customer.php" class="pager">
                        <input type="hidden" name="q" value="<?= e($q) ?>">
                        <button type="submit" name="page" value="<?= max(1, $page - 1) ?>" aria-label="Previous page"<?= $page <= 1 ? ' disabled' : '' ?>><i class="bx bx-chevron-left"></i></button>
                        <button type="button" class="current" aria-current="page"><?= $page ?></button>
                        <button type="submit" name="page" value="<?= min($pages, $page + 1) ?>" aria-label="Next page"<?= $page >= $pages ? ' disabled' : '' ?>><i class="bx bx-chevron-right"></i></button>
                    </form>
                </div>
            </section>
        </main>
    </div>
</div>

<?php include '../includes/footer.php'; ?>