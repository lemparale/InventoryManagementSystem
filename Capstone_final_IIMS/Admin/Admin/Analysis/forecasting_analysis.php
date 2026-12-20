<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = '';
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;
$storeName = $_SESSION['admin_store_name'] ?? '';
$forecastRows = [];
$filteredForecastRows = [];

$needStockCount = 0;
$lowStockCount = 0;
$sufficientStockCount = 0;
$totalMonthSold = 0;
$totalForecastedDemand = 0;

$monthNames = [
    'all' => 'All Months',
    1     => 'January',
    2     => 'February',
    3     => 'March',
    4     => 'April',
    5     => 'May',
    6     => 'June',
    7     => 'July',
    8     => 'August',
    9     => 'September',
    10    => 'October',
    11    => 'November',
    12    => 'December',
];

$statusMap = [
    'need_stock' => 'Need to Stock',
    'low_stock'  => 'Low Stock',
    'sufficient' => 'Sufficient Stock',
];

$rawMonth = $_GET['month'] ?? (string) date('n');
if ($rawMonth === 'all') {
    $selectedMonth = 'all';
} else {
    $monthInt = (int) $rawMonth;
    $selectedMonth = ($monthInt >= 1 && $monthInt <= 12) ? (string) $monthInt : (string) date('n');
}

$rawYear = $_GET['year'] ?? (string) date('Y');
$selectedYear = ($rawYear === 'all' || ctype_digit((string) $rawYear)) ? (string) $rawYear : (string) date('Y');

$rawStatus = strtolower(trim((string) ($_GET['status'] ?? 'all')));
$selectedStatus = array_key_exists($rawStatus, $statusMap) ? $rawStatus : 'all';

$availableYears = [];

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

    // Collect distinct years from total_sale and products for the Year filter
    $yearSql = "SELECT yr FROM (
                    SELECT DISTINCT YEAR(created_at) AS yr
                    FROM total_sale
                    WHERE admin_id = :admin_id_ts AND created_at IS NOT NULL
                    UNION
                    SELECT DISTINCT YEAR(created_at) AS yr
                    FROM products
                    WHERE admin_id = :admin_id_prod AND created_at IS NOT NULL
                ) years_union
                WHERE yr IS NOT NULL
                ORDER BY yr DESC";
    $yearStmt = $pdo->prepare($yearSql);
    $yearStmt->execute([
        ':admin_id_ts'   => (int) $adminId,
        ':admin_id_prod' => (int) $adminId,
    ]);
    foreach ($yearStmt->fetchAll() as $yrRow) {
        if (!empty($yrRow['yr'])) {
            $availableYears[] = (int) $yrRow['yr'];
        }
    }
    $currentYearInt = (int) date('Y');
    if (!in_array($currentYearInt, $availableYears, true)) {
        array_unshift($availableYears, $currentYearInt);
    }

    // Sales velocity query filtered by selected month and year
    $joinDateConditions = ["ts.created_at IS NOT NULL"];
    $params = [
        ':admin_id_join'  => (int) $adminId,
        ':admin_id_where' => (int) $adminId,
    ];

    if ($selectedMonth !== 'all') {
        $joinDateConditions[] = "MONTH(ts.created_at) = :month";
        $params[':month'] = (int) $selectedMonth;
    }

    if ($selectedYear !== 'all') {
        $joinDateConditions[] = "YEAR(ts.created_at) = :year";
        $params[':year'] = (int) $selectedYear;
    }

    $joinDateSql = implode(' AND ', $joinDateConditions);

    $sql = "SELECT
                p.product_id,
                p.product_name,
                p.product_category,
                p.product_unit,
                p.product_price,
                p.product_quantity,
                COALESCE(SUM(ts.quantity_sold), 0) AS month_sold
            FROM products p
            LEFT JOIN total_sale ts
                ON p.product_id = ts.product_id
                AND ts.admin_id = :admin_id_join
                AND {$joinDateSql}
            WHERE p.admin_id = :admin_id_where
            GROUP BY
                p.product_id,
                p.product_name,
                p.product_category,
                p.product_unit,
                p.product_price,
                p.product_quantity
            ORDER BY p.product_name ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        $monthSold = (int) $row['month_sold'];
        $currentStock = (int) $row['product_quantity'];

        $avgWeeklyDemand = round($monthSold / 4.0, 1);
        $forecastedDemand = (int) ceil($monthSold * 1.10);

        if ($currentStock === 0) {
            $statusKey = 'need_stock';
            $statusLabel = 'Need to Stock';
            $statusClass = 'status-need-stock';
            $needStockCount++;
        } elseif ($currentStock <= 25) {
            $statusKey = 'low_stock';
            $statusLabel = 'Low Stock';
            $statusClass = 'status-low-stock';
            $lowStockCount++;
        } else {
            $statusKey = 'sufficient';
            $statusLabel = 'Sufficient Stock';
            $statusClass = 'status-sufficient';
            $sufficientStockCount++;
        }

        $totalMonthSold += $monthSold;
        $totalForecastedDemand += $forecastedDemand;

        $itemData = [
            'product_id'        => (int) $row['product_id'],
            'product_name'      => (string) $row['product_name'],
            'product_category'  => (string) $row['product_category'],
            'product_unit'      => (string) $row['product_unit'],
            'current_stock'     => $currentStock,
            'month_sold'        => $monthSold,
            'avg_weekly_demand' => $avgWeeklyDemand,
            'forecasted_demand' => $forecastedDemand,
            'status_key'        => $statusKey,
            'status_label'      => $statusLabel,
            'status_class'      => $statusClass,
        ];

        $forecastRows[] = $itemData;

        // Keep only products matching the clicked stock status card
        if ($selectedStatus === 'all' || $selectedStatus === $statusKey) {
            $filteredForecastRows[] = $itemData;
        }
    }
} catch (PDOException $e) {
    $error = 'Database error: ' . $e->getMessage();
}

