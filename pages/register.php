<?php
session_start();
require '../database/connection.php';

$errors = [];
$old    = ['first_name' => '','middle_name'=> '', 'last_name' => '', 
            'contact' => '', 'address' => '', 'id_type' => '', 'username' => ''
            ];

$allowedIds = ['National ID (PhilSys)', "Driver's License", 'Passport', 'UMID', 'Postal ID', 'Student ID'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($old as $key => $_) {
        $old[$key] = trim($_POST[$key] ?? '');
    }
    $password = $_POST['password'] ?? '';
    $file     = $_FILES['valid_id'] ?? null;

    // ---------- Validation ----------
    if ($old['first_name'] === '' || $old['last_name'] === '') {
        $errors[] = 'First name and surname are required.';
    }
    if (!preg_match('/^[0-9+\-\s]{7,15}$/', $old['contact'])) {
        $errors[] = 'Enter a valid contact number.';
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
    }

    // ---------- File check ----------
    $ext = '';
    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'Please upload a photo of your valid ID.';
    } else {
        $ext   = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $mime  = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $okMime = ['image/jpeg', 'image/png', 'application/pdf'];

        if ($file['size'] > 5 * 1024 * 1024) {
            $errors[] = 'ID file must be 5MB or smaller.';
        } elseif (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'], true) || !in_array($mime, $okMime, true)) {
            $errors[] = 'ID must be a JPG, PNG, or PDF file.';
        }
    }

    // ---------- Username taken? ----------
    if (!$errors) {
        $check = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $check->execute([$old['username']]);
        if ($check->fetch()) {
            $errors[] = 'That username is already taken.';
        }
    }

    // ---------- Save ----------
    if (!$errors) {
        $dir = __DIR__ . '/../uploads/ids/';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $savedName = bin2hex(random_bytes(16)) . '.' . $ext;   // random name, hindi ang orihinal
        move_uploaded_file($file['tmp_name'], $dir . $savedName);

        try {
            $pdo->beginTransaction();

            $pdo->prepare(
                "INSERT INTO users (username, password_hash, role)
                 VALUES (?, ?, 'customer')"
            )->execute([$old['username'], password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int)$pdo->lastInsertId();

            $pdo->prepare(
                "INSERT INTO customers (user_id, first_name, middle_name, last_name, phone, address, id_type, id_file)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$userId, 
                $old['first_name'], $old['middle_name'] !== '' ? $old['middle_name'] : null, 
                $old['last_name'], $old['contact'], $old['address'], $old['id_type'], $savedName]);

            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            @unlink($dir . $savedName);   // burahin ang na-upload kung pumalya ang database
            throw $e;
        }

        header('Location: login.php?registered=1');
        exit;
    }
}
function selected($a, $b) { return $a === $b ? 'selected' : ''; }
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register</title>
    <link rel="stylesheet" href="../Styles/login.css">
    <link rel="stylesheet" href="../Styles/register.css">
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
</head>
<body>
    <a href="#" class="back-btn">Back to BookStore</a>

    <main class="page">
        <div class="card">
            <form method="post" action="register.php" enctype="multipart/form-data">
                <h1>Register Account</h1>
                <h2 class="desc">A new chapter starts with you.</h2>
                <p>Create your account to reserve books and manage your rentals.</p>

                <?php if ($errors) : ?>
                    <div class="form-error">
                        <?php foreach ($errors as $e) : ?>
                            <p><?= htmlspecialchars($e) ?></p>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="row">
                    <div class="field">
                        <label for="first_name">First Name<span class="req" aria-hidden="true">*</span></label>
                        <input type="text" id="first_name" name="first_name" placeholder="Enter First Name" 
                            value="<?= htmlspecialchars($old['first_name']) ?>" required>
                    </div>
                    <div class="field">
                        <label for="middle_name">Middle Name<span class="optional"></span></label>
                        <input type="text" id="middle_name" name="middle_name" placeholder="Enter Middle Name"
                            value="<?= htmlspecialchars($old['middle_name']) ?>">
                    </div>
                    <div class="field">
                        <label for="last_name">Surname<span class="reg" aria-hidden="true">*</span></label>
                        <input type="text" id="last_name" name="last_name" placeholder="Surname"
                            value="<?= htmlspecialchars($old['last_name']) ?>" required>
                    </div>
                </div>

                <div class="field">
                    <label for="contact">Contact Number<span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="contact" name="contact" placeholder="Enter Contact Number"
                         value="<?= htmlspecialchars($old['contact']) ?>" required>
                </div>

                <div class="field">
                    <label for="address">Address<span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="address" name="address" placeholder="Enter Address" 
                         value="<?= htmlspecialchars($old['address']) ?>" required>
                </div>

                <div class="field">
                    <label for="id_type">ID Type<span class="req" aria-hidden="true">*</span></label>
                    <select id="id_type" name="id_type" required>
                        <option value="" disabled <?= $old['id_type'] === '' ? 'selected' : '' ?> hidden>Select a valid ID type</option>
                        <?php foreach ($allowedIds as $opt) : ?>
                            <option value="<?= htmlspecialchars($opt) ?>" <?= selected($old['id_type'], $opt) ?>>
                                <?= htmlspecialchars($opt) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <span class="label">Valid ID<span class="req" aria-hidden="true">*</span></span>
                    <label class="upload" for="valid_id"><span>Upload a clear photo of your valid ID<small id="fileHint"><br>JPG, PNG, or PDF; Up to 5MB</small></span>
                    <span class="upload-btn">Choose a file</span>
                    <input type="file" id="valid_id" name="valid_id" accept=".jpg, .jpeg, .png, .pdf" required>
                    </label>
                </div>

                <div class="field">
                    <label for="username">Username<span class="req" aria-hidden="true">*</span></label>
                    <input type="text" id="username" name="username" placeholder="Enter Username"
                        value="<?= htmlspecialchars($old['username']) ?>" required>
                </div>

                <div class="field">
                    <label for="password">Password<span class="req" aria-hidden="true">*</span></label>
                    <input type="password" id="password" name="password" placeholder="Enter Password" required>
                </div>
                <p class="hint">Use at least 8 characters with a mix of letters and numbers.</p>
                <p class="privacy">Your ID is used only to verify your identity for book rentals.</p>

                <button type="submit" class="btn">Register</button>
            </form>
        </div>
    </main>
    
    <script>
        document.getElementById('valid_id').addEventListener('change', function () {
            if (this.files[0]) {
                document.getElementById('fileHint').textContent = this.files[0].name;
            }
        });
    </script>

</body>
</html>