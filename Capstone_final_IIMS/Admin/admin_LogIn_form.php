<?php
require_once __DIR__ . '/../database_connection.php';
session_start();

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

$error = $_SESSION['admin_login_error'] ?? '';
unset($_SESSION['admin_login_error']);

$redirectSelf = basename($_SERVER['PHP_SELF']);

/**
 * Verify plain-text or password_hash() values safely.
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
    $gmail = trim((string) ($_POST['admin_gmail'] ?? ''));
    $pass  = (string) ($_POST['admin_password'] ?? '');

    if ($gmail === '' || $pass === '') {
        $_SESSION['admin_login_error'] = 'Please enter both your Gmail address and password.';
        header("Location: {$redirectSelf}");
        exit;
    }

    try {
        $pdo = getDatabaseConnection();

        // Reject cashier accounts if someone tries to sign in through the Admin / Super Admin form
        $cashierCheckStmt = $pdo->prepare(
            "SELECT cashier_id FROM user_cashier WHERE cashier_gmail = :gmail LIMIT 1"
        );
        $cashierCheckStmt->execute([':gmail' => $gmail]);
        if ($cashierCheckStmt->fetch()) {
            $_SESSION['admin_login_error'] = 'Cashier accounts must log in through the Cashier LogIn Form.';
            header("Location: {$redirectSelf}");
            exit;
        }

        // 1. Check user_super_admin table first
        $superStmt = $pdo->prepare(
            "SELECT *
             FROM user_super_admin
             WHERE LOWER(TRIM(COALESCE(super_admin_gmail, ''))) = LOWER(:gmail)
             LIMIT 1"
        );
        $superStmt->execute([':gmail' => $gmail]);
        $superAdmin = $superStmt->fetch();

        if ($superAdmin) {
            $superId = (int) ($superAdmin['super_admin_id'] ?? $superAdmin['id'] ?? $superAdmin['admin_id'] ?? 0);
            $superName = (string) ($superAdmin['super_admin_name'] ?? $superAdmin['name'] ?? $superAdmin['admin_name'] ?? 'Super Admin');
            $superPass = (string) ($superAdmin['super_admin_password'] ?? $superAdmin['password'] ?? $superAdmin['admin_password'] ?? '');

            if (!verifyStoredPassword($pass, $superPass)) {
                $_SESSION['admin_login_error'] = 'Invalid Gmail address or password.';
                header("Location: {$redirectSelf}");
                exit;
            }

            if (isset($superAdmin['status']) && trim((string) $superAdmin['status']) !== '') {
                $superStatus = strtolower(trim((string) $superAdmin['status']));
                if ($superStatus !== 'activated' && $superStatus !== 'active') {
                    $_SESSION['admin_login_error'] = 'Your Super Admin account is not active.';
                    header("Location: {$redirectSelf}");
                    exit;
                }
            }

            session_regenerate_id(true);
            $_SESSION['role'] = 'super_admin';
            $_SESSION['user_id'] = $superId;
            $_SESSION['user_name'] = $superName;
            $_SESSION['super_admin_id'] = $superId;
            $_SESSION['super_admin_name'] = $superName;

            header('Location: /Capstone_final_IIMS/Admin/SuperAdmin/Dashboard/index.php');
            exit;
        }

        // 2. Otherwise check user_admin table
        $stmt = $pdo->prepare(
            "SELECT admin_id,
                    admin_name,
                    admin_gmail,
                    admin_password,
                    admin_store_name,
                    status
             FROM user_admin
             WHERE LOWER(TRIM(admin_gmail)) = LOWER(:gmail)
             LIMIT 1"
        );
        $stmt->execute([':gmail' => $gmail]);
        $admin = $stmt->fetch();

        $storedPass = (string) ($admin['admin_password'] ?? '');
        if (!$admin || !verifyStoredPassword($pass, $storedPass)) {
            $_SESSION['admin_login_error'] = 'Invalid Gmail address or password.';
            header("Location: {$redirectSelf}");
            exit;
        }

        $status = strtolower(trim((string) ($admin['status'] ?? 'pending')));
        $adminIdVal = (int) $admin['admin_id'];

        if ($status !== 'activated') {
            $_SESSION['admin_login_error'] = 'Your store admin account status is currently pending. It needs to be activated by the Super Admin before you can log in.';
            header("Location: {$redirectSelf}");
            exit;
        }

        session_regenerate_id(true);
        $_SESSION['role'] = 'admin';
        $_SESSION['user_id'] = $adminIdVal;
        $_SESSION['user_name'] = (string) $admin['admin_name'];
        $_SESSION['admin_id'] = $adminIdVal;
        $_SESSION['admin_name'] = (string) $admin['admin_name'];
        $_SESSION['admin_store_name'] = (string) ($admin['admin_store_name'] ?? '');
        $_SESSION['admin_status'] = $admin['status'] ?? 'activated';

        header('Location: /Capstone_final_IIMS/Admin/Admin/Dashboard/index.php');
        exit;
    } catch (PDOException $e) {
        $_SESSION['admin_login_error'] = 'Database connection failed: ' . $e->getMessage();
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
    <title>Admin LogIn Form</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/CSS/admin_login_form.css">
</head>
<body>
    <main>
        <h1>Admin Log In Form</h1>
        <p>Sign in with your admin or super admin credentials</p>

        <?php if ($error !== ''): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <form action="<?= htmlspecialchars($redirectSelf, ENT_QUOTES, 'UTF-8') ?>" method="POST">
            <div>
                <label for="admin_gmail">Gmail Address</label>
                <input
                    type="email"
                    id="admin_gmail"
                    name="admin_gmail"
                    placeholder="admin@gmail.com"
                    required
                    autocomplete="email"
                >
            </div>

            <div>
                <label for="admin_password">Password</label>
                <input
                    type="password"
                    id="admin_password"
                    name="admin_password"
                    placeholder="••••••••"
                    required
                    autocomplete="current-password"
                >
            </div>

            <button type="submit">Log In</button>
        </form>

        <div>
            <a href="/Capstone_final_IIMS/"><button type="button">Home</button></a>
            <a href="/Capstone_final_IIMS/Admin/admin_registration_form.php"><button type="button">Registration</button></a>
        </div>
    </main>
</body>
</html>