<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = '';
$storeName = $_SESSION['admin_store_name'] ?? '';
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1;

$totalProducts = 0;
$totalCashier = 0;
$totalSales = 0.0;
$totalExpenses = 0.0;
$totalRevenue = 0.0;

// Filter parameters (GET so Filter / Reset / CSV Export work cleanly)
$inMonth = isset($_GET['in_month']) && $_GET['in_month'] !== '' ? (int) $_GET['in_month'] : 1;
$toMonth = isset($_GET['to_month']) && $_GET['to_month'] !== '' ? (int) $_GET['to_month'] : 12;
$selectedYear = $_GET['year'] ?? 'all';
$exportCsv = isset($_GET['export']) && $_GET['export'] === 'csv';

if ($inMonth < 1 || $inMonth > 12) {
    $inMonth = 1;
}
if ($toMonth < 1 || $toMonth > 12) {
    $toMonth = 12;
}
if ($inMonth > $toMonth) {
    $tempMonth = $inMonth;
    $inMonth = $toMonth;
    $toMonth = $tempMonth;
}

$monthNames = [
    1  => 'January',
    2  => 'February',
    3  => 'March',
    4  => 'April',
    5  => 'May',
    6  => 'June',
    7  => 'July',
    8  => 'August',
    9  => 'September',
    10 => 'October',
    11 => 'November',
    12 => 'December',
];

$shortMonthNames = [
    1  => 'Jan',
    2  => 'Feb',
    3  => 'Mar',
    4  => 'Apr',
    5  => 'May',
    6  => 'Jun',
    7  => 'Jul',
    8  => 'Aug',
    9  => 'Sep',
    10 => 'Oct',
    11 => 'Nov',
    12 => 'Dec',
];

$availableYears = [];
$monthlySalesSeries = [];
$monthlyExpensesSeries = [];
$monthlyRevenueSeries = [];
$top15Products = [];
$categorySalesMap = [];

for ($m = $inMonth; $m <= $toMonth; $m++) {
    $monthlySalesSeries[$m] = 0.0;
    $monthlyExpensesSeries[$m] = 0.0;
    $monthlyRevenueSeries[$m] = 0.0;
}

// Reusable MariaDB/MySQL subquery for latest revenue per (product_id, admin_id)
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
  ON rev_latest.product_id = ts.product_id
 AND rev_latest.admin_id = ts.admin_id";

