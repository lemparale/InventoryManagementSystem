<?php
require_once __DIR__ . '/../../database_connection.php';
session_start();
require_once __DIR__ . '/../../session_auth.php';
requireAuthenticatedRole('cashier');

// Handle logout cleanly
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

$error = $_SESSION['pos_error'] ?? '';
$success = $_SESSION['pos_success'] ?? '';
$changeAmount = $_SESSION['pos_change'] ?? null;
unset($_SESSION['pos_error'], $_SESSION['pos_success'], $_SESSION['pos_change']);

if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

$cashierId = (int) ($_SESSION['cashier_id'] ?? 1);
$cashierName = (string) ($_SESSION['cashier_name'] ?? 'Cashier');
$adminId = (int) ($_SESSION['admin_id'] ?? 0);
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$products = [];

try {
    $pdo = getDatabaseConnection();

    // Resolve cashier_name and admin_id from user_cashier
    $cStmt = $pdo->prepare(
        "SELECT cashier_id, admin_id, cashier_name, status
         FROM user_cashier
         WHERE cashier_id = :cashier_id
         LIMIT 1"
    );
    $cStmt->execute([':cashier_id' => $cashierId]);
    $cashierRow = $cStmt->fetch();

    if ($cashierRow) {
        $cashierName = $cashierRow['cashier_name'];
        $adminId = (int) $cashierRow['admin_id'];
        $_SESSION['cashier_name'] = $cashierName;
        $_SESSION['admin_id'] = $adminId;
    } elseif ($adminId <= 0) {
        $adminId = 1;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';

        if ($action === 'add_to_cart') {
            $productId = (int) ($_POST['product_id'] ?? 0);
            $qtyToAdd  = (int) ($_POST['qty'] ?? 1);

            if ($productId <= 0 || $qtyToAdd <= 0) {
                $_SESSION['pos_error'] = 'Please enter a valid quantity.';
            } else {
                $pStmt = $pdo->prepare(
                    "SELECT product_id, product_name, product_unit, product_price, product_category, product_quantity
                     FROM products
                     WHERE product_id = :product_id AND admin_id = :admin_id
                     LIMIT 1"
                );
                $pStmt->execute([
                    ':product_id' => $productId,
                    ':admin_id'   => $adminId,
                ]);
                $prod = $pStmt->fetch();

                if (!$prod) {
                    $_SESSION['pos_error'] = 'Product not found.';
                } else {
                    $existingQty = (int) ($_SESSION['cart'][$productId]['qty'] ?? 0);
                    $newQty = $existingQty + $qtyToAdd;
                    $maxStock = (int) $prod['product_quantity'];

                    if ($maxStock <= 0) {
                        $_SESSION['pos_error'] = 'Product is out of stock.';
                    } elseif ($newQty > $maxStock) {
                        $_SESSION['pos_error'] = "Only {$maxStock} {$prod['product_unit']} available in stock.";
                    } else {
                        $_SESSION['cart'][$productId] = [
                            'product_id' => (int) $prod['product_id'],
                            'name'       => $prod['product_name'],
                            'unit'       => $prod['product_unit'],
                            'price'      => (float) $prod['product_price'],
                            'qty'        => $newQty,
                        ];
                        $_SESSION['pos_success'] = 'Product added to cart.';
                    }
                }
            }
        } elseif ($action === 'remove_item') {
            $productId = (int) ($_POST['product_id'] ?? 0);
            if ($productId > 0 && isset($_SESSION['cart'][$productId])) {
                unset($_SESSION['cart'][$productId]);
                $_SESSION['pos_success'] = 'Item removed from cart.';
            }
        } elseif ($action === 'clear_cart') {
            $_SESSION['cart'] = [];
            $_SESSION['pos_success'] = 'Cart cleared.';
        } elseif ($action === 'complete_sale') {
            $cashReceived = (float) ($_POST['cash_received'] ?? 0);
            $cartItems = $_SESSION['cart'];

            if (empty($cartItems)) {
                $_SESSION['pos_error'] = 'Your cart is empty.';
            } else {
                $grandTotal = 0.0;
                foreach ($cartItems as $item) {
                    $grandTotal += ((float) $item['price']) * ((int) $item['qty']);
                }
                $grandTotal = round($grandTotal, 2);

                if ($cashReceived < $grandTotal) {
                    $_SESSION['pos_error'] = 'Cash received is less than the grand total (₱' . number_format($grandTotal, 2) . ').';
                } else {
                    $pdo->beginTransaction();

                    $stockCheckStmt = $pdo->prepare(
                        "SELECT product_name, product_price, product_quantity
                         FROM products
                         WHERE product_id = :product_id AND admin_id = :admin_id
                         FOR UPDATE"
                    );
                    $deductStockStmt = $pdo->prepare(
                        "UPDATE products
                         SET product_quantity = product_quantity - :qty_sold
                         WHERE product_id = :product_id AND admin_id = :admin_id"
                    );
                    $insertSaleStmt = $pdo->prepare(
                        "INSERT INTO total_sale (
                            admin_id,
                            cashier_id,
                            product_id,
                            total_sale,
                            quantity_sold
                        ) VALUES (
                            :admin_id,
                            :cashier_id,
                            :product_id,
                            :total_sale,
                            :quantity_sold
                        )"
                    );

                    $verifiedTotal = 0.0;

                    foreach ($cartItems as $item) {
                        $pid = (int) $item['product_id'];
                        $qtySold = (int) $item['qty'];

                        $stockCheckStmt->execute([
                            ':product_id' => $pid,
                            ':admin_id'   => $adminId,
                        ]);
                        $dbProd = $stockCheckStmt->fetch();

                        if (!$dbProd || (int) $dbProd['product_quantity'] < $qtySold) {
                            throw new RuntimeException('Insufficient stock for ' . ($item['name'] ?? 'product') . '.');
                        }

                        $unitPrice = (float) $dbProd['product_price'];
                        $lineTotal = round($unitPrice * $qtySold, 2);
                        $verifiedTotal += $lineTotal;

                        $deductStockStmt->execute([
                            ':qty_sold'   => $qtySold,
                            ':product_id' => $pid,
                            ':admin_id'   => $adminId,
                        ]);

                        $insertSaleStmt->execute([
                            ':admin_id'      => $adminId,
                            ':cashier_id'    => $cashierId,
                            ':product_id'    => $pid,
                            ':total_sale'    => $lineTotal,
                            ':quantity_sold' => $qtySold,
                        ]);
                    }

                    $pdo->commit();

                    $verifiedTotal = round($verifiedTotal, 2);
                    $change = round($cashReceived - $verifiedTotal, 2);
                    $_SESSION['cart'] = [];
                    $_SESSION['pos_success'] = 'Sale completed successfully.';
                    $_SESSION['pos_change'] = $change;
                }
            }
        }

        $redirectTarget = 'index.php' . ($searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '');
        header("Location: {$redirectTarget}");
        exit;
    }

    // Load product catalog for this admin
    if ($searchQuery !== '') {
        $like = '%' . $searchQuery . '%';
        $pListStmt = $pdo->prepare(
            "SELECT product_id, product_name, product_unit, product_price, product_category, product_quantity
             FROM products
             WHERE admin_id = :admin_id
               AND (
                   product_name ILIKE :q_name
                   OR product_category ILIKE :q_cat
                   OR product_unit ILIKE :q_unit
               )
             ORDER BY product_id ASC"
        );
        $pListStmt->execute([
            ':admin_id' => $adminId,
            ':q_name'   => $like,
            ':q_cat'    => $like,
            ':q_unit'   => $like,
        ]);
    } else {
        $pListStmt = $pdo->prepare(
            "SELECT product_id, product_name, product_unit, product_price, product_category, product_quantity
             FROM products
             WHERE admin_id = :admin_id
             ORDER BY product_id ASC"
        );
        $pListStmt->execute([':admin_id' => $adminId]);
    }
    $products = $pListStmt->fetchAll();
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $error = $e->getMessage();
}

