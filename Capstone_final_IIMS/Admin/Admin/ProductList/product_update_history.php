<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = '';
$success = $_SESSION['hist_success'] ?? '';
unset($_SESSION['hist_success']);

$adminId = (int) ($_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1);
$storeName = (string) ($_SESSION['admin_store_name'] ?? '');
$historyRows = [];
$totalExpenses = 0.0;
$totalQuantityAdded = 0;

$rawFromDate = trim((string) ($_GET['from_date'] ?? ''));
$rawToDate = trim((string) ($_GET['to_date'] ?? ''));
$fromDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawFromDate) ? $rawFromDate : '';
$toDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawToDate) ? $rawToDate : '';

if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    $tempDate = $fromDate;
    $fromDate = $toDate;
    $toDate = $tempDate;
}

$exportCsv = isset($_GET['export']) && $_GET['export'] === 'csv';

try {
    $pdo = getDatabaseConnection();

    // Fetch admin_store_name if not already stored in session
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

    $whereParts = ["e.admin_id = :admin_id"];
    $params = [':admin_id' => $adminId];

    if ($fromDate !== '') {
        $whereParts[] = "DATE(e.created_at) >= :from_date";
        $params[':from_date'] = $fromDate;
    }

    if ($toDate !== '') {
        $whereParts[] = "DATE(e.created_at) <= :to_date";
        $params[':to_date'] = $toDate;
    }

    $whereSql = implode(' AND ', $whereParts);

    // Fetch quantity update history scoped to this admin and optional date range
    $histStmt = $pdo->prepare(
        "SELECT e.expenses_id,
                s.supplier_company_name,
                p.product_name,
                p.product_category,
                p.product_unit,
                e.quantity_added,
                e.quantity_price,
                e.total_expenses,
                e.created_at
         FROM expenses e
         INNER JOIN supplier s ON e.supplier_id = s.supplier_id
         INNER JOIN products p ON e.product_id = p.product_id
         WHERE {$whereSql}
         ORDER BY (e.created_at IS NULL) ASC, e.created_at DESC, e.expenses_id DESC"
    );
    $histStmt->execute($params);
    $historyRows = $histStmt->fetchAll();

    foreach ($historyRows as $row) {
        $totalQuantityAdded += (int) ($row['quantity_added'] ?? 0);
        $totalExpenses += (float) ($row['total_expenses'] ?? 0);
    }
    $totalExpenses = round($totalExpenses, 2);
} catch (PDOException $e) {
    $error = 'Database error: ' . $e->getMessage();
}

if ($storeName === '') {
    $storeName = 'Store Name';
}

if ($exportCsv && $error === '') {
    $rangeSlug = ($fromDate !== '' || $toDate !== '')
        ? '_' . ($fromDate !== '' ? $fromDate : 'start') . '_to_' . ($toDate !== '' ? $toDate : 'end')
        : '_all_dates';
    $filename = 'products_stock_in_history' . $rangeSlug . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, [
        'No.',
        'Supplier Company',
        'Product Name',
        'Category',
        'Unit',
        'Quantity Added',
        'Quantity Price (₱)',
        'Total Expenses (₱)',
        'Date',
    ]);

    foreach ($historyRows as $index => $row) {
        fputcsv($output, [
            $index + 1,
            (string) $row['supplier_company_name'],
            (string) $row['product_name'],
            (string) $row['product_category'],
            (string) $row['product_unit'],
            (int) $row['quantity_added'],
            number_format((float) $row['quantity_price'], 2, '.', ''),
            number_format((float) $row['total_expenses'], 2, '.', ''),
            (string) $row['created_at'],
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, [
        'Total Quantity Added',
        $totalQuantityAdded,
        'Total Expenses (₱)',
        number_format($totalExpenses, 2, '.', ''),
    ]);

    fclose($output);
    exit;
}

$csvQuery = http_build_query([
    'from_date' => $fromDate,
    'to_date'   => $toDate,
    'export'    => 'csv',
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Product Quantity Update History</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/ProductList/CSS/product_update_history.css">   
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
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1>Products Stock In History</h1>

        <?php if ($error): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if ($success): ?>
            <p style="color: green;"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <div class="history_summary">
            <p>
                Total Quantity Added: <strong><?= htmlspecialchars((string) $totalQuantityAdded, ENT_QUOTES, 'UTF-8') ?></strong>
                |
                Total Expenses: <strong>₱<?= htmlspecialchars(number_format($totalExpenses, 2), ENT_QUOTES, 'UTF-8') ?></strong>
            </p>
        </div>

        <form class="history_filter_bar" method="GET" action="product_update_history.php">
            <label for="from_date">From:</label>
            <input
                type="date"
                id="from_date"
                name="from_date"
                value="<?= htmlspecialchars($fromDate, ENT_QUOTES, 'UTF-8') ?>"
            >

            <label for="to_date">To:</label>
            <input
                type="date"
                id="to_date"
                name="to_date"
                value="<?= htmlspecialchars($toDate, ENT_QUOTES, 'UTF-8') ?>"
            >

            <button type="submit">Filter</button>
            <a href="product_update_history.php">Reset</a>
            <a href="product_update_history.php?<?= htmlspecialchars($csvQuery, ENT_QUOTES, 'UTF-8') ?>">Download CSV</a>
        </form>

        <div class="history_list">
            <?php if (empty($historyRows)): ?>
                <p>No quantity update history found.</p>
            <?php else: ?>
                <table border="1" cellpadding="6" cellspacing="0">
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>supplier_company_name</th>
                            <th>product_name</th>
                            <th>category</th>
                            <th>Unit</th>
                            <th>quantity</th>
                            <th>price</th>
                            <th>total_expenses</th>
                            <th>date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($historyRows as $index => $row): ?>
                            <tr>
                                <td><?= $index + 1 ?></td>
                                <td><?= htmlspecialchars($row['supplier_company_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['product_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($row['product_unit'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $row['quantity_added'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td>₱<?= htmlspecialchars(number_format((float) $row['quantity_price'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>₱<?= htmlspecialchars(number_format((float) $row['total_expenses'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $row['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>