try {
    $pdo = getDatabaseConnection();

    $adminIntId = (int) $adminId;

    // Fetch admin_store_name from user_admin if not already stored in session
    if ($storeName === '' && $adminIntId > 0) {
        $stmt = $pdo->prepare(
            "SELECT admin_store_name FROM user_admin WHERE admin_id = :admin_id LIMIT 1"
        );
        $stmt->execute([':admin_id' => $adminIntId]);
        $row = $stmt->fetch();

        if ($row) {
            $storeName = (string) $row['admin_store_name'];
            $_SESSION['admin_store_name'] = $storeName;
        }
    }

    if ($adminIntId > 0) {
        // Total Products (store-wide)
        $prodStmt = $pdo->prepare(
            "SELECT COUNT(*) AS total FROM products WHERE admin_id = :admin_id"
        );
        $prodStmt->execute([':admin_id' => $adminIntId]);
        $totalProducts = (int) ($prodStmt->fetchColumn() ?? 0);

        // Total Cashiers (store-wide)
        $cashierStmt = $pdo->prepare(
            "SELECT COUNT(*) AS total FROM user_cashier WHERE admin_id = :admin_id"
        );
        $cashierStmt->execute([':admin_id' => $adminIntId]);
        $totalCashier = (int) ($cashierStmt->fetchColumn() ?? 0);

        // Collect distinct years from total_sale and expenses for the Year selector
        $yearSql = "SELECT yr FROM (
                        SELECT DISTINCT YEAR(created_at) AS yr
                        FROM total_sale
                        WHERE admin_id = :admin_id_ts AND created_at IS NOT NULL
                        UNION
                        SELECT DISTINCT YEAR(created_at) AS yr
                        FROM expenses
                        WHERE admin_id = :admin_id_exp AND created_at IS NOT NULL
                    ) years_union
                    WHERE yr IS NOT NULL
                    ORDER BY yr DESC";
        $yearStmt = $pdo->prepare($yearSql);
        $yearStmt->execute([
            ':admin_id_ts'  => $adminIntId,
            ':admin_id_exp' => $adminIntId,
        ]);
        foreach ($yearStmt->fetchAll() as $yrRow) {
            if (!empty($yrRow['yr'])) {
                $availableYears[] = (int) $yrRow['yr'];
            }
        }

        $yearFilterClause = '';
        $tsYearClause = '';
        $filterParams = [
            ':admin_id' => $adminIntId,
            ':in_month' => $inMonth,
            ':to_month' => $toMonth,
        ];
        if ($selectedYear !== 'all' && ctype_digit((string) $selectedYear)) {
            $yearFilterClause = " AND YEAR(created_at) = :yr";
            $tsYearClause = " AND YEAR(ts.created_at) = :yr";
            $filterParams[':yr'] = (int) $selectedYear;
        }

        // Filtered Total Sales card
        $salesSql = "SELECT COALESCE(SUM(total_sale), 0) AS total
                     FROM total_sale
                     WHERE admin_id = :admin_id
                       AND created_at IS NOT NULL
                       AND MONTH(created_at) BETWEEN :in_month AND :to_month
                       {$yearFilterClause}";
        $salesStmt = $pdo->prepare($salesSql);
        $salesStmt->execute($filterParams);
        $totalSales = round((float) ($salesStmt->fetchColumn() ?? 0), 2);

        // Filtered Total Expenses card
        $expSql = "SELECT COALESCE(SUM(total_expenses), 0) AS total
                   FROM expenses
                   WHERE admin_id = :admin_id
                     AND created_at IS NOT NULL
                     AND MONTH(created_at) BETWEEN :in_month AND :to_month
                     {$yearFilterClause}";
        $expStmt = $pdo->prepare($expSql);
        $expStmt->execute($filterParams);
        $totalExpenses = round((float) ($expStmt->fetchColumn() ?? 0), 2);

        // Filtered Total Revenue card = SUM(product_sold * input_revenue)
        $revSql = "SELECT COALESCE(SUM(ts.quantity_sold * COALESCE(rev_latest.latest_input_revenue, 0)), 0) AS total
                   FROM total_sale ts
                   {$latestRevenueJoin}
                   WHERE ts.admin_id = :admin_id
                     AND ts.created_at IS NOT NULL
                     AND MONTH(ts.created_at) BETWEEN :in_month AND :to_month
                     {$tsYearClause}";
        $revStmt = $pdo->prepare($revSql);
        $revStmt->execute($filterParams);
        $totalRevenue = round((float) ($revStmt->fetchColumn() ?? 0), 2);

        // Monthly Sales
        $mSalesSql = "SELECT
                        MONTH(created_at) AS m,
                        COALESCE(SUM(total_sale), 0) AS total
                      FROM total_sale
                      WHERE admin_id = :admin_id
                        AND created_at IS NOT NULL
                        AND MONTH(created_at) BETWEEN :in_month AND :to_month
                        {$yearFilterClause}
                      GROUP BY MONTH(created_at)";
        $mSalesStmt = $pdo->prepare($mSalesSql);
        $mSalesStmt->execute($filterParams);
        foreach ($mSalesStmt->fetchAll() as $mRow) {
            $mNum = (int) $mRow['m'];
            if (isset($monthlySalesSeries[$mNum])) {
                $monthlySalesSeries[$mNum] = round((float) $mRow['total'], 2);
            }
        }

        // Monthly Expenses
        $mExpSql = "SELECT
                      MONTH(created_at) AS m,
                      COALESCE(SUM(total_expenses), 0) AS total
                    FROM expenses
                    WHERE admin_id = :admin_id
                      AND created_at IS NOT NULL
                      AND MONTH(created_at) BETWEEN :in_month AND :to_month
                      {$yearFilterClause}
                    GROUP BY MONTH(created_at)";
        $mExpStmt = $pdo->prepare($mExpSql);
        $mExpStmt->execute($filterParams);
        foreach ($mExpStmt->fetchAll() as $eRow) {
            $mNum = (int) $eRow['m'];
            if (isset($monthlyExpensesSeries[$mNum])) {
                $monthlyExpensesSeries[$mNum] = round((float) $eRow['total'], 2);
            }
        }

        // Monthly Revenue = SUM(product_sold * input_revenue) per month
        $mRevSql = "SELECT
                      MONTH(ts.created_at) AS m,
                      COALESCE(SUM(ts.quantity_sold * COALESCE(rev_latest.latest_input_revenue, 0)), 0) AS total
                    FROM total_sale ts
                    {$latestRevenueJoin}
                    WHERE ts.admin_id = :admin_id
                      AND ts.created_at IS NOT NULL
                      AND MONTH(ts.created_at) BETWEEN :in_month AND :to_month
                      {$tsYearClause}
                    GROUP BY MONTH(ts.created_at)";
        $mRevStmt = $pdo->prepare($mRevSql);
        $mRevStmt->execute($filterParams);
        foreach ($mRevStmt->fetchAll() as $rRow) {
            $mNum = (int) $rRow['m'];
            if (isset($monthlyRevenueSeries[$mNum])) {
                $monthlyRevenueSeries[$mNum] = round((float) $rRow['total'], 2);
            }
        }

        // Top 15 Selling Products ranked using the exact same ABC Analysis logic
        $topProdSql = "SELECT
                        p.product_id,
                        p.product_name,
                        p.product_category,
                        p.product_price,
                        COALESCE(SUM(ts.quantity_sold), 0) AS quantity_sold,
                        COALESCE(SUM(ts.total_sale), 0) AS total_sale,
                        COALESCE(rev_latest.latest_input_revenue, 0) AS input_revenue
                       FROM products p
                       INNER JOIN total_sale ts
                         ON p.product_id = ts.product_id
                        AND ts.admin_id = :admin_id
                       {$latestRevenueJoin}
                       WHERE p.admin_id = :admin_id
                         AND ts.created_at IS NOT NULL
                         AND MONTH(ts.created_at) BETWEEN :in_month AND :to_month
                         {$tsYearClause}
                       GROUP BY
                        p.product_id,
                        p.product_name,
                        p.product_category,
                        p.product_price,
                        rev_latest.latest_input_revenue
                       HAVING COALESCE(SUM(ts.quantity_sold), 0) > 0";
        $topProdStmt = $pdo->prepare($topProdSql);
        $topProdStmt->execute($filterParams);
        $activeProducts = [];

        foreach ($topProdStmt->fetchAll() as $row) {
            $qtySold = (int) $row['quantity_sold'];
            $saleAmount = round((float) $row['total_sale'], 2);
            $inputRevenue = round((float) $row['input_revenue'], 2);
            $productRevenue = round($qtySold * $inputRevenue, 2);

            $row['quantity_sold'] = $qtySold;
            $row['total_sale'] = $saleAmount;
            $row['input_revenue'] = $inputRevenue;
            $row['product_revenue'] = $productRevenue;
            $activeProducts[] = $row;
        }

        // Same comparator as abc_analysis.php
        usort($activeProducts, function (array $a, array $b): int {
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

        $activeCount = count($activeProducts);
        $tierSize = $activeCount > 0 ? (int) ceil($activeCount / 3) : 0;

        $sumQty = 0;
        $sumRev = 0.0;
        $sumSale = 0.0;
        foreach ($activeProducts as $p) {
            $sumQty += (int) $p['quantity_sold'];
            $sumRev += (float) $p['product_revenue'];
            $sumSale += (float) $p['total_sale'];
        }
        $avgQty = $activeCount > 0 ? ($sumQty / $activeCount) : 0.0;
        $avgRev = $activeCount > 0 ? ($sumRev / $activeCount) : 0.0;
        $avgSale = $activeCount > 0 ? ($sumSale / $activeCount) : 0.0;

        $classAItems = [];
        $classBItems = [];
        $classCItems = [];

        foreach ($activeProducts as $index => $prod) {
            $qtySold = (int) $prod['quantity_sold'];
            $prodRev = (float) $prod['product_revenue'];
            $prodSale = (float) $prod['total_sale'];

            $isLowMovement = (
                $qtySold <= 1
                || ($qtySold < ($avgQty * 0.4) && $prodRev < ($avgRev * 0.4) && $prodSale < ($avgSale * 0.4))
                || $index >= ($tierSize * 2)
            );

            $isHighRevOrSaleWithLowerQty = (
                ($prodRev >= $avgRev || $prodSale >= $avgSale)
                && $qtySold < $avgQty
            );

            if ($isLowMovement) {
                $classCItems[] = $prod;
            } elseif ($isHighRevOrSaleWithLowerQty) {
                $classBItems[] = $prod;
            } elseif ($index < $tierSize || ($prodRev >= $avgRev && $qtySold >= $avgQty)) {
                $classAItems[] = $prod;
            } else {
                $classBItems[] = $prod;
            }
        }

        $rankedProducts = [];
        $rankCounter = 1;
        foreach (array_merge($classAItems, $classBItems, $classCItems) as $prod) {
            $prod['rank_position'] = $rankCounter++;
            $rankedProducts[] = $prod;
        }
        $top15Products = array_slice($rankedProducts, 0, 15);

        // Sales by Category (filtered by selected month range and year)
        $catSql = "SELECT
                    p.product_category,
                    COALESCE(SUM(ts.total_sale), 0) AS category_sales
                   FROM total_sale ts
                   INNER JOIN products p
                     ON ts.product_id = p.product_id
                    AND p.admin_id = :admin_id
                   WHERE ts.admin_id = :admin_id
                     AND ts.created_at IS NOT NULL
                     AND MONTH(ts.created_at) BETWEEN :in_month AND :to_month
                     {$tsYearClause}
                   GROUP BY p.product_category
                   HAVING COALESCE(SUM(ts.total_sale), 0) > 0
                   ORDER BY category_sales DESC, p.product_category ASC";
        $catStmt = $pdo->prepare($catSql);
        $catStmt->execute($filterParams);
        foreach ($catStmt->fetchAll() as $catRow) {
            $catName = (string) ($catRow['product_category'] ?? 'Uncategorized');
            $categorySalesMap[$catName] = round((float) $catRow['category_sales'], 2);
        }
    }
} catch (PDOException $e) {
    $error = 'Database error: ' . $e->getMessage();
    if ($storeName === '') {
        $storeName = 'Store Name Unavailable';
    }
}

if ($storeName === '') {
    $storeName = 'Store Name';
}

if ($exportCsv && $error === '') {
    $yearLabel = ($selectedYear !== 'all' && ctype_digit((string) $selectedYear)) ? $selectedYear : 'All_Years';
    $filename = 'dashboard_report_' . $monthNames[$inMonth] . '_to_' . $monthNames[$toMonth] . '_' . $yearLabel . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, ['Month', 'Total Sales (₱)', 'Total Expenses (₱)', 'Total Revenue (₱)']);
    for ($m = $inMonth; $m <= $toMonth; $m++) {
        $mSale = number_format((float) ($monthlySalesSeries[$m] ?? 0.0), 2, '.', '');
        $mExp = number_format((float) ($monthlyExpensesSeries[$m] ?? 0.0), 2, '.', '');
        $mRev = number_format((float) ($monthlyRevenueSeries[$m] ?? 0.0), 2, '.', '');
        fputcsv($output, [$monthNames[$m], $mSale, $mExp, $mRev]);
    }

    fputcsv($output, []);
    fputcsv($output, ['Rank', 'Top 15 Selling Products', 'Category', 'Unit Price (₱)', 'Total Quantity Sold', 'Total Sale (₱)', 'Total Revenue (₱)']);
    foreach ($top15Products as $prod) {
        fputcsv($output, [
            (int) $prod['rank_position'],
            (string) $prod['product_name'],
            (string) $prod['product_category'],
            number_format((float) $prod['product_price'], 2, '.', ''),
            (int) $prod['quantity_sold'],
            number_format((float) $prod['total_sale'], 2, '.', ''),
            number_format((float) $prod['product_revenue'], 2, '.', ''),
        ]);
    }

    fclose($output);
    exit;
}

