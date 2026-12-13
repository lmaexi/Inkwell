<?php
require __DIR__ . '/../includes/bootstrap.php';

$user    = require_role($pdo, STAFF_ROLES);
$meId    = (int)$user['id'];
$isAdmin = in_array($user['role'], ADMIN_ROLES, true);
expire_reservations($pdo);

$rules = shop_rules($pdo);

$tab = $_GET['tab'] ?? 'pending';
if (!in_array($tab, ['pending', 'ready', 'history'], true)) $tab = 'pending';
$q = trim($_GET['q'] ?? '');

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $id     = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $back   = 'reservations.php?tab=' . $tab;

    $stop = function (string $msg) use ($pdo, $back) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_set('error', $msg);
        redirect($back);
    };

    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare(
            "SELECT rv.reservation_id AS id, rv.book_id, rv.status, rv.type, rv.created_at, u.first_name, u.middle_name, u.last_name, b.title
             FROM reservations rv
             JOIN users u ON u.user_id = rv.user_id
             JOIN books b ON b.book_id = rv.book_id
             WHERE rv.reservation_id = ? FOR UPDATE"
        );
        $s->execute([$id]);
        $rv = $s->fetch();
        if (!$rv) $stop('That reservation was not found.');

        $who = full_name($rv);

        if ($action === 'ready') {
            if ($rv['status'] !== 'pending') $stop('Only pending reservations can be set aside.');
            $b = $pdo->prepare("SELECT stock FROM books WHERE book_id = ? FOR UPDATE");
            $b->execute([$rv['book_id']]);
            $stock = (int)$b->fetchColumn();
            $free  = $stock - held_copies($pdo, (int)$rv['book_id'], 0);
            if ($free < 1) {
                $stop('There is no free copy of "' . $rv['title'] . '" to set aside yet.');
            }

            // first come, first served: readers who reserved earlier get the free copies first
            $a = $pdo->prepare("SELECT COUNT(*) FROM reservations
                                WHERE book_id = ? AND status = 'pending'
                                  AND (created_at < ? OR (created_at = ? AND reservation_id < ?))");
            $a->execute([$rv['book_id'], $rv['created_at'], $rv['created_at'], $id]);
            if ((int)$a->fetchColumn() >= $free) {
                $stop('Other readers reserved "' . $rv['title'] . '" before ' . $who . '. Set aside their copy first, or cancel their reservation.');
            }

            $pdo->prepare("UPDATE reservations SET status = 'ready', handled_by = ?, expires_at = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE reservation_id = ?")
                ->execute([$meId, $rules['hold_days'], $id]);
            log_activity($pdo, $meId, 'reservation_ready', 'reservation', $id, $who . ': ' . $rv['title']);
            $msg = '"' . $rv['title'] . '" is set aside for ' . $who . ' for ' . $rules['hold_days'] . ' days.';

        } elseif ($action === 'cancel') {
            if (!in_array($rv['status'], ['pending', 'ready'], true)) $stop('That reservation is already closed.');
            $pdo->prepare("UPDATE reservations SET status = 'cancelled', closed_at = NOW(), handled_by = ? WHERE reservation_id = ?")
                ->execute([$meId, $id]);
            log_activity($pdo, $meId, 'reservation_cancelled', 'reservation', $id, $who . ': ' . $rv['title']);
            $msg = 'Reservation for ' . $who . ' was cancelled.';
            // a released copy goes to the next reader in line
            if ($rv['status'] === 'ready') {
                $next = promote_next_reservation($pdo, (int)$rv['book_id'], $meId, $rules['hold_days']);
                if ($next) $msg .= ' The copy is now set aside for ' . $next . '.';
            }

        } elseif ($action === 'extend') {
            if ($rv['status'] !== 'ready') $stop('Only reservations that are set aside can be extended.');
            $pdo->prepare("UPDATE reservations SET expires_at = DATE_ADD(GREATEST(COALESCE(expires_at, NOW()), NOW()), INTERVAL ? DAY) WHERE reservation_id = ?")
                ->execute([$rules['hold_days'], $id]);
            log_activity($pdo, $meId, 'reservation_extended', 'reservation', $id, $who . ': ' . $rv['title']);
            $msg = 'The hold for ' . $who . ' was extended by ' . $rules['hold_days'] . ' days.';

        } else {
            $stop('Unknown action.');
        }

        $pdo->commit();
        flash_set('success', $msg);
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
    redirect($back);
}

