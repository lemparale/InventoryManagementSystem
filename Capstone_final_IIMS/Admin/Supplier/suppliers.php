<?php
require_once __DIR__ . '/../../database_connection.php';
session_start();
require_once __DIR__ . '/../../session_auth.php';
requireAuthenticatedRole('admin');

$error = $_SESSION['sup_error'] ?? '';
$success = $_SESSION['sup_success'] ?? '';
unset($_SESSION['sup_error'], $_SESSION['sup_success']);

$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;
$storeName = $_SESSION['admin_store_name'] ?? '';
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$suppliers = [];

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
        $actionType = $_POST['action'] ?? 'add';
        $redirectUrl = basename($_SERVER['PHP_SELF']) . ($searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '');

        if ($actionType === 'delete') {
            $deleteSupplierId = (int) ($_POST['delete_supplier_id'] ?? 0);
            if ($deleteSupplierId <= 0) {
                $_SESSION['sup_error'] = 'Invalid supplier ID for deletion.';
            } else {
                $deleteStmt = $pdo->prepare(
                    "DELETE FROM supplier
                     WHERE supplier_id = :supplier_id AND user_admin_id = :user_admin_id"
                );
                $deleteStmt->execute([
                    ':supplier_id'   => $deleteSupplierId,
                    ':user_admin_id' => (int) $adminId,
                ]);

                if ($deleteStmt->rowCount() > 0) {
                    $_SESSION['sup_success'] = 'Supplier deleted successfully.';
                } else {
                    $_SESSION['sup_error'] = 'Supplier not found or already deleted.';
                }
            }
        } else {
            $supplierName        = trim($_POST['supplier_name'] ?? '');
            $supplierGmail       = trim($_POST['supplier_gmail'] ?? '');
            $supplierNumber      = trim($_POST['supplier_number'] ?? '');
            $supplierCompanyName = trim($_POST['supplier_company_name'] ?? '');
            $supplierAddress     = trim($_POST['supplier_address'] ?? '');

            if (
                $supplierName === '' ||
                $supplierGmail === '' ||
                $supplierNumber === '' ||
                $supplierCompanyName === '' ||
                $supplierAddress === ''
            ) {
                $_SESSION['sup_error'] = 'Please fill in all required supplier fields.';
            } else {
                $insertStmt = $pdo->prepare(
                    "INSERT INTO supplier (
                        user_admin_id,
                        supplier_name,
                        supplier_gmail,
                        supplier_number,
                        supplier_company_name,
                        supplier_address
                    ) VALUES (
                        :user_admin_id,
                        :supplier_name,
                        :supplier_gmail,
                        :supplier_number,
                        :supplier_company_name,
                        :supplier_address
                    )"
                );

                $insertStmt->execute([
                    ':user_admin_id'         => (int) $adminId,
                    ':supplier_name'         => $supplierName,
                    ':supplier_gmail'        => $supplierGmail,
                    ':supplier_number'       => $supplierNumber,
                    ':supplier_company_name' => $supplierCompanyName,
                    ':supplier_address'      => $supplierAddress,
                ]);

                $_SESSION['sup_success'] = 'Supplier added successfully.';
            }
        }

        // Redirect via GET so refreshing never re-runs the POST action
        header("Location: {$redirectUrl}");
        exit;
    }

    // Fetch suppliers scoped to this admin in alphabetical order by supplier_name
    if ($searchQuery !== '') {
        $like = '%' . $searchQuery . '%';
        $listStmt = $pdo->prepare(
            "SELECT supplier_id,
                    user_admin_id,
                    supplier_name,
                    supplier_gmail,
                    supplier_number,
                    supplier_company_name,
                    supplier_address,
                    created_at
             FROM supplier
             WHERE user_admin_id = :user_admin_id
               AND (
                   supplier_name ILIKE :q_name
                   OR supplier_company_name ILIKE :q_company
                   OR supplier_gmail ILIKE :q_gmail
                   OR supplier_number ILIKE :q_number
                   OR supplier_address ILIKE :q_address
               )
             ORDER BY LOWER(supplier_name) ASC, supplier_id ASC"
        );
        $listStmt->execute([
            ':user_admin_id' => (int) $adminId,
            ':q_name'        => $like,
            ':q_company'     => $like,
            ':q_gmail'       => $like,
            ':q_number'      => $like,
            ':q_address'     => $like,
        ]);
    } else {
        $listStmt = $pdo->prepare(
            "SELECT supplier_id,
                    user_admin_id,
                    supplier_name,
                    supplier_gmail,
                    supplier_number,
                    supplier_company_name,
                    supplier_address,
                    created_at
             FROM supplier
             WHERE user_admin_id = :user_admin_id
             ORDER BY LOWER(supplier_name) ASC, supplier_id ASC"
        );
        $listStmt->execute([':user_admin_id' => (int) $adminId]);
    }
    $suppliers = $listStmt->fetchAll();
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
    <title>Admin Supplier Management</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Supplier/CSS/suppliers.css">
