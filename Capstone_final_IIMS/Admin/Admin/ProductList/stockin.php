<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = '';
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;
$storeName = $_SESSION['admin_store_name'] ?? '';
$productId = (int) ($_GET['product_id'] ?? $_GET['id'] ?? $_POST['product_id'] ?? 0);
$suppliers = [];

$selectedSupplierId = (int) ($_POST['supplier_id'] ?? 0);
$quantityPriceInput = (string) ($_POST['quantity_price'] ?? '0.00');
$addQuantityInput   = (string) ($_POST['add_quantity'] ?? '');

$product = [
    'product_id'       => $productId,
    'product_name'     => '',
    'product_category' => '',
    'product_unit'     => '',
    'product_price'    => '0.00',
    'product_quantity' => 0,
    'revenue'          => '0.00',
];

// MariaDB/MySQL-compatible latest input_revenue lookup per (product_id, admin_id)
$latestRevenueJoin = "LEFT JOIN (
    SELECT r1.product_id, r1.admin_id, r1.input_revenue AS latest_revenue
    FROM revenue r1
    INNER JOIN (
        SELECT product_id, admin_id, MAX(revenue_id) AS max_revenue_id
        FROM revenue
        GROUP BY product_id, admin_id
    ) r2
      ON r1.product_id = r2.product_id
     AND r1.admin_id = r2.admin_id
     AND r1.revenue_id = r2.max_revenue_id
) rev_latest
  ON rev_latest.product_id = p.product_id
 AND rev_latest.admin_id = p.admin_id";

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
            $storeName = (string) $storeRow['admin_store_name'];
            $_SESSION['admin_store_name'] = $storeName;
        }
    }

    // Load suppliers belonging to this admin
    $supStmt = $pdo->prepare(
        "SELECT supplier_id, supplier_company_name, supplier_name
         FROM supplier
         WHERE user_admin_id = :admin_id
         ORDER BY supplier_company_name ASC, supplier_name ASC, supplier_id ASC"
    );
    $supStmt->execute([':admin_id' => (int) $adminId]);
    $suppliers = $supStmt->fetchAll();

    if ($productId <= 0) {
        $error = 'Invalid product ID.';
    } else {
        $selectStmt = $pdo->prepare(
            "SELECT p.product_id,
                    p.product_name,
                    p.product_category,
                    p.product_unit,
                    p.product_price,
                    p.product_quantity,
                    COALESCE(rev_latest.latest_revenue, 0) AS revenue
             FROM products p
             {$latestRevenueJoin}
             WHERE p.product_id = :product_id AND p.admin_id = :admin_id
             LIMIT 1"
        );
        $selectStmt->execute([
            ':product_id' => $productId,
            ':admin_id'   => (int) $adminId,
        ]);
        $row = $selectStmt->fetch();

        if (!$row) {
            $error = 'Product not found.';
        } else {
            $product = $row;

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $supplierId    = (int) ($_POST['supplier_id'] ?? 0);
                $quantityPrice = (float) ($_POST['quantity_price'] ?? 0);
                $addQuantity   = (int) ($_POST['add_quantity'] ?? 0);

                if ($supplierId <= 0) {
                    $error = 'Please select the supplier.';
                } elseif ($addQuantity <= 0 || $quantityPrice < 0) {
                    $error = 'Please enter a quantity greater than 0 and a valid non-negative quantity price.';
                } else {
                    $checkSupStmt = $pdo->prepare(
                        "SELECT supplier_id
                         FROM supplier
                         WHERE supplier_id = :supplier_id AND user_admin_id = :admin_id
                         LIMIT 1"
                    );
                    $checkSupStmt->execute([
                        ':supplier_id' => $supplierId,
                        ':admin_id'    => (int) $adminId,
                    ]);

                    if (!$checkSupStmt->fetch()) {
                        $error = 'Please select the supplier.';
                    } else {
                        $currentProductPrice = (float) $product['product_price'];
                        $fixedRevenue        = round((float) $product['revenue'], 2);
                        $priceExceeded       = round($quantityPrice, 2) > round($currentProductPrice, 2);

                        // Update product_price based on revenue when quantity_price exceeds product_price
                        $newProductPrice = $priceExceeded
                            ? round($quantityPrice + $fixedRevenue, 2)
                            : round($currentProductPrice, 2);

                        $totalExpenses = round($quantityPrice * $addQuantity, 2);

                        $pdo->beginTransaction();

                        if ($priceExceeded) {
                            $updateQtyStmt = $pdo->prepare(
                                "UPDATE products
                                 SET product_quantity = product_quantity + :add_quantity,
                                     product_price = :new_price
                                 WHERE product_id = :product_id AND admin_id = :admin_id"
                            );
                            $updateQtyStmt->execute([
                                ':add_quantity' => $addQuantity,
                                ':new_price'    => $newProductPrice,
                                ':product_id'   => $productId,
                                ':admin_id'     => (int) $adminId,
                            ]);
                        } else {
                            $updateQtyStmt = $pdo->prepare(
                                "UPDATE products
                                 SET product_quantity = product_quantity + :add_quantity
                                 WHERE product_id = :product_id AND admin_id = :admin_id"
                            );
                            $updateQtyStmt->execute([
                                ':add_quantity' => $addQuantity,
                                ':product_id'   => $productId,
                                ':admin_id'     => (int) $adminId,
                            ]);
                        }

                        $expStmt = $pdo->prepare(
                            "INSERT INTO expenses (
                                admin_id,
                                supplier_id,
                                product_id,
                                quantity_added,
                                quantity_price,
                                total_expenses
                            ) VALUES (
                                :admin_id,
                                :supplier_id,
                                :product_id,
                                :quantity_added,
                                :quantity_price,
                                :total_expenses
                            )"
                        );
                        $expStmt->execute([
                            ':admin_id'       => (int) $adminId,
                            ':supplier_id'    => $supplierId,
                            ':product_id'     => $productId,
                            ':quantity_added' => $addQuantity,
                            ':quantity_price' => round($quantityPrice, 2),
                            ':total_expenses' => $totalExpenses,
                        ]);

                        $pdo->commit();

                        $_SESSION['prod_success'] = $priceExceeded
                            ? "Stocked in +{$addQuantity} for {$product['product_name']}. Product Price updated to " . number_format($newProductPrice, 2) . " (Quantity Price + Revenue)."
                            : "Stocked in +{$addQuantity} for {$product['product_name']}.";
                        header('Location: add_product.php');
                        exit;
                    }
                }
            }
        }
    }
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $error = 'Database error: ' . $e->getMessage();
}

