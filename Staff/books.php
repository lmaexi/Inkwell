<?php
require __DIR__ . '/../includes/bootstrap.php';

$user    = require_role($pdo, STAFF_ROLES);
$isAdmin = in_array($user['role'], ADMIN_ROLES, true);   // only admins change the catalog
expire_reservations($pdo);

const PER_PAGE_OPTIONS = [10, 25, 50];
const BOOK_TYPES       = ['sale', 'rent', 'both'];
const LOW_STOCK        = 2;     // "Low stock" when this many (or fewer) copies are available
const SORTS = [
    'title'  => 'b.title',
    'author' => 'a.name',
    'genre'  => 'g.name',
    'price'  => 'b.price',
    'rental' => 'b.rental_per_day',
    'stock'  => 'b.stock',
];

/** Find an author or genre by name, or create it. Returns its id (null if blank). */
function lookup_id(PDO $pdo, string $table, string $name): ?int {
    $name = trim($name);
    if ($name === '') return null;
    if (!in_array($table, ['authors', 'genres'], true)) throw new InvalidArgumentException('Unknown table');
    $key = $table === 'authors' ? 'author_id' : 'genre_id';
    $pdo->prepare("INSERT INTO `$table` (name) VALUES (?) ON DUPLICATE KEY UPDATE `$key` = LAST_INSERT_ID(`$key`)")
        ->execute([$name]);
    return (int)$pdo->lastInsertId();
}
/** Check an uploaded cover photo. Returns an error message, or '' if it is fine. */
function check_cover(array $f): string {
    if ($f['error'] === UPLOAD_ERR_NO_FILE) return '';
    if ($f['error'] !== UPLOAD_ERR_OK)      return 'The cover upload failed. Please try again.';
    if ($f['size'] > 2 * 1024 * 1024)       return 'The cover must be 2 MB or smaller.';
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    return in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
        ? '' : 'The cover must be a JPG, PNG or WebP image.';
}

/** Current URL with some parameters changed. Empty values are dropped to keep links short. */
function books_url(array $over = []): string {
    $qs = $_GET;
    unset($qs['add'], $qs['export']);          // one-time parameters never carry over
    $qs = array_merge($qs, $over);
    foreach ($qs as $k => $v) {
        if ($v === '' || $v === null
            || ($k === 'genre' && (int)$v === 0)
            || ($k === 'page'  && (int)$v <= 1)) {
            unset($qs[$k]);
        }
    }
    return 'books.php' . ($qs ? '?' . http_build_query($qs) : '');
}

function sort_link(string $key, string $label, string $sort, string $dir): string {
    $on   = $sort === $key;
    $next = ($on && $dir === 'asc') ? 'desc' : 'asc';
    $icon = $on ? ($dir === 'asc' ? 'bx-sort-up' : 'bx-sort-down') : 'bx-sort-alt-2';
    return '<a class="bk-sort' . ($on ? ' on' : '') . '" href="' . e(books_url(['sort' => $key, 'dir' => $next, 'page' => 1])) . '">'
         . e($label) . ' <i class="bx ' . $icon . '"></i></a>';
}
function aria_sort(string $key, string $sort, string $dir): string {
    return $sort === $key ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '';
}

/** Stops spreadsheet programs from running a title that starts with = + - @ as a formula. */
function csv_text($v): string {
    $v = (string)$v;
    return ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
}

