<?php
session_start();
require '../database/connection.php';

// Shop details shown in the footer. Change these to your real info.
$shopEmail = 'hello@inkwell.example';
$shopHours = 'Open daily, 9:00 AM – 7:00 PM';

$errors = [];
$old    = ['first_name' => '', 'middle_name' => '', 'last_name' => '',
           'contact' => '', 'email' => '', 'address' => '', 'id_type' => '', 'username' => ''];

$allowedIds = ['National ID (PhilSys)', "Driver's License", 'Passport', 'UMID', 'Postal ID', 'Student ID'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $key => $_) {
        $old[$key] = trim($_POST[$key] ?? '');
    }
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['password_confirm'] ?? '';
    $file     = $_FILES['valid_id'] ?? null;

    // ---------- Validation ----------
    if ($old['first_name'] === '' || $old['last_name'] === '') {
        $errors[] = 'First name and surname are required.';
    }
    if (!preg_match('/^[0-9+\-\s]{7,15}$/', $old['contact'])) {
        $errors[] = 'Enter a valid contact number.';
    }
    if ($old['email'] === '') {
        $errors[] = 'Email is required.';
    } elseif (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }
    if ($old['address'] === '') {
        $errors[] = 'Address is required.';
    }
    if (!in_array($old['id_type'], $allowedIds, true)) {
        $errors[] = 'Select a valid ID type.';
    }
    if (!preg_match('/^[A-Za-z0-9_]{4,30}$/', $old['username'])) {
        $errors[] = 'Username must be 4-30 characters: letters, numbers, underscore only.';
    }
    if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        $errors[] = 'Password must be at least 8 characters with letters and numbers.';
    } elseif ($password !== $confirm) {
        $errors[] = 'Passwords do not match.';
    }

    // ---------- File check ----------
    $ext = '';
    if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Please upload a photo of your valid ID.';
    } elseif (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        $errors[] = 'ID file must be 5MB or smaller.';
    } elseif ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'The ID upload failed. Please try again.';
    } else {
        $ext    = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $mime   = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $okMime = ['image/jpeg', 'image/png', 'application/pdf'];

        if ($file['size'] > 5 * 1024 * 1024) {
            $errors[] = 'ID file must be 5MB or smaller.';
        } elseif (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'], true) || !in_array($mime, $okMime, true)) {
            $errors[] = 'ID must be a JPG, PNG, or PDF file.';
        }
    }

    // ---------- Username taken? ----------
    if (!$errors) {
        $check = $pdo->prepare("SELECT user_id FROM users WHERE username = ?");
        $check->execute([$old['username']]);
        if ($check->fetch()) {
            $errors[] = 'That username is already taken.';
        }
    }
        if (!$errors && $old['email'] !== '') {
        $checkMail = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
        $checkMail->execute([$old['email']]);
        if ($checkMail->fetch()) {
            $errors[] = 'That email is already registered.';
        }
    }

    // ---------- Save ----------
    if (!$errors) {
        $dir = __DIR__ . '/../uploads/ids/';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $savedName = bin2hex(random_bytes(16)) . '.' . $ext;   // random name, hindi ang orihinal

        if (!move_uploaded_file($file['tmp_name'], $dir . $savedName)) {
            $errors[] = 'We couldn’t save your ID file. Please try again.';
        } else {
            try {
                $pdo->beginTransaction();

                // Reader details and login are stored together in "users".
                $pdo->prepare(
                    "INSERT INTO users (first_name, middle_name, last_name, phone, email, username, password_hash, address, role)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'customer')"
                )->execute([
                    $old['first_name'],
                    $old['middle_name'] !== '' ? $old['middle_name'] : null,
                    $old['last_name'],
                    $old['contact'],
                    $old['email'],
                    $old['username'],
                    password_hash($password, PASSWORD_DEFAULT),
                    $old['address']
                ]);
                $userId = (int)$pdo->lastInsertId();

                // The ID goes in "customer_verifications" (one row per submission, starts as pending)
                $pdo->prepare(
                    "INSERT INTO customer_verifications (customer_id, id_type, id_file, status, submitted_at)
                     VALUES (?, ?, ?, 'pending', NOW())"
                )->execute([$userId, $old['id_type'], $savedName]);

                $pdo->commit();

                header('Location: login.php?registered=1');
                exit;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                @unlink($dir . $savedName);   // burahin ang na-upload kung pumalya ang database
                error_log($e->getMessage());
                $errors[] = 'We couldn’t create your account right now. Please try again in a moment.';
            }
        }
    }
}

