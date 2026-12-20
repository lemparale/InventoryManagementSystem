<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = '';
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;
$storeName = $_SESSION['admin_store_name'] ?? '';
$cashierId = (int) ($_GET['id'] ?? $_POST['cashier_id'] ?? 0);

$cashier = [
    'cashier_id'       => $cashierId,
    'cashier_name'     => '',
    'cashier_gmail'    => '',
    'cashier_password' => '',
    'status'           => 'pending',
];

try {
    $pdo = getDatabaseConnection();

    // Fetch admin_store_name if not already stored in session
    if ($storeName === '') {
        $storeStmt = $pdo->prepare(
            "SELECT admin_store_name FROM user_admin WHERE admin_id = :admin_id LIMIT 1"
        );
        $storeStmt->execute([':admin_id' => (int) $adminId]);
        $storeRow = $storeStmt->fetch();
        if ($storeRow) {
            $storeName = $storeRow['admin_store_name'];
            $_SESSION['admin_store_name'] = $storeName;
        }
    }

    if ($cashierId <= 0) {
        $error = 'Invalid cashier ID.';
    } else {
        $selectStmt = $pdo->prepare(
            "SELECT cashier_id, cashier_name, cashier_gmail, cashier_password, status
             FROM user_cashier
             WHERE cashier_id = :cashier_id AND admin_id = :admin_id
             LIMIT 1"
        );
        $selectStmt->execute([
            ':cashier_id' => $cashierId,
            ':admin_id'   => (int) $adminId,
        ]);
        $row = $selectStmt->fetch();

        if (!$row) {
            $error = 'Cashier not found.';
        } else {
            $cashier = $row;

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $cashierName     = trim($_POST['cashier_name'] ?? '');
                $cashierGmail    = trim($_POST['cashier_gmail'] ?? '');
                $cashierPassword = (string) ($_POST['cashier_password'] ?? '');
                $newStatus       = $_POST['status'] ?? 'pending';
                $allowedStatuses = ['pending', 'activated'];

                $cashier['cashier_name']     = $cashierName;
                $cashier['cashier_gmail']    = $cashierGmail;
                $cashier['cashier_password'] = $cashierPassword;
                $cashier['status']           = in_array($newStatus, $allowedStatuses, true) ? $newStatus : 'pending';

                if ($cashierName === '' || $cashierGmail === '' || $cashierPassword === '') {
                    $error = 'Please fill in all required cashier fields.';
                } else {
                    // Check if another cashier already uses this Gmail
                    $dupStmt = $pdo->prepare(
                        "SELECT cashier_id
                         FROM user_cashier
                         WHERE cashier_gmail = :cashier_gmail AND cashier_id <> :cashier_id
                         LIMIT 1"
                    );
                    $dupStmt->execute([
                        ':cashier_gmail' => $cashierGmail,
                        ':cashier_id'    => $cashierId,
                    ]);

                    if ($dupStmt->fetch()) {
                        $error = 'Another cashier account already uses that Gmail address.';
                    } else {
                        $updateStmt = $pdo->prepare(
                            "UPDATE user_cashier
                             SET cashier_name = :cashier_name,
                                 cashier_gmail = :cashier_gmail,
                                 cashier_password = :cashier_password,
                                 status = :status
                             WHERE cashier_id = :cashier_id AND admin_id = :admin_id"
                        );

                        $updateStmt->execute([
                            ':cashier_name'     => $cashierName,
                            ':cashier_gmail'    => $cashierGmail,
                            ':cashier_password' => $cashierPassword,
                            ':status'           => $cashier['status'],
                            ':cashier_id'       => $cashierId,
                            ':admin_id'         => (int) $adminId,
                        ]);

                        $_SESSION['cashier_success'] = 'Cashier updated successfully.';
                        header('Location: add_cashier.php');
                        exit;
                    }
                }
            }
        }
    }
} catch (PDOException $e) {
    $error = 'Database error: ' . $e->getMessage();
}

if ($storeName === '') {
    $storeName = 'Store Name';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Cashier Update Managemant</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/Employee/CSS/update.css">
</head>
<body>
    <div class = "side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Dashboard/index.php">Dashboard</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/add_product.php">Products</a></li>
                <li><a href="add_cashier.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Cashiers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/abc_analysis.php">ABC Analysis</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php">Forecasting</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class = "main">
        <div class = "update_cashier">
            <h1>Update Cashier</h1>

            <?php if ($error): ?>
                <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($cashierId > 0 && $error !== 'Cashier not found.' && $error !== 'Invalid cashier ID.'): ?>
                <form action="update.php?id=<?= urlencode((string) $cashierId) ?>" method="POST">
                    <input type="hidden" name="cashier_id" value="<?= htmlspecialchars((string) $cashierId, ENT_QUOTES, 'UTF-8') ?>">

                    <div>
                        <label for="cashier_name">Cashier Name *</label>
                        <input
                            type="text"
                            id="cashier_name"
                            name="cashier_name"
                            value="<?= htmlspecialchars($cashier['cashier_name'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="cashier_gmail">Cashier Gmail *</label>
                        <input
                            type="email"
                            id="cashier_gmail"
                            name="cashier_gmail"
                            value="<?= htmlspecialchars($cashier['cashier_gmail'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="cashier_password">Password *</label>
                        <input
                            type="text"
                            id="cashier_password"
                            name="cashier_password"
                            value="<?= htmlspecialchars($cashier['cashier_password'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="status">Status *</label>
                        <select id="status" name="status" required>
                            <option value="pending" <?= $cashier['status'] === 'pending' ? 'selected' : '' ?>>pending</option>
                            <option value="activated" <?= $cashier['status'] === 'activated' ? 'selected' : '' ?>>activated</option>
                        </select>
                    </div>

                    <button type="submit">Save Changes</button>
                    <a href="add_cashier.php">Cancel</a>
                </form>
            <?php else: ?>
                <p><a href="add_cashier.php">Back to Cashiers</a></p>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>