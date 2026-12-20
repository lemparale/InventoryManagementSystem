<?php
require_once __DIR__ . '/../database_connection.php';
session_start();

$error = $_SESSION['reg_error'] ?? '';
$success = $_SESSION['reg_success'] ?? '';
unset($_SESSION['reg_error'], $_SESSION['reg_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $storeName = trim($_POST['admin_store_name'] ?? '');
    $adminName = trim($_POST['admin_name'] ?? '');
    $gmail     = trim($_POST['admin_gmail'] ?? '');
    $pass      = $_POST['admin_password'] ?? '';

    try {
        $pdo = getDatabaseConnection();

        // Check if Gmail is already registered
        $checkStmt = $pdo->prepare(
            "SELECT admin_id FROM user_admin WHERE admin_gmail = :gmail LIMIT 1"
        );
        $checkStmt->execute([':gmail' => $gmail]);

        if ($checkStmt->fetch()) {
            $_SESSION['reg_error'] = 'An admin account with this Gmail address already exists.';
        } else {
            // status is explicitly set to 'pending' and password is stored without hashing
            $insertStmt = $pdo->prepare(
                "INSERT INTO user_admin (
                    admin_store_name,
                    admin_name,
                    admin_gmail,
                    admin_password,
                    status
                ) VALUES (
                    :admin_store_name,
                    :admin_name,
                    :admin_gmail,
                    :admin_password,
                    'pending'
                )"
            );

            $insertStmt->execute([
                ':admin_store_name' => $storeName,
                ':admin_name'       => $adminName,
                ':admin_gmail'      => $gmail,
                ':admin_password'   => $pass,
            ]);

            $_SESSION['reg_success'] = 'Registration submitted. Your account status is set to pending.';
        }
    } catch (PDOException $e) {
        $_SESSION['reg_error'] = 'Database error: ' . $e->getMessage();
    }

    // Redirect via GET so refreshing never re-runs the POST insert
    $redirectUrl = htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES, 'UTF-8');
    header("Location: {$redirectUrl}");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Registration Form</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/CSS/admin_registration_form.css">
</head>
<body>
    <main>
        <h1>Admin Registration</h1>
        <p>Create a store administrator account</p>

        <?php if ($error): ?>
            <p style="color: red;"><?= htmlspecialchars($error) ?></p>
        <?php endif; ?>

        <?php if ($success): ?>
            <p style="color: green;"><?= htmlspecialchars($success) ?></p>
        <?php endif; ?>

        <form action="<?= htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES, 'UTF-8') ?>" method="POST">
            <div>
                <label for="admin_store_name">Store Name</label>
                <input
                    type="text"
                    id="admin_store_name"
                    name="admin_store_name"
                    placeholder="Enter store name"
                    required
                >
            </div>

            <div>
                <label for="admin_name">Admin Name</label>
                <input
                    type="text"
                    id="admin_name"
                    name="admin_name"
                    placeholder="Enter full name"
                    required
                    autocomplete="name"
                >
            </div>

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
                    autocomplete="new-password"
                >
            </div>

            <button type="submit">Register</button>
        </form>

        <div>
            <a href="/Capstone_final_IIMS/Admin/admin_LogIn_form.php"><button type="button">Log In</button></a>
        </div>
    </main>
</body>
</html>