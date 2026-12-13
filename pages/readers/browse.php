<?php
session_start();
require '../../database/connection.php';

// Reservation statuses in the live schema include pending, ready, fulfilled, cancelled and expired.
const OPEN_STATUSES = ['pending', 'ready'];   // statuses that count as an open reservation
const TYPE_RENT     = 'rent';
const TYPE_BUY      = 'buy';
const MAX_RESERVATIONS = 3;

// ---------- Must be logged in ----------
$sess = $_SESSION['user'] ?? null;
if (!$sess) {
    header('Location: ../login.php');
    exit;
}
$uid = (int)$sess['id'];

$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$csrf  = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// reader's ID status (decides what the pop-up tells them)
$c = $pdo->prepare(
    "SELECT u.user_id AS id, cv.review_note,
            CASE
                WHEN cv.status = 'pending' AND cv.reviewed_at IS NOT NULL AND cv.review_note IS NOT NULL
                    THEN 'changes_requested'
                ELSE cv.status
            END AS verification
     FROM users u
     LEFT JOIN customer_verifications cv ON cv.verification_id = (
        SELECT MAX(cv2.verification_id) FROM customer_verifications cv2 WHERE cv2.customer_id = u.user_id
     )
     WHERE u.user_id = ? AND u.role = 'customer' AND u.status = 'active'"
);
$c->execute([$uid]);
$cust   = $c->fetch();
$cid    = (int)($cust['id'] ?? 0);
$ver    = $cust['verification'] ?? 'pending';
$reviewNote = trim((string)($cust['review_note'] ?? ''));
$openIn = "'" . implode("','", OPEN_STATUSES) . "'";   // built from the constant above, not user input

// ---------- Reserve ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reserve') {
    $msg = ['error', 'Something went wrong. Please try again.'];

    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request.');
    }

    $bid     = (int)($_POST['book_id'] ?? 0);
    $purpose = $_POST['purpose'] ?? '';

    $s = $pdo->prepare("SELECT books.*, book_id AS id FROM books WHERE book_id = ?");
    $s->execute([$bid]);
    $book = $s->fetch();

    $active = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE user_id = ? AND status IN ($openIn)");
    $active->execute([$cid]);

    $dupe = $pdo->prepare("SELECT 1 FROM reservations WHERE user_id = ? AND book_id = ? AND status IN ($openIn)");
    $dupe->execute([$cid, $bid]);

    $okBuy  = $book && in_array($book['type'], ['sale', 'both'], true) && (float)$book['price'] > 0;
    $okRent = $book && in_array($book['type'], ['rent', 'both'], true) && (float)$book['rental_per_day'] > 0;

    if ($sess['role'] !== 'customer') {
        $msg = ['error', 'Only reader accounts can reserve books.'];
    } elseif (!$cid) {
        $msg = ['error', 'Your reader profile was not found. Please contact the shop.'];
    } elseif (!$book) {
        $msg = ['error', 'That book could not be found.'];
    } elseif (!in_array($purpose, ['rent', 'buy'], true) || ($purpose === 'buy' && !$okBuy) || ($purpose === 'rent' && !$okRent)) {
        $msg = ['error', 'That option is not available for this book.'];
    } elseif ($dupe->fetchColumn()) {
        $msg = ['error', 'You already have an open reservation for this book.'];
    } elseif ((int)$active->fetchColumn() >= MAX_RESERVATIONS) {
        $msg = ['error', 'You can have up to ' . MAX_RESERVATIONS . ' open reservations. Cancel one in My Reservations first.'];
    } else {
        $pdo->prepare("INSERT INTO reservations (user_id, book_id, type) VALUES (?, ?, ?)")
            ->execute([$cid, $bid, $purpose === 'buy' ? TYPE_BUY : TYPE_RENT]);
        $msg = ['success', '"' . $book['title'] . '" is reserved. Track it in My Reservations.'];
    }

    $_SESSION['flash'] = $msg;
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '#'));
    exit;
}

// ---------- Search, filters, sort (from the URL) ----------
$q     = trim($_GET['q'] ?? '');
$genre = trim($_GET['genre'] ?? '');
$type  = $_GET['type'] ?? '';
$sort  = $_GET['sort'] ?? 'title';

$where  = [];
$params = [];

if ($q !== '') {
    $where[] = "(books.title LIKE :q1 OR a.name LIKE :q2 OR books.isbn LIKE :q3)";
    $params[':q1'] = $params[':q2'] = $params[':q3'] = "%$q%";
}
if ($genre !== '') {
    $where[] = "books.genre_id = :genre";
    $params[':genre'] = $genre;
}
if ($type === 'buy') {
    $where[] = "type IN ('sale','both')";
} elseif ($type === 'rent') {
    $where[] = "type IN ('rent','both')";
}

