<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = $_SESSION['cashier_error'] ?? '';
$success = $_SESSION['cashier_success'] ?? '';
unset($_SESSION['cashier_error'], $_SESSION['cashier_success']);

$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;
$storeName = $_SESSION['admin_store_name'] ?? '';
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$cashiers = [];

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

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? 'add';

        if ($action === 'set_status') {
            $targetCashierId = (int) ($_POST['cashier_id'] ?? 0);
            $newStatus = $_POST['new_status'] ?? '';
            $allowedStatuses = ['pending', 'activated'];

            if ($targetCashierId > 0 && in_array($newStatus, $allowedStatuses, true)) {
                $statusStmt = $pdo->prepare(
                    "UPDATE user_cashier
                     SET status = :status
                     WHERE cashier_id = :cashier_id AND admin_id = :admin_id"
                );
                $statusStmt->execute([
                    ':status'     => $newStatus,
                    ':cashier_id' => $targetCashierId,
                    ':admin_id'   => (int) $adminId,
                ]);

                if ($statusStmt->rowCount() > 0) {
                    $_SESSION['cashier_success'] = "Cashier #{$targetCashierId} status updated to {$newStatus}.";
                } else {
                    $_SESSION['cashier_error'] = 'Cashier account not found.';
                }
            } else {
                $_SESSION['cashier_error'] = 'Invalid status request.';
            }
        } else {
            $cashierName     = trim($_POST['cashier_name'] ?? '');
            $cashierGmail    = trim($_POST['cashier_gmail'] ?? '');
            $cashierPassword = (string) ($_POST['cashier_password'] ?? '');

            if ($cashierName === '' || $cashierGmail === '' || $cashierPassword === '') {
                $_SESSION['cashier_error'] = 'Please fill in all required cashier fields.';
            } else {
                // Check if gmail already exists in user_cashier
                $dupStmt = $pdo->prepare(
                    "SELECT cashier_id FROM user_cashier WHERE cashier_gmail = :cashier_gmail LIMIT 1"
                );
                $dupStmt->execute([':cashier_gmail' => $cashierGmail]);

                if ($dupStmt->fetch()) {
                    $_SESSION['cashier_error'] = 'A cashier account with that Gmail already exists.';
                } else {
                    $insertStmt = $pdo->prepare(
                        "INSERT INTO user_cashier (
                            admin_id,
                            cashier_name,
                            cashier_gmail,
                            cashier_password,
                            status
                        ) VALUES (
                            :admin_id,
                            :cashier_name,
                            :cashier_gmail,
                            :cashier_password,
                            'pending'
                        )"
                    );

                    $insertStmt->execute([
                        ':admin_id'         => (int) $adminId,
                        ':cashier_name'     => $cashierName,
                        ':cashier_gmail'    => $cashierGmail,
                        ':cashier_password' => $cashierPassword,
                    ]);

                    $_SESSION['cashier_success'] = 'Cashier added successfully.';
                }
            }
        }

        // Redirect via GET so refreshing never re-runs POST add/status update
        $redirectUrl = basename($_SERVER['PHP_SELF']) . ($searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '');
        header("Location: {$redirectUrl}");
        exit;
    }

    // Fetch cashiers scoped to this admin in alphabetical order by cashier_name
    if ($searchQuery !== '') {
        $like = '%' . $searchQuery . '%';
        $listStmt = $pdo->prepare(
            "SELECT cashier_id,
                    admin_id,
                    cashier_name,
                    cashier_gmail,
                    cashier_password,
                    status
             FROM user_cashier
             WHERE admin_id = :admin_id
               AND (
                   cashier_name ILIKE :q_name
                   OR cashier_gmail ILIKE :q_gmail
                   OR status ILIKE :q_status
               )
             ORDER BY LOWER(cashier_name) ASC, cashier_id ASC"
        );
        $listStmt->execute([
            ':admin_id' => (int) $adminId,
            ':q_name'   => $like,
            ':q_gmail'  => $like,
            ':q_status' => $like,
        ]);
    } else {
        $listStmt = $pdo->prepare(
            "SELECT cashier_id,
                    admin_id,
                    cashier_name,
                    cashier_gmail,
                    cashier_password,
                    status
             FROM user_cashier
             WHERE admin_id = :admin_id
             ORDER BY LOWER(cashier_name) ASC, cashier_id ASC"
        );
        $listStmt->execute([':admin_id' => (int) $adminId]);
    }
    $cashiers = $listStmt->fetchAll();
} catch (PDOException $e) {
    $error = 'Database error: ' . $e->getMessage();
}