$chartLabels = [];
$chartSalesData = [];
$chartExpensesData = [];
$chartRevenueData = [];
for ($m = $inMonth; $m <= $toMonth; $m++) {
    $chartLabels[] = $shortMonthNames[$m];
    $chartSalesData[] = $monthlySalesSeries[$m] ?? 0.0;
    $chartExpensesData[] = $monthlyExpensesSeries[$m] ?? 0.0;
    $chartRevenueData[] = $monthlyRevenueSeries[$m] ?? 0.0;
}

$categoryLabels = array_keys($categorySalesMap);
$categoryValues = array_values($categorySalesMap);

$csvQueryString = http_build_query([
    'in_month' => $inMonth,
    'to_month' => $toMonth,
    'year'     => $selectedYear,
    'export'   => 'csv',
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/Dashboard/CSS/ind.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body>
    <div class="side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="index.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Dashboard</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/add_product.php">Products</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Employee/add_cashier.php">Cashiers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/abc_analysis.php">ABC Analysis</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php">Forecasting</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <?php if ($error !== ''): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <div class="card">
            <div class="total_products">
                <h3>Total Products</h3>
                <p><?= htmlspecialchars((string) $totalProducts, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div class="total_cashier">
                <h3>Total Cashiers</h3>
                <p><?= htmlspecialchars((string) $totalCashier, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div class="total_sales">
                <h3>Total Sales</h3>
                <p>₱<?= htmlspecialchars(number_format($totalSales, 2), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div class="total_expenses">
                <h3>Total Expenses</h3>
                <p>₱<?= htmlspecialchars(number_format($totalExpenses, 2), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div class="total_revenue">
                <h3>Total Revenue</h3>
                <p>₱<?= htmlspecialchars(number_format($totalRevenue, 2), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </div>

        <form class="chart_filter_bar" method="GET" action="index.php">
            <label for="in_month">In Month:</label>
            <select id="in_month" name="in_month">
                <?php foreach ($monthNames as $mNum => $mLabel): ?>
                    <option value="<?= $mNum ?>" <?= $inMonth === $mNum ? 'selected' : '' ?>>
                        <?= htmlspecialchars($mLabel, ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="to_month">To Month:</label>
            <select id="to_month" name="to_month">
                <?php foreach ($monthNames as $mNum => $mLabel): ?>
                    <option value="<?= $mNum ?>" <?= $toMonth === $mNum ? 'selected' : '' ?>>
                        <?= htmlspecialchars($mLabel, ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="year">Year:</label>
            <select id="year" name="year">
                <option value="all" <?= $selectedYear === 'all' ? 'selected' : '' ?>>All Years</option>
                <?php foreach ($availableYears as $yr): ?>
                    <option value="<?= $yr ?>" <?= (string) $selectedYear === (string) $yr ? 'selected' : '' ?>>
                        <?= $yr ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="btn_filter">Filter</button>
            <a href="index.php" class="btn_reset">Reset</a>
            <a href="index.php?<?= htmlspecialchars($csvQueryString, ENT_QUOTES, 'UTF-8') ?>" class="btn_csv">Download CSV</a>
        </form>

        <div class="monthly_chart">
            <div class="total_sales_vs_total_expenses">
                <h2>Sale vs Expenses</h2>
                <div class="chart_canvas_wrap">
                    <canvas id="saleVsExpensesChart"></canvas>
                </div>
            </div>

            <div class="total_sales_every_month">
                <h2>Total Revenue by Month</h2>
                <div class="chart_canvas_wrap">
                    <canvas id="totalRevenueByMonthChart"></canvas>
                </div>
            </div>
        </div>

        <div class="analytics_bottom_row">
            <div class="top_5_best_selling_products">
                <h2>Top 15 Selling Products</h2>
                <?php if (empty($top15Products)): ?>
                    <p class="empty_state">No product sales found for the selected filter.</p>
                <?php else: ?>
                    <table class="top_products_table">
                        <thead>
                            <tr>
                                <th>Rank</th>
                                <th>Product Name</th>
                                <th>Category</th>
                                <th>Unit Price</th>
                                <th>Total Quantity Sold</th>
                                <th>Total Sale</th>
                                <th>Total Revenue</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($top15Products as $prod): ?>
                                <tr>
                                    <td><?= htmlspecialchars((string) $prod['rank_position'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $prod['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $prod['product_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= htmlspecialchars(number_format((float) $prod['product_price'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) (int) $prod['quantity_sold'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= htmlspecialchars(number_format((float) $prod['total_sale'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= htmlspecialchars(number_format((float) $prod['product_revenue'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <div class="Category_Donut_Chart">
                <h2>Sales by Category</h2>
                <?php if (empty($categoryLabels)): ?>
                    <p class="empty_state">No category sales found for the selected filter.</p>
                <?php else: ?>
                    <div class="donut_canvas_wrap">
                        <canvas id="salesByCategoryDonut"></canvas>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
        const chartLabels = <?= json_encode($chartLabels, JSON_UNESCAPED_UNICODE) ?>;
        const salesSeries = <?= json_encode($chartSalesData, JSON_NUMERIC_CHECK) ?>;
        const expensesSeries = <?= json_encode($chartExpensesData, JSON_NUMERIC_CHECK) ?>;
        const revenueSeries = <?= json_encode($chartRevenueData, JSON_NUMERIC_CHECK) ?>;
        const categoryLabels = <?= json_encode($categoryLabels, JSON_UNESCAPED_UNICODE) ?>;
        const categoryValues = <?= json_encode($categoryValues, JSON_NUMERIC_CHECK) ?>;

        const saleVsExpensesCtx = document.getElementById('saleVsExpensesChart').getContext('2d');
        new Chart(saleVsExpensesCtx, {
            type: 'line',
            data: {
                labels: chartLabels,
                datasets: [
                    {
                        label: 'Total sales',
                        data: salesSeries,
                        borderColor: '#f5b041',
                        backgroundColor: 'rgba(245, 176, 65, 0.14)',
                        borderWidth: 2,
                        pointRadius: 3,
                        pointHoverRadius: 5,
                        fill: true,
                        tension: 0.15
                    },
                    {
                        label: 'Total expenses',
                        data: expensesSeries,
                        borderColor: '#533478',
                        backgroundColor: 'rgba(83, 52, 120, 0.14)',
                        borderWidth: 2,
                        pointRadius: 3,
                        pointHoverRadius: 5,
                        fill: true,
                        tension: 0.15
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top',
                        labels: {
                            color: '#18161f',
                            boxWidth: 28,
                            padding: 16
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { color: '#ece6f5' },
                        ticks: { color: '#4c435c' }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: '#ece6f5' },
                        ticks: { color: '#4c435c' }
                    }
                }
            }
        });

        const totalRevenueMonthCtx = document.getElementById('totalRevenueByMonthChart').getContext('2d');
        new Chart(totalRevenueMonthCtx, {
            type: 'bar',
            data: {
                labels: chartLabels,
                datasets: [
                    {
                        label: 'Total revenue',
                        data: revenueSeries,
                        backgroundColor: '#533478',
                        borderColor: '#272133',
                        borderWidth: 1,
                        borderRadius: 3,
                        maxBarThickness: 26
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: false
                    }
                },
                scales: {
                    x: {
                        grid: { color: '#ece6f5' },
                        ticks: { color: '#4c435c' }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: '#ece6f5' },
                        ticks: { color: '#4c435c' }
                    }
                }
            }
        });

        const donutEl = document.getElementById('salesByCategoryDonut');
        if (donutEl && categoryLabels.length > 0) {
            const paletteColors = [
                '#06d67a',
                '#533478',
                '#f5b041',
                '#272133',
                '#8e6bbf',
                '#16a085',
                '#d35400',
                '#7f8c8d'
            ];
            const backgroundColors = categoryLabels.map(
                (_, index) => paletteColors[index % paletteColors.length]
            );

            new Chart(donutEl.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: categoryLabels,
                    datasets: [
                        {
                            data: categoryValues,
                            backgroundColor: backgroundColors,
                            borderColor: '#ffffff',
                            borderWidth: 2
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '58%',
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                color: '#18161f',
                                boxWidth: 12,
                                padding: 16,
                                font: {
                                    size: 12
                                }
                            }
                        }
                    }
                }
            });
        }
    </script>
</body>
</html>