$orders = [
    'title' => 'title ASC',
    'low'   => 'price ASC, title ASC',
    'high'  => 'price DESC, title ASC',
    'new'   => 'book_id DESC',
];
$orderBy = $orders[$sort] ?? $orders['title'];

$stmt = $pdo->prepare(
    "SELECT books.*, books.book_id AS id, a.name AS author, g.name AS genre
     FROM books
     LEFT JOIN authors a ON a.author_id = books.author_id
     LEFT JOIN genres g ON g.genre_id = books.genre_id"
     . ($where ? " WHERE " . implode(' AND ', $where) : "") . " ORDER BY $orderBy"
);
$stmt->execute($params);
$books = $stmt->fetchAll();

$genres = $pdo->query("SELECT DISTINCT g.name FROM genres g JOIN books b ON b.genre_id = g.genre_id ORDER BY g.name")
              ->fetchAll(PDO::FETCH_COLUMN);

// books this reader already reserved
$m = $pdo->prepare("SELECT book_id FROM reservations WHERE user_id = ? AND status IN ($openIn)");
$m->execute([$cid]);
$mine = array_flip($m->fetchAll(PDO::FETCH_COLUMN));

// ---------- Helpers ----------
function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }

function peso($n) {
    $n = (float)$n;
    return '₱' . number_format($n, $n == floor($n) ? 0 : 2);
}

function link_with(array $change) {
    $qs = array_merge($_GET, $change);
    $qs = array_filter($qs, fn($v) => $v !== '' && $v !== null);
    return 'browse.php' . ($qs ? '?' . http_build_query($qs) : '');
}

$palette = [
    ['#D9CDB4', '#2B2433'], ['#BFD8D0', '#1F3B36'], ['#C9A57E', '#3A2A18'], ['#E2B05E', '#3B2A0D'],
    ['#C7D3E3', '#22324A'], ['#1F2A44', '#C9D4F0'], ['#CFD4B8', '#2F3820'], ['#8E3B3B', '#F3D9D2'],
    ['#CDB8E8', '#2D1F4A'], ['#2B2433', '#CBB6F5'],
];

