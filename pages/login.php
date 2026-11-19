<?php
session_start();
require '../database/connection.php';

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php');
    exit;
}

if (!empty($_SESSION['user'])) {
    header('Location: ' . ($_SESSION['user']['role'] === 'customer'
        ? 'readers/browse.php'
        : '../staff/staffDashboard.php'));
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

            $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")
                ->execute([$user['id']]);

            $_SESSION['user'] = [
                'id'      => (int)$user['id'],
                'name'    => trim($user['first_name'] . ' ' . $user['last_name']),
                'role'    => $user['role'],
                'version' => (int)($user['session_version'] ?? 1),
            ];

            header('Location: ' . ($user['role'] === 'customer'
                ? 'readers/browse.php'
                : '../Staff/staffDashboard.php'));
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
    <title>Login</title>
    <link rel="stylesheet" href="../Styles/login.css">
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
</head>
<body>

    <div class="card">
        <form method="post" action="login.php">
            <h1>Login</h1>
            <p class="desc">A new chapter starts here. Log in to your account.</p>

            <?php if (isset($_GET['registered'])) : ?>
                <div class="form-success">Account created! You can now log in.</div>
            <?php endif; ?>

            <?php if ($error) : ?>
                <div class="form-error"><p><?= htmlspecialchars($error) ?></p></div>
            <?php endif; ?>

            <div class="inputBox">
                <i class="bx bx-user"></i>
                <input type="text" placeholder="Username" name="username" placeholder="Username"
                    value="<?= htmlspecialchars($username) ?>" required>
            </div>
            
            <div class="inputBox">
                <i class="bx bx-lock"></i>
                <input type="password" name="password" placeholder="Password">
            </div>
            <button type="submit">Login</button>
            
            <div class="register-lnk">
                <p>Don't have an account? <a href="#">Register</a></p>
            </div>
        </form>
    </div>

</body>
</html>