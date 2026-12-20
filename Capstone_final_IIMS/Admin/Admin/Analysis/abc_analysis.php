<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = '';
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;
$storeName = $_SESSION['admin_store_name'] ?? '';
$items = [];
$filteredItems = [];

$selectedClass = trim((string) ($_GET['class'] ?? ''));
$validClasses = ['Class A', 'Class B', 'Class C'];
if (!in_array($selectedClass, $validClasses, true)) {
    $selectedClass = '';
}

$countA = 0;
$countB = 0;
$countC = 0;
$totalCatalogSale = 0.0;
$totalCatalogRevenue = 0.0;
$totalCatalogQtySold = 0;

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

    // Aggregate sales and latest input_revenue per product for this admin
    // total_sale comes directly from total_sale and is never calculated from quantity_sold or revenue
    $sql = "SELECT
                p.product_id,
                p.product_name,
                p.product_category,
                p.product_unit,
                p.product_price,
                p.product_quantity,
                COALESCE(ts_agg.quantity_sold, 0) AS quantity_sold,
                COALESCE(ts_agg.total_sale, 0) AS total_sale,
                COALESCE(rev_latest.latest_input_revenue, 0) AS input_revenue
            FROM products p
            LEFT JOIN (
                SELECT
                    product_id,
                    COALESCE(SUM(quantity_sold), 0) AS quantity_sold,
                    COALESCE(SUM(total_sale), 0) AS total_sale
                FROM total_sale
                WHERE admin_id = :admin_id
                GROUP BY product_id
            ) ts_agg
                ON p.product_id = ts_agg.product_id
            {$latestRevenueJoin}
            WHERE p.admin_id = :admin_id
            ORDER BY quantity_sold DESC, total_sale DESC, p.product_id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':admin_id' => (int) $adminId]);
    $rawProducts = $stmt->fetchAll();

    $movingProducts = [];
    $nonMovingProducts = [];

    foreach ($rawProducts as $row) {
        $qtySold = (int) $row['quantity_sold'];
        $saleAmount = round((float) $row['total_sale'], 2);
        $inputRevenue = round((float) $row['input_revenue'], 2);
        $productRevenue = round($qtySold * $inputRevenue, 2);

        $row['quantity_sold'] = $qtySold;
        $row['total_sale'] = $saleAmount;
        $row['input_revenue'] = $inputRevenue;
        $row['product_revenue'] = $productRevenue;

        $totalCatalogSale += $saleAmount;
        $totalCatalogQtySold += $qtySold;
        $totalCatalogRevenue += $productRevenue;

        // ABC moving logic is based strictly on products that have sold, sale, or revenue
        if ($qtySold > 0 || $saleAmount > 0.0 || $productRevenue > 0.0) {
            $movingProducts[] = $row;
        } else {
            $nonMovingProducts[] = $row;
        }
    }

    $totalCatalogSale = round($totalCatalogSale, 2);
    $totalCatalogRevenue = round($totalCatalogRevenue, 2);

    // Sort moving products:
    // Class A: High revenue / high quantity sold
    // Class B: High revenue / high sale but low sold quantity
    usort($movingProducts, static function (array $a, array $b): int {
        $revCmp = ((float) $b['product_revenue']) <=> ((float) $a['product_revenue']);
        if ($revCmp !== 0) {
            return $revCmp;
        }
        $qtyCmp = ((int) $b['quantity_sold']) <=> ((int) $a['quantity_sold']);
        if ($qtyCmp !== 0) {
            return $qtyCmp;
        }
        $saleCmp = ((float) $b['total_sale']) <=> ((float) $a['total_sale']);
        if ($saleCmp !== 0) {
            return $saleCmp;
        }
        return ((int) $a['product_id']) <=> ((int) $b['product_id']);
    });

    // ABC targets are calculated from $movingCount (even if total products >= 9)
    $movingCount = count($movingProducts);

    $fixedTargets = [
        0  => [0, 0],
        1  => [1, 0],
        2  => [1, 1],
        3  => [1, 1],
        4  => [1, 1],
        5  => [1, 2],
        6  => [2, 2],
        7  => [2, 2],
        8  => [2, 3],
        9  => [3, 3],
        10 => [3, 3],
        11 => [3, 4],
    ];

    if (isset($fixedTargets[$movingCount])) {
        [$targetA, $targetB] = $fixedTargets[$movingCount];
    } else {
        $block = (int) floor($movingCount / 3);
        $rem = $movingCount % 3;
        $targetA = $block;
        $targetB = $block + ($rem === 2 ? 1 : 0);
    }

    if (($targetA + $targetB) > $movingCount) {
        $targetB = max(0, $movingCount - $targetA);
    }

    $classAItems = [];
    $classBItems = [];
    $classCItems = [];

    foreach ($movingProducts as $prod) {
        if (count($classAItems) < $targetA) {
            $prod['abc_class'] = 'Class A';
            $classAItems[] = $prod;
        } elseif (count($classBItems) < $targetB) {
            $prod['abc_class'] = 'Class B';
            $classBItems[] = $prod;
        } else {
            $prod['abc_class'] = 'Class C';
            $classCItems[] = $prod;
        }
    }

    // Non-moving products are automatically Class C
    foreach ($nonMovingProducts as $prod) {
        $prod['abc_class'] = 'Class C';
        $classCItems[] = $prod;
    }

    $rankCounter = 1;
    foreach ($classAItems as $prod) {
        $prod['rank_position'] = $rankCounter++;
        $items[] = $prod;
        $countA++;
    }
    foreach ($classBItems as $prod) {
        $prod['rank_position'] = $rankCounter++;
        $items[] = $prod;
        $countB++;
    }
    foreach ($classCItems as $prod) {
        $prod['rank_position'] = (
            (int) $prod['quantity_sold'] > 0
            || (float) $prod['total_sale'] > 0.0
            || (float) $prod['product_revenue'] > 0.0
        ) ? $rankCounter++ : '-';
        $items[] = $prod;
        $countC++;
    }

    if ($selectedClass !== '') {
        foreach ($items as $item) {
            if ($item['abc_class'] === $selectedClass) {
                $filteredItems[] = $item;
            }
        }
    } else {
        $filteredItems = $items;
    }
} catch (PDOException $e) {
    $error = 'Database error: ' . $e->getMessage();
}

