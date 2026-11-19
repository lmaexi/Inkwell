<?php
// Reader (customer) top bar. Include it inside <body> on every page in /pages/readers.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$base       = '/BookStore';   // change if your htdocs folder has another name
$rbName     = $_SESSION['user']['name'] ?? 'Reader';
$rbInitials = strtoupper(substr($rbName, 0, 1) . substr(strrchr(' ' . $rbName, ' '), 1, 1));

$rbLinks = [
    ['Browse Books',    $base . '/pages/readers/browse.php'],
    ['My Rentals',      $base . '/pages/readers/myrentals.php'],
    ['My Reservations', $base . '/pages/readers/myreservation.php'],
    ['My History',      $base . '/pages/readers/myhistory.php'],
];
$rbCurrent = $_SERVER['SCRIPT_NAME'];   // full path, so it matches the links above
?>
<header class="rb">
    <div class="rb-in">
        <a class="rb-logo" href="<?= $base ?>/pages/readers/browse.php"><i class="bx bx-book-open"></i>Inkwell</a>

        <nav class="rb-links" aria-label="Main">
            <?php foreach ($rbLinks as [$label, $href]) : ?>
                <a href="<?= $href ?>"<?= $rbCurrent === $href ? ' class="active" aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="rb-user">
            <span class="rb-avatar"><?= htmlspecialchars($rbInitials) ?></span>
            <div class="rb-who">
                <strong><?= htmlspecialchars($rbName) ?></strong>
                <small>Reader</small>
            </div>
            <a class="rb-logout" href="<?= $base ?>/pages/login.php?logout=1">Logout</a>
        </div>
    </div>
</header>