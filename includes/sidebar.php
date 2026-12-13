<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ---------- Logout ----------
if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: /BookStore/pages/login.php');
    exit;
}

$base        = '/BookStore';          // palitan kung iba ang pangalan ng folder mo sa htdocs
$currentPage = $currentPage ?? '';
$role        = $_SESSION['user']['role'] ?? '';
$isAdminRole = in_array($role, ['admin', 'superadmin'], true);

$pendingCount = 0;
if ($isAdminRole) {
    require_once __DIR__ . '/../database/connection.php';
    try {
        $pendingCount = (int)$pdo->query(
            "SELECT COUNT(*) FROM customer_verifications cv
             JOIN users u ON u.user_id = cv.customer_id
             WHERE cv.status = 'pending' AND cv.reviewed_at IS NULL AND u.role = 'customer'"
        )->fetchColumn();
    } catch (PDOException $e) { /* leave at 0 */ }
}

function navClass($page, $currentPage) {
    return $page === $currentPage ? 'nav-link active' : 'nav-link';
}
?>
<aside class="sidebar">
    <a class="brand" href="<?= $base ?>/Staff/staffDashboard.php">Inkwell</a>

    <p class="nav-label">Workspace</p>

    <a class="<?= navClass('staffDashboard', $currentPage) ?>" href="<?= $base ?>/Staff/staffDashboard.php"><i class="bx bx-grid-alt"></i>Dashboard</a>
    <a class="<?= navClass('books', $currentPage) ?>" href="<?= $base ?>/Staff/books.php"><i class="bx bx-book"></i>Books</a>
    <a class="<?= navClass('sellSales', $currentPage) ?>" href="<?= $base ?>/Staff/sellSales.php"><i class="bx bx-shopping-bag"></i>Sell</a>
    <a class="<?= navClass('rent', $currentPage) ?>" href="<?= $base ?>/Staff/rent.php"><i class="bx bx-book-open"></i>Rent</a>
    <a class="<?= navClass('reservations', $currentPage) ?>" href="<?= $base ?>/Staff/reservations.php"><i class="bx bx-bookmark"></i>Reservations</a>
    <a class="<?= navClass('return', $currentPage) ?>" href="<?= $base ?>/Staff/return.php"><i class="bx bx-undo"></i>Return</a>
    <a class="<?= navClass('Customers', $currentPage) ?>" href="<?= $base ?>/Staff/Customer.php"><i class="bx bx-group"></i>Customers</a>
    <a class="<?= navClass('reports', $currentPage) ?>" href="<?= $base ?>/Staff/reports.php"><i class="bx bx-bar-chart-alt-2"></i>Reports</a>

    <?php if ($isAdminRole) : ?>
        <p class="nav-label">Main admin</p>

        <a class="<?= navClass('verification', $currentPage) ?>" href="<?= $base ?>/Admin/verification.php">
            <i class="bx bx-check-circle"></i>Verification
            <?php if ($pendingCount > 0) : ?><span class="nav-count"><?= $pendingCount ?></span><?php endif; ?>
        </a>
    <?php endif; ?>

    <div class="nav-spacer"></div>

    <div class="shopBranch">
        <strong>Shop Branch: Main Branch</strong>
        <span><i class="dot"></i>Open for a good story</span>
    </div>
    <a class="nav-link" href="?logout=1"><i class="bx bx-log-out"></i>Logout</a>
</aside>