if ($storeName === '') {
    $storeName = 'Store Name';
}

$buildFilterUrl = static function (string $statusOverride) use ($selectedMonth, $selectedYear): string {
    $query = [
        'month' => $selectedMonth,
        'year'  => $selectedYear,
    ];
    if ($statusOverride !== 'all') {
        $query['status'] = $statusOverride;
    }
    return 'forecasting_analysis.php?' . http_build_query($query);
};

$needStockUrl = $buildFilterUrl($selectedStatus === 'need_stock' ? 'all' : 'need_stock');
$lowStockUrl = $buildFilterUrl($selectedStatus === 'low_stock' ? 'all' : 'low_stock');
$sufficientStockUrl = $buildFilterUrl($selectedStatus === 'sufficient' ? 'all' : 'sufficient');
$showAllStatusUrl = $buildFilterUrl('all');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Forecasting</title>
    <link rel="stylesheet" href="forecasting_analysis.css">
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/Analysis/CSS/forecasting_analysis.css">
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
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Forecasting</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1>Demand Forecasting</h1>

        <?php if ($error !== ''): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <form class="forecast_filter_bar" method="GET" action="forecasting_analysis.php">
            <?php if ($selectedStatus !== 'all'): ?>
                <input type="hidden" name="status" value="<?= htmlspecialchars($selectedStatus, ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>

            <label for="month">Month:</label>
            <select id="month" name="month">
                <?php foreach ($monthNames as $mKey => $mLabel): ?>
                    <option value="<?= htmlspecialchars((string) $mKey, ENT_QUOTES, 'UTF-8') ?>" <?= $selectedMonth === (string) $mKey ? 'selected' : '' ?>>
                        <?= htmlspecialchars($mLabel, ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="year">Year:</label>
            <select id="year" name="year">
                <option value="all" <?= $selectedYear === 'all' ? 'selected' : '' ?>>All Years</option>
                <?php foreach ($availableYears as $yr): ?>
                    <option value="<?= $yr ?>" <?= $selectedYear === (string) $yr ? 'selected' : '' ?>>
                        <?= $yr ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit">Filter</button>
            <a href="forecasting_analysis.php">Reset</a>
        </form>

        <div class="forecast_cards">
            <div>
                <h3>1-Month Sold</h3>
                <p><?= htmlspecialchars((string) $totalMonthSold, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div>
                <h3>Forecasted Demand</h3>
                <p><?= htmlspecialchars((string) $totalForecastedDemand, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div class="<?= $selectedStatus === 'need_stock' ? 'active-status-card' : '' ?>">
                <a href="<?= htmlspecialchars($needStockUrl, ENT_QUOTES, 'UTF-8') ?>" title="Show only Need to Stock products">
                    <h3>Need to Stock</h3>
                    <p><?= htmlspecialchars((string) $needStockCount, ENT_QUOTES, 'UTF-8') ?></p>
                </a>
            </div>
            <div class="<?= $selectedStatus === 'low_stock' ? 'active-status-card' : '' ?>">
                <a href="<?= htmlspecialchars($lowStockUrl, ENT_QUOTES, 'UTF-8') ?>" title="Show only Low Stock products">
                    <h3>Low Stock</h3>
                    <p><?= htmlspecialchars((string) $lowStockCount, ENT_QUOTES, 'UTF-8') ?></p>
                </a>
            </div>
            <div class="<?= $selectedStatus === 'sufficient' ? 'active-status-card' : '' ?>">
                <a href="<?= htmlspecialchars($sufficientStockUrl, ENT_QUOTES, 'UTF-8') ?>" title="Show only Sufficient Stock products">
                    <h3>Sufficient Stock</h3>
                    <p><?= htmlspecialchars((string) $sufficientStockCount, ENT_QUOTES, 'UTF-8') ?></p>
                </a>
            </div>
        </div>

        <div class="forecast_table_card">
            <h2>
                Product 1-Month Sales Velocity &amp; Stock Forecast
                <?= $selectedStatus !== 'all' ? ' — ' . htmlspecialchars($statusMap[$selectedStatus], ENT_QUOTES, 'UTF-8') : '' ?>
            </h2>

            <?php if ($selectedStatus !== 'all'): ?>
                <p>
                    Showing only <strong><?= htmlspecialchars($statusMap[$selectedStatus], ENT_QUOTES, 'UTF-8') ?></strong> products (<?= count($filteredForecastRows) ?>).
                    <a href="<?= htmlspecialchars($showAllStatusUrl, ENT_QUOTES, 'UTF-8') ?>">Show All</a>
                </p>
            <?php endif; ?>

            <?php if (empty($filteredForecastRows)): ?>
                <p>No products found for this filter.</p>
            <?php else: ?>
                <table border="1" cellpadding="6" cellspacing="0">
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Product Name</th>
                            <th>Category</th>
                            <th>Unit</th>
                            <th>Current Stock</th>
                            <th>1-Month Sold</th>
                            <th>Avg Weekly Demand</th>
                            <th>Forecasted Demand</th>
                            <th>Stock Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredForecastRows as $index => $item): ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><?= htmlspecialchars($item['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($item['product_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($item['product_unit'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $item['current_stock'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $item['month_sold'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars(number_format((float) $item['avg_weekly_demand'], 1), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $item['forecasted_demand'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <span class="status_badge <?= htmlspecialchars($item['status_class'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($item['status_label'], ENT_QUOTES, 'UTF-8') ?>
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