</head>
<body>
    <div class="side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Dashboard/index.php">Dashboard</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/add_product.php">Products</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Employee/add_cashier.php">Cashiers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/abc_analysis.php">ABC Analysis</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php">Forecasting</a></li>
                <li><a href="suppliers.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1>Suppliers Management</h1>

        <?php if ($error): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if ($success): ?>
            <p style="color: green;"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <div class="add_supplier">
            <h1>Add Supplier</h1>
            <form action="<?= $formActionWithSearch ?>" method="POST">
                <input type="hidden" name="action" value="add">

                <div>
                    <label for="supplier_name">Supplier Name *</label>
                    <input
                        type="text"
                        id="supplier_name"
                        name="supplier_name"
                        placeholder="Enter supplier name"
                        required
                    >
                </div>

                <div>
                    <label for="supplier_gmail">Supplier Gmail *</label>
                    <input
                        type="email"
                        id="supplier_gmail"
                        name="supplier_gmail"
                        placeholder="supplier@gmail.com"
                        required
                    >
                </div>

                <div>
                    <label for="supplier_number">Supplier Number *</label>
                    <input
                        type="text"
                        id="supplier_number"
                        name="supplier_number"
                        placeholder="09XXXXXXXXX"
                        required
                    >
                </div>

                <div>
                    <label for="supplier_company_name">Company Name *</label>
                    <input
                        type="text"
                        id="supplier_company_name"
                        name="supplier_company_name"
                        placeholder="Enter company name"
                        required
                    >
                </div>

                <div>
                    <label for="supplier_address">Address *</label>
                    <textarea
                        id="supplier_address"
                        name="supplier_address"
                        placeholder="Enter supplier address"
                        required
                    ></textarea>
                </div>

                <button type="submit">Add Supplier</button>
            </form>
        </div>

        <div class="supplier_list">
            <h1>Supplier List</h1>

            <form method="GET" action="suppliers.php" class="search-form">
                <input
                    type="text"
                    name="q"
                    value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="Search supplier name, company, gmail, number, or address..."
                >
                <button type="submit">Search</button>
                <?php if ($searchQuery !== ''): ?>
                    <a href="suppliers.php">Reset</a>
                <?php endif; ?>
            </form>

            <?php if (empty($suppliers)): ?>
                <p>No suppliers found.</p>
            <?php else: ?>
                <table border="1" cellpadding="6" cellspacing="0">
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Supplier Name</th>
                            <th>Company Name</th>
                            <th>Gmail</th>
                            <th>Number</th>
                            <th>Address</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($suppliers as $index => $row): ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><?= htmlspecialchars($row['supplier_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['supplier_company_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['supplier_gmail'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['supplier_number'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['supplier_address'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <a href="update_supplier.php?id=<?= urlencode((string) $row['supplier_id']) ?>">Update</a>
                                    <form action="<?= $formActionWithSearch ?>" method="POST" style="display:inline;" onsubmit="return confirm('Delete this supplier?');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="delete_supplier_id" value="<?= htmlspecialchars((string) $row['supplier_id'], ENT_QUOTES, 'UTF-8') ?>">
                                        <button type="submit">Delete</button>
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