// ---------- Numbers ----------
$counts = $pdo->query(
    "SELECT COALESCE(SUM(status = 'pending'), 0) AS pending,
            COALESCE(SUM(status = 'ready'), 0)   AS ready,
            COALESCE(SUM(status IN ('fulfilled','cancelled','expired')), 0) AS history
     FROM reservations"
)->fetch();
$counts = array_map('intval', $counts);

// ---------- The list ----------
$cond  = ['pending' => "rv.status = 'pending'", 'ready' => "rv.status = 'ready'",
          'history' => "rv.status IN ('fulfilled','cancelled','expired')"][$tab];
$order = ['pending' => 'rv.created_at ASC, rv.reservation_id ASC', 'ready' => 'rv.expires_at ASC, rv.reservation_id ASC',
          'history' => 'rv.closed_at DESC, rv.reservation_id DESC LIMIT 50'][$tab];

$where  = [$cond];
$params = [];
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[] = "(CONCAT(u.first_name,' ',u.last_name) LIKE :a OR b.title LIKE :b)";
    $params[':a'] = $params[':b'] = $like;
}

$stmt = $pdo->prepare(
    "SELECT rv.reservation_id AS id, rv.type, rv.status, rv.created_at, rv.expires_at, rv.closed_at,
            u.user_id AS customer_id, cv.status AS verification, u.first_name, u.middle_name, u.last_name, u.phone,
            b.book_id AS book_id, b.title, b.stock, COALESCE(a.name, '') AS author,
            (SELECT COUNT(*) FROM reservations x WHERE x.book_id = b.book_id AND x.status = 'ready'
               AND (x.expires_at IS NULL OR x.expires_at > NOW())) AS held,
            (SELECT COUNT(*) FROM reservations y WHERE y.book_id = b.book_id AND y.status = 'pending'
               AND (y.created_at < rv.created_at OR (y.created_at = rv.created_at AND y.reservation_id < rv.reservation_id))) AS ahead
     FROM reservations rv
     JOIN users u ON u.user_id = rv.user_id
     JOIN books b ON b.book_id = rv.book_id
     LEFT JOIN authors a ON a.author_id = b.author_id
     LEFT JOIN customer_verifications cv ON cv.verification_id = (
        SELECT MAX(cv2.verification_id) FROM customer_verifications cv2 WHERE cv2.customer_id = u.user_id
     )
     WHERE " . implode(' AND ', $where) . " ORDER BY $order"
);
$stmt->execute($params);
$rows  = $stmt->fetchAll();
$flash = flash_get();

$tabs = ['pending' => ['Pending', $counts['pending']], 'ready' => ['Ready for pickup', $counts['ready']], 'history' => ['History', $counts['history']]];

