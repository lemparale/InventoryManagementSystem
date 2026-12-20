<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = '';
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;
$storeName = $_SESSION['admin_store_name'] ?? '';
$productId = (int) ($_GET['id'] ?? $_POST['product_id'] ?? 0);

$categories = [
    'Grocery',
    'Food & Beverage',
    'Chips',
    'Soft Drinks',
    'Shampoo',
    'Soap',
    'Laundry Powder/Bar',
    'Dishwashing',
    'Cans',
    'Biscuits',
    'Noodles',
    'Candy',
];

$units = [
    'pcs'    => 'pcs (Pieces)',
    'kg'     => 'kg (Kilograms)',
    'g'      => 'g (Grams)',
    'box'    => 'box',
    'pack'   => 'pack',
    'bottle' => 'bottle',
    'cup'    => 'cup',
];

$product = [
    'product_id'       => $productId,
    'product_name'     => '',
    'product_category' => '',
    'product_unit'     => '',
    'product_price'    => '0.00',
    'product_quantity' => 0,
    'input_revenue'    => '0.00',
];

// MariaDB/MySQL-compatible latest input_revenue lookup per (product_id, admin_id)
$latestRevenueJoin = "LEFT JOIN (
    SELECT r1.product_id, r1.admin_id, r1.input_revenue AS latest_input_revenue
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
                    COALESCE(rev_latest.latest_input_revenue, 0) AS input_revenue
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
                $productName     = trim((string) ($_POST['product_name'] ?? ''));
                $productUnit     = trim((string) ($_POST['product_unit'] ?? ''));
                $productPrice    = (float) ($_POST['product_price'] ?? 0);
                $productCategory = trim((string) ($_POST['product_category'] ?? ''));
                $productQuantity = (int) ($_POST['product_quantity'] ?? 0);
                $inputRevenue    = (float) ($_POST['revenue'] ?? 0);

                $product['product_name']     = $productName;
                $product['product_unit']     = $productUnit;
                $product['product_price']    = $productPrice;
                $product['product_category'] = $productCategory;
                $product['product_quantity'] = $productQuantity;
                $product['input_revenue']    = $inputRevenue;

                if ($productName === '' || $productUnit === '' || $productCategory === '') {
                    $error = 'Please fill in all required product fields.';
                } elseif ($productPrice < 0 || $productQuantity < 0 || $inputRevenue < 0) {
                    $error = 'Price, quantity, and revenue cannot be negative.';
                } else {
                    $pdo->beginTransaction();

                    $updateStmt = $pdo->prepare(
                        "UPDATE products
                         SET product_name = :product_name,
                             product_unit = :product_unit,
                             product_price = :product_price,
                             product_category = :product_category,
                             product_quantity = :product_quantity
                         WHERE product_id = :product_id AND admin_id = :admin_id"
                    );
                    $updateStmt->execute([
                        ':product_name'     => $productName,
                        ':product_unit'     => $productUnit,
                        ':product_price'    => $productPrice,
                        ':product_category' => $productCategory,
                        ':product_quantity' => $productQuantity,
                        ':product_id'       => $productId,
                        ':admin_id'         => (int) $adminId,
                    ]);

                    $roundedInputRevenue = round($inputRevenue, 2);

                    $revSelectStmt = $pdo->prepare(
                        "SELECT revenue_id
                         FROM revenue
                         WHERE product_id = :product_id AND admin_id = :admin_id
                         ORDER BY revenue_id DESC
                         LIMIT 1"
                    );
                    $revSelectStmt->execute([
                        ':product_id' => $productId,
                        ':admin_id'   => (int) $adminId,
                    ]);
                    $existingRev = $revSelectStmt->fetch();

                    if ($existingRev) {
                        $revUpdateStmt = $pdo->prepare(
                            "UPDATE revenue
                             SET input_revenue = :input_revenue
                             WHERE revenue_id = :revenue_id AND admin_id = :admin_id"
                        );
                        $revUpdateStmt->execute([
                            ':input_revenue' => $roundedInputRevenue,
                            ':revenue_id'    => (int) $existingRev['revenue_id'],
                            ':admin_id'      => (int) $adminId,
                        ]);
                    } else {
                        $revInsertStmt = $pdo->prepare(
                            "INSERT INTO revenue (
                                admin_id,
                                product_id,
                                input_revenue,
                                total_revenue
                            ) VALUES (
                                :admin_id,
                                :product_id,
                                :input_revenue,
                                :total_revenue
                            )"
                        );
                        $revInsertStmt->execute([
                            ':admin_id'      => (int) $adminId,
                            ':product_id'    => $productId,
                            ':input_revenue' => $roundedInputRevenue,
                            ':total_revenue' => 0.00,
                        ]);
                    }

                    $pdo->commit();

                    $_SESSION['prod_success'] = 'Product updated successfully.';
                    header('Location: add_product.php');
                    exit;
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Update Management</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/ProductList/CSS/update.css">
</head>
<body>
    <div class="side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Dashboard/index.php">Dashboard</a></li>
                <li><a href="add_product.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Products</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Employee/add_cashier.php">Cashiers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/abc_analysis.php">ABC Analysis</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php">Forecasting</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Product Stock in History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1>Update Product</h1>

        <?php if ($error): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if ($productId > 0 && $error !== 'Product not found.' && $error !== 'Invalid product ID.'): ?>
            <div class="update_product_details">
                <h2>Product Details</h2>
                <form action="update.php?id=<?= urlencode((string) $productId) ?>" method="POST">
                    <input type="hidden" name="product_id" value="<?= htmlspecialchars((string) $productId, ENT_QUOTES, 'UTF-8') ?>">

                    <div>
                        <label for="product_name">Name *</label>
                        <input
                            type="text"
                            id="product_name"
                            name="product_name"
                            value="<?= htmlspecialchars((string) $product['product_name'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="product_unit">Unit *</label>
                        <select id="product_unit" name="product_unit" required>
                            <option value="" disabled>-- Select Unit --</option>
                            <?php foreach ($units as $unitValue => $unitLabel): ?>
                                <option
                                    value="<?= htmlspecialchars($unitValue, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= (string) $product['product_unit'] === $unitValue ? 'selected' : '' ?>
                                >
                                    <?= htmlspecialchars($unitLabel, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="product_price">Price *</label>
                        <input
                            type="number"
                            id="product_price"
                            name="product_price"
                            step="0.01"
                            min="0"
                            value="<?= htmlspecialchars((string) $product['product_price'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="product_category">Category *</label>
                        <select id="product_category" name="product_category" required>
                            <option value="" disabled>-- Select Category --</option>
                            <?php foreach ($categories as $cat): ?>
                                <option
                                    value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= (string) $product['product_category'] === $cat ? 'selected' : '' ?>
                                >
                                    <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="product_quantity">Quantity *</label>
                        <input
                            type="number"
                            id="product_quantity"
                            name="product_quantity"
                            min="0"
                            value="<?= htmlspecialchars((string) $product['product_quantity'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="revenue">Revenue *</label>
                        <input
                            type="number"
                            id="revenue"
                            name="revenue"
                            step="0.01"
                            min="0"
                            value="<?= htmlspecialchars((string) $product['input_revenue'], ENT_QUOTES, 'UTF-8') ?>"
                            required
                        >
                    </div>

                    <button type="submit">Save Changes</button>
                    <a href="add_product.php">Cancel</a>
                </form>
            </div>
        <?php else: ?>
            <p><a href="add_product.php">Back to Products</a></p>
        <?php endif; ?>
    </div>
</body>
</html>