if ($storeName === '') {
    $storeName = 'Store Name';
}

$initQtyPrice = is_numeric($quantityPriceInput) ? max(0.0, (float) $quantityPriceInput) : 0.0;
$initAddQty   = is_numeric($addQuantityInput) ? max(0, (int) $addQuantityInput) : 0;
$initTotalExp = number_format(round($initQtyPrice * $initAddQty, 2), 2, '.', '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Products Stock in Management</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/ProductList/CSS/stockin.css">
</head>
<body>
    <div class="side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <ul>
            <li><a href="/Capstone_final_IIMS/Admin/Admin/Dashboard/index.php">Dashboard</a></li>
            <li><a href="add_product.php" class="active">Products</a></li>
            <li><a href="/Capstone_final_IIMS/Admin/Admin/Employee/add_cashier.php">Cashiers</a></li>
            <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/abc_analysis.php">ABC Analysis</a></li>
            <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php">Forecasting</a></li>
            <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
            <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Products Stock In History</a></li>
            <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
        </ul>
    </div>

    <div class="main">
        <?php if ($error !== ''): ?>
            <p class="error-msg"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if ($productId > 0 && $error !== 'Product not found.' && $error !== 'Invalid product ID.'): ?>
            <div class="section_card">
                <h2>Product Details</h2>
                <div class="details-grid">
                    <div class="field">
                        <label for="detail_product_name">Product Name *</label>
                        <input
                            type="text"
                            id="detail_product_name"
                            value="<?= htmlspecialchars((string) $product['product_name'], ENT_QUOTES, 'UTF-8') ?>"
                            readonly
                        >
                    </div>

                    <div class="field">
                        <label for="detail_category">Category</label>
                        <input
                            type="text"
                            id="detail_category"
                            value="<?= htmlspecialchars((string) $product['product_category'], ENT_QUOTES, 'UTF-8') ?>"
                            readonly
                        >
                    </div>

                    <div class="field">
                        <label for="detail_unit">Unit</label>
                        <input
                            type="text"
                            id="detail_unit"
                            value="<?= htmlspecialchars((string) $product['product_unit'], ENT_QUOTES, 'UTF-8') ?>"
                            readonly
                        >
                    </div>

                    <div class="field">
                        <label for="detail_price">Price *</label>
                        <input
                            type="text"
                            id="detail_price"
                            value="<?= htmlspecialchars(number_format((float) $product['product_price'], 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                            readonly
                        >
                    </div>

                    <div class="field">
                        <label for="detail_revenue">Revenue</label>
                        <input
                            type="text"
                            id="detail_revenue"
                            value="<?= htmlspecialchars(number_format((float) $product['revenue'], 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                            readonly
                        >
                    </div>
                </div>
            </div>

            <div class="section_card">
                <h2>Stock In Quantity</h2>
                <div class="stock_banner">
                    Current Stock: <strong><?= htmlspecialchars((string) $product['product_quantity'], ENT_QUOTES, 'UTF-8') ?></strong> <?= htmlspecialchars((string) $product['product_unit'], ENT_QUOTES, 'UTF-8') ?>
                </div>

                <form action="stockin.php?product_id=<?= urlencode((string) $productId) ?>" method="POST">
                    <input type="hidden" name="product_id" value="<?= htmlspecialchars((string) $productId, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="stockin-grid">
                        <div class="field">
                            <label for="supplier_id">Supplier Company Name *</label>
                            <select id="supplier_id" name="supplier_id" required>
                                <option value="" <?= $selectedSupplierId <= 0 ? 'selected' : '' ?>>-- Select Supplier Company --</option>
                                <?php foreach ($suppliers as $sup): ?>
                                    <?php $supId = (int) $sup['supplier_id']; ?>
                                    <option
                                        value="<?= htmlspecialchars((string) $supId, ENT_QUOTES, 'UTF-8') ?>"
                                        <?= $selectedSupplierId === $supId ? 'selected' : '' ?>
                                    >
                                        <?= htmlspecialchars((string) ($sup['supplier_company_name'] ?: $sup['supplier_name']), ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="field">
                            <label for="quantity_price">Supplier Quantity Price</label>
                            <input
                                type="number"
                                id="quantity_price"
                                name="quantity_price"
                                step="0.01"
                                min="0"
                                value="<?= htmlspecialchars($quantityPriceInput, ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="0.00"
                                oninput="updateTotalExpenses()"
                            >
                        </div>

                        <div class="field">
                            <label for="add_quantity">Quantity to Add *</label>
                            <input
                                type="number"
                                id="add_quantity"
                                name="add_quantity"
                                min="1"
                                value="<?= htmlspecialchars($addQuantityInput, ENT_QUOTES, 'UTF-8') ?>"
                                placeholder="Enter quantity"
                                required
                                oninput="updateTotalExpenses()"
                            >
                        </div>

                        <div class="field">
                            <label for="total_expenses_display">Total Expenses</label>
                            <input
                                type="text"
                                id="total_expenses_display"
                                value="<?= htmlspecialchars($initTotalExp, ENT_QUOTES, 'UTF-8') ?>"
                                readonly
                            >
                        </div>

                        <div class="actions-row">
                            <button type="submit" class="btn-primary">Stock In Quantity</button>
                            <a href="add_product.php" class="btn-cancel">Cancel</a>
                        </div>
                    </div>
                </form>

                <script>
                    function updateTotalExpenses() {
                        const qtyPriceEl = document.getElementById('quantity_price');
                        const addQtyEl = document.getElementById('add_quantity');
                        const totalEl = document.getElementById('total_expenses_display');

                        const price = parseFloat(qtyPriceEl.value);
                        const qty = parseInt(addQtyEl.value, 10);

                        const validPrice = Number.isFinite(price) && price >= 0 ? price : 0;
                        const validQty = Number.isInteger(qty) && qty > 0 ? qty : 0;

                        totalEl.value = (validPrice * validQty).toFixed(2);
                    }
                </script>
            </div>
        <?php else: ?>
            <div class="section_card">
                <p><a href="add_product.php" class="btn-cancel back-btn">Back to Products</a></p>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>