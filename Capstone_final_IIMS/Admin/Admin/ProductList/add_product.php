<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = $_SESSION['prod_error'] ?? '';
$success = $_SESSION['prod_success'] ?? '';
unset($_SESSION['prod_error'], $_SESSION['prod_success']);

$products = [];

// Resolve active admin_id from session (with fallback to 1 for local testing if needed)
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;
$storeName = $_SESSION['admin_store_name'] ?? '';
$searchQuery = trim((string) ($_GET['q'] ?? ''));

/**
 * Generates a 13-digit EAN-13 style numeric barcode with a valid check digit.
 */
function generateBarcode13(PDO $pdo): string
{
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $prefix = '2' . str_pad((string) random_int(0, 99999999999), 11, '0', STR_PAD_LEFT);
        $sumOdd = 0;
        $sumEven = 0;

        for ($i = 0; $i < 12; $i++) {
            $digit = (int) $prefix[$i];
            if ($i % 2 === 0) {
                $sumOdd += $digit;
            } else {
                $sumEven += $digit;
            }
        }

        $total = $sumOdd + ($sumEven * 3);
        $checkDigit = (10 - ($total % 10)) % 10;
        $candidate = $prefix . (string) $checkDigit;

        $checkStmt = $pdo->prepare("SELECT 1 FROM products WHERE barcode = :barcode LIMIT 1");
        $checkStmt->execute([':barcode' => $candidate]);
        if (!$checkStmt->fetchColumn()) {
            return $candidate;
        }
    }

    throw new RuntimeException('Unable to generate a unique barcode.');
}

/**
 * Builds a scannable-style barcode bar strip using HTML table cells so Microsoft Word renders bars reliably.
 */
function buildWordBarcodeBarsHtml(string $code): string
{
    $clean = preg_replace('/[^A-Za-z0-9\-]/', '', $code) ?? '';
    if ($clean === '') {
        $clean = '0000000000000';
    }

    // Start, character, and stop bar patterns (alternating bar width in px, true = black bar, false = space)
    $patterns = [
        '0' => [[2, true], [1, false], [1, true], [2, false]],
        '1' => [[1, true], [2, false], [2, true], [1, false]],
        '2' => [[1, true], [1, false], [2, true], [2, false]],
        '3' => [[2, true], [2, false], [1, true], [1, false]],
        '4' => [[1, true], [2, false], [1, true], [2, false]],
        '5' => [[2, true], [1, false], [1, true], [2, false]],
        '6' => [[1, true], [1, false], [1, true], [3, false]],
        '7' => [[1, true], [3, false], [1, true], [1, false]],
        '8' => [[1, true], [1, false], [3, true], [1, false]],
        '9' => [[3, true], [1, false], [1, true], [1, false]],
    ];

    $segments = [[2, true], [1, false], [1, true], [1, false]]; // Start guard
    $chars = str_split($clean);
    foreach ($chars as $ch) {
        $upper = strtoupper($ch);
        if (isset($patterns[$upper])) {
            foreach ($patterns[$upper] as $seg) {
                $segments[] = $seg;
            }
        } else {
            $ord = ord($upper);
            $segments[] = [(($ord % 2) + 1), true];
            $segments[] = [1, false];
            $segments[] = [(($ord % 3) + 1), true];
            $segments[] = [1, false];
        }
    }
    $segments[] = [[2, true], [1, false], [2, true]]; // Stop guard

    $cells = '';
    foreach ($segments as [$widthPx, $isBar]) {
        $bg = $isBar ? '#000000' : '#ffffff';
        $cells .= '<td style="width:' . (int) $widthPx . 'px;height:54px;background-color:' . $bg . ';padding:0;margin:0;border:none;"></td>';
    }

    return '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:0 auto;"><tr>' . $cells . '</tr></table>';
}