if ($storeName === '') {
    $storeName = 'Store Name';
}

$urlClassA = $selectedClass === 'Class A' ? 'abc_analysis.php' : 'abc_analysis.php?class=' . urlencode('Class A');
$urlClassB = $selectedClass === 'Class B' ? 'abc_analysis.php' : 'abc_analysis.php?class=' . urlencode('Class B');
$urlClassC = $selectedClass === 'Class C' ? 'abc_analysis.php' : 'abc_analysis.php?class=' . urlencode('Class C');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin ABC Analysis</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/Analysis/CSS/abc_analysis.css">
    <style>
        .summary_cards a.card_filter_link {
            display: block;
            text-decoration: none;
            color: inherit;
            border-radius: inherit;
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }

        .summary_cards a.card_filter_link:hover {
            transform: translateY(-2px);
        }

        .summary_cards .active_filter_card {
            outline: 2px solid #6d44a6;
            box-shadow: 0 0 0 3px rgba(109, 68, 166, 0.2);
        }

        .abc_card_header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 14px;
        }

        .abc_card_header h2 {
            margin: 0;
        }

        .reset_class_filter {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 6px;
            background-color: #6d44a6;
            color: #ffffff;
            text-decoration: none;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .reset_class_filter:hover {
            background-color: #533478;
        }
    </style>
</head>
<body>
    <div class="side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Dashboard/index.php">Dashboard</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/add_product.php">Products</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Employee/add_cashier.php">Cashiers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/abc_analysis.php" class="active" style="background-color: #6d44a6; color: #ffffff;">ABC Analysis</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php">Forecasting</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1>ABC Inventory Analysis</h1>

        <?php if ($error !== ''): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <div class="summary_cards">
            <div class="<?= $selectedClass === 'Class A' ? 'active_filter_card' : '' ?>">
                <a href="<?= htmlspecialchars($urlClassA, ENT_QUOTES, 'UTF-8') ?>" class="card_filter_link" title="Filter table by Class A">
                    <h3>Class A Products</h3>
                    <p><?= htmlspecialchars((string) $countA, ENT_QUOTES, 'UTF-8') ?></p>
                </a>
            </div>
            <div class="<?= $selectedClass === 'Class B' ? 'active_filter_card' : '' ?>">
                <a href="<?= htmlspecialchars($urlClassB, ENT_QUOTES, 'UTF-8') ?>" class="card_filter_link" title="Filter table by Class B">
                    <h3>Class B Products</h3>
                    <p><?= htmlspecialchars((string) $countB, ENT_QUOTES, 'UTF-8') ?></p>
                </a>
            </div>
            <div class="<?= $selectedClass === 'Class C' ? 'active_filter_card' : '' ?>">
                <a href="<?= htmlspecialchars($urlClassC, ENT_QUOTES, 'UTF-8') ?>" class="card_filter_link" title="Filter table by Class C">
                    <h3>Class C Products</h3>
                    <p><?= htmlspecialchars((string) $countC, ENT_QUOTES, 'UTF-8') ?></p>
                </a>
            </div>
            <div>
                <h3>Total Quantity Sold</h3>
                <p><?= htmlspecialchars((string) $totalCatalogQtySold, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div>
                <h3>Total Revenue</h3>
                <p>₱<?= htmlspecialchars(number_format($totalCatalogRevenue, 2), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </div>

        <div class="abc_table_card">
            <div class="abc_card_header">
                <h2>
                    Product ABC Classification
                    <?= $selectedClass !== '' ? ' — ' . htmlspecialchars($selectedClass, ENT_QUOTES, 'UTF-8') : '' ?>
                </h2>
                <?php if ($selectedClass !== ''): ?>
                    <a href="abc_analysis.php" class="reset_class_filter">Show All Classes</a>
                <?php endif; ?>
            </div>

            <?php if (empty($filteredItems)): ?>
                <p>
                    <?= $selectedClass !== ''
                        ? 'No products belong to ' . htmlspecialchars($selectedClass, ENT_QUOTES, 'UTF-8') . '.'
                        : 'No products found for this store.' ?>
                </p>
            <?php else: ?>
                <table border="1" cellpadding="6" cellspacing="0">
                    <thead>
                        <tr>
                            <th>Revenue Rank</th>
                            <th>Product Name</th>
                            <th>Category</th>
                            <th>Unit</th>
                            <th>Current Stock</th>
                            <th>Quantity Sold</th>
                            <th>Total Sale</th>
                            <th>Total Revenue</th>
                            <th>ABC Class</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredItems as $item): ?>
                            <?php
                                $cls = $item['abc_class'];
                                $badgeClass = $cls === 'Class A' ? 'class-a' : ($cls === 'Class B' ? 'class-b' : 'class-c');
                            ?>
                            <tr>
                                <td><?= htmlspecialchars((string) $item['rank_position'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $item['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $item['product_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $item['product_unit'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $item['product_quantity'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $item['quantity_sold'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>₱<?= htmlspecialchars(number_format((float) $item['total_sale'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>₱<?= htmlspecialchars(number_format((float) $item['product_revenue'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <span class="badge <?= htmlspecialchars($badgeClass, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($cls, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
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