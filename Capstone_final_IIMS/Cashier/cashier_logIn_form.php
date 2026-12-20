<?php
require_once __DIR__ . '/../database_connection.php';
session_start();

$redirectSelf = basename($_SERVER['PHP_SELF']);

// Handle logout cleanly if ?logout=1 is visited
if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
    header('Location: /Capstone_final_IIMS/');
    exit;
}

$error = $_SESSION['cashier_login_error'] ?? '';
unset($_SESSION['cashier_login_error']);

/**
 * Verify hashed (password_hash) or legacy plain-text passwords safely.
 */
function verifyStoredPassword(string $inputPass, string $storedPass): bool
{
    if ($storedPass === '') {
        return false;
    }

    if (password_verify($inputPass, $storedPass)) {
        return true;
    }

    return strlen($inputPass) === strlen($storedPass) && hash_equals($storedPass, $inputPass);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $gmail = trim((string) ($_POST['cashier_gmail'] ?? ''));
    $pass  = (string) ($_POST['cashier_password'] ?? '');

    if ($gmail === '' || $pass === '') {
        $_SESSION['cashier_login_error'] = 'Please enter both your Gmail address and password.';
        header("Location: {$redirectSelf}");
        exit;
    }

    try {
        $pdo = getDatabaseConnection();

        $stmt = $pdo->prepare(
            "SELECT cashier_id,
                    admin_id,
                    cashier_name,
                    cashier_gmail,
                    cashier_password,
                    status
             FROM user_cashier
             WHERE LOWER(TRIM(cashier_gmail)) = LOWER(:gmail)
             LIMIT 1"
        );
        $stmt->execute([':gmail' => $gmail]);
        $cashier = $stmt->fetch();

        $storedPass = (string) ($cashier['cashier_password'] ?? '');
        if (!$cashier || !verifyStoredPassword($pass, $storedPass)) {
            $_SESSION['cashier_login_error'] = 'Invalid Gmail address or password.';
            header("Location: {$redirectSelf}");
            exit;
        }

        $status = strtolower(trim((string) ($cashier['status'] ?? 'pending')));
        if ($status !== 'activated' && $status !== 'active') {
            $_SESSION['cashier_login_error'] = 'Your cashier account status is currently pending. It needs to be activated by the Store Admin before you can log in.';
            header("Location: {$redirectSelf}");
            exit;
        }

        session_regenerate_id(true);
        $_SESSION['role'] = 'cashier';
        $_SESSION['user_id'] = (int) $cashier['cashier_id'];
        $_SESSION['user_name'] = (string) $cashier['cashier_name'];
        $_SESSION['cashier_id'] = (int) $cashier['cashier_id'];
        $_SESSION['cashier_name'] = (string) $cashier['cashier_name'];
        $_SESSION['admin_id'] = (int) $cashier['admin_id'];
        $_SESSION['cashier_status'] = (string) $cashier['status'];

        header('Location: /Capstone_final_IIMS/Cashier/Dashboard/index.php');
        exit;
    } catch (PDOException $e) {
        $_SESSION['cashier_login_error'] = 'Database connection failed: ' . $e->getMessage();
        header("Location: {$redirectSelf}");
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cashier LogIn Form</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Cashier/CSS/cashier_login_form.css">
</head>
<body>
    <main>
        <h1>Cashier Log In Form</h1>
        <p>Sign in with your cashier credentials</p>

        <?php if ($error !== ''): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <form action="<?= htmlspecialchars($redirectSelf, ENT_QUOTES, 'UTF-8') ?>" method="POST">
            <div>
                <label for="cashier_gmail">Gmail Address</label>
                <input
                    type="email"
                    id="cashier_gmail"
                    name="cashier_gmail"
                    placeholder="cashier@gmail.com"
                    required
                    autocomplete="email"
                >
            </div>

            <div>
                <label for="cashier_password">Password</label>
                <input
                    type="password"
                    id="cashier_password"
                    name="cashier_password"
                    placeholder="••••••••"
                    required
                    autocomplete="current-password"
                >
            </div>

            <button type="submit">Log In</button>
        </form>

        <div>
            <a href="/Capstone_final_IIMS/"><button type="button">Home</button></a>
        </div>
    </main>
</body>
</html>