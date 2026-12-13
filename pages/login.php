<?php
session_start();
require '../database/connection.php';

// Shop details shown on the page. Change these to your real info.
$shopEmail = 'hello@inkwell.example';
$shopHours = 'Open daily, 9:00 AM – 7:00 PM';

// Where each role goes after logging in
function dashboardFor(string $role): string {
    return $role === 'customer' ? 'readers/browse.php' : '../Staff/staffDashboard.php';
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php');
    exit;
}

if (!empty($_SESSION['user'])) {
    header('Location: ' . dashboardFor($_SESSION['user']['role']));
    exit;
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        $error = 'Enter your username and password.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = 'Incorrect username or password.';
        } elseif (($user['status'] ?? 'active') === 'suspended') {
            $error = 'This account is suspended. Please contact the shop.';
        } else {
            session_regenerate_id(true);

            $pdo->prepare("UPDATE users SET last_login = NOW() WHERE user_id = ?")
                ->execute([$user['user_id']]);

            $_SESSION['user'] = [
                'id'      => (int)$user['user_id'],   // pages read $_SESSION['user']['id']
                'name'    => trim($user['first_name'] . ' ' . $user['last_name']),
                'role'    => $user['role'],
                'version' => (int)($user['session_version'] ?? 1),
            ];

            header('Location: ' . dashboardFor($user['role']));
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login · Inkwell</title>
    <meta name="description" content="Log in to your Inkwell account.">
    <meta name="theme-color" content="#0F0B17">
    <link rel="stylesheet" href="../Styles/login.css">
    <link href="https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css" rel="stylesheet">
</head>
<body>

    <header class="site-header">
        <a class="site-brand" href="../index.php"><i class="bx bx-book-heart"></i><span>Inkwell</span></a>
        <a class="site-back" href="../index.php"><i class="bx bx-arrow-back"></i><span>Back to home</span></a>
    </header>

    <div class="bg-books" aria-hidden="true">
        <i class="bx bx-book-heart"></i>
        <i class="bx bx-bookmark"></i>
        <i class="bx bx-star"></i>
        <i class="bx bx-book-open"></i>
        <i class="bx bx-heart"></i>
        <i class="bx bx-book"></i>
        <i class="bx bx-star"></i>
        <i class="bx bx-bookmark-heart"></i>
    </div>

    <main class="login-wrap">

        <div class="card">
            <form method="post" action="login.php" id="loginForm" novalidate>
                <h1>Login</h1>
                <p class="desc">A new chapter starts here. Log in to your account.</p>

                <?php if (isset($_GET['registered'])) : ?>
                    <div class="form-success" role="status">Account created! You can now log in.</div>
                <?php endif; ?>

                <?php if ($error) : ?>
                    <div class="form-error" role="alert"><p><?= htmlspecialchars($error) ?></p></div>
                <?php endif; ?>

                <div class="field">
                    <label for="username">Username</label>
                    <div class="inputBox">
                        <i class="bx bx-user"></i>
                        <input type="text" id="username" name="username" placeholder="Enter your username"
                               value="<?= htmlspecialchars($username) ?>"
                               autocomplete="username" autocapitalize="none" spellcheck="false"
                               aria-describedby="userHint"
                               required <?= ($error && $username !== '') ? '' : 'autofocus' ?>>
                    </div>
                    <small class="field-hint" id="userHint" aria-live="polite"></small>
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="inputBox">
                        <i class="bx bx-lock"></i>
                        <input type="password" id="password" name="password" class="has-toggle"
                               placeholder="Enter your password"
                               autocomplete="current-password" aria-describedby="passHint"
                               required <?= ($error && $username !== '') ? 'autofocus' : '' ?>>
                        <button type="button" class="toggle-pass" id="togglePass"
                                aria-label="Show password" aria-pressed="false"><i class="bx bx-show"></i></button>
                    </div>
                    <small class="field-hint" id="passHint" aria-live="polite"></small>
                </div>

                <button type="submit" class="btn-login" id="loginBtn">
                    <span class="btn-spin" aria-hidden="true"></span>
                    <span id="btnText">Login</span>
                </button>

                <div class="secure-note"><i class="bx bx-lock-alt"></i>Your details are private and never shared.</div>

                <div class="register-lnk">
                    <p>Don't have an account? <a href="register.php">Register</a></p>
                </div>

                <div class="card-help">
                    Trouble logging in?
                    <a href="mailto:<?= htmlspecialchars($shopEmail) ?>">Contact the shop</a>
                </div>
            </form>
        </div>

        <ul class="perks" aria-label="Benefits of having an account">
            <li><i class="bx bx-bookmark-heart"></i>Save favourites</li>
            <li><i class="bx bx-package"></i>Track orders</li>
            <li><i class="bx bx-bolt-circle"></i>Fast checkout</li>
        </ul>

    </main>

    <footer class="site-footer">
        <span><i class="bx bx-time-five"></i><?= htmlspecialchars($shopHours) ?></span>
        <span><i class="bx bx-envelope"></i><a href="mailto:<?= htmlspecialchars($shopEmail) ?>"><?= htmlspecialchars($shopEmail) ?></a></span>
        <span>&copy; <?= date('Y') ?> Inkwell</span>
    </footer>

    <script>
    (function () {
        var form = document.getElementById('loginForm');
        var user = document.getElementById('username');
        var pass = document.getElementById('password');
        var tog  = document.getElementById('togglePass');
        var userHint = document.getElementById('userHint');
        var passHint = document.getElementById('passHint');
        var btn  = document.getElementById('loginBtn');
        var txt  = document.getElementById('btnText');

        // Show a message under a field (type: 'error' or 'warn'); empty text clears it
        function setHint(input, hint, msg, type) {
            input.parentNode.classList.toggle('invalid', type === 'error' && !!msg);
            input.setAttribute('aria-invalid', (type === 'error' && msg) ? 'true' : 'false');
            hint.textContent = msg || '';
            hint.className = 'field-hint' + (msg ? ' is-' + type : '');
        }
        function checkUser() {
            var ok = user.value.trim() !== '';
            setHint(user, userHint, ok ? '' : 'Please enter your username.', 'error');
            return ok;
        }
        function checkPass() {
            var ok = pass.value !== '';
            setHint(pass, passHint, ok ? '' : 'Please enter your password.', 'error');
            return ok;
        }

        // Validate when leaving a field, clear the message as soon as they type
        user.addEventListener('blur', checkUser);
        pass.addEventListener('blur', checkPass);
        user.addEventListener('input', function () { if (user.value.trim()) setHint(user, userHint, '', 'error'); });
        pass.addEventListener('input', function () { if (pass.value) setHint(pass, passHint, '', 'error'); });

        // Show / hide password
        tog.addEventListener('click', function () {
            var show = pass.type === 'password';
            pass.type = show ? 'text' : 'password';
            tog.querySelector('i').className = show ? 'bx bx-hide' : 'bx bx-show';
            tog.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            tog.setAttribute('aria-pressed', show ? 'true' : 'false');
            pass.focus();
        });

        // Caps Lock warning
        function checkCaps(e) {
            if (!e.getModifierState) return;
            if (e.getModifierState('CapsLock')) {
                if (!passHint.classList.contains('is-error')) setHint(pass, passHint, 'Caps Lock is on.', 'warn');
            } else if (passHint.classList.contains('is-warn')) {
                setHint(pass, passHint, '', 'warn');
            }
        }
        pass.addEventListener('keydown', checkCaps);
        pass.addEventListener('keyup', checkCaps);
        pass.addEventListener('blur', function () {
            if (passHint.classList.contains('is-warn')) setHint(pass, passHint, '', 'warn');
        });

        // Check both fields on submit, then show the loading state
        form.addEventListener('submit', function (e) {
            var okU = checkUser();
            var okP = checkPass();
            if (!okU || !okP) {
                e.preventDefault();
                (okU ? pass : user).focus();
                return;
            }
            btn.classList.add('loading');
            btn.disabled = true;
            txt.textContent = 'Logging in…';
        });
        window.addEventListener('pageshow', function () {
            btn.classList.remove('loading');
            btn.disabled = false;
            txt.textContent = 'Login';
        });
    })();
    </script>

</body>
</html>