<?php
require_once __DIR__ . '/../../../database_connection.php';
session_start();
require_once __DIR__ . '/../../../session_auth.php';
requireAuthenticatedRole('admin');

$error = '';
$storeName = $_SESSION['admin_store_name'] ?? '';
$adminId = $_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? null;
$cashierId = (int) ($_GET['cashier_id'] ?? 0);
$cashierName = 'Cashier';
$transactions = [];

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

    if ($cashierId <= 0) {
        $error = 'Invalid cashier ID.';
    } else {
        $cStmt = $pdo->prepare(
            "SELECT cashier_id, admin_id, cashier_name
             FROM user_cashier
             WHERE cashier_id = :cashier_id
             LIMIT 1"
        );
        $cStmt->execute([':cashier_id' => $cashierId]);
        $cashierRow = $cStmt->fetch();

        if (!$cashierRow) {
            $error = 'Cashier account not found.';
        } else {
            $cashierName = (string) $cashierRow['cashier_name'];
            if ($adminId === null || $adminId === '') {
                $adminId = (int) $cashierRow['admin_id'];
            }
        }
    }

    // Fetch admin_store_name from user_admin if not already stored in session
    if ($storeName === '' && $adminId !== null && (int) $adminId > 0) {
        $stmt = $pdo->prepare(
            "SELECT admin_store_name FROM user_admin WHERE admin_id = :admin_id LIMIT 1"
        );
        $stmt->execute([':admin_id' => (int) $adminId]);
        $row = $stmt->fetch();

        if ($row) {
            $storeName = $row['admin_store_name'];
            $_SESSION['admin_store_name'] = $storeName;
        }
    }

    if ($error === '' && $cashierId > 0) {
        $sql = "SELECT ts.sale_id,
                       ts.cashier_id,
                       uc.cashier_name,
                       p.product_name,
                       p.product_category,
                       p.product_unit,
                       p.product_price,
                       ts.quantity_sold,
                       ts.total_sale,
                       ts.created_at
                FROM total_sale ts
                INNER JOIN products p ON ts.product_id = p.product_id
                INNER JOIN user_cashier uc ON ts.cashier_id = uc.cashier_id
                WHERE ts.cashier_id = :cashier_id";

        $params = [':cashier_id' => $cashierId];

        if ($adminId !== null && (int) $adminId > 0) {
            $sql .= " AND ts.admin_id = :admin_id";
            $params[':admin_id'] = (int) $adminId;
        }

        if ($fromDate !== '') {
            $sql .= " AND DATE(ts.created_at) >= :from_date";
            $params[':from_date'] = $fromDate;
        }

        if ($toDate !== '') {
            $sql .= " AND DATE(ts.created_at) <= :to_date";
            $params[':to_date'] = $toDate;
        }

        $sql .= " ORDER BY (ts.created_at IS NULL) ASC, ts.created_at DESC, ts.sale_id DESC";

        $histStmt = $pdo->prepare($sql);
        $histStmt->execute($params);
        $transactions = $histStmt->fetchAll();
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

$totalSalesAmount = 0.0;
$totalItemsSold = 0;
foreach ($transactions as $tx) {
    $totalSalesAmount += (float) $tx['total_sale'];
    $totalItemsSold += (int) $tx['quantity_sold'];
}
$totalSalesAmount = round($totalSalesAmount, 2);

if ($exportCsv && $error === '' && $cashierId > 0) {
    $safeCashierSlug = preg_replace('/[^A-Za-z0-9_-]+/', '_', $cashierName);
    $rangeSlug = ($fromDate !== '' || $toDate !== '')
        ? '_' . ($fromDate !== '' ? $fromDate : 'start') . '_to_' . ($toDate !== '' ? $toDate : 'end')
        : '_all_dates';
    $filename = 'cashier_transactions_' . $safeCashierSlug . $rangeSlug . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, ['No.', 'Cashier Name', 'Product Name', 'Category', 'Unit', 'Unit Price (₱)', 'Quantity Sold', 'Total Sale (₱)', 'Date']);
    foreach ($transactions as $index => $tx) {
        fputcsv($output, [
            $index + 1,
            (string) $tx['cashier_name'],
            (string) $tx['product_name'],
            (string) $tx['product_category'],
            (string) $tx['product_unit'],
            number_format((float) $tx['product_price'], 2, '.', ''),
            (int) $tx['quantity_sold'],
            number_format((float) $tx['total_sale'], 2, '.', ''),
            (string) $tx['created_at'],
        ]);
    }

    fputcsv($output, []);
    fputcsv($output, ['Total Quantity Sold', $totalItemsSold, 'Total Sales (₱)', number_format($totalSalesAmount, 2, '.', '')]);

    fclose($output);
    exit;
}

