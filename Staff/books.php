<?php
require '../database/connection.php';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_book'){
    $title  = trim($_POST['title'] ?? '');
    $author = trim($_POST['author'] ?? '');
    $isbn   = trim($_POST['isbn'] ?? '');
    $genre  = trim($_POST['genre'] ?? '');
    $type   = $_POST['type'] ?? 'both';
    $price  = (float)($_POST['price'] ?? 0);
    $rental = (float)($_POST['rental_per_day'] ?? 0);
    $stock  = (int)($_POST['stock'] ?? 0);

    if ($title === '') {
        $error = 'Title is required.';
    } elseif (!in_array($type, ['sale', 'rent', 'both'], true)) {
        $error = 'Invalid book type.';
    } elseif ($price < 0 || $rental < 0 || $stock < 0) {
        $error = 'Price, rental and stock cannot be negative.';
    } else {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO books (isbn, title, author, genre, type, price, rental_per_day, stock)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([$isbn ?: null, $title, $author, $genre, $type, $price, $rental, $stock]);
            header('Location: books.php?added=1');   // redirect para hindi mag-resubmit pag nag-refresh
            exit;
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $error = 'A book with that ISBN already exists.';
            } else {
                throw $e;
            }
        }
    }
}

$q = trim($_GET['q'] ?? '');
$type = $_GET['type'] ?? '';
$status = $_GET['status'] ?? '';

$where = [];
$params = [];

if ($q !== ''){
    $where[] = "(title LIKE :q1 OR author LIKE :q2 OR isbn LIKE :q3)";
    $params[':q1'] = "%$q%";
    $params[':q2'] = "%$q%";
    $params[':q3'] = "%$q%";
}

if ($type === 'sale') {
    $where[] = "type IN ('sale','both')";
} elseif ($type === 'rent') {
    $where[] = "type IN ('rent','both')";
}

if ($status === 'available') {
    $where[] = "stock > 0";
} elseif ($status === 'soldout') {
    $where[] = "stock = 0";
}

$sql = "SELECT * FROM books"
    . ($where ? " WHERE " . implode(' AND ', $where) : "")
    . " ORDER BY title";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$books = $stmt->fetchAll();

$totals = $pdo->query("SELECT COUNT(*) AS titles, COALESCE(SUM(stock),0) AS stock FROM books")->fetch();
$totalAll = (int)$totals['titles'];
$totalStock = (int)$totals['stock'];
$shown = count($books);
$onRent = (int)$pdo->query("SELECT COUNT(*) FROM rentals WHERE date_returned IS NULL")->fetchColumn();
$hasFilter = ($q !== '' || $type !== '' || $status !== '');

$isAdmin = true;
$currentPage = 'books';
$pageTitle   = 'Books';
$extraCss = '../Styles/staff/book.css';
include '../includes/header.php';
?>

<div class="layout">
        
    <?php include '../includes/sidebar.php'; ?>

    <div class="main">

    <?php include '../includes/topbar.php'; ?>
    
    <main class="content">
        <?php if (isset($_GET['added'])) : ?>
            <p class="alert success"><i class="bx bx-check-circle"></i> Book added successfully.</p>
        <?php endif; ?>

        <div class="page-head">
            <div>
                <h1>Books</h1>
                <p class="sub">Keep every title, copy and price in good order.</p>
            </div>
            <button class="btn-primary" type="button" id="openAddBook"><i class="bx bx-plus"></i> Add Book</button>
        </div>
 
        <form class="toolbar" method="get" action="books.php" id="filterForm">
            <label class="search">
                <i class="bx bx-search"></i>
                <input type="search" name="q" id="searchInput"
                    placeholder="Search by title, author or ISBN"
                    value="<?= htmlspecialchars($q) ?>">
            </label>

            <div class="filters">
                <?php if ($hasFilter) : ?>
                    <a class="btn-outline" href="books.php"><i class="bx bx-x"></i> Clear</a>
                <?php endif; ?>

                <label class="btn-outline">
                    <i class="bx bx-book"></i>
                    <select name="type" onchange="this.form.submit()">
                        <option value="">All types</option>
                        <option value="sale" <?= $type === 'sale' ? 'selected' : '' ?>>Sell</option>
                        <option value="rent" <?= $type === 'rent' ? 'selected' : '' ?>>Rent</option>
                    </select>
                </label>

                <label class="btn-outline">
                    <i class="bx bx-slider"></i>
                    <select name="status" onchange="this.form.submit()">
                        <option value="">All statuses</option>
                        <option value="available" <?= $status === 'available' ? 'selected' : '' ?>>Available</option>
                        <option value="soldout" <?= $status === 'soldout' ? 'selected' : '' ?>>Sold out</option>
                    </select>
                </label>
            </div>
        </form>
 
        <section class="catalog">
            <div class="catalog-head">
                <div>
                    <h2>Book catalog</h2>
                    <p><?= $totalAll ?> titles · <?= $totalStock ?> copies in stock · <?= $onRent ?> copies out on rent</p>
                </div>
                <p class="note">Stock reflects available copies</p>
            </div>
 
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Title / ISBN</th>
                            <th>Author</th>
                            <th>Genre</th>
                            <th>Type</th>
                            <th>Price</th>
                            <th>Rental / Day</th>
                            <th>Stock</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$books) : ?>
                            <tr><td colspan="8" style="text-align:center; padding:32px;">No books match your search.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($books as $b) : ?>
                            <tr>
                                <td>
                                    <span class="title"><?=  htmlspecialchars($b['title']) ?></span>
                                    <span class="isbn"><?= htmlspecialchars($b['isbn']) ?></span>
                                </td>
                                <td><?= htmlspecialchars($b['author']) ?></td>
                                <td><?= htmlspecialchars($b['genre']) ?></td>
                                <td><span class="chip"><?= ucfirst($b['type']) ?></span></td>
                                <td>₱<?= number_format($b['price']) ?></td>
                                <td>₱<?= number_format($b['rental_per_day']) ?></td>
                                <td><?= (int)$b['stock'] ?></td>
                                <td>
                                    <?php if ($b['stock'] > 0) : ?>
                                        <span class="status available">Available</span>
                                    <?php else : ?>
                                        <span class="status soldout">Sold Out</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
 
            <div class="catalog-foot">
                <p>Showing 1–<?= $shown ?> of <?= $totalAll ?> titles</p>
                <div class="pager">
                    <button type="button" aria-label="Previous page" disabled><i class="bx bx-chevron-left"></i></button>
                    <button type="button" class="current" aria-current="page">1</button>
                    <button type="button" aria-label="Next page" disabled><i class="bx bx-chevron-right"></i></button>
                </div>
            </div>
        </section>
 
        <p class="footnote"><i class="bx bx-info-circle"></i> Rental rates are per copy, per day. Returned copies are added back to stock.</p>
        </main>
    </div>