// everything the pop-up needs, keyed by book id
$popup = [];
foreach ($books as $b) {
    [$bg, $ink] = $palette[crc32($b['title']) % count($palette)];
    $popup[$b['id']] = [
        'id'       => (int)$b['id'],
        'title'    => $b['title'],
        'author'   => $b['author'],
        'genre'    => $b['genre'] ?: 'Book',
        'isbn'     => $b['isbn'] ?: '—',
        'stock'    => (int)$b['stock'],
        'buy'      => in_array($b['type'], ['sale', 'both'], true) && (float)$b['price'] > 0 ? peso($b['price']) : null,
        'rent'     => in_array($b['type'], ['rent', 'both'], true) && (float)$b['rental_per_day'] > 0 ? peso($b['rental_per_day']) . '/day' : null,
        'reserved' => isset($mine[$b['id']]),
        'bg'       => $bg,
        'ink'      => $ink,
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Browse Books | Inkwell</title>
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Nunito:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../../Styles/shared/base.css">
    <link rel="stylesheet" href="../../Styles/user/browse.css">
    <link rel="stylesheet" href="../../Styles/user/bookmodal.css">
</head>
<body>

<?php include '../../includes/readerbar.php'; ?>

<main class="wrap">
    <div class="head">
        <div>
            <h1>Browse Books</h1>
            <p>Find your next chapter. Buy a favorite, borrow something new, or reserve a title for later.</p>
        </div>
        <time class="today"><?= date('l, d M Y') ?></time>
    </div>

    <?php if ($flash) : ?>
        <p class="bm-alert <?= e($flash[0]) ?>" role="status"><?= e($flash[1]) ?></p>
    <?php endif; ?>

    <form class="tools" method="get" action="browse.php">
        <?php if ($genre !== '') : ?><input type="hidden" name="genre" value="<?= e($genre) ?>"><?php endif; ?>

        <label class="search">
            <i class="bx bx-search"></i>
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search by title, author or ISBN">
        </label>

        <label class="select">
            <select name="type" aria-label="Type" onchange="this.form.submit()">
                <option value="">All types</option>
                <option value="buy"  <?= $type === 'buy'  ? 'selected' : '' ?>>Buy</option>
                <option value="rent" <?= $type === 'rent' ? 'selected' : '' ?>>Rent</option>
            </select>
        </label>

        <label class="select">
            <select name="sort" aria-label="Sort" onchange="this.form.submit()">
                <option value="title" <?= $sort === 'title' ? 'selected' : '' ?>>Sort: Title A–Z</option>
                <option value="low"   <?= $sort === 'low'   ? 'selected' : '' ?>>Price: low to high</option>
                <option value="high"  <?= $sort === 'high'  ? 'selected' : '' ?>>Price: high to low</option>
                <option value="new"   <?= $sort === 'new'   ? 'selected' : '' ?>>Newest</option>
            </select>
        </label>
    </form>

    <nav class="chips" aria-label="Genres">
        <a class="chip<?= $genre === '' ? ' on' : '' ?>" href="<?= e(link_with(['genre' => ''])) ?>">All genres</a>
        <?php foreach ($genres as $g) : ?>
            <a class="chip<?= $genre === $g ? ' on' : '' ?>" href="<?= e(link_with(['genre' => $g])) ?>"><?= e($g) ?></a>
        <?php endforeach; ?>
    </nav>

    <div class="count">
        <span><?= count($books) ?> book<?= count($books) === 1 ? '' : 's' ?> to discover</span>
        <span>Prices in PHP. Rental rates are per copy, per day.</span>
    </div>

    <?php if (!$books) : ?>
        <div class="empty">
            <i class="bx bx-search-alt"></i>
            <p>No books match your search.</p>
            <a class="btn ghost" href="browse.php">Clear filters</a>
        </div>
    <?php endif; ?>

    <section class="grid">
        <?php foreach ($books as $b) :
            $p     = $popup[$b['id']];
            $avail = $p['stock'] > 0;
        ?>
        <article class="book">
            <div class="shelf">
                <div class="cover" style="--bg:<?= $p['bg'] ?>; --ink:<?= $p['ink'] ?>">
                    <span class="c-author"><?= e($p['author']) ?></span>
                    <span class="c-title"><?= e($p['title']) ?></span>
                </div>
            </div>

            <div class="info">
                <div class="meta">
                    <span class="genre"><?= e($p['genre']) ?></span>
                    <span class="tag <?= $avail ? 'ok' : 'no' ?>"><?= $avail ? 'Available' : 'Unavailable' ?></span>
                </div>
                <h2><?= e($p['title']) ?></h2>
                <p class="by"><?= e($p['author']) ?></p>

                <p class="price">
                    <?php if ($p['buy'])  : ?><span>Buy <b><?= e($p['buy']) ?></b></span><?php endif; ?>
                    <?php if ($p['rent']) : ?><span>Rent <b><?= e($p['rent']) ?></b></span><?php endif; ?>
                    <?php if ($p['buy'] && !$p['rent']) : ?><span class="only">Purchase only</span><?php endif; ?>
                    <?php if ($p['rent'] && !$p['buy']) : ?><span class="only">Rental only</span><?php endif; ?>
                </p>

                <?php if ($p['reserved']) : ?>
                    <button type="button" class="btn ghost js-open" data-id="<?= $p['id'] ?>"><i class="bx bx-check"></i>&nbsp;Reserved</button>
                <?php elseif ($avail) : ?>
                    <button type="button" class="btn ghost js-open" data-id="<?= $p['id'] ?>">View details</button>
                <?php else : ?>
                    <button type="button" class="btn solid js-open" data-id="<?= $p['id'] ?>">Reserve</button>
                <?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </section>

    <aside class="banner">
        <i class="bx bx-bookmark"></i>
        <p>Can't find a copy of a title? Select Reserve and track your request in My Reservations.</p>
        <a href="myreservation.php">My Reservations</a>
    </aside>
</main>

<footer class="foot">
    <p>&copy; <?= date('Y') ?> Inkwell. All rights reserved.</p>
    <p>Need a hand? Visit the Inkwell main shop.</p>
</footer>

<!-- ================= Book details pop-up ================= -->
<div class="bm" id="bm" aria-hidden="true">
    <div class="bm-box" role="dialog" aria-modal="true" aria-labelledby="bmTitle">
        <button type="button" class="bm-x" data-close aria-label="Close"><i class="bx bx-x"></i></button>

        <div class="bm-top">
            <div class="cover" id="bmCover"><span class="c-author" id="bmCoverAuthor"></span><span class="c-title" id="bmCoverTitle"></span></div>
            <div class="bm-head">
                <span class="genre" id="bmGenre"></span>
                <h2 id="bmTitle"></h2>
                <p class="by" id="bmAuthor"></p>
                <span class="tag" id="bmTag"></span>
            </div>
        </div>

        <dl class="bm-facts">
            <div><dt>ISBN</dt><dd id="bmIsbn"></dd></div>
            <div><dt>Copies in shop</dt><dd id="bmCopies"></dd></div>
            <div id="bmBuyRow"><dt>Buy</dt><dd id="bmBuy"></dd></div>
            <div id="bmRentRow"><dt>Rent</dt><dd id="bmRent"></dd></div>
        </dl>

        <?php if ($ver !== 'approved') : ?>
            <p class="bm-note warn"><i class="bx bx-id-card"></i>
                <?php if ($ver === 'rejected') : ?>
                    Your ID was not approved.<?= $reviewNote !== '' ? ' ' . e($reviewNote) : '' ?> You can reserve, but you can only rent after a new ID is accepted.
                <?php elseif ($ver === 'changes_requested') : ?>
                    Your ID needs changes.<?= $reviewNote !== '' ? ' ' . e($reviewNote) : '' ?> You can reserve, but you can only rent once it is approved.
                <?php else : ?>
                    Your ID is still being reviewed. You can reserve now, but you can only rent once it is approved.
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <form method="post" action="<?= e($_SERVER['REQUEST_URI']) ?>" id="bmForm">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="reserve">
            <input type="hidden" name="book_id" id="bmId" value="">

            <fieldset class="bm-choice" id="bmChoice">
                <legend>I would like to</legend>
                <label id="bmOptRent"><input type="radio" name="purpose" value="rent"> <span>Rent it</span></label>
                <label id="bmOptBuy"><input type="radio" name="purpose" value="buy"> <span>Buy it</span></label>
            </fieldset>

            <button type="submit" class="btn solid bm-submit" id="bmSubmit"><i class="bx bx-bookmark"></i>&nbsp;Reserve this book</button>
        </form>

        <p class="bm-fine">Reserving sets the book aside for you. Rentals and purchases are completed and paid at the main shop.</p>
    </div>
</div>

<script>
const BOOKS = <?= json_encode($popup, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

const $ = id => document.getElementById(id);
const modal = $('bm');
let opener = null;

function openBook(id, trigger) {
    const b = BOOKS[id];
    if (!b) return;
    opener = trigger;

    $('bmId').value = b.id;
    $('bmTitle').textContent = b.title;
    $('bmAuthor').textContent = b.author;
    $('bmGenre').textContent = b.genre;
    $('bmIsbn').textContent = b.isbn;
    $('bmCoverTitle').textContent = b.title;
    $('bmCoverAuthor').textContent = b.author;
    $('bmCover').style.setProperty('--bg', b.bg);
    $('bmCover').style.setProperty('--ink', b.ink);

    const avail = b.stock > 0;
    $('bmTag').className = 'tag ' + (avail ? 'ok' : 'no');
    $('bmTag').textContent = avail ? 'Available' : 'Unavailable';
    $('bmCopies').textContent = avail ? b.stock + (b.stock === 1 ? ' copy' : ' copies') : 'None right now';

    $('bmBuy').textContent = b.buy || '';
    $('bmRent').textContent = b.rent || '';
    $('bmBuyRow').hidden = !b.buy;
    $('bmRentRow').hidden = !b.rent;

    // only offer what the shop actually offers for this book
    $('bmOptBuy').hidden = !b.buy;
    $('bmOptRent').hidden = !b.rent;
    const radios = document.querySelectorAll('#bmForm input[name="purpose"]');
    radios.forEach(r => { r.checked = false; });
    const first = b.rent ? 'rent' : (b.buy ? 'buy' : null);
    if (first) document.querySelector('#bmForm input[value="' + first + '"]').checked = true;

    const submit = $('bmSubmit');
    if (b.reserved) {
        submit.disabled = true;
        submit.innerHTML = '<i class="bx bx-check"></i>&nbsp;Already reserved';
    } else if (!first) {
        submit.disabled = true;
        submit.textContent = 'Not available to reserve';
    } else {
        submit.disabled = false;
        submit.innerHTML = '<i class="bx bx-bookmark"></i>&nbsp;Reserve this book';
    }

    modal.classList.add('open');
    modal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('bm-lock');
    modal.querySelector('.bm-x').focus();
}

function closeBook() {
    modal.classList.remove('open');
    modal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('bm-lock');
    if (opener) opener.focus();
}

document.querySelectorAll('.js-open').forEach(btn =>
    btn.addEventListener('click', () => openBook(btn.dataset.id, btn)));
modal.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', closeBook));
modal.addEventListener('click', e => { if (e.target === modal) closeBook(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.classList.contains('open')) closeBook(); });
</script>

</body>
</html>