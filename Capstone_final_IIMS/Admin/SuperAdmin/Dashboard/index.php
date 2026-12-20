<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('super_admin');

$logoutRedirectUrl = '/Capstone_final_IIMS/';
$selfPage = basename($_SERVER['PHP_SELF']);

// Handle logout cleanly and return to project root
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
    header("Location: {$logoutRedirectUrl}");
    exit;
}

$error = $_SESSION['super_error'] ?? '';
$success = $_SESSION['super_success'] ?? '';
unset($_SESSION['super_error'], $_SESSION['super_success']);

$storeName = $_SESSION['super_admin_name'] ?? $_SESSION['admin_store_name'] ?? 'Super Admin';
$admins = [];

try {
    $pdo = getDatabaseConnection();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';
        $targetAdminId = (int) ($_POST['admin_id'] ?? 0);

        if ($action === 'set_status' && $targetAdminId > 0) {
            $newStatus = $_POST['new_status'] ?? '';
            $allowedStatuses = ['pending', 'activated'];

            if (in_array($newStatus, $allowedStatuses, true)) {
                $updateStmt = $pdo->prepare(
                    "UPDATE user_admin
                     SET status = :status
                     WHERE admin_id = :admin_id"
                );
                $updateStmt->execute([
                    ':status'   => $newStatus,
                    ':admin_id' => $targetAdminId,
                ]);

                if ($updateStmt->rowCount() > 0) {
                    $_SESSION['super_success'] = "Admin #{$targetAdminId} status updated to {$newStatus}.";
                } else {
                    $_SESSION['super_error'] = 'Admin account not found.';
                }
            } else {
                $_SESSION['super_error'] = 'Invalid status value.';
            }
        }

        // Redirect via GET so refreshing never re-runs the POST status update
        header("Location: {$selfPage}");
        exit;
    }

    $listStmt = $pdo->query(
        "SELECT admin_id,
                admin_store_name,
                admin_name,
                admin_gmail,
                status
         FROM user_admin
         ORDER BY admin_id DESC"
    );
    $admins = $listStmt->fetchAll();
} catch (PDOException $e) {
    $error = 'Database error: ' . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Super Admin Dashboard</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/CSS/super_admin_index.css">
</head>
<body>
    <h1>Super Admin Dashboard </h1>

    <div class="side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="<?= htmlspecialchars($selfPage, ENT_QUOTES, 'UTF-8') ?>">Dashboard</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1>Welcome to the Super Admin Dashboard</h1>

        <?php if ($error): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if ($success): ?>
            <p style="color: green;"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <div class="adminlist">
            <h1>Admin List</h1>

            <?php if (empty($admins)): ?>
                <p>No admin accounts found.</p>
            <?php else: ?>
                <table border="1" cellpadding="6" cellspacing="0">
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Store Name</th>
                            <th>Admin Name</th>
                            <th>Gmail</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($admins as $index => $row): ?>
                            <?php $currentStatus = $row['status'] ?? 'pending'; ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><?= htmlspecialchars($row['admin_store_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['admin_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['admin_gmail'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($currentStatus, ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <form
                                        action="<?= htmlspecialchars($selfPage, ENT_QUOTES, 'UTF-8') ?>"
                                        method="POST"
                                        style="display:inline;"
                                    >
                                        <input type="hidden" name="action" value="set_status">
                                        <input type="hidden" name="admin_id" value="<?= htmlspecialchars((string) $row['admin_id'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input
                                            type="hidden"
                                            name="new_status"
                                            value="<?= $currentStatus === 'activated' ? 'pending' : 'activated' ?>"
                                        >
                                        <button type="submit">
                                            <?= $currentStatus === 'activated' ? 'Set Pending' : 'Activate' ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>