<?php
session_start();

// where the main button should go
$user = $_SESSION['user'] ?? null;
$home = $user ? ($user['role'] === 'customer' ? 'pages/readers/browse.php' : 'Staff/staffDashboard.php') : null;

// a few real books from the shop (the page still works if the database is off)
$featured = [];
try {
    require __DIR__ . '/database/connection.php';
    $featured = $pdo->query(
        "SELECT b.title, a.name AS author, g.name AS genre, b.type, b.price, b.rental_per_day
         FROM books b
         LEFT JOIN authors a ON a.author_id = b.author_id
         LEFT JOIN genres g ON g.genre_id = b.genre_id
         WHERE b.stock > 0 ORDER BY b.book_id DESC LIMIT 4"
    )->fetchAll();
} catch (Throwable $e) {
    $featured = [];
}

function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function peso($n) { $n = (float)$n; return '₱' . number_format($n, $n == floor($n) ? 0 : 2); }

$palette = [
    ['#D9CDB4', '#2B2433'], ['#BFD8D0', '#1F3B36'], ['#C9A57E', '#3A2A18'], ['#E2B05E', '#3B2A0D'],
    ['#C7D3E3', '#22324A'], ['#1F2A44', '#C9D4F0'], ['#CFD4B8', '#2F3820'], ['#CDB8E8', '#2D1F4A'],
];
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Inkwell | Books to buy, borrow and reserve</title>
    <meta name="description" content="Inkwell is your neighborhood bookshop with a lending shelf. Buy a favorite, borrow something new, or reserve a title for later.">

    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,500;0,600;0,700;1,500;1,600&family=Nunito:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">

    <!-- Tailwind CSS (CDN build, fine for development; compile it for a live site) -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { display: ['"Cormorant Garamond"', 'serif'], sans: ['Nunito', 'system-ui', 'sans-serif'] },
                    colors: {
                        ink: { 950: '#0F0B17', 900: '#17111F', 800: '#1D1628', 700: '#281F38' },
                        line: '#332845',
                        lav: { 200: '#E4D8FA', 300: '#CBB6F5', 400: '#B79CED', 500: '#8B6FD1' },
                        mute: '#A99FBD'
                    }
                }
            }
        };
    </script>

    <style>
        .glow  { background: radial-gradient(60% 50% at 50% 0%, rgba(139,111,209,.28), transparent 70%); }
        .grain { background-image: radial-gradient(rgba(255,255,255,.035) 1px, transparent 1px); background-size: 22px 22px; }
        .cover { box-shadow: 0 30px 50px -18px rgba(0,0,0,.75), inset 7px 0 0 rgba(0,0,0,.14), inset 8px 0 0 rgba(255,255,255,.12); }

        /* drifting colour clouds behind the hero */
        .orb { position: absolute; border-radius: 9999px; filter: blur(80px); opacity: .55; pointer-events: none; animation: orb 18s ease-in-out infinite; }
        @keyframes orb { 0%,100% { transform: translate(0,0) scale(1); } 33% { transform: translate(50px,-35px) scale(1.15); } 66% { transform: translate(-35px,35px) scale(.9); } }

        /* twinkling stars */
        .stars { position: absolute; inset: 0; pointer-events: none; opacity: .45; animation: twinkle 6s ease-in-out infinite;
                 background-image: radial-gradient(circle,#fff 0 1px,transparent 1.6px), radial-gradient(circle,#CBB6F5 0 1.3px,transparent 2.2px);
                 background-size: 210px 210px, 310px 310px; background-position: 0 0, 110px 150px; }
        @keyframes twinkle { 0%,100% { opacity: .25; } 50% { opacity: .6; } }

        /* light that follows the mouse */
        .hero-glow { background: radial-gradient(440px circle at var(--mx,50%) var(--my,30%), rgba(183,156,237,.17), transparent 60%); }

        /* floating covers */
        @keyframes drift { 0%,100% { transform: translateY(0) rotate(var(--r)); } 50% { transform: translateY(-12px) rotate(var(--r)); } }
        .drift { animation: drift 7s ease-in-out infinite; }
        .par { transition: translate .3s ease-out; }

        /* scroll reveal */
        .reveal { opacity: 0; transform: translateY(30px); transition: opacity .8s cubic-bezier(.2,.8,.2,1), transform .8s cubic-bezier(.2,.8,.2,1); transition-delay: var(--d, 0s); }
        .reveal.in { opacity: 1; transform: none; }
        .lift { transition: opacity .8s cubic-bezier(.2,.8,.2,1), transform .8s cubic-bezier(.2,.8,.2,1), translate .3s ease, border-color .3s, box-shadow .3s;
                transition-delay: var(--d, 0s), var(--d, 0s), 0s, 0s, 0s; }
        .lift:hover { translate: 0 -8px; box-shadow: 0 24px 50px -22px rgba(139,111,209,.55); }

        /* shimmering lavender words */
        .shimmer { background: linear-gradient(90deg,#B79CED,#E4D8FA,#B79CED); background-size: 200% auto;
                   -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; animation: shimmer 4s linear infinite; }
        @keyframes shimmer { to { background-position: 200% center; } }

        /* rotating headline word (all words share one cell, so the line never jumps) */
        .rot { display: inline-grid; vertical-align: bottom; }
        .rot > span { grid-area: 1 / 1; opacity: 0; transform: translateY(.45em); transition: opacity .55s ease, transform .55s ease; }
        .rot > span.on { opacity: 1; transform: none; }

        /* scrolling strip */
        .marquee { overflow: hidden; -webkit-mask-image: linear-gradient(90deg,transparent,#000 12%,#000 88%,transparent); mask-image: linear-gradient(90deg,transparent,#000 12%,#000 88%,transparent); }
        .marquee-track { display: flex; width: max-content; animation: marquee 34s linear infinite; }
        .marquee:hover .marquee-track { animation-play-state: paused; }
        @keyframes marquee { to { transform: translateX(-50%); } }

        /* shine sweep on main buttons */
        .btn-shine { position: relative; overflow: hidden; }
        .btn-shine::after { content: ""; position: absolute; inset: 0; background: linear-gradient(110deg,transparent 30%,rgba(255,255,255,.55) 50%,transparent 70%); transform: translateX(-120%); animation: shine 3.6s ease-in-out infinite; }
        @keyframes shine { 0%,55% { transform: translateX(-120%); } 100% { transform: translateX(120%); } }

        /* little sparkles in the call to action */
        .spark { position: absolute; color: rgba(203,182,245,.55); text-shadow: 0 0 18px rgba(183,156,237,.7); animation: spark 6s ease-in-out infinite; }
        @keyframes spark { 0%,100% { transform: translateY(0) scale(1); opacity: .5; } 50% { transform: translateY(-14px) scale(1.25); opacity: 1; } }

        .reveal-fallback .reveal { opacity: 1; transform: none; }

        html { scroll-behavior: smooth; }

        @media (prefers-reduced-motion: reduce) {
            html { scroll-behavior: auto; }
            .reveal { opacity: 1; transform: none; transition: none; }
            .orb, .stars, .drift, .shimmer, .marquee-track, .btn-shine::after, .spark { animation: none; }
            .par, .lift { transition: none; }
        }
    </style>
    <noscript><style>.reveal { opacity: 1 !important; transform: none !important; }</style></noscript>
    <script>setTimeout(function () { if (!window.__revealOk) document.documentElement.classList.add("reveal-fallback"); }, 2500);</script>
</head>
<body class="bg-ink-950 font-sans text-[15px] leading-relaxed text-[#F1ECFA] antialiased">

<div id="progress" class="fixed left-0 top-0 z-50 h-[3px] w-0 bg-gradient-to-r from-lav-500 via-lav-300 to-lav-400"></div>

<!-- ================= Navigation ================= -->
<header id="topbar" class="sticky top-0 z-30 border-b border-line/70 bg-ink-950/80 backdrop-blur transition-shadow duration-300">
    <div class="mx-auto flex h-[68px] max-w-6xl items-center justify-between px-6">
        <a href="#top" class="flex items-center gap-2.5 font-display text-[26px] font-bold">
            <span class="grid h-9 w-9 place-items-center rounded-xl bg-lav-400 text-xl text-ink-950"><i class="bx bx-book-open"></i></span>
            Inkwell
        </a>

        <nav class="hidden items-center gap-8 text-sm font-bold text-mute md:flex" aria-label="Main">
            <a class="transition hover:text-white" href="#how">How it works</a>
            <a class="transition hover:text-white" href="#shelf">The shelf</a>
            <a class="transition hover:text-white" href="#why">Why Inkwell</a>
            <a class="transition hover:text-white" href="#visit">Visit</a>
        </nav>

        <div class="hidden items-center gap-3 md:flex">
            <?php if ($home) : ?>
                <a href="<?= $home ?>" class="rounded-xl bg-lav-400 px-5 py-2.5 text-sm font-extrabold text-ink-950 transition hover:bg-lav-300">Go to my account</a>
            <?php else : ?>
                <a href="pages/login.php" class="px-3 py-2 text-sm font-bold text-mute transition hover:text-white">Log in</a>
                <a href="pages/register.php" class="rounded-xl bg-lav-400 px-5 py-2.5 text-sm font-extrabold text-ink-950 transition hover:bg-lav-300">Create account</a>
            <?php endif; ?>
        </div>

        <button type="button" id="menuBtn" class="grid h-10 w-10 place-items-center rounded-xl border border-line text-2xl md:hidden" aria-label="Open menu" aria-expanded="false" aria-controls="mobileMenu">
            <i class="bx bx-menu"></i>
        </button>
    </div>

    <div id="mobileMenu" class="hidden border-t border-line bg-ink-900 px-6 py-4 md:hidden">
        <nav class="grid gap-1 text-sm font-bold" aria-label="Mobile">
            <a class="rounded-lg px-3 py-3 hover:bg-ink-700" href="#how">How it works</a>
            <a class="rounded-lg px-3 py-3 hover:bg-ink-700" href="#shelf">The shelf</a>
            <a class="rounded-lg px-3 py-3 hover:bg-ink-700" href="#why">Why Inkwell</a>
            <a class="rounded-lg px-3 py-3 hover:bg-ink-700" href="#visit">Visit</a>
            <?php if ($home) : ?>
                <a href="<?= $home ?>" class="mt-2 rounded-xl bg-lav-400 px-5 py-3 text-center font-extrabold text-ink-950">Go to my account</a>
            <?php else : ?>
                <a href="pages/login.php" class="mt-2 rounded-xl border border-line px-5 py-3 text-center">Log in</a>
                <a href="pages/register.php" class="rounded-xl bg-lav-400 px-5 py-3 text-center font-extrabold text-ink-950">Create account</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main id="top">

<!-- ================= Hero ================= -->
<section id="hero" class="relative overflow-hidden">
    <div class="glow pointer-events-none absolute inset-0"></div>
    <div class="orb -left-24 top-0 h-80 w-80 bg-lav-500/60"></div>
    <div class="orb right-0 top-40 h-72 w-72 bg-lav-400/40" style="animation-delay:-6s"></div>
    <div class="orb bottom-0 left-1/3 h-64 w-64 bg-[#6A4BB3]/50" style="animation-delay:-11s"></div>
    <div class="stars"></div>
    <div class="grain pointer-events-none absolute inset-0 opacity-70"></div>
    <div class="hero-glow pointer-events-none absolute inset-0"></div>

    <div class="relative mx-auto grid max-w-6xl items-center gap-14 px-6 pb-24 pt-20 lg:grid-cols-[1.1fr_.9fr] lg:pt-28">
        <div>
            <p class="reveal mb-6 inline-flex items-center gap-2.5 rounded-full border border-line bg-ink-900 px-4 py-1.5 text-xs font-extrabold uppercase tracking-widest text-lav-300" style="--d:.05s">
                <span class="relative flex h-2 w-2"><span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-lav-400 opacity-75"></span><span class="relative inline-flex h-2 w-2 rounded-full bg-lav-400"></span></span>
                Open for a good story
            </p>

            <h1 class="reveal font-display text-5xl font-semibold leading-[1.02] tracking-tight sm:text-6xl lg:text-7xl" style="--d:.15s">
                Every story deserves<br> a
                <span class="rot italic" id="rot" aria-live="polite">
                    <span class="shimmer on">reader.</span><span class="shimmer">shelf.</span><span class="shimmer">second chance.</span>
                </span>
            </h1>

            <p class="reveal mt-7 max-w-xl text-lg text-mute" style="--d:.28s">
                Inkwell is a neighborhood bookshop with a lending shelf. Buy a favorite, borrow something new,
                or reserve a title for later, all from one account.
            </p>

            <div class="reveal mt-10 flex flex-wrap gap-3" style="--d:.4s">
                <?php if ($home) : ?>
                    <a href="<?= $home ?>" class="btn-shine rounded-xl bg-lav-400 px-7 py-3.5 font-extrabold text-ink-950 shadow-lg shadow-lav-500/20 transition hover:-translate-y-0.5 hover:bg-lav-300">Go to my account</a>
                <?php else : ?>
                    <a href="pages/register.php" class="btn-shine rounded-xl bg-lav-400 px-7 py-3.5 font-extrabold text-ink-950 shadow-lg shadow-lav-500/20 transition hover:-translate-y-0.5 hover:bg-lav-300">Create your account</a>
                    <a href="pages/login.php" class="rounded-xl border border-line px-7 py-3.5 font-extrabold transition hover:border-lav-400 hover:text-lav-300">Browse the shelves</a>
                <?php endif; ?>
            </div>

            <dl class="reveal mt-14 grid max-w-lg grid-cols-3 gap-6 border-t border-line pt-8" style="--d:.52s">
                <div><dt class="text-xs text-mute">Borrow up to</dt><dd class="mt-1 font-display text-3xl font-semibold"><span data-count="3">3</span> books</dd></div>
                <div><dt class="text-xs text-mute">Late fee</dt><dd class="mt-1 font-display text-3xl font-semibold">₱<span data-count="5">5</span><span class="text-base text-mute">/day</span></dd></div>
                <div><dt class="text-xs text-mute">Deposit</dt><dd class="mt-1 font-display text-3xl font-semibold">Refundable</dd></div>
            </dl>
        </div>

        <!-- stacked covers -->
        <div id="covers" class="relative mx-auto hidden h-[440px] w-full max-w-md lg:block" aria-hidden="true">
            <div class="cover par drift absolute left-2 top-14 flex h-72 w-48 flex-col justify-between rounded-r-md rounded-l-[3px] p-5 pl-7" style="--r:-9deg; background:#C7D3E3; color:#22324A; animation-delay:-2s; translate: calc(var(--px,0)*22px) calc(var(--py,0)*14px)">
                <span class="text-[9px] font-extrabold uppercase tracking-widest opacity-70">A. de Saint-Exupéry</span>
                <span class="font-display text-3xl font-bold leading-none">The Little Prince</span>
            </div>
            <div class="cover par drift absolute right-0 top-0 flex h-80 w-52 flex-col justify-between rounded-r-md rounded-l-[3px] p-5 pl-7" style="--r:7deg; background:#E2B05E; color:#3B2A0D; translate: calc(var(--px,0)*-16px) calc(var(--py,0)*-10px)">
                <span class="text-[9px] font-extrabold uppercase tracking-widest opacity-70">Paulo Coelho</span>
                <span class="font-display text-4xl font-bold leading-none">The Alchemist</span>
            </div>
            <div class="cover par drift absolute bottom-0 left-24 flex h-72 w-48 flex-col justify-between rounded-r-md rounded-l-[3px] p-5 pl-7" style="--r:-2deg; background:#1F2A44; color:#C9D4F0; animation-delay:-4s; translate: calc(var(--px,0)*10px) calc(var(--py,0)*-18px)">
                <span class="text-[9px] font-extrabold uppercase tracking-widest opacity-70">Matt Haig</span>
                <span class="font-display text-3xl font-bold leading-none">The Midnight Library</span>
            </div>
        </div>
    </div>
</section>

<!-- ================= Scrolling strip ================= -->
<?php $tags = ['Fiction', 'Self-help', 'Wellness', 'Classics', 'Dystopian', 'Finance', 'Rent a favorite', 'Buy a keeper', 'Reserve for later', 'Open for a good story']; ?>
<section class="border-y border-line bg-ink-900/70 py-5" aria-hidden="true">
    <div class="marquee">
        <div class="marquee-track font-display text-2xl italic text-mute">
            <?php foreach (array_merge($tags, $tags) as $t) : ?>
                <span class="flex items-center gap-10 whitespace-nowrap pr-10"><?= e($t) ?> <i class="bx bxs-star text-sm text-lav-400"></i></span>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ================= How it works ================= -->
<section id="how" class="border-y border-line bg-ink-900/60">
    <div class="mx-auto max-w-6xl px-6 py-24">
        <div class="reveal max-w-2xl">
            <p class="text-xs font-extrabold uppercase tracking-widest text-lav-400">How it works</p>
            <h2 class="mt-3 font-display text-4xl font-semibold sm:text-5xl">From first page to last, in three steps.</h2>
        </div>

        <ol class="mt-14 grid gap-6 md:grid-cols-3">
            <li class="group lift reveal rounded-2xl border border-line bg-ink-800 p-7 hover:border-lav-500/70" style="--d:0s">
                <span class="grid h-11 w-11 place-items-center rounded-xl bg-lav-400/15 text-2xl text-lav-300 transition duration-300 group-hover:-rotate-6 group-hover:scale-110 group-hover:bg-lav-400/25"><i class="bx bx-user-plus"></i></span>
                <p class="mt-6 font-display text-sm font-bold text-lav-400">01</p>
                <h3 class="mt-1 font-display text-2xl font-bold">Create an account</h3>
                <p class="mt-2 text-sm text-mute">Register and upload a photo of a valid ID. We review it so every borrower is someone we can trust.</p>
            </li>
            <li class="group lift reveal rounded-2xl border border-line bg-ink-800 p-7 hover:border-lav-500/70" style="--d:.12s">
                <span class="grid h-11 w-11 place-items-center rounded-xl bg-lav-400/15 text-2xl text-lav-300 transition duration-300 group-hover:-rotate-6 group-hover:scale-110 group-hover:bg-lav-400/25"><i class="bx bx-search-alt"></i></span>
                <p class="mt-6 font-display text-sm font-bold text-lav-400">02</p>
                <h3 class="mt-1 font-display text-2xl font-bold">Browse and reserve</h3>
                <p class="mt-2 text-sm text-mute">Search the shelves, see what is in stock, and reserve a book to rent or buy. Out of stock? Reserve it anyway.</p>
            </li>
            <li class="group lift reveal rounded-2xl border border-line bg-ink-800 p-7 hover:border-lav-500/70" style="--d:.24s">
                <span class="grid h-11 w-11 place-items-center rounded-xl bg-lav-400/15 text-2xl text-lav-300 transition duration-300 group-hover:-rotate-6 group-hover:scale-110 group-hover:bg-lav-400/25"><i class="bx bx-store-alt"></i></span>
                <p class="mt-6 font-display text-sm font-bold text-lav-400">03</p>
                <h3 class="mt-1 font-display text-2xl font-bold">Pick up at the shop</h3>
                <p class="mt-2 text-sm text-mute">Pay at the counter and take your book home. Bring rentals back by the due date and get your deposit back.</p>
            </li>
        </ol>
    </div>
</section>

<!-- ================= The shelf ================= -->
<section id="shelf" class="mx-auto max-w-6xl px-6 py-24">
    <div class="flex flex-wrap items-end justify-between gap-6">
        <div class="reveal max-w-2xl">
            <p class="text-xs font-extrabold uppercase tracking-widest text-lav-400">The shelf</p>
            <h2 class="mt-3 font-display text-4xl font-semibold sm:text-5xl">Fresh on the shelves.</h2>
            <p class="mt-3 text-mute">A few titles you can pick up today.</p>
        </div>
        <a href="<?= $home ? 'pages/readers/browse.php' : 'pages/login.php' ?>" class="inline-flex items-center gap-2 font-extrabold text-lav-300 transition hover:text-white">
            See every book <i class="bx bx-right-arrow-alt text-xl"></i>
        </a>
    </div>

    <?php if ($featured) : ?>
    <div class="mt-12 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
        <?php foreach ($featured as $i => $b) :
            [$bg, $ink] = $palette[crc32($b['title']) % count($palette)];
            $canBuy  = in_array($b['type'], ['sale', 'both'], true) && (float)$b['price'] > 0;
            $canRent = in_array($b['type'], ['rent', 'both'], true) && (float)$b['rental_per_day'] > 0;
        ?>
        <article class="group lift reveal overflow-hidden rounded-2xl border border-line bg-ink-800 hover:border-lav-500" style="--d:<?= $i * .1 ?>s">
            <div class="grid place-items-center border-b border-line bg-gradient-to-b from-ink-700 to-[#3A2D52] px-6 py-8">
                <div class="cover flex aspect-[3/4.2] w-28 flex-col justify-between rounded-r-md rounded-l-[3px] p-3 pl-5 transition duration-300 group-hover:-translate-y-2 group-hover:-rotate-3" style="background:<?= $bg ?>; color:<?= $ink ?>">
                    <span class="text-[7px] font-extrabold uppercase tracking-widest opacity-70"><?= e($b['author']) ?></span>
                    <span class="font-display text-lg font-bold leading-none"><?= e($b['title']) ?></span>
                </div>
            </div>
            <div class="p-5">
                <p class="text-xs text-mute"><?= e($b['genre'] ?: 'Book') ?></p>
                <h3 class="mt-1 font-display text-xl font-bold leading-tight"><?= e($b['title']) ?></h3>
                <p class="text-sm text-mute"><?= e($b['author']) ?></p>
                <p class="mt-4 flex flex-wrap gap-x-4 text-xs text-mute">
                    <?php if ($canBuy) : ?><span>Buy <b class="font-extrabold text-white"><?= peso($b['price']) ?></b></span><?php endif; ?>
                    <?php if ($canRent) : ?><span>Rent <b class="font-extrabold text-white"><?= peso($b['rental_per_day']) ?>/day</b></span><?php endif; ?>
                </p>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php else : ?>
        <p class="mt-12 rounded-2xl border border-dashed border-line p-10 text-center text-mute">New titles are arriving soon. Create an account to be the first to browse.</p>
    <?php endif; ?>
</section>

<!-- ================= Why Inkwell ================= -->
<section id="why" class="border-y border-line bg-ink-900/60">
    <div class="mx-auto max-w-6xl px-6 py-24">
        <div class="reveal max-w-2xl">
            <p class="text-xs font-extrabold uppercase tracking-widest text-lav-400">Why Inkwell</p>
            <h2 class="mt-3 font-display text-4xl font-semibold sm:text-5xl">A small shop that gets the details right.</h2>
        </div>

        <div class="mt-14 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            <?php
            $perks = [
                ['bx-shopping-bag', 'Buy or borrow',        'Keep a favorite forever or read it for a few days. Many titles are offered both ways.'],
                ['bx-bookmark',     'Reserve any title',    'Set a book aside, even when the shelf is empty, and track every request in one place.'],
                ['bx-shield-quarter','Verified readers',    'Every borrower is checked with a valid ID, which keeps the whole shelf safe.'],
                ['bx-receipt',      'Fair, clear fees',     'Late fees are a flat ₱5 a day, and your deposit comes back when the book does.'],
                ['bx-history',      'Your reading history', 'See every purchase and returned rental, with dates and amounts, whenever you like.'],
                ['bx-calendar-check','Never miss a due date','Your current rentals show what is due and when, so there are no surprises.'],
            ];
            foreach ($perks as $i => [$icon, $title, $text]) : ?>
            <div class="group lift reveal rounded-2xl border border-line bg-ink-800 p-6 hover:border-lav-500/60" style="--d:<?= ($i % 3) * .1 ?>s">
                <span class="grid h-11 w-11 place-items-center rounded-xl bg-lav-400/15 text-2xl text-lav-300 transition duration-300 group-hover:-rotate-6 group-hover:scale-110 group-hover:bg-lav-400/25"><i class="bx <?= $icon ?>"></i></span>
                <h3 class="mt-5 font-display text-2xl font-bold"><?= $title ?></h3>
                <p class="mt-2 text-sm text-mute"><?= $text ?></p>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ================= Call to action ================= -->
<section class="mx-auto max-w-6xl px-6 py-24">
    <div class="reveal relative overflow-hidden rounded-3xl border border-line bg-ink-800 px-8 py-16 text-center sm:px-16">
        <div class="glow pointer-events-none absolute inset-0"></div>
        <i class="bx bxs-star spark left-[8%] top-[18%] text-2xl"></i>
        <i class="bx bxs-heart spark right-[10%] top-[24%] text-xl" style="animation-delay:-2s"></i>
        <i class="bx bxs-star spark bottom-[16%] left-[18%] text-lg" style="animation-delay:-4s"></i>
        <i class="bx bx-book-heart spark bottom-[20%] right-[14%] text-3xl" style="animation-delay:-1s"></i>
        <div class="relative">
            <h2 class="font-display text-4xl font-semibold sm:text-5xl">A new chapter starts with <span class="shimmer italic">you.</span></h2>
            <p class="mx-auto mt-4 max-w-xl text-mute">Create your free account in a few minutes and reserve your first book today.</p>
            <div class="mt-9 flex flex-wrap justify-center gap-3">
                <?php if ($home) : ?>
                    <a href="<?= $home ?>" class="btn-shine rounded-xl bg-lav-400 px-8 py-3.5 font-extrabold text-ink-950 transition hover:-translate-y-0.5 hover:bg-lav-300">Go to my account</a>
                <?php else : ?>
                    <a href="pages/register.php" class="btn-shine rounded-xl bg-lav-400 px-8 py-3.5 font-extrabold text-ink-950 transition hover:-translate-y-0.5 hover:bg-lav-300">Create your account</a>
                    <a href="pages/login.php" class="rounded-xl border border-line px-8 py-3.5 font-extrabold transition hover:border-lav-400 hover:text-lav-300">I already have one</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

</main>

<!-- ================= Footer ================= -->
<footer id="visit" class="border-t border-line bg-ink-900">
    <div class="mx-auto grid max-w-6xl gap-10 px-6 py-14 md:grid-cols-[1.3fr_1fr_1fr]">
        <div>
            <a href="#top" class="flex items-center gap-2.5 font-display text-2xl font-bold">
                <span class="grid h-9 w-9 place-items-center rounded-xl bg-lav-400 text-xl text-ink-950"><i class="bx bx-book-open"></i></span>
                Inkwell
            </a>
            <p class="mt-4 max-w-xs text-sm text-mute">Books to buy, borrow and reserve. Open for a good story.</p>
        </div>

        <div>
            <h3 class="text-xs font-extrabold uppercase tracking-widest text-lav-400">Visit the shop</h3>
            <ul class="mt-4 space-y-2 text-sm text-mute">
                <li class="flex gap-2"><i class="bx bx-map mt-0.5 text-lg text-lav-300"></i> Your shop address here</li>
                <li class="flex gap-2"><i class="bx bx-time mt-0.5 text-lg text-lav-300"></i> Mon to Sat, 9:00 AM to 7:00 PM</li>
                <li class="flex gap-2"><i class="bx bx-phone mt-0.5 text-lg text-lav-300"></i> 09XX XXX XXXX</li>
            </ul>
        </div>

        <div>
            <h3 class="text-xs font-extrabold uppercase tracking-widest text-lav-400">Quick links</h3>
            <ul class="mt-4 space-y-2 text-sm text-mute">
                <li><a class="transition hover:text-white" href="pages/login.php">Log in</a></li>
                <li><a class="transition hover:text-white" href="pages/register.php">Create account</a></li>
                <li><a class="transition hover:text-white" href="#how">How it works</a></li>
            </ul>
        </div>
    </div>

    <div class="border-t border-line">
        <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3 px-6 py-6 text-xs text-mute">
            <p>&copy; <?= date('Y') ?> Inkwell. All rights reserved.</p>
            <a class="transition hover:text-white" href="pages/login.php">Staff sign in</a>
        </div>
    </div>
</footer>

<script>
    const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const fine   = matchMedia('(pointer: fine)').matches;

    // ----- mobile menu -----
    const btn  = document.getElementById('menuBtn');
    const menu = document.getElementById('mobileMenu');
    const closeMenu = () => { menu.classList.add('hidden'); btn.setAttribute('aria-expanded', 'false'); btn.querySelector('i').className = 'bx bx-menu'; };
    btn.addEventListener('click', () => {
        const open = menu.classList.toggle('hidden') === false;
        btn.setAttribute('aria-expanded', open);
        btn.querySelector('i').className = open ? 'bx bx-x' : 'bx bx-menu';
    });
    menu.querySelectorAll('a').forEach(a => a.addEventListener('click', closeMenu));

    // ----- reveal on scroll -----
    const io = new IntersectionObserver(entries => entries.forEach(en => {
        if (en.isIntersecting) { en.target.classList.add('in'); io.unobserve(en.target); }
    }), { threshold: .12 });
    document.querySelectorAll('.reveal').forEach(el => reduce ? el.classList.add('in') : io.observe(el));
    window.__revealOk = true;

    // ----- scroll progress bar and header shadow -----
    const bar = document.getElementById('progress');
    const siteHeader = document.getElementById('topbar');
    const onScroll = () => {
        const max = document.documentElement.scrollHeight - innerHeight;
        bar.style.width = (max > 0 ? scrollY / max * 100 : 0) + '%';
        siteHeader.classList.toggle('shadow-lg', scrollY > 10);
        siteHeader.classList.toggle('shadow-black/40', scrollY > 10);
    };
    addEventListener('scroll', onScroll, { passive: true });
    onScroll();

    // ----- count up -----
    if (!reduce) {
        document.querySelectorAll('[data-count]').forEach(el => {
            const end = Number(el.dataset.count);
            const t0 = performance.now() + 500;
            el.textContent = '0';
            const tick = now => {
                const p = Math.min(Math.max((now - t0) / 1300, 0), 1);
                el.textContent = Math.round(end * (1 - Math.pow(1 - p, 3)));
                if (p < 1) requestAnimationFrame(tick);
            };
            requestAnimationFrame(tick);
        });
    }

    // ----- rotating headline word -----
    if (!reduce) {
        const words = [...document.querySelectorAll('#rot > span')];
        let w = 0;
        setInterval(() => {
            words[w].classList.remove('on');
            w = (w + 1) % words.length;
            words[w].classList.add('on');
        }, 2800);
    }

    // ----- hero: light follows the mouse, covers float with it -----
    const hero = document.getElementById('hero');
    const covers = document.getElementById('covers');
    if (!reduce && fine) {
        hero.addEventListener('mousemove', e => {
            const r = hero.getBoundingClientRect();
            const x = (e.clientX - r.left) / r.width;
            const y = (e.clientY - r.top) / r.height;
            hero.style.setProperty('--mx', (x * 100) + '%');
            hero.style.setProperty('--my', (y * 100) + '%');
            covers.style.setProperty('--px', ((x - .5) * 2).toFixed(3));
            covers.style.setProperty('--py', ((y - .5) * 2).toFixed(3));
        });
        hero.addEventListener('mouseleave', () => {
            covers.style.setProperty('--px', 0);
            covers.style.setProperty('--py', 0);
        });
    }
</script>

</body>
</html>