$currentPage = 'reservations';
$pageTitle   = 'Reservations';
$extraCss    = '../Styles/staff/reservations.css';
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
                    <h1>Reservations</h1>
                    <p class="sub">Readers reserve online. You set the copy aside, then complete the sale or rental at the counter.</p>
                </div>
                <span class="badge"><?= $counts['pending'] ?> waiting</span>
            </div>

            <?php if ($flash) : ?>
                <p class="ret-alert <?= e($flash['type']) ?>" role="status"><?= e($flash['text']) ?></p>
            <?php endif; ?>

            <form class="toolbar" method="get" action="reservations.php">
                <div class="tabs" role="group" aria-label="Filter reservations">
                    <?php foreach ($tabs as $key => [$label, $count]) : ?>
                        <button type="submit" name="tab" value="<?= $key ?>" class="tab"
                                aria-pressed="<?= $tab === $key ? 'true' : 'false' ?>"><?= $label ?> · <?= $count ?></button>
                    <?php endforeach; ?>
                </div>

                <label class="search-box">
                    <i class="bx bx-search"></i>
                    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search reader or book">
                </label>
            </form>

            <section class="panel rented">
                <div class="tableHead">
                    <div>
                        <h2 class="panel-title"><?= e($tabs[$tab][0]) ?></h2>
                        <p class="panel-sub">
                            <?php if ($tab === 'pending') : ?>Set a copy aside when one is free. First come, first served.
                            <?php elseif ($tab === 'ready') : ?>Held for <?= $rules['hold_days'] ?> days. Unclaimed holds expire on their own and the copy goes to the next reader.
                            <?php else : ?>The 50 most recent closed reservations.<?php endif; ?>
                        </p>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="ret-table">
                        <thead>
                            <tr>
                                <th>Reader</th>
                                <th>Book</th>
                                <th>Wants to</th>
                                <th><?= $tab === 'ready' ? 'Held until' : ($tab === 'history' ? 'Closed' : 'Reserved on') ?></th>
                                <th><?= $tab === 'history' ? 'Result' : ($tab === 'ready' ? 'Hold' : 'Copies') ?></th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$rows) : ?>
                            <tr><td colspan="6" class="ret-empty">Nothing here right now.</td></tr>
                        <?php endif; ?>

                        <?php foreach ($rows as $r) :
                            $free  = (int)$r['stock'] - (int)$r['held'];
                            $ahead = (int)$r['ahead'];
                            $can   = $free > $ahead;   // a copy is free and nobody earlier is waiting for it
                            $soon  = $r['expires_at'] && strtotime($r['expires_at']) - time() < 86400;
                            $go    = ($r['type'] === 'rent' ? 'rent.php' : 'sellSales.php') . '?customer=' . (int)$r['customer_id'] . '&book=' . (int)$r['book_id'];
                        ?>
                        <tr>
                            <td>
                                <span class="ret-name"><?= e(full_name($r)) ?></span>
                                <span class="ret-ref"><?= e($r['phone'] ?: 'No phone') ?><?= $r['type'] === 'rent' && $r['verification'] !== 'approved' ? ' · ID not verified' : '' ?></span>
                            </td>
                            <td>
                                <span class="ret-book"><?= e($r['title']) ?></span>
                                <span class="ret-ref"><?= e($r['author']) ?></span>
                            </td>
                            <td><span class="badge"><?= $r['type'] === 'rent' ? 'Rent' : 'Buy' ?></span></td>
                            <td>
                                <?php if ($tab === 'ready') : ?><span class="<?= $soon ? 'late-text' : '' ?>"><?= $r['expires_at'] ? date('d M Y, g:i A', strtotime($r['expires_at'])) : '—' ?></span>
                                <?php elseif ($tab === 'history') : ?><?= $r['closed_at'] ? date('d M Y', strtotime($r['closed_at'])) : '—' ?>
                                <?php else : ?><?= date('d M Y', strtotime($r['created_at'])) ?><?php endif; ?>
                            </td>
                            <td>
                                <?php if ($tab === 'history') : ?>
                                    <span class="badge"><?= e(ucfirst($r['status'])) ?></span>
                                <?php elseif ($tab === 'ready') : ?>
                                    <span class="avail ok"><i class="bx bx-bookmark"></i> Set aside</span>
                                <?php else : ?>
                                    <span class="avail <?= $can ? 'ok' : 'wait' ?>"><?= $can ? 'Copy available' : ($free < 1 ? 'Waiting for a copy' : 'Others are first') ?></span>
                                    <span class="ret-ref"><?= max($free, 0) ?> of <?= (int)$r['stock'] ?> free · #<?= $ahead + 1 ?> in line</span>
                                <?php endif; ?>
                            </td>
                            <td class="x-actions">
                                <?php if ($tab === 'pending') : ?>
                                    <form method="post" action="reservations.php?tab=pending">
                                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="ready">
                                        <button class="btn btn-primary btn-sm" type="submit"<?= $can ? '' : ' disabled' ?>><i class="bx bx-bookmark-plus"></i> Set aside</button>
                                        <?php if (!$can) : ?><span class="hint"><?= $free < 1 ? 'No free copy yet' : 'Earlier readers go first' ?></span><?php endif; ?>
                                    </form>
                                <?php elseif ($tab === 'ready') : ?>
                                    <a class="btn btn-primary btn-sm" href="<?= e($go) ?>"><?= $r['type'] === 'rent' ? 'Rent it' : 'Sell it' ?></a>
                                    <form method="post" action="reservations.php?tab=ready">
                                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="extend">
                                        <button class="btn btn-outline btn-sm" type="submit">Extend</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($tab !== 'history') : ?>
                                    <form method="post" action="reservations.php?tab=<?= e($tab) ?>" onsubmit="return confirm('Cancel this reservation?')">
                                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="action" value="cancel">
                                        <button class="btn btn-outline btn-sm" type="submit">Cancel</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>