function selected($a, $b) { return $a === $b ? 'selected' : ''; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create account · Inkwell</title>
    <meta name="description" content="Create your Inkwell account to reserve books and manage your rentals.">
    <meta name="theme-color" content="#0F0B17">
    <link rel="stylesheet" href="../Styles/login.css">
    <link rel="stylesheet" href="../Styles/register.css">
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

    <main class="login-wrap register-wrap">
        <div class="card">
            <form method="post" action="register.php" enctype="multipart/form-data" id="regForm" novalidate>
                <h1>Create your account</h1>
                <p class="desc">A new chapter starts with you. Sign up to reserve books and manage your rentals.</p>
                <div class="req-note"><span class="req">*</span> Required</div>

                <?php if ($errors) : ?>
                    <div class="form-error" role="alert">
                        <strong>Please fix the following:</strong>
                        <ul class="error-list">
                            <?php foreach ($errors as $e) : ?>
                                <li><?= htmlspecialchars($e) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <!-- 1. Personal details -->
                <h3 class="form-section"><span class="step-num">1</span>Personal details</h3>

                <div class="name-row">
                    <div class="field">
                        <label for="first_name">First name<span class="req" aria-hidden="true">*</span></label>
                        <div class="inputBox no-icon">
                            <input type="text" id="first_name" name="first_name" placeholder="First name"
                                   value="<?= htmlspecialchars($old['first_name']) ?>"
                                   autocomplete="given-name" aria-describedby="hint-first_name" required>
                        </div>
                        <small class="field-hint" id="hint-first_name" aria-live="polite"></small>
                    </div>
                    <div class="field">
                        <label for="middle_name">Middle name<span class="opt">(optional)</span></label>
                        <div class="inputBox no-icon">
                            <input type="text" id="middle_name" name="middle_name" placeholder="Middle name"
                                   value="<?= htmlspecialchars($old['middle_name']) ?>"
                                   autocomplete="additional-name">
                        </div>
                        <small class="field-hint" aria-hidden="true"></small>
                    </div>
                    <div class="field">
                        <label for="last_name">Surname<span class="req" aria-hidden="true">*</span></label>
                        <div class="inputBox no-icon">
                            <input type="text" id="last_name" name="last_name" placeholder="Surname"
                                   value="<?= htmlspecialchars($old['last_name']) ?>"
                                   autocomplete="family-name" aria-describedby="hint-last_name" required>
                        </div>
                        <small class="field-hint" id="hint-last_name" aria-live="polite"></small>
                    </div>
                </div>

                <div class="field">
                    <label for="contact">Contact number<span class="req" aria-hidden="true">*</span></label>
                    <div class="inputBox">
                        <i class="bx bx-phone"></i>
                        <input type="tel" id="contact" name="contact" placeholder="0917 123 4567" inputmode="tel"
                               value="<?= htmlspecialchars($old['contact']) ?>" maxlength="15"
                               autocomplete="tel" aria-describedby="hint-contact" required>
                    </div>
                    <small class="field-hint is-help" id="hint-contact" data-help="We’ll only use this for your rentals and orders." aria-live="polite">We’ll only use this for your rentals and orders.</small>
                </div>

                <div class="field">
                    <label for="email">Email<span class="opt">(optional)</span></label>
                    <div class="inputBox">
                        <i class="bx bx-envelope"></i>
                        <input type="email" id="email" name="email" placeholder="you@example.com" maxlength="100"
                            value="<?= htmlspecialchars($old['email']) ?>"
                            autocomplete="email" aria-describedby="hint-email">
                    </div>
                    <small class="field-hint is-help" id="hint-email" data-help="For receipts and password help. You can add it later." aria-live="polite">For receipts and password help. You can add it later.</small>
                </div>

                <div class="field">
                    <label for="address">Address<span class="req" aria-hidden="true">*</span></label>
                    <div class="inputBox">
                        <i class="bx bx-map"></i>
                        <input type="text" id="address" name="address" placeholder="House no., street, barangay, city"
                               value="<?= htmlspecialchars($old['address']) ?>"
                               autocomplete="street-address" aria-describedby="hint-address" required>
                    </div>
                    <small class="field-hint" id="hint-address" aria-live="polite"></small>
                </div>

                <!-- 2. Identity verification -->
                <h3 class="form-section"><span class="step-num">2</span>Verify your identity</h3>
                <div class="section-note">We check your ID once so we can safely lend you books. It’s never shown to other users.</div>

                <div class="field">
                    <label for="id_type">ID type<span class="req" aria-hidden="true">*</span></label>
                    <div class="inputBox">
                        <i class="bx bx-id-card"></i>
                        <select id="id_type" name="id_type" aria-describedby="hint-id_type" required>
                            <option value="" disabled hidden <?= $old['id_type'] === '' ? 'selected' : '' ?>>Select a valid ID type</option>
                            <?php foreach ($allowedIds as $opt) : ?>
                                <option value="<?= htmlspecialchars($opt) ?>" <?= selected($old['id_type'], $opt) ?>>
                                    <?= htmlspecialchars($opt) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <small class="field-hint" id="hint-id_type" aria-live="polite"></small>
                </div>

                <div class="field">
                    <span class="label" id="idLabel">Photo of your ID<span class="req" aria-hidden="true">*</span></span>
                    <div class="dropzone" id="dropzone">
                        <span class="dz-icon"><i class="bx bx-cloud-upload"></i></span>
                        <span class="dz-text">
                            <strong id="dzTitle">Upload a clear photo of your valid ID</strong>
                            <small>JPG, PNG or PDF · up to 5 MB · drag &amp; drop or browse</small>
                        </span>
                        <span class="dz-btn" id="dzBtn">Browse</span>
                        <input type="file" id="valid_id" name="valid_id" accept=".jpg,.jpeg,.png,.pdf"
                               aria-labelledby="idLabel" aria-describedby="hint-valid_id" required>
                    </div>
                    <div class="file-chip" id="fileChip" hidden>
                        <span class="chip-thumb" id="chipThumb"></span>
                        <span class="chip-meta">
                            <span class="chip-name" id="chipName"></span>
                            <span class="chip-size" id="chipSize"></span>
                        </span>
                        <button type="button" class="chip-remove" id="chipRemove" aria-label="Remove file"><i class="bx bx-x"></i></button>
                    </div>
                    <?php $fileHelp = $errors ? 'Please choose your ID photo again. For security, it can’t be kept after an error.' : ''; ?>
                    <small class="field-hint<?= $fileHelp ? ' is-help' : '' ?>" id="hint-valid_id" data-help="<?= htmlspecialchars($fileHelp) ?>" aria-live="polite"><?= htmlspecialchars($fileHelp) ?></small>
                </div>

                <!-- 3. Account -->
                <h3 class="form-section"><span class="step-num">3</span>Set up your login</h3>

                <div class="field">
                    <label for="username">Username<span class="req" aria-hidden="true">*</span></label>
                    <div class="inputBox">
                        <i class="bx bx-user"></i>
                        <input type="text" id="username" name="username" placeholder="Choose a username" maxlength="30"
                               value="<?= htmlspecialchars($old['username']) ?>"
                               autocomplete="username" autocapitalize="none" spellcheck="false"
                               aria-describedby="hint-username" required>
                    </div>
                    <small class="field-hint is-help" id="hint-username" data-help="4–30 characters. Letters, numbers and underscore only." aria-live="polite">4–30 characters. Letters, numbers and underscore only.</small>
                </div>

                <div class="field">
                    <label for="password">Password<span class="req" aria-hidden="true">*</span></label>
                    <div class="inputBox">
                        <i class="bx bx-lock"></i>
                        <input type="password" id="password" name="password" class="has-toggle"
                               placeholder="Create a password" autocomplete="new-password"
                               aria-describedby="hint-password" required>
                        <button type="button" class="toggle-pass" data-target="password"
                                aria-label="Show password" aria-pressed="false"><i class="bx bx-show"></i></button>
                    </div>
                    <div class="strength" id="strength" aria-hidden="true">
                        <div class="strength-bars"><span></span><span></span><span></span><span></span></div>
                        <span class="strength-label" id="strengthLabel"></span>
                    </div>
                    <ul class="checklist" id="pwChecklist">
                        <li data-rule="len"><i class="bx bx-circle"></i>8+ characters</li>
                        <li data-rule="letter"><i class="bx bx-circle"></i>A letter</li>
                        <li data-rule="number"><i class="bx bx-circle"></i>A number</li>
                    </ul>
                    <small class="field-hint" id="hint-password" aria-live="polite"></small>
                </div>

                <div class="field">
                    <label for="password_confirm">Confirm password<span class="req" aria-hidden="true">*</span></label>
                    <div class="inputBox">
                        <i class="bx bx-lock-alt"></i>
                        <input type="password" id="password_confirm" name="password_confirm" class="has-toggle"
                               placeholder="Re-enter your password" autocomplete="new-password"
                               aria-describedby="hint-password_confirm" required>
                        <button type="button" class="toggle-pass" data-target="password_confirm"
                                aria-label="Show password" aria-pressed="false"><i class="bx bx-show"></i></button>
                    </div>
                    <small class="field-hint" id="hint-password_confirm" aria-live="polite"></small>
                </div>

                <button type="submit" class="btn-login" id="regBtn">
                    <span class="btn-spin" aria-hidden="true"></span>
                    <span id="btnText">Create account</span>
                </button>

                <div class="secure-note"><i class="bx bx-lock-alt"></i>Your ID is used only to verify your identity for book rentals.</div>

                <div class="alt-link">Already have an account? <a href="login.php">Log in</a></div>

                <div class="card-help">
                    Need help signing up?
                    <a href="mailto:<?= htmlspecialchars($shopEmail) ?>">Contact the shop</a>
                </div>
            </form>
        </div>
    </main>

    <footer class="site-footer">
        <span><i class="bx bx-time-five"></i><?= htmlspecialchars($shopHours) ?></span>
        <span><i class="bx bx-envelope"></i><a href="mailto:<?= htmlspecialchars($shopEmail) ?>"><?= htmlspecialchars($shopEmail) ?></a></span>
        <span>&copy; <?= date('Y') ?> Inkwell</span>
    </footer>

    <script>
    (function () {
        var form = document.getElementById('regForm');
        var pass = document.getElementById('password');
        var conf = document.getElementById('password_confirm');

        /* ---------- Hints under fields ---------- */
        // type: 'error' | 'ok' | 'warn'. Empty message falls back to the field's helper text.
        function setHint(name, msg, type) {
            var el = document.getElementById(name);
            var hint = document.getElementById('hint-' + name);
            var box = el.closest('.inputBox, .dropzone');
            var bad = type === 'error' && !!msg;
            if (box) box.classList.toggle('invalid', bad);
            el.setAttribute('aria-invalid', bad ? 'true' : 'false');
            if (!hint) return;
            var help = hint.getAttribute('data-help') || '';
            hint.textContent = msg || help;
            hint.className = 'field-hint' + (msg ? ' is-' + type : (help ? ' is-help' : ''));
        }

        var rules = {
            first_name: function (v) { return v.trim() ? '' : 'Enter your first name.'; },
            last_name:  function (v) { return v.trim() ? '' : 'Enter your surname.'; },
            contact:    function (v) { return /^[0-9+\-\s]{7,15}$/.test(v.trim()) ? '' : 'Enter a valid number, e.g. 0917 123 4567.'; },
            email:      function (v) { return !v.trim() || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim()) ? '' : 'Enter a valid email, or leave it blank.'; },
            address:    function (v) { return v.trim() ? '' : 'Enter your address.'; },
            id_type:    function (v) { return v ? '' : 'Select the type of ID you will upload.'; },
            username:   function (v) { return /^[A-Za-z0-9_]{4,30}$/.test(v.trim()) ? '' : 'Use 4–30 letters, numbers or underscores.'; },
            password:   function (v) { return (v.length >= 8 && /[A-Za-z]/.test(v) && /\d/.test(v)) ? '' : 'Use at least 8 characters with letters and numbers.'; }
        };

        function check(name) {
            var msg = rules[name](document.getElementById(name).value);
            setHint(name, msg, 'error');
            return !msg;
        }
        function checkConfirm() {
            var v = conf.value, msg = '';
            if (!v) msg = 'Please re-enter your password.';
            else if (v !== pass.value) msg = 'Passwords don’t match.';
            if (msg) setHint('password_confirm', msg, 'error');
            else setHint('password_confirm', 'Passwords match.', 'ok');
            return !msg;
        }

        Object.keys(rules).forEach(function (name) {
            var el = document.getElementById(name);
            el.addEventListener('blur', function () { check(name); });
            el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', function () {
                if (el.getAttribute('aria-invalid') === 'true' || el.tagName === 'SELECT') check(name);
            });
        });

        conf.addEventListener('blur', checkConfirm);
        conf.addEventListener('input', function () {
            if (conf.value && conf.value === pass.value) setHint('password_confirm', 'Passwords match.', 'ok');
            else if (conf.getAttribute('aria-invalid') === 'true') checkConfirm();
            else setHint('password_confirm', '', 'error');
        });

        /* ---------- Password strength + checklist ---------- */
        var strength = document.getElementById('strength');
        var strengthLabel = document.getElementById('strengthLabel');
        var items = document.querySelectorAll('#pwChecklist li');
        var labels = ['', 'Weak', 'Fair', 'Good', 'Strong'];

        function updateStrength() {
            var v = pass.value;
            var met = {
                len: v.length >= 8,
                letter: /[A-Za-z]/.test(v),
                number: /\d/.test(v)
            };
            Array.prototype.forEach.call(items, function (li) {
                var ok = met[li.getAttribute('data-rule')];
                li.classList.toggle('met', ok);
                li.querySelector('i').className = ok ? 'bx bx-check-circle' : 'bx bx-circle';
            });
            var s = 0;
            if (v) {
                if (met.len) s++;
                if (met.letter && met.number) s++;
                if (v.length >= 12) s++;
                if (/[^A-Za-z0-9]/.test(v) || (/[a-z]/.test(v) && /[A-Z]/.test(v))) s++;
                if (s === 0) s = 1;
            }
            strength.className = 'strength' + (s ? ' s' + s : '');
            strengthLabel.textContent = labels[s];
        }
        pass.addEventListener('input', function () {
            updateStrength();
            if (pass.getAttribute('aria-invalid') === 'true') check('password');
            if (conf.value) { if (conf.value === pass.value) setHint('password_confirm', 'Passwords match.', 'ok'); else checkConfirm(); }
        });
        updateStrength();

        /* ---------- Show / hide password ---------- */
        Array.prototype.forEach.call(document.querySelectorAll('.toggle-pass'), function (tog) {
            tog.addEventListener('click', function () {
                var input = document.getElementById(tog.getAttribute('data-target'));
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                tog.querySelector('i').className = show ? 'bx bx-hide' : 'bx bx-show';
                tog.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                tog.setAttribute('aria-pressed', show ? 'true' : 'false');
                input.focus();
            });
        });

        /* ---------- ID upload ---------- */
        var MAX = 5 * 1024 * 1024, EXT = ['jpg', 'jpeg', 'png', 'pdf'];
        var fileInput = document.getElementById('valid_id');
        var zone = document.getElementById('dropzone');
        var chip = document.getElementById('fileChip');
        var thumb = document.getElementById('chipThumb');
        var chipName = document.getElementById('chipName');
        var chipSize = document.getElementById('chipSize');
        var dzBtn = document.getElementById('dzBtn');
        var thumbUrl = null;

        function fmtSize(b) {
            return b < 1048576 ? Math.max(1, Math.round(b / 1024)) + ' KB' : (b / 1048576).toFixed(1) + ' MB';
        }
        function fileProblem(f) {
            if (!f) return 'Please upload a photo of your valid ID.';
            var ext = f.name.split('.').pop().toLowerCase();
            if (EXT.indexOf(ext) < 0) return 'ID must be a JPG, PNG or PDF file.';
            if (f.size > MAX) return 'That file is ' + fmtSize(f.size) + '. The limit is 5 MB.';
            return '';
        }
        function checkFile() {
            var msg = fileProblem(fileInput.files[0]);
            setHint('valid_id', msg, 'error');
            return !msg;
        }
        function resetChip() {
            if (thumbUrl) { URL.revokeObjectURL(thumbUrl); thumbUrl = null; }
            chip.hidden = true;
            zone.classList.remove('has-file');
            dzBtn.textContent = 'Browse';
        }
        function onFile() {
            var f = fileInput.files[0];
            resetChip();
            if (!f) return;
            var msg = fileProblem(f);
            if (msg) { fileInput.value = ''; setHint('valid_id', msg, 'error'); return; }
            setHint('valid_id', '', 'error');
            chipName.textContent = f.name;
            chipSize.textContent = fmtSize(f.size);
            thumb.innerHTML = '';
            if (/^image\//.test(f.type)) {
                thumbUrl = URL.createObjectURL(f);
                var img = new Image();
                img.alt = 'Preview of your ID';
                img.src = thumbUrl;
                thumb.appendChild(img);
            } else {
                thumb.innerHTML = '<i class="bx bxs-file-pdf"></i>';
            }
            chip.hidden = false;
            zone.classList.add('has-file');
            dzBtn.textContent = 'Change';
        }
        fileInput.addEventListener('change', onFile);
        document.getElementById('chipRemove').addEventListener('click', function () {
            fileInput.value = '';
            onFile();
            fileInput.focus();
        });
        ['dragenter', 'dragover'].forEach(function (ev) {
            zone.addEventListener(ev, function () { zone.classList.add('drag'); });
        });
        ['dragleave', 'drop'].forEach(function (ev) {
            zone.addEventListener(ev, function () { zone.classList.remove('drag'); });
        });

        // Tell them which ID to photograph
        var dzTitle = document.getElementById('dzTitle');
        document.getElementById('id_type').addEventListener('change', function () {
            dzTitle.textContent = this.value
                ? 'Upload a clear photo of your ' + this.value
                : 'Upload a clear photo of your valid ID';
        });

        /* ---------- Submit ---------- */
        var btn = document.getElementById('regBtn');
        var btnText = document.getElementById('btnText');

        form.addEventListener('submit', function (e) {
            var first = null;
            ['first_name', 'last_name', 'contact', 'address', 'id_type', 'valid_id', 'username', 'password', 'password_confirm']
                .forEach(function (n) {
                    var ok = n === 'valid_id' ? checkFile() : (n === 'password_confirm' ? checkConfirm() : check(n));
                    if (!ok && !first) first = document.getElementById(n);
                });
            if (first) { e.preventDefault(); first.focus(); return; }
            btn.classList.add('loading');
            btn.disabled = true;
            btnText.textContent = 'Creating your account…';
        });
        window.addEventListener('pageshow', function () {
            btn.classList.remove('loading');
            btn.disabled = false;
            btnText.textContent = 'Create account';
        });
    })();
    </script>

</body>
</html>