$cart = $_SESSION['cart'];
$grandTotal = 0.0;
foreach ($cart as $item) {
    $grandTotal += ((float) $item['price']) * ((int) $item['qty']);
}
$grandTotal = round($grandTotal, 2);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cashier Dashboard</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Cashier/CSS/index.css">
</head>
<body>
    <div class="side">
        <div class="side-title"><?= htmlspecialchars($cashierName, ENT_QUOTES, 'UTF-8') ?></div>
        <ul>
            <li><a href="index.php">Dashboard</a></li>
            <li><a href="/Capstone_final_IIMS/Cashier/Dashboard/cashier_transaction_history.php">Transaction History</a></li>
            <li><a href="/Capstone_final_IIMS/logout.php">Logout</a></li>
        </ul>
    </div>

    <div class="main">
        <?php if ($error !== ''): ?>
            <div class="alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="alert-success">
                <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
                <?php if ($changeAmount !== null): ?>
                    — Change: ₱<?= htmlspecialchars(number_format((float) $changeAmount, 2), ENT_QUOTES, 'UTF-8') ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="shopping_cart">
            <div class="product_list">
                <h2>Product Catalog</h2>

                <form action="index.php" method="GET" class="search-form">
                    <input
                        type="text"
                        name="q"
                        value="<?= htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Search product name, category, or unit.."
                    >
                    <button type="submit" class="btn-primary">Search</button>
                </form>

                <?php if (empty($products)): ?>
                    <p>No products found.</p>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>No.</th>
                                <th>Product Name</th>
                                <th>Price</th>
                                <th>Stock</th>
                                <th>Unit</th>
                                <th>Category</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($products as $index => $prod): ?>
                                <?php $stock = (int) $prod['product_quantity']; ?>
                                <tr>
                                    <td><?= $index + 1 ?></td>
                                    <td><?= htmlspecialchars($prod['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= htmlspecialchars(number_format((float) $prod['product_price'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $stock, ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($prod['product_unit'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($prod['product_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <form action="index.php<?= $searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '' ?>" method="POST" class="add-form">
                                            <input type="hidden" name="action" value="add_to_cart">
                                            <input type="hidden" name="product_id" value="<?= htmlspecialchars((string) $prod['product_id'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input
                                                type="number"
                                                name="qty"
                                                value="1"
                                                min="1"
                                                max="<?= max(1, $stock) ?>"
                                                <?= $stock <= 0 ? 'disabled' : '' ?>
                                                required
                                            >
                                            <button type="submit" class="btn-primary" <?= $stock <= 0 ? 'disabled' : '' ?>>Add</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <div class="cart_list">
                <h2>Current Order / Cart</h2>

                <?php if (empty($cart)): ?>
                    <p>Your cart is currently empty.</p>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th>Price</th>
                                <th>Qty</th>
                                <th>Subtotal</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cart as $item): ?>
                                <?php
                                $itemPrice = (float) $item['price'];
                                $itemQty = (int) $item['qty'];
                                $subtotal = round($itemPrice * $itemQty, 2);
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= htmlspecialchars(number_format($itemPrice, 2), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $itemQty, ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= htmlspecialchars(number_format($subtotal, 2), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <form action="index.php<?= $searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '' ?>" method="POST" style="display:inline;">
                                            <input type="hidden" name="action" value="remove_item">
                                            <input type="hidden" name="product_id" value="<?= htmlspecialchars((string) $item['product_id'], ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit" class="remove-btn" title="Remove item">X</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>

                <div class="grand-total">
                    Grand Total: ₱<?= htmlspecialchars(number_format($grandTotal, 2), ENT_QUOTES, 'UTF-8') ?>
                </div>

                <form action="index.php<?= $searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '' ?>" method="POST">
                    <input type="hidden" name="action" value="complete_sale">
                    <label for="cash_received" class="cash-label">Cash Received (₱):</label>
                    <input
                        type="number"
                        id="cash_received"
                        name="cash_received"
                        class="cash-input"
                        step="0.01"
                        min="0"
                        placeholder="0.00"
                        required
                    >
                    <button type="submit" class="btn-complete">Complete Sale</button>
                </form>

                <form action="index.php<?= $searchQuery !== '' ? '?q=' . urlencode($searchQuery) : '' ?>" method="POST" class="clear-cart-wrap">
                    <input type="hidden" name="action" value="clear_cart">
                    <button type="submit" class="clear-cart-btn">Clear Cart</button>
                </form>
            </div>
        </div>
    </div>
</body>
</html>