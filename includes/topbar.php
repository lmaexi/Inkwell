<?php
require_once __DIR__ . '/../database/connection.php';   // gives $pdo (skipped if already loaded)
if (session_status() === PHP_SESSION_NONE) session_start();

date_default_timezone_set('Asia/Manila');   // better: put this once in connection.php

$pageTitle = $pageTitle ?? 'Dashboard';
$tbBase    = $base ?? '/BookStore';          // $base is set by sidebar.php

// ---------- Who is signed in? Look them up fresh in the database ----------
$tbUser = null;
$sessionUser = $_SESSION['user'] ?? null;

if ($sessionUser) {
    $stmt = $pdo->prepare("SELECT first_name, last_name, role FROM users WHERE user_id = ?");
    $stmt->execute([(int)$sessionUser['id']]);
    $tbUser = $stmt->fetch();
}

$tbFirst    = $tbUser['first_name'] ?? '';
$tbName     = $tbUser ? trim($tbUser['first_name'] . ' ' . $tbUser['last_name']) : 'Guest';
$tbInitials = $tbUser
    ? mb_strtoupper(mb_substr($tbUser['first_name'], 0, 1) . mb_substr($tbUser['last_name'], 0, 1))
    : '?';

$roleLabels = ['admin' => 'Admin', 'superadmin' => 'Superadmin', 'staff' => 'Staff', 'customer' => 'Reader'];
$tbRoleKey  = $tbUser['role'] ?? '';
$tbRole     = $tbUser ? ($roleLabels[$tbRoleKey] ?? ucfirst($tbRoleKey)) : '';
$tbIsAdmin  = in_array($tbRoleKey, ['admin', 'superadmin'], true);

// ---------- Greeting ----------
$hour = (int)date('G');
$tbGreeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');

// ---------- Notifications ----------
// A page can add its own before including this file:
//   $tbAlerts[] = ['bx-time-five', '2 overdue rentals', 'Ana Reyes, Miguel Cruz', $base . '/Staff/return.php'];
$tbAlerts = $tbAlerts ?? [];

if ($tbUser && $tbRoleKey !== 'customer') {
    try {
        $tbPendingReservations = (int)$pdo->query("SELECT COUNT(*) FROM reservations WHERE status = 'pending'")->fetchColumn();
        if ($tbPendingReservations > 0) {
            $tbAlerts[] = [
                'bx-bookmark',
                $tbPendingReservations . ' pending reservation' . ($tbPendingReservations === 1 ? '' : 's'),
                'Waiting to be fulfilled at the shop',
                $tbBase . '/Staff/reservations.php',
            ];
        }
    } catch (PDOException $ex) { /* table missing or renamed: no alert */ }
}
$tbAlertCount = count($tbAlerts);
?>
<div class="nav-scrim" id="navScrim"></div>

<header class="topbar">
    <div class="tb-left">
        <button type="button" class="tb-burger" id="tbBurger" aria-label="Open menu" aria-expanded="false">
            <i class="bx bx-menu"></i>
        </button>
        <div class="tb-hello">
            <strong><?= htmlspecialchars($tbGreeting . ($tbFirst !== '' ? ', ' . $tbFirst : '')) ?></strong>
            <small><time datetime="<?= date('Y-m-d') ?>"><?= date('l, d M Y') ?></time></small>
        </div>
    </div>

    <div class="topbar-right">

        <!-- Notifications -->
        <div class="tb-menu" data-tb-menu>
            <button type="button" class="tb-icon-btn" data-tb-toggle aria-label="Notifications" aria-expanded="false" aria-haspopup="true">
                <i class="bx bx-bell"></i>
                <?php if ($tbAlertCount > 0) : ?><span class="tb-badge"><?= $tbAlertCount > 9 ? '9+' : $tbAlertCount ?></span><?php endif; ?>
            </button>
            <div class="tb-pop tb-alerts" role="menu">
                <p class="tb-pop-title">Notifications</p>
                <?php if (!$tbAlerts) : ?>
                    <p class="tb-empty">You're all caught up.</p>
                <?php endif; ?>
                <?php foreach ($tbAlerts as [$icon, $title, $sub, $href]) : ?>
                    <<?= $href ? 'a href="' . htmlspecialchars($href) . '"' : 'div' ?> class="tb-alert" role="menuitem">
                        <span class="tb-alert-icon"><i class="bx <?= htmlspecialchars($icon) ?>"></i></span>
                        <span><strong><?= htmlspecialchars($title) ?></strong><small><?= htmlspecialchars($sub) ?></small></span>
                    </<?= $href ? 'a' : 'div' ?>>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Account menu -->
        <div class="tb-menu" data-tb-menu>
            <button type="button" class="user tb-user" data-tb-toggle aria-expanded="false" aria-haspopup="true">
                <span class="avatar"><?= htmlspecialchars($tbInitials) ?></span>
                <span class="user-info">
                    <strong><?= htmlspecialchars($tbName) ?></strong>
                    <small><?= htmlspecialchars($tbRole) ?></small>
                </span>
                <i class="bx bx-chevron-down"></i>
            </button>
            <div class="tb-pop tb-account" role="menu">
                <div class="tb-who">
                    <strong><?= htmlspecialchars($tbName) ?></strong>
                    <span class="tb-role"><?= htmlspecialchars($tbRole) ?></span>
                </div>
                <?php if ($tbIsAdmin) : ?>
                    <a href="<?= htmlspecialchars($tbBase) ?>/Admin/users.php" role="menuitem"><i class="bx bx-user"></i>Users &amp; access</a>
                    <a href="<?= htmlspecialchars($tbBase) ?>/Admin/activityLog.php" role="menuitem"><i class="bx bx-history"></i>Activity log</a>
                    <a href="<?= htmlspecialchars($tbBase) ?>/Admin/adminSettings.php" role="menuitem"><i class="bx bx-cog"></i>Admin settings</a>
                <?php endif; ?>
                <a href="?logout=1" class="tb-logout" role="menuitem"><i class="bx bx-log-out"></i>Log out</a>
            </div>
        </div>
    </div>
</header>

<script>
(() => {
    const menus  = [...document.querySelectorAll('[data-tb-menu]')];
    const burger = document.getElementById('tbBurger');

    function closeMenus(except) {
        menus.forEach(m => {
            if (m === except) return;
            m.classList.remove('open');
            m.querySelector('[data-tb-toggle]').setAttribute('aria-expanded', 'false');
        });
    }

    menus.forEach(m => {
        const btn = m.querySelector('[data-tb-toggle]');
        btn.addEventListener('click', e => {
            e.stopPropagation();
            const open = !m.classList.contains('open');
            closeMenus();
            m.classList.toggle('open', open);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    });

    document.addEventListener('click', e => { if (!e.target.closest('[data-tb-menu]')) closeMenus(); });

    function setNav(open) {
        document.body.classList.toggle('nav-open', open);
        burger.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    burger.addEventListener('click', () => setNav(!document.body.classList.contains('nav-open')));
    document.getElementById('navScrim').addEventListener('click', () => setNav(false));

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') { closeMenus(); setNav(false); }
    });
})();
</script>