// Reusable MariaDB/MySQL subquery for latest input_revenue per (product_id, admin_id)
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
            $storeName = $storeRow['admin_store_name'];
            $_SESSION['admin_store_name'] = $storeName;
        }
    }

    // Export a single product's barcode as a Word (.doc) file
    if (isset($_GET['print_barcode_id'])) {
        $printProductId = (int) $_GET['print_barcode_id'];
        if ($printProductId <= 0) {
            throw new RuntimeException('Invalid product ID for barcode export.');
        }

        $pStmt = $pdo->prepare(
            "SELECT p.product_id,
                    p.barcode,
                    p.product_name,
                    p.product_unit,
                    p.product_price,
                    p.product_category,
                    p.product_quantity,
                    COALESCE(rev_latest.latest_input_revenue, 0) AS input_revenue
             FROM products p
             {$latestRevenueJoin}
             WHERE p.product_id = :product_id AND p.admin_id = :admin_id
             LIMIT 1"
        );
        $pStmt->execute([
            ':product_id' => $printProductId,
            ':admin_id'   => (int) $adminId,
        ]);
        $prodRow = $pStmt->fetch();

        if (!$prodRow) {
            throw new RuntimeException('Product not found.');
        }

        $barcodeValue = trim((string) ($prodRow['barcode'] ?? ''));
        if ($barcodeValue === '') {
            $barcodeValue = generateBarcode13($pdo);
            $updBarStmt = $pdo->prepare(
                "UPDATE products SET barcode = :barcode WHERE product_id = :product_id AND admin_id = :admin_id"
            );
            $updBarStmt->execute([
                ':barcode'    => $barcodeValue,
                ':product_id' => $printProductId,
                ':admin_id'   => (int) $adminId,
            ]);
        }

        $safeSlug = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $prodRow['product_name']) ?? 'product';
        $safeSlug = trim($safeSlug, '_');
        if ($safeSlug === '') {
            $safeSlug = 'product';
        }
        $docFilename = 'barcode_' . $safeSlug . '_' . $barcodeValue . '.doc';
        $barsHtml = buildWordBarcodeBarsHtml($barcodeValue);

        header('Content-Type: application/msword; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $docFilename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo "\xEF\xBB\xBF";
        echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">';
        echo '<head><meta charset="UTF-8"><title>Barcode Label</title></head>';
        echo '<body style="font-family: Arial, Helvetica, sans-serif; color: #18161f; padding: 24px;">';
        echo '<div style="width: 340px; border: 1px solid #333333; padding: 14px; text-align: center; margin: 0 auto;">';
        echo '<div style="font-size: 12px; font-weight: bold; text-transform: uppercase; margin-bottom: 4px;">' . htmlspecialchars($storeName !== '' ? $storeName : 'Store Name', ENT_QUOTES, 'UTF-8') . '</div>';
        echo '<div style="font-size: 15px; font-weight: bold; margin-bottom: 4px;">' . htmlspecialchars((string) $prodRow['product_name'], ENT_QUOTES, 'UTF-8') . '</div>';
        echo '<div style="font-size: 12px; color: #444444; margin-bottom: 10px;">' . htmlspecialchars((string) $prodRow['product_category'], ENT_QUOTES, 'UTF-8') . ' | Price: PHP ' . htmlspecialchars(number_format((float) $prodRow['product_price'], 2), ENT_QUOTES, 'UTF-8') . ' / ' . htmlspecialchars((string) $prodRow['product_unit'], ENT_QUOTES, 'UTF-8') . '</div>';
        echo $barsHtml;
        echo '<div style="font-family: Consolas, Courier New, monospace; font-size: 14px; font-weight: bold; letter-spacing: 2px; margin-top: 6px;">' . htmlspecialchars($barcodeValue, ENT_QUOTES, 'UTF-8') . '</div>';
        echo '</div>';
        echo '</body></html>';
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? 'add';

        if ($action === 'delete') {
            $deleteId = (int) ($_POST['product_id'] ?? 0);

            if ($deleteId > 0) {
                $deleteStmt = $pdo->prepare(
                    "DELETE FROM products
                     WHERE product_id = :product_id AND admin_id = :admin_id"
                );
                $deleteStmt->execute([
                    ':product_id' => $deleteId,
                    ':admin_id'   => (int) $adminId,
                ]);

                if ($deleteStmt->rowCount() > 0) {
                    $_SESSION['prod_success'] = 'Product deleted successfully.';
                } else {
                    $_SESSION['prod_error'] = 'Product not found or could not be deleted.';
                }
            } else {
                $_SESSION['prod_error'] = 'Invalid product ID.';
            }
        } else {
            $productName     = trim($_POST['product_name'] ?? '');
            $productUnit     = trim($_POST['unit'] ?? '');
            $productPrice    = (float) ($_POST['product_price'] ?? 0);
            $productCategory = trim($_POST['category'] ?? '');
            $rawQuantity     = trim((string) ($_POST['product_quantity'] ?? ''));
            $productQuantity = $rawQuantity === '' ? 0 : (int) $rawQuantity;
            $inputRevenue    = (float) ($_POST['revenue'] ?? 0);

            if ($productName === '' || $productUnit === '' || $productCategory === '') {
                $_SESSION['prod_error'] = 'Please fill in all required product fields.';
            } elseif ($productPrice < 0 || $productQuantity < 0 || $inputRevenue < 0) {
                $_SESSION['prod_error'] = 'Price, quantity, and revenue cannot be negative.';
            } else {
                $pdo->beginTransaction();

                $generatedBarcode = generateBarcode13($pdo);

                $insertStmt = $pdo->prepare(
                    "INSERT INTO products (
                        admin_id,
                        barcode,
                        product_name,
                        product_unit,
                        product_price,
                        product_category,
                        product_quantity
                    ) VALUES (
                        :admin_id,
                        :barcode,
                        :product_name,
                        :product_unit,
                        :product_price,
                        :product_category,
                        :product_quantity
                    )"
                );

                $insertStmt->execute([
                    ':admin_id'         => (int) $adminId,
                    ':barcode'          => $generatedBarcode,
                    ':product_name'     => $productName,
                    ':product_unit'     => $productUnit,
                    ':product_price'    => $productPrice,
                    ':product_category' => $productCategory,
                    ':product_quantity' => $productQuantity,
                ]);

                $newProductId = (int) $pdo->lastInsertId();
                $totalRevenue = round($inputRevenue * ($productQuantity > 0 ? $productQuantity : 1), 2);

                $revStmt = $pdo->prepare(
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

                $revStmt->execute([
                    ':admin_id'      => (int) $adminId,
                    ':product_id'    => $newProductId,
                    ':input_revenue' => round($inputRevenue, 2),
                    ':total_revenue' => $totalRevenue,
                ]);

                $pdo->commit();
                $_SESSION['prod_success'] = "Product added successfully (Barcode: {$generatedBarcode}).";
            }
        }

        // Redirect via GET so refreshing never re-runs POST add/delete
        $redirectUrl = basename($_SERVER['PHP_SELF']) . ($searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '');
        header("Location: {$redirectUrl}");
        exit;
    }

    if ($searchQuery !== '') {
        $like = '%' . $searchQuery . '%';
        $listStmt = $pdo->prepare(
            "SELECT p.product_id,
                    p.admin_id,
                    p.barcode,
                    p.product_name,
                    p.product_unit,
                    p.product_price,
                    p.product_category,
                    p.product_quantity,
                    p.created_at,
                    COALESCE(rev_latest.latest_input_revenue, 0) AS input_revenue
             FROM products p
             {$latestRevenueJoin}
             WHERE p.admin_id = :admin_id
               AND (
                   p.product_name LIKE :q_name
                   OR COALESCE(p.barcode, '') LIKE :q_barcode
                   OR p.product_category LIKE :q_cat
                   OR p.product_unit LIKE :q_unit
               )
             ORDER BY p.product_name ASC, p.product_id ASC"
        );
        $listStmt->execute([
            ':admin_id'  => (int) $adminId,
            ':q_name'    => $like,
            ':q_barcode' => $like,
            ':q_cat'     => $like,
            ':q_unit'    => $like,
        ]);
    } else {
        $listStmt = $pdo->prepare(
            "SELECT p.product_id,
                    p.admin_id,
                    p.barcode,
                    p.product_name,
                    p.product_unit,
                    p.product_price,
                    p.product_category,
                    p.product_quantity,
                    p.created_at,
                    COALESCE(rev_latest.latest_input_revenue, 0) AS input_revenue
             FROM products p
             {$latestRevenueJoin}
             WHERE p.admin_id = :admin_id
             ORDER BY p.product_name ASC, p.product_id ASC"
        );
        $listStmt->execute([':admin_id' => (int) $adminId]);
    }
    $products = $listStmt->fetchAll();
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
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
    <title>Admin Product Management</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/ProductList/CSS/add_products.css">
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
        <div class="add_product">
            <h1>Add Product</h1>

            <?php if ($error): ?>
                <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($success): ?>
                <p style="color: green;"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <form action="<?= $formActionWithSearch ?>" method="POST">
                <input type="hidden" name="action" value="add">

                <div>
                    <label for="product_name">Product Name</label>
                    <input
                        type="text"
                        id="product_name"
                        name="product_name"
                        placeholder="Enter product name"
                        required
                    >
                </div>

                <div>
                    <label for="category">Category *</label>
                    <select id="category" name="category" required>
                        <option value="" disabled selected>-- Select Category --</option>
                        <option value="Grocery">Grocery</option>
                        <option value="Food & Beverage">Food & Beverage</option>
                        <option value="Chips">Chips</option>
                        <option value="Soft Drinks">Soft Drinks</option>
                        <option value="Shampoo">Shampoo</option>
                        <option value="Soap">Soap</option>
                        <option value="Laundry Powder/Bar">Laundry Powder/Bar</option>
                        <option value="Dishwashing">Dishwashing</option>
                        <option value="Cans">Cans</option>
                        <option value="Biscuits">Biscuits</option>
                        <option value="Noodles">Noodles</option>
                        <option value="Candy">Candy</option>
                    </select>
                </div>

                <div>
                    <label for="unit">Unit *</label>
                    <select id="unit" name="unit" required>
                        <option value="" disabled selected>-- Select Unit --</option>
                        <option value="pcs">pcs (Pieces)</option>
                        <option value="kg">kg (Kilograms)</option>
                        <option value="g">g (Grams)</option>
                        <option value="box">box</option>
                        <option value="pack">pack</option>
                        <option value="bottle">bottle</option>
                        <option value="cup">cup</option>
                    </select>
                </div>

                <div>
                    <label for="product_price">Price</label>
                    <input
                        type="number"
                        id="product_price"
                        name="product_price"
                        step="0.01"
                        min="0"
                        placeholder="0.00"
                        required
                    >
                </div>

                <div>
                    <label for="product_quantity">Quantity (Optional)</label>
                    <input
                        type="number"
                        id="product_quantity"
                        name="product_quantity"
                        min="0"
                        placeholder="0"
                    >
                </div>

                <div>
                    <label for="revenue">Revenue</label>
                    <input
                        type="number"
                        id="revenue"
                        name="revenue"
                        step="0.01"
                        min="0"
                        placeholder="0.00"
                        required
                    >
                </div>

                <button type="submit">Add Product</button>
            </form>
        </div>

        <div class="product_list">
            <h2>Product List</h2>

            <form method="GET" action="add_product.php" class="search-form">
                <input
                    type="text"
                    name="q"
                    value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>"
                    placeholder="Search barcode, product name, category, or unit..."
                >
                <button type="submit">Search</button>
                <?php if ($searchQuery !== ''): ?>
                    <a href="add_product.php">Reset</a>
                <?php endif; ?>
            </form>

            <?php if (empty($products)): ?>
                <p>No products found.</p>
            <?php else: ?>
                <table border="1" cellpadding="6" cellspacing="0">
                    <thead>
                        <tr>
                            <th>NO</th>
                            <th>Barcode</th>
                            <th>Name</th>
                            <th>Unit</th>
                            <th>Price</th>
                            <th>Category</th>
                            <th>Quantity</th>
                            <th>Revenue</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($products as $index => $row): ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><?= htmlspecialchars((string) ($row['barcode'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $row['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $row['product_unit'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars(number_format((float) $row['product_price'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $row['product_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $row['product_quantity'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars(number_format((float) $row['input_revenue'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <a href="update.php?id=<?= urlencode((string) $row['product_id']) ?>">Update</a>
                                    <a href="stockin.php?product_id=<?= urlencode((string) $row['product_id']) ?>">Stock In</a>
                                    <a href="add_product.php?print_barcode_id=<?= urlencode((string) $row['product_id']) ?>">Print</a>
                                    <form
                                        action="<?= $formActionWithSearch ?>"
                                        method="POST"
                                        style="display:inline;"
                                        onsubmit="return confirm('Delete this product?');"
                                    >
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="product_id" value="<?= htmlspecialchars((string) $row['product_id'], ENT_QUOTES, 'UTF-8') ?>">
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