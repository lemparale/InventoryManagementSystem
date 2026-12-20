<?php
require_once __DIR__ . '/../../database_connection.php';
session_start();
require_once __DIR__ . '/../../session_auth.php';
requireAuthenticatedRole('admin');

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

$error = '';
$adminId = (int) ($_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1);
$storeName = (string) ($_SESSION['admin_store_name'] ?? '');
$supplierId = (int) ($_GET['id'] ?? $_POST['supplier_id'] ?? 0);

$supplier = [
    'supplier_id'           => $supplierId,
    'supplier_name'         => '',
    'supplier_gmail'        => '',
    'supplier_number'       => '',
    'supplier_company_name' => '',
    'supplier_address'      => '',
];

try {
    $pdo = getDatabaseConnection();

    // Fetch admin_store_name from user_admin if not already stored in session
    if ($storeName === '') {
        $storeStmt = $pdo->prepare(
            "SELECT admin_store_name FROM user_admin WHERE admin_id = :admin_id LIMIT 1"
        );
        $storeStmt->execute([':admin_id' => $adminId]);
        $storeRow = $storeStmt->fetch();
        if ($storeRow) {
            $storeName = (string) $storeRow['admin_store_name'];
            $_SESSION['admin_store_name'] = $storeName;
        }
    }

    if ($supplierId <= 0) {
        $error = 'Invalid supplier ID.';
    } else {
        $selectStmt = $pdo->prepare(
            "SELECT supplier_id,
                    user_admin_id,
                    supplier_name,
                    supplier_gmail,
                    supplier_number,
                    supplier_company_name,
                    supplier_address
             FROM supplier
             WHERE supplier_id = :supplier_id AND user_admin_id = :user_admin_id
             LIMIT 1"
        );
        $selectStmt->execute([
            ':supplier_id'   => $supplierId,
            ':user_admin_id' => $adminId,
        ]);
        $row = $selectStmt->fetch();

        if (!$row) {
            $error = 'Supplier not found.';
        } else {
            $supplier = $row;

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $supplierName        = trim((string) ($_POST['supplier_name'] ?? ''));
                $supplierGmail       = trim((string) ($_POST['supplier_gmail'] ?? ''));
                $supplierNumber      = trim((string) ($_POST['supplier_number'] ?? ''));
                $supplierCompanyName = trim((string) ($_POST['supplier_company_name'] ?? ''));
                $supplierAddress     = trim((string) ($_POST['supplier_address'] ?? ''));

                $supplier['supplier_name']         = $supplierName;
                $supplier['supplier_gmail']        = $supplierGmail;
                $supplier['supplier_number']       = $supplierNumber;
                $supplier['supplier_company_name'] = $supplierCompanyName;
                $supplier['supplier_address']      = $supplierAddress;

                if (
                    $supplierName === '' ||
                    $supplierGmail === '' ||
                    $supplierNumber === '' ||
                    $supplierCompanyName === '' ||
                    $supplierAddress === ''
                ) {
                    $error = 'Please fill in all required supplier fields.';
                } elseif (!filter_var($supplierGmail, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Please enter a valid Gmail address.';
                } else {
                    $updateStmt = $pdo->prepare(
                        "UPDATE supplier
                         SET supplier_name = :supplier_name,
                             supplier_gmail = :supplier_gmail,
                             supplier_number = :supplier_number,
                             supplier_company_name = :supplier_company_name,
                             supplier_address = :supplier_address
                         WHERE supplier_id = :supplier_id AND user_admin_id = :user_admin_id"
                    );

                    $updateStmt->execute([
                        ':supplier_name'         => $supplierName,
                        ':supplier_gmail'        => $supplierGmail,
                        ':supplier_number'       => $supplierNumber,
                        ':supplier_company_name' => $supplierCompanyName,
                        ':supplier_address'      => $supplierAddress,
                        ':supplier_id'           => $supplierId,
                        ':user_admin_id'         => $adminId,
                    ]);

                    $_SESSION['sup_success'] = 'Supplier updated successfully.';
                    header('Location: suppliers.php');
                    exit;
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
    <title>Admin Update Suppliers</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Supplier/CSS/update_supplier.css">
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
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1>Suppliers Management</h1>

        <div class="update_supplier">
            <h2>Update Supplier</h2>

            <?php if ($error !== ''): ?>
                <p class="error-msg"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($supplierId > 0 && $error !== 'Supplier not found.' && $error !== 'Invalid supplier ID.'): ?>
                <form action="update_supplier.php?id=<?= urlencode((string) $supplierId) ?>" method="POST">
                    <input type="hidden" name="supplier_id" value="<?= htmlspecialchars((string) $supplierId, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="form-group">
                        <label for="supplier_name">Supplier Name *</label>
                        <input
                            type="text"
                            id="supplier_name"
                            name="supplier_name"
                            value="<?= htmlspecialchars((string) $supplier['supplier_name'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="supplier_gmail">Supplier Gmail *</label>
                        <input
                            type="email"
                            id="supplier_gmail"
                            name="supplier_gmail"
                            value="<?= htmlspecialchars((string) $supplier['supplier_gmail'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="supplier_number">Supplier Number *</label>
                        <input
                            type="text"
                            id="supplier_number"
                            name="supplier_number"
                            value="<?= htmlspecialchars((string) $supplier['supplier_number'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="supplier_company_name">Company Name *</label>
                        <input
                            type="text"
                            id="supplier_company_name"
                            name="supplier_company_name"
                            value="<?= htmlspecialchars((string) $supplier['supplier_company_name'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="supplier_address">Address *</label>
                        <textarea
                            id="supplier_address"
                            name="supplier_address"
                            rows="3"
                            required
                        ><?= htmlspecialchars((string) $supplier['supplier_address'], ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn-save">Save Changes</button>
                        <a href="suppliers.php" class="btn-cancel">Cancel</a>
                    </div>
                </form>
            <?php else: ?>
                <p><a href="suppliers.php" class="btn-cancel">Back to Suppliers</a></p>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>