$resetQuery = http_build_query([
    'cashier_id' => $cashierId,
]);

$csvQuery = http_build_query([
    'cashier_id' => $cashierId,
    'from_date'  => $fromDate,
    'to_date'    => $toDate,
    'export'     => 'csv',
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Admin/Admin/Employee/CSS/cashier_transaction_history.css">
</head>
<body>
    <div class="side">
        <h2><?= htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Dashboard/index.php">Dashboard</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/add_product.php">Products</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Employee/add_cashier.php" class="active" style="background-color: #6d44a6; color: #ffffff;">Cashiers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/abc_analysis.php">ABC Analysis</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/Analysis/forecasting_analysis.php">Forecasting</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Supplier/suppliers.php">Suppliers</a></li>
                <li><a href="/Capstone_final_IIMS/Admin/Admin/ProductList/product_update_history.php">Products Stock In History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1><?= htmlspecialchars($cashierName, ENT_QUOTES, 'UTF-8') ?></h1>
        <div class="transaction_history">
            <h2>Cashier Transaction History</h2>
            <a href="add_cashier.php">Back to Cashiers</a>

            <form class="history_filter_bar" method="GET" action="cashier_transaction_history.php">
                <input type="hidden" name="cashier_id" value="<?= htmlspecialchars((string) $cashierId, ENT_QUOTES, 'UTF-8') ?>">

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
                <a href="cashier_transaction_history.php?<?= htmlspecialchars($resetQuery, ENT_QUOTES, 'UTF-8') ?>">Reset</a>
                
                <a href="cashier_transaction_history.php?<?= htmlspecialchars($csvQuery, ENT_QUOTES, 'UTF-8') ?>">Download CSV</a>
            </form>

            <?php if ($error !== ''): ?>
                <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($error === ''): ?>
                <?php if (empty($transactions)): ?>
                    <p>No transactions found for this cashier.</p>
                <?php else: ?>
                    <p>
                        Total Quantity Sold: <strong><?= htmlspecialchars((string) $totalItemsSold, ENT_QUOTES, 'UTF-8') ?></strong>
                        |
                        Total Sales: <strong>₱<?= htmlspecialchars(number_format($totalSalesAmount, 2), ENT_QUOTES, 'UTF-8') ?></strong>
                    </p>

                    <table border="1" cellpadding="6" cellspacing="0">
                        <thead>
                            <tr>
                                <th>No.</th>
                                <th>Product Name</th>
                                <th>Category</th>
                                <th>Unit</th>
                                <th>Unit Price</th>
                                <th>Quantity Sold</th>
                                <th>Total Sale</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($transactions as $index => $tx): ?>
                                <tr>
                                    <td><?= $index + 1 ?></td>
                                    <td><?= htmlspecialchars($tx['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($tx['product_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($tx['product_unit'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= htmlspecialchars(number_format((float) $tx['product_price'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $tx['quantity_sold'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>₱<?= htmlspecialchars(number_format((float) $tx['total_sale'], 2), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $tx['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>