if ($storeName === '') {
    $storeName = 'Store Name';
}

$formActionWithSearch = htmlspecialchars(basename($_SERVER['PHP_SELF']), ENT_QUOTES, 'UTF-8')
    . ($searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Cashier Managemant</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/Employee/CSS/add_cashier.css">
</head>
<body>
    <div class="side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Dashboard/index.php">Dashboard</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/add_product.php">Products</a></li>
                <li><a href="add_cashier.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Cashiers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/abc_analysis.php">ABC Analysis</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php">Forecasting</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php"> Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <?php if ($error): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if ($success): ?>
            <p style="color: green;"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <div class="add_cashier">
            <h1>Add Cashier</h1>
            <form action="<?= $formActionWithSearch ?>" method="POST">
                <input type="hidden" name="action" value="add">

                <div>
                    <label for="cashier_name">Cashier Name *</label>
                    <input
                        type="text"
                        id="cashier_name"
                        name="cashier_name"
                        placeholder="Enter cashier name"
                        required
                    >
                </div>

                <div>
                    <label for="cashier_gmail">Cashier Gmail *</label>
                    <input
                        type="email"
                        id="cashier_gmail"
                        name="cashier_gmail"
                        placeholder="cashier@gmail.com"
                        required
                    >
                </div>

                <div>
                    <label for="cashier_password">Password *</label>
                    <input
                        type="text"
                        id="cashier_password"
                        name="cashier_password"
                        placeholder="Enter password"
                        required
                    >
                </div>

                <button type="submit">Add Cashier</button>
            </form>
        </div>

        <div class="cashier_list">
            <h1>Cashier List</h1>

            <form method="GET" action="add_cashier.php" class="search-form">
                <input
                    type="text"
                    name="q"
                    value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="Search cashier name, gmail, or status..."
                >
                <button type="submit">Search</button>
                <?php if ($searchQuery !== ''): ?>
                    <a href="add_cashier.php">Reset</a>
                <?php endif; ?>
            </form>

            <?php if (empty($cashiers)): ?>
                <p>No cashiers found.</p>
            <?php else: ?>
                <table border="1" cellpadding="6" cellspacing="0">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Cashier Name</th>
                            <th>Gmail</th>
                            <th>Password</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cashiers as $index => $row): ?>
                            <?php $currentStatus = strtolower(trim((string) ($row['status'] ?? 'pending'))); ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><?= htmlspecialchars($row['cashier_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['cashier_gmail'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['cashier_password'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($currentStatus, ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <form
                                        action="<?= $formActionWithSearch ?>"
                                        method="POST"
                                        style="display:inline;"
                                    >
                                        <input type="hidden" name="action" value="set_status">
                                        <input type="hidden" name="cashier_id" value="<?= htmlspecialchars((string) $row['cashier_id'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input
                                            type="hidden"
                                            name="new_status"
                                            value="<?= $currentStatus === 'activated' ? 'pending' : 'activated' ?>"
                                        >
                                        <button type="submit">
                                            <?= $currentStatus === 'activated' ? 'Set Pending' : 'Set Activate' ?>
                                        </button>
                                    </form>
                                    |
                                    <a href="update.php?id=<?= urlencode((string) $row['cashier_id']) ?>">Update</a>
                                    |
                                    <a href="cashier_transaction_history.php?cashier_id=<?= urlencode((string) $row['cashier_id']) ?>">View History</a>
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