</div>

<div class="modal<?= $error ? ' open' : '' ?>" id="addBookModal">
    <div class="modal-box" role="dialog" aria-labelledby="addBookTitle">
        <div class="modal-head">
            <h2 id="addBookTitle">Add a book</h2>
            <button type="button" class="modal-close" data-close aria-label="Close"><i class="bx bx-x"></i></button>
        </div>

        <?php if ($error) : ?>
            <p class="alert error"><i class="bx bx-error-circle"></i> <?= htmlspecialchars($error) ?></p>
        <?php endif; ?>

        <form method="post" action="books.php">
            <input type="hidden" name="action" value="add_book">

            <div class="m-field">
                <label for="m-title">Title *</label>
                <input type="text" id="m-title" name="title" required value="<?= htmlspecialchars($_POST['title'] ?? '') ?>">
            </div>

            <div class="m-row">
                <div class="m-field">
                    <label for="m-author">Author</label>
                    <input type="text" id="m-author" name="author" value="<?= htmlspecialchars($_POST['author'] ?? '') ?>">
                </div>
                <div class="m-field">
                    <label for="m-isbn">ISBN</label>
                    <input type="text" id="m-isbn" name="isbn" value="<?= htmlspecialchars($_POST['isbn'] ?? '') ?>">
                </div>
            </div>

            <div class="m-row">
                <div class="m-field">
                    <label for="m-genre">Genre</label>
                    <input type="text" id="m-genre" name="genre" value="<?= htmlspecialchars($_POST['genre'] ?? '') ?>">
                </div>
                <div class="m-field">
                    <label for="m-type">Type</label>
                    <select id="m-type" name="type">
                        <option value="both">Both (sale &amp; rent)</option>
                        <option value="sale">Sale only</option>
                        <option value="rent">Rent only</option>
                    </select>
                </div>
            </div>

            <div class="m-row m-row-3">
                <div class="m-field">
                    <label for="m-price">Price (₱)</label>
                    <input type="number" id="m-price" name="price" min="0" step="0.01" value="<?= htmlspecialchars($_POST['price'] ?? '0') ?>">
                </div>
                <div class="m-field">
                    <label for="m-rental">Rental / day (₱)</label>
                    <input type="number" id="m-rental" name="rental_per_day" min="0" step="0.01" value="<?= htmlspecialchars($_POST['rental_per_day'] ?? '0') ?>">
                </div>
                <div class="m-field">
                    <label for="m-stock">Stock</label>
                    <input type="number" id="m-stock" name="stock" min="0" value="<?= htmlspecialchars($_POST['stock'] ?? '1') ?>">
                </div>
            </div>

            <div class="modal-foot">
                <button type="button" class="btn-outline" data-close>Cancel</button>
                <button type="submit" class="btn-primary"><i class="bx bx-check"></i> Save book</button>
            </div>
        </form>
    </div>
</div>

<script>
    const modal = document.getElementById('addBookModal');
    document.getElementById('openAddBook').addEventListener('click', () => modal.classList.add('open'));
    modal.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', () => modal.classList.remove('open')));
    modal.addEventListener('click', e => { if (e.target === modal) modal.classList.remove('open'); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') modal.classList.remove('open'); });
</script>