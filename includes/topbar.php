<?php
require_once __DIR__ . '/../database/connection.php';   // gives $pdo (skipped if already loaded)
if (session_status() === PHP_SESSION_NONE) session_start();

date_default_timezone_set('Asia/Manila');   // better: put this once in connection.php

$pageTitle = $pageTitle ?? 'Dashboard';

// Who is signed in? Look them up fresh in the database.
$tbUser = null;
$sessionUser = $_SESSION['user'] ?? null;

if ($sessionUser) {
    $stmt = $pdo->prepare("SELECT first_name, last_name, role FROM users WHERE id = ?");
    $stmt->execute([(int)$sessionUser['id']]);
    $tbUser = $stmt->fetch();
}

$tbName = $tbUser ? trim($tbUser['first_name'] . ' ' . $tbUser['last_name']) : 'Guest';
$tbInitials = $tbUser
    ? mb_strtoupper(mb_substr($tbUser['first_name'], 0, 1) . mb_substr($tbUser['last_name'], 0, 1))
    : '?';

$roleLabels = ['admin' => 'Admin', 'staff' => 'Staff', 'customer' => 'Reader'];
$tbRole = $tbUser ? ($roleLabels[$tbUser['role']] ?? ucfirst($tbUser['role'])) : '';
?>
<header class="topbar">
    <nav class="crumbs"><strong><?= htmlspecialchars($pageTitle) ?></strong></nav>
    <div class="topbar-right">
        <time class="date" datetime="<?= date('Y-m-d') ?>"><?= date('l, d M Y') ?></time>
        <div class="user">
            <span class="avatar"><?= htmlspecialchars($tbInitials) ?></span>
            <span class="user-info">
                <strong><?= htmlspecialchars($tbName) ?></strong>
                <small><?= htmlspecialchars($tbRole) ?></small>
            </span>
            <i class="bx bx-chevron-down"></i>
        </div>
    </div>
</header>