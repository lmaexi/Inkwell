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

$pendingCount = 0;
if ($role === 'admin') {
    require_once __DIR__ . '/../database/connection.php';
    try {
        $pendingCount = (int)$pdo->query("SELECT COUNT(*) FROM customers WHERE verification = 'pending'")->fetchColumn();
    } catch (PDOException $e) { /* leave at 0 */ }
}

function navClass($page, $currentPage) {
    return $page === $currentPage ? 'nav-link active' : 'nav-link';
}
?>
<aside class="sidebar">
    <a class="brand" href="<?= $base ?>/Staff/staffDashboard.php">BookStore</a>

    <p class="nav-label">Workspace</p>

    <a class="<?= navClass('staffDashboard', $currentPage) ?>" href="<?= $base ?>/staff/StaffDashboard.php"><i class="bx bx-grid-alt"></i>Dashboard</a>
    <a class="<?= navClass('books', $currentPage) ?>" href="<?= $base ?>/Staff/books.php"><i class="bx bx-book"></i>Books</a>
    <a class="<?= navClass('sellSales', $currentPage) ?>" href="<?= $base ?>/Staff/sellSales.php"><i class="bx bx-shopping-bag"></i>Sell</a>
    <a class="<?= navClass('rent', $currentPage) ?>" href="<?= $base ?>/Staff/rent.php"><i class="bx bx-book-open"></i>Rent</a>
    <a class="<?= navClass('return', $currentPage) ?>" href="<?= $base ?>/Staff/return.php"><i class="bx bx-undo"></i>Return</a>
    <a class="<?= navClass('Customers', $currentPage) ?>" href="<?= $base ?>/Staff/Customer.php"><i class="bx bx-group"></i>Customers</a>
    <a class="<?= navClass('reports', $currentPage) ?>" href="<?= $base ?>/Staff/reports.php"><i class="bx bx-bar-chart-alt-2"></i>Reports</a>

    <?php if ($role === 'admin') : ?>
        <p class="nav-label">Main admin</p>

        <a class="<?= navClass('verification', $currentPage) ?>" href="<?= $base ?>/Admin/verification.php">
            <i class="bx bx-check-circle"></i>Verification
            <?php if ($pendingCount > 0) : ?><span class="nav-count"><?= $pendingCount ?></span><?php endif; ?>
        </a>
        <a class="<?= navClass('users', $currentPage) ?>" href="<?= $base ?>/Admin/users.php">
            <i class="bx bx-user"></i>Users &amp; access
        </a>
        <a class="<?= navClass('activity', $currentPage) ?>" href="<?= $base ?>/Admin/activityLog.php">
            <i class="bx bx-history"></i>Activity log
        </a>
        <a class="<?= navClass('settings', $currentPage) ?>" href="<?= $base ?>/Admin/adminSettings.php">
            <i class="bx bx-cog"></i>Admin settings
        </a>
    <?php endif; ?>

    <div class="nav-spacer"></div>

    <div class="shopBranch">
        <strong>Shop Branch: Main Branch</strong>
        <span><i class="dot"></i>Open for a good story</span>
    </div>
    <a class="nav-link" href="?logout=1"><i class="bx bx-log-out"></i>Logout</a>
</aside>