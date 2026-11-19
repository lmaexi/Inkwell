<?php
$pageTitle = $pageTitle ?? 'BookStore';
$isAdmin   = $isAdmin ?? false;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($pageTitle) ?> | BookStore</title>

    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">

    <link rel="stylesheet" href="../Styles/staff/dashboard.css">
    <link rel="stylesheet" href="../Styles/staff/layout.css">

    <?php if (!empty($extraCss)) : ?>
        <link rel="stylesheet" href="<?= $extraCss ?>">
    <?php endif; ?>
</head>
<body>