// ---------- Add or edit a book (admin only) ----------
$error = '';
$form  = ['id' => '0', 'title' => '', 'author' => '', 'isbn' => '', 'genre' => '',
          'type' => 'both', 'price' => '', 'rental_per_day' => '', 'stock' => '1'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$isAdmin) {
        http_response_code(403);
        exit('Only admins can change the catalog.');
    }

    foreach ($form as $k => $default) {
        $form[$k] = trim((string)($_POST[$k] ?? $default));
    }
    $id     = (int)$form['id'];
    $isNew  = $id === 0;
    $again  = $isNew && !empty($_POST['again']);       // "Save & add another"
    $type   = $form['type'];
    $price  = $form['price'] === '' ? null : (float)$form['price'];
    $rate   = $form['rental_per_day'] === '' ? null : (float)$form['rental_per_day'];
    $stock  = filter_var($form['stock'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

    // these rules match the CHECK rules in the database
    if ($form['title'] === '' || mb_strlen($form['title']) > 150) {
        $error = 'Enter a title (up to 150 characters).';
    } elseif (mb_strlen($form['author']) > 100 || mb_strlen($form['genre']) > 50) {
        $error = 'Author is limited to 100 characters and genre to 50.';
    } elseif (!preg_match('/^[0-9Xx-]{0,20}$/', $form['isbn'])) {
        $error = 'ISBN can only contain digits, hyphens and X (up to 20 characters).';
    } elseif (!in_array($type, BOOK_TYPES, true)) {
        $error = 'Choose a valid book type.';
    } elseif ($type !== 'rent' && ($price === null || $price <= 0)) {
        $error = 'A book for sale needs a price above zero.';
    } elseif ($type !== 'sale' && ($rate === null || $rate <= 0)) {
        $error = 'A book for rent needs a rental rate above zero.';
    } elseif ($stock === false) {
        $error = 'Stock must be a whole number, zero or more.';
    } elseif ($id > 0 && !$pdo->query("SELECT 1 FROM books WHERE book_id = $id")->fetchColumn()) {
        $error = 'That book no longer exists.';
    } elseif (($coverErr = check_cover($_FILES['cover'] ?? ['error' => UPLOAD_ERR_NO_FILE])) !== '') {
        $error = $coverErr;
    } else {
        if ($type === 'rent') $price = null;   // keep unused prices empty
        if ($type === 'sale') $rate  = null;

        $pdo->beginTransaction();
        try {
            $authorId = lookup_id($pdo, 'authors', $form['author']);
            $genreId  = lookup_id($pdo, 'genres', $form['genre']);
                        $isbn     = $form['isbn'] !== '' ? $form['isbn'] : null;

            // save the cover photo (optional)
            $coverName = null;
            if (!empty($_FILES['cover']['name']) && $_FILES['cover']['error'] === UPLOAD_ERR_OK) {
                $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp']
                       [(new finfo(FILEINFO_MIME_TYPE))->file($_FILES['cover']['tmp_name'])];
                $dir = __DIR__ . '/../uploads/covers/';
                if (!is_dir($dir)) mkdir($dir, 0775, true);
                $coverName = bin2hex(random_bytes(12)) . '.' . $ext;
                move_uploaded_file($_FILES['cover']['tmp_name'], $dir . $coverName);
            }

            if ($id > 0) {
                $pdo->prepare("UPDATE books SET isbn = ?, title = ?, author_id = ?, genre_id = ?, type = ?,
                                      price = ?, rental_per_day = ?, stock = ?, cover_file = COALESCE(?, cover_file) WHERE book_id = ?")
                    ->execute([$isbn, $form['title'], $authorId, $genreId, $type, $price, $rate, $stock, $coverName, $id]);
                log_activity($pdo, (int)$user['id'], 'book_updated', 'book', $id, $form['title']);
                $msg = '"' . $form['title'] . '" was updated.';
            } else {
                $pdo->prepare("INSERT INTO books (isbn, title, author_id, genre_id, type, price, rental_per_day, stock, cover_file)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$isbn, $form['title'], $authorId, $genreId, $type, $price, $rate, $stock, $coverName]);
                $id = (int)$pdo->lastInsertId();
                log_activity($pdo, (int)$user['id'], 'book_added', 'book', $id, $form['title']);
                $msg = '"' . $form['title'] . '" was added to the catalog.';
            }
            $pdo->commit();
            flash_set('success', $msg);
            redirect($again ? 'books.php?add=1' : 'books.php');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ((int)($ex->errorInfo[1] ?? 0) === 1062) {
                $error = 'A book with that ISBN already exists.';
            } else {
                throw $ex;
            }
        }
    }
}

// ---------- Filters, sorting, paging ----------
$q      = trim($_GET['q'] ?? '');
$type   = $_GET['type'] ?? '';
$status = $_GET['status'] ?? '';
$genre  = (int)($_GET['genre'] ?? 0);
$page   = max(1, (int)($_GET['page'] ?? 1));

if (!in_array($type, ['sale', 'rent'], true))                       $type = '';
if (!in_array($status, ['available', 'low', 'soldout'], true))      $status = '';

$sort = $_GET['sort'] ?? 'title';
if (!isset(SORTS[$sort])) $sort = 'title';
$dir  = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
$orderSql = SORTS[$sort] . ' ' . strtoupper($dir) . ', b.book_id';

$perPage = (int)($_GET['per'] ?? PER_PAGE_OPTIONS[0]);
if (!in_array($perPage, PER_PAGE_OPTIONS, true)) $perPage = PER_PAGE_OPTIONS[0];

// copies that are set aside for readers (reservations marked ready)
$heldSql = "(SELECT COUNT(*) FROM reservations rv WHERE rv.book_id = b.book_id AND rv.status = 'ready'
             AND (rv.expires_at IS NULL OR rv.expires_at > NOW()))";
$availSql = "(b.stock - $heldSql)";

$where  = [];
$params = [];
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[] = "(b.title LIKE :q1 OR a.name LIKE :q2 OR b.isbn LIKE :q3)";
    $params[':q1'] = $params[':q2'] = $params[':q3'] = $like;
}
if ($type === 'sale')      $where[] = "b.type IN ('sale','both')";
elseif ($type === 'rent')  $where[] = "b.type IN ('rent','both')";
if ($genre > 0) {
    $where[] = "b.genre_id = :genre";
    $params[':genre'] = $genre;
}
if ($status === 'available')   $where[] = "$availSql > 0";
elseif ($status === 'low')     $where[] = "$availSql BETWEEN 1 AND " . LOW_STOCK;
elseif ($status === 'soldout') $where[] = "$availSql <= 0";

$from     = "FROM books b LEFT JOIN authors a ON a.author_id = b.author_id LEFT JOIN genres g ON g.genre_id = b.genre_id";
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// ---------- Export what is currently filtered as a CSV (opens in Excel) ----------
if (isset($_GET['export'])) {
    $ex = $pdo->prepare("SELECT b.title, a.name AS author, b.isbn, g.name AS genre, b.type, b.price,
                                b.rental_per_day, b.stock, $heldSql AS held
                         $from $whereSql ORDER BY $orderSql");
    $ex->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="books-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel reads accents and ₱ correctly
    fputcsv($out, ['Title', 'Author', 'ISBN', 'Genre', 'Type', 'Price', 'Rental per day', 'Stock', 'Held for reservations', 'Available'], ',', '"', '\\');
    while ($r = $ex->fetch()) {
        fputcsv($out, [csv_text($r['title']), csv_text($r['author']), csv_text($r['isbn']), csv_text($r['genre']),
                       $r['type'], $r['price'], $r['rental_per_day'], $r['stock'], $r['held'],
                       (int)$r['stock'] - (int)$r['held']], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$cnt = $pdo->prepare("SELECT COUNT(*) $from $whereSql");
$cnt->execute($params);
$matches = (int)$cnt->fetchColumn();
$pages   = max(1, (int)ceil($matches / $perPage));
$page    = min($page, $pages);

$stmt = $pdo->prepare(
    "SELECT b.book_id AS id, b.isbn, b.title, b.type, b.price, b.rental_per_day, b.stock,
            a.name AS author, g.name AS genre, $heldSql AS held
     $from $whereSql ORDER BY $orderSql LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) $stmt->bindValue($k, $v);
$stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':off', ($page - 1) * $perPage, PDO::PARAM_INT);
$stmt->execute();
$books = $stmt->fetchAll();

$totals     = $pdo->query("SELECT COUNT(*) AS titles, COALESCE(SUM(stock),0) AS stock FROM books")->fetch();
$totalAll   = (int)$totals['titles'];
$totalStock = (int)$totals['stock'];
$onRent     = (int)$pdo->query("SELECT COUNT(*) FROM rentals WHERE date_returned IS NULL")->fetchColumn();

// counts for the stock tabs (whole catalog, not just the current filter)
$tabCounts = $pdo->query(
    "SELECT COUNT(*) AS n,
            COALESCE(SUM(t.av > 0), 0) AS available,
            COALESCE(SUM(t.av BETWEEN 1 AND " . LOW_STOCK . "), 0) AS low,
            COALESCE(SUM(t.av <= 0), 0) AS soldout
     FROM (SELECT $availSql AS av FROM books b) t"
)->fetch();
$needRestock = (int)$tabCounts['low'] + (int)$tabCounts['soldout'];

$genreList  = $pdo->query("SELECT genre_id AS id, name FROM genres ORDER BY name")->fetchAll();
$authorList = $pdo->query("SELECT name FROM authors ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
$flash      = flash_get();

$firstShown = $matches ? ($page - 1) * $perPage + 1 : 0;
$lastShown  = $firstShown + count($books) - ($matches ? 1 : 0);

// active filters shown as removable chips
$chips = [];
if ($q !== '') $chips[] = ['Search: “' . $q . '”', books_url(['q' => '', 'page' => 1])];
if ($genre > 0) {
    foreach ($genreList as $g) {
        if ((int)$g['id'] === $genre) { $chips[] = ['Genre: ' . $g['name'], books_url(['genre' => 0, 'page' => 1])]; break; }
    }
}
if ($type !== '') $chips[] = ['Type: ' . ($type === 'sale' ? 'Sell' : 'Rent'), books_url(['type' => '', 'page' => 1])];
$hasFilter = $chips || $status !== '';

$modalTitle = (int)$form['id'] > 0 ? 'Edit book' : 'Add a book';

$currentPage = 'books';
$pageTitle   = 'Books';
$extraCss    = '../Styles/staff/book.css';
include __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="../Styles/staff/extras.css">

<style>
/* ===== Books page polish (you can move this block into extras.css) ===== */

/* header buttons */
.bk-actions .btn-primary { background: #B79CED; color: #1B1528; font-weight: 800; }
.bk-actions .btn-primary i { color: inherit; }
.bk-actions .btn-primary:hover { background: #CBB6F5; }

/* summary cards */
.bk-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.bk-kpi { display: flex; align-items: center; gap: 14px; padding: 16px 18px; background: #FFFCF7; border: 1px solid #E6DCEF; border-radius: 14px; color: inherit; text-decoration: none; }
.bk-kpi-icon { display: grid; place-items: center; flex: none; width: 38px; height: 38px; border-radius: 10px; background: #EDE5FB; color: #5B3FA0; font-size: 20px; }
.bk-kpi small { display: block; font-size: 11px; color: #6B6275; }
.bk-kpi strong { display: block; margin-top: 2px; font-size: 22px; font-weight: 700; color: #1B1528; }
a.bk-kpi-alert:hover { border-color: #B79CED; }
.bk-kpi-alert.has .bk-kpi-icon { background: #FDF0D8; color: #8A5A00; }

/* search key hint */
.search kbd { margin-left: auto; padding: 2px 8px; border: 1px solid #E6DCEF; border-bottom-width: 2px; border-radius: 6px; background: #F3EDF8; font: inherit; font-size: 11px; font-weight: 800; color: #6B6275; }
.search:focus-within kbd { display: none; }

/* stock tabs */
.catalog .bk-tabs a.active { background: #B79CED; border-color: #B79CED; color: #1B1528; }
.catalog .bk-tabs a.active span { background: rgba(255, 255, 255, .65); color: #1B1528; }

/* catalog header note */
.catalog-head .note { display: flex; align-items: center; gap: 6px; font-size: 11px; color: #6B6275; }

/* status pills */
.status { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 800; white-space: nowrap; }
.status.available { background: #EDE5FB; color: #5B3FA0; }
.status.low       { background: #FDF0D8; color: #8A5A00; }
.status.soldout   { background: #EFEAF5; color: #6B6275; }

/* table */
.catalog tbody tr:hover td { background: #FBF7FE; }
.catalog th.num, .catalog td.num { text-align: right; font-variant-numeric: tabular-nums; }
.catalog td.is-low { font-weight: 800; color: #8A5A00; }
.x-muted { color: #A69DB3; }
.x-btn-sm { padding: 6px 12px; font-size: 12px; }

@media (max-width: 1000px) {
    .hide-md { display: none; }
    .bk-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 560px) { .bk-kpis { grid-template-columns: minmax(0, 1fr); } }
/* ---- cover photo field ---- */
#m-cover {
    display: block;
    width: 100%;
    height: auto;
    padding: 8px 12px;
    background: #FFFCF7;
    border: 1px solid #E6DCEF;
    border-radius: 8px;
    font-size: 14px;
    color: #6B6275;
    cursor: pointer;
}
#m-cover:focus { outline: 0; border-color: #B79CED; }
#m-cover::file-selector-button {
    margin-right: 12px;
    padding: 8px 14px;
    border: 1px solid #E6DCEF;
    border-radius: 8px;
    background: #EDE5FB;
    color: #5B3FA0;
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}
#m-cover::file-selector-button:hover { background: rgba(155, 127, 224, .14); }
label[for="m-cover"] .opt { font-weight: 500; color: #6B6275; }
</style>

<div class="layout">

    <?php include __DIR__ . '/../includes/sidebar.php'; ?>

    <div class="main">

    <?php include __DIR__ . '/../includes/topbar.php'; ?>

    <main class="content">
        <?php if ($flash) : ?>
            <p class="alert <?= e($flash['type']) ?>" role="status"><i class="bx bx-check-circle"></i> <?= e($flash['text']) ?></p>
        <?php endif; ?>

        <div class="page-head">
            <div>
                <h1>Books</h1>
                <p class="sub">Keep every title, copy and price in good order.</p>
            </div>
            <div class="bk-actions">
                <a class="btn-outline" href="<?= e(books_url(['export' => 1])) ?>" title="Download the current list as a spreadsheet file">
                    <i class="bx bx-download"></i> Export<?= $hasFilter ? ' filtered' : '' ?>
                </a>
                <?php if ($isAdmin) : ?>
                    <button class="btn-primary" type="button" data-open-add><i class="bx bx-plus"></i> Add Book</button>
                <?php endif; ?>
            </div>
        </div>

        <!-- Summary -->
        <section class="bk-kpis" aria-label="Catalog summary">
            <div class="bk-kpi">
                <span class="bk-kpi-icon"><i class="bx bx-book"></i></span>
                <div><small>Titles</small><strong><?= $totalAll ?></strong></div>
            </div>
            <div class="bk-kpi">
                <span class="bk-kpi-icon"><i class="bx bx-layer"></i></span>
                <div><small>Copies in stock</small><strong><?= $totalStock ?></strong></div>
            </div>
            <div class="bk-kpi">
                <span class="bk-kpi-icon"><i class="bx bx-book-open"></i></span>
                <div><small>Out on rent</small><strong><?= $onRent ?></strong></div>
            </div>
            <a class="bk-kpi bk-kpi-alert<?= $needRestock ? ' has' : '' ?>" href="<?= e(books_url(['status' => 'low', 'page' => 1])) ?>">
                <span class="bk-kpi-icon"><i class="bx bx-error-circle"></i></span>
                <div><small>Needs restock</small><strong><?= $needRestock ?></strong></div>
            </a>
        </section>

        <form class="toolbar" method="get" action="books.php" id="filterForm">
            <?php // keep sorting, tab and page size when searching or changing a filter ?>
            <?php if ($status !== '') : ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
            <?php if ($sort !== 'title' || $dir !== 'asc') : ?>
                <input type="hidden" name="sort" value="<?= e($sort) ?>"><input type="hidden" name="dir" value="<?= e($dir) ?>">
            <?php endif; ?>
            <?php if ($perPage !== PER_PAGE_OPTIONS[0]) : ?><input type="hidden" name="per" value="<?= (int)$perPage ?>"><?php endif; ?>

            <label class="search">
                <i class="bx bx-search"></i>
                <input type="search" name="q" id="searchInput"
                    placeholder="Search by title, author or ISBN"
                    value="<?= e($q) ?>" autocomplete="off">
                <kbd>/</kbd>
            </label>

            <div class="filters">
                <?php if ($hasFilter) : ?>
                    <a class="btn-outline" href="books.php"><i class="bx bx-x"></i> Clear all</a>
                <?php endif; ?>

                <label class="btn-outline">
                    <i class="bx bx-purchase-tag"></i>
                    <select name="genre" onchange="this.form.submit()" aria-label="Filter by genre">
                        <option value="0">All genres</option>
                        <?php foreach ($genreList as $g) : ?>
                            <option value="<?= (int)$g['id'] ?>" <?= $genre === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="btn-outline">
                    <i class="bx bx-book"></i>
                    <select name="type" onchange="this.form.submit()" aria-label="Filter by type">
                        <option value="">All types</option>
                        <option value="sale" <?= $type === 'sale' ? 'selected' : '' ?>>Sell</option>
                        <option value="rent" <?= $type === 'rent' ? 'selected' : '' ?>>Rent</option>
                    </select>
                </label>
            </div>
        </form>

        <?php if ($chips) : ?>
            <div class="bk-chips" aria-label="Active filters">
                <?php foreach ($chips as [$label, $url]) : ?>
                    <a class="bk-chip" href="<?= e($url) ?>" title="Remove this filter"><?= e($label) ?> <i class="bx bx-x"></i></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <section class="catalog">
            <div class="catalog-head">
                <div>
                    <h2>All titles</h2>
                    <p><?= $matches ?> shown<?= $hasFilter ? ' (filtered)' : '' ?></p>
                </div>
                <p class="note"><i class="bx bx-info-circle"></i> Reserved copies are held back from "available"</p>
            </div>

            <nav class="bk-tabs" aria-label="Stock status">
                <a href="<?= e(books_url(['status' => '', 'page' => 1])) ?>" class="<?= $status === '' ? 'active' : '' ?>">All <span><?= (int)$tabCounts['n'] ?></span></a>
                <a href="<?= e(books_url(['status' => 'available', 'page' => 1])) ?>" class="<?= $status === 'available' ? 'active' : '' ?>">Available <span><?= (int)$tabCounts['available'] ?></span></a>
                <a href="<?= e(books_url(['status' => 'low', 'page' => 1])) ?>" class="<?= $status === 'low' ? 'active' : '' ?>">Low stock <span><?= (int)$tabCounts['low'] ?></span></a>
                <a href="<?= e(books_url(['status' => 'soldout', 'page' => 1])) ?>" class="<?= $status === 'soldout' ? 'active' : '' ?>">Sold out <span><?= (int)$tabCounts['soldout'] ?></span></a>
            </nav>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th<?= aria_sort('title', $sort, $dir) ?>><?= sort_link('title', 'Title / ISBN', $sort, $dir) ?></th>
                            <th<?= aria_sort('author', $sort, $dir) ?>><?= sort_link('author', 'Author', $sort, $dir) ?></th>
                            <th class="hide-md"<?= aria_sort('genre', $sort, $dir) ?>><?= sort_link('genre', 'Genre', $sort, $dir) ?></th>
                            <th>Type</th>
                            <th class="num"<?= aria_sort('price', $sort, $dir) ?>><?= sort_link('price', 'Price', $sort, $dir) ?></th>
                            <th class="num hide-md"<?= aria_sort('rental', $sort, $dir) ?>><?= sort_link('rental', 'Rental / Day', $sort, $dir) ?></th>
                            <th class="num"<?= aria_sort('stock', $sort, $dir) ?>><?= sort_link('stock', 'Stock', $sort, $dir) ?></th>
                            <th>Status</th>
                            <?php if ($isAdmin) : ?><th>Action</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$books) : ?>
                            <tr><td colspan="<?= $isAdmin ? 9 : 8 ?>">
                                <div class="bk-empty">
                                    <?php if ($hasFilter) : ?>
                                        <i class="bx bx-search-alt"></i>
                                        <strong>No books match your filters</strong>
                                        <span>Try a different search, or remove a filter.</span>
                                        <a class="btn-outline" href="books.php"><i class="bx bx-x"></i> Clear all filters</a>
                                    <?php else : ?>
                                        <i class="bx bx-book-add"></i>
                                        <strong>Your catalog is empty</strong>
                                        <span><?= $isAdmin ? 'Add your first book to get started.' : 'An admin needs to add the first books.' ?></span>
                                        <?php if ($isAdmin) : ?><button type="button" class="btn-primary" data-open-add><i class="bx bx-plus"></i> Add Book</button><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </td></tr>
                        <?php endif; ?>
                        <?php foreach ($books as $b) :
                            $held  = (int)$b['held'];
                            $avail = (int)$b['stock'] - $held;
                            $edit  = ['id' => (int)$b['id'], 'title' => $b['title'], 'author' => (string)$b['author'],
                                      'isbn' => (string)$b['isbn'], 'genre' => (string)$b['genre'], 'type' => $b['type'],
                                      'price' => $b['price'], 'rental_per_day' => $b['rental_per_day'], 'stock' => (int)$b['stock']];
                        ?>
                            <tr>
                                <td>
                                    <span class="title"><?= e($b['title']) ?></span>
                                    <span class="isbn"><?= e($b['isbn']) ?></span>
                                </td>
                                <td><?= e($b['author']) ?></td>
                                <td class="hide-md"><?= e($b['genre']) ?></td>
                                <td><span class="chip"><?= e(ucfirst($b['type'])) ?></span></td>
                                <td class="num"><?= $b['price'] !== null ? peso($b['price']) : '<span class="x-muted">—</span>' ?></td>
                                <td class="num hide-md"><?= $b['rental_per_day'] !== null ? peso($b['rental_per_day']) : '<span class="x-muted">—</span>' ?></td>
                                <td class="num<?= $avail <= LOW_STOCK ? ' is-low' : '' ?>"><?= (int)$b['stock'] ?><?php if ($held) : ?> <small class="x-muted">(<?= $held ?> held)</small><?php endif; ?></td>
                                <td>
                                    <?php if ($avail > LOW_STOCK) : ?>
                                        <span class="status available">Available</span>
                                    <?php elseif ($avail > 0) : ?>
                                        <span class="status low"><?= $avail ?> left</span>
                                    <?php elseif ((int)$b['stock'] > 0) : ?>
                                        <span class="status soldout">All held</span>
                                    <?php else : ?>
                                        <span class="status soldout">Sold Out</span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($isAdmin) : ?>
                                    <td><button type="button" class="btn-outline x-btn-sm js-edit" data-book="<?= e(json_encode($edit)) ?>"><i class="bx bx-edit"></i> Edit</button></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="catalog-foot">
                <div class="bk-foot-left">
                    <p>Showing <?= $firstShown ?>–<?= max($lastShown, 0) ?> of <?= $matches ?> title<?= $matches === 1 ? '' : 's' ?><?= $hasFilter ? ' (filtered)' : '' ?></p>
                    <span class="bk-per" aria-label="Rows per page">Rows:
                        <?php foreach (PER_PAGE_OPTIONS as $n) : ?>
                            <a href="<?= e(books_url(['per' => $n === PER_PAGE_OPTIONS[0] ? '' : $n, 'page' => 1])) ?>" class="<?= $perPage === $n ? 'on' : '' ?>"><?= $n ?></a>
                        <?php endforeach; ?>
                    </span>
                </div>
                <nav class="x-pager" aria-label="Pages">
                    <?php if ($page > 1) : ?>
                        <a href="<?= e(books_url(['page' => $page - 1])) ?>" aria-label="Previous page"><i class="bx bx-chevron-left"></i></a>
                    <?php else : ?>
                        <span class="x-disabled"><i class="bx bx-chevron-left"></i></span>
                    <?php endif; ?>

                    <?php for ($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++) : ?>
                        <?php if ($p === $page) : ?>
                            <span class="x-current" aria-current="page"><?= $p ?></span>
                        <?php else : ?>
                            <a href="<?= e(books_url(['page' => $p])) ?>"><?= $p ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($page < $pages) : ?>
                        <a href="<?= e(books_url(['page' => $page + 1])) ?>" aria-label="Next page"><i class="bx bx-chevron-right"></i></a>
                    <?php else : ?>
                        <span class="x-disabled"><i class="bx bx-chevron-right"></i></span>
                    <?php endif; ?>
                </nav>
            </div>
        </section>

        <p class="footnote"><i class="bx bx-info-circle"></i> Rental rates are per copy, per day. Returned copies are added back to stock.<?= $isAdmin ? '' : ' Only admins can add or edit books.' ?></p>
    </main>
    </div>
</div>

<?php if ($isAdmin) : ?>
<div class="modal<?= $error ? ' open' : '' ?>" id="addBookModal">
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="addBookTitle">
        <div class="modal-head">
            <h2 id="addBookTitle"><?= e($modalTitle) ?></h2>
            <button type="button" class="modal-close" data-close aria-label="Close"><i class="bx bx-x"></i></button>
        </div>

        <?php if ($error) : ?>
            <p class="alert error" role="alert"><i class="bx bx-error-circle"></i> <?= e($error) ?></p>
        <?php endif; ?>

        <form method="post" action="books.php" id="bookForm" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="m-id" value="<?= e($form['id']) ?>">

            <div class="m-field">
                <label for="m-title">Title *</label>
                <input type="text" id="m-title" name="title" required maxlength="150" value="<?= e($form['title']) ?>">
            </div>

            <div class="m-field">
                <label for="m-cover">Cover photo <span class="opt">(optional)</span></label>
                <input type="file" id="m-cover" name="cover" accept=".jpg,.jpeg,.png,.webp">
                <small class="m-help">JPG, PNG or WebP, up to 2 MB.</small>
            </div>

            <div class="m-row">
                <div class="m-field">
                    <label for="m-author">Author</label>
                    <input type="text" id="m-author" name="author" maxlength="100" list="authorList" value="<?= e($form['author']) ?>">
                    <datalist id="authorList"><?php foreach ($authorList as $n) : ?><option value="<?= e($n) ?>"><?php endforeach; ?></datalist>
                    <small class="m-help">Pick an existing author or type a new one.</small>
                </div>
                <div class="m-field">
                    <label for="m-isbn">ISBN</label>
                    <input type="text" id="m-isbn" name="isbn" maxlength="20" value="<?= e($form['isbn']) ?>" placeholder="978-0-00-000000-0">
                    <small class="m-help">Digits, hyphens and X only.</small>
                </div>
            </div>

            <div class="m-row">
                <div class="m-field">
                    <label for="m-genre">Genre</label>
                    <input type="text" id="m-genre" name="genre" maxlength="50" list="genreListData" value="<?= e($form['genre']) ?>">
                    <datalist id="genreListData"><?php foreach ($genreList as $g) : ?><option value="<?= e($g['name']) ?>"><?php endforeach; ?></datalist>
                </div>
                <div class="m-field">
                    <label for="m-type">Type</label>
                    <select id="m-type" name="type">
                        <option value="both" <?= $form['type'] === 'both' ? 'selected' : '' ?>>Both (sale &amp; rent)</option>
                        <option value="sale" <?= $form['type'] === 'sale' ? 'selected' : '' ?>>Sale only</option>
                        <option value="rent" <?= $form['type'] === 'rent' ? 'selected' : '' ?>>Rent only</option>
                    </select>
                </div>
            </div>

            <div class="m-row m-row-3">
                <div class="m-field" id="priceField">
                    <label for="m-price">Price (₱)</label>
                    <input type="number" id="m-price" name="price" min="0.01" step="0.01" inputmode="decimal" value="<?= e($form['price']) ?>">
                </div>
                <div class="m-field" id="rentalField">
                    <label for="m-rental">Rental / day (₱)</label>
                    <input type="number" id="m-rental" name="rental_per_day" min="0.01" step="0.01" inputmode="decimal" value="<?= e($form['rental_per_day']) ?>">
                </div>
                <div class="m-field">
                    <label for="m-stock">Stock</label>
                    <input type="number" id="m-stock" name="stock" min="0" step="1" inputmode="numeric" required value="<?= e($form['stock']) ?>">
                </div>
            </div>

            <div class="modal-foot">
                <button type="button" class="btn-outline" data-close>Cancel</button>
                <button type="submit" name="again" value="1" class="btn-outline" id="saveAgain" <?= (int)$form['id'] > 0 ? 'hidden' : '' ?>><i class="bx bx-plus"></i> Save &amp; add another</button>
                <button type="submit" class="btn-primary" id="saveBtn"><i class="bx bx-check"></i> Save book</button>
            </div>
        </form>
    </div>
</div>

<script>
(() => {
    const modal = document.getElementById('addBookModal');
    const $ = id => document.getElementById(id);
    const type = $('m-type');
    let lastFocus = null;

    // show only the fields that make sense for the chosen type
    function syncType() {
        const needPrice = type.value !== 'rent', needRate = type.value !== 'sale';
        $('priceField').hidden  = !needPrice;
        $('rentalField').hidden = !needRate;
        $('m-price').disabled   = !needPrice;  $('m-price').required  = needPrice;
        $('m-rental').disabled  = !needRate;   $('m-rental').required = needRate;
    }

    function open(data) {
        const d = data || { id: 0, title: '', author: '', isbn: '', genre: '', type: 'both', price: '', rental_per_day: '', stock: 1 };
        lastFocus = document.activeElement;
        $('addBookTitle').textContent = d.id ? 'Edit book' : 'Add a book';
        $('saveAgain').hidden = !!d.id;
        $('m-id').value = d.id;      $('m-title').value = d.title;   $('m-author').value = d.author;
        $('m-isbn').value = d.isbn;  $('m-genre').value = d.genre;   type.value = d.type;
        $('m-price').value = d.price ?? '';  $('m-rental').value = d.rental_per_day ?? '';  $('m-stock').value = d.stock;
        document.querySelectorAll('#addBookModal .alert').forEach(a => a.remove());
        syncType();
        modal.classList.add('open');
        $('m-title').focus();
    }
    const close = () => { modal.classList.remove('open'); if (lastFocus) lastFocus.focus(); };

    document.querySelectorAll('[data-open-add]').forEach(b => b.addEventListener('click', () => open(null)));
    document.querySelectorAll('.js-edit').forEach(b => b.addEventListener('click', () => open(JSON.parse(b.dataset.book))));
    modal.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', close));
    modal.addEventListener('click', e => { if (e.target === modal) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.classList.contains('open')) close(); });
    type.addEventListener('change', syncType);
    syncType();

    // "Save & add another" lands here: open a fresh form straight away
    const params = new URLSearchParams(location.search);
    if (params.has('add')) {
        params.delete('add');
        history.replaceState(null, '', location.pathname + (params.toString() ? '?' + params : ''));
        open(null);
    }

    // stop double clicks while saving (done after the click so the chosen button still submits)
    $('bookForm').addEventListener('submit', () => {
        setTimeout(() => {
            $('saveBtn').disabled = true;
            $('saveAgain').disabled = true;
            $('saveBtn').textContent = 'Saving…';
        }, 0);
    });
})();
</script>
<?php endif; ?>

<script>
(() => {
    const search = document.getElementById('searchInput');
    const form   = document.getElementById('filterForm');

    // search as you type (waits until you pause), and keep the cursor in the box after the page reloads
    let timer;
    search.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(() => { sessionStorage.setItem('booksFocus', '1'); form.submit(); }, 450);
    });
    if (sessionStorage.getItem('booksFocus')) {
        sessionStorage.removeItem('booksFocus');
        search.focus();
        search.setSelectionRange(search.value.length, search.value.length);
    }

    // press "/" anywhere to jump to the search box
    document.addEventListener('keydown', e => {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
        if (/^(input|textarea|select)$/i.test(e.target.tagName)) return;
        e.preventDefault();
        search.focus();
    });

    // the "saved" message fades away by itself
    document.querySelectorAll('.alert.success').forEach(a => {
        setTimeout(() => {
            a.style.transition = 'opacity .4s';
            a.style.opacity = '0';
            setTimeout(() => a.remove(), 450);
        }, 6000);
    });
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>