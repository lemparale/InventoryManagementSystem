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

$error = '';
$transactions = [];
$role = $_SESSION['role'] ?? 'cashier';
$sessionAdminId = (int) ($_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 1);
$sessionCashierId = (int) ($_SESSION['cashier_id'] ?? 1);
$targetCashierId = isset($_GET['cashier_id']) ? (int) $_GET['cashier_id'] : 0;
if ($targetCashierId > 0 && $targetCashierId !== $sessionCashierId) {
    header('Location: /Capstone_final_IIMS/Cashier/Dashboard/cashier_transaction_history.php');
    exit;
}
$cashierName = (string) ($_SESSION['cashier_name'] ?? '');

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

    // If opened with ?cashier_id=..., resolve that cashier's admin_id & name
    if ($targetCashierId > 0) {
        $cInfoStmt = $pdo->prepare(
            "SELECT cashier_id, admin_id, cashier_name
             FROM user_cashier
             WHERE cashier_id = :cashier_id
             LIMIT 1"
        );
        $cInfoStmt->execute([':cashier_id' => $targetCashierId]);
        $cInfo = $cInfoStmt->fetch();

        if ($cInfo) {
            $filterCashierId = (int) $cInfo['cashier_id'];
            $filterAdminId = (int) $cInfo['admin_id'];
            if ($cashierName === '' || $role !== 'cashier') {
                $cashierName = (string) $cInfo['cashier_name'];
            }
        } else {
            $filterCashierId = $targetCashierId;
            $filterAdminId = $sessionAdminId;
            $error = 'Cashier record not found.';
        }
    } else {
        $filterCashierId = $sessionCashierId;
        $filterAdminId = $sessionAdminId;

        $cSelfStmt = $pdo->prepare(
            "SELECT cashier_id, admin_id, cashier_name
             FROM user_cashier
             WHERE cashier_id = :cashier_id
             LIMIT 1"
        );
        $cSelfStmt->execute([':cashier_id' => $filterCashierId]);
        $cSelf = $cSelfStmt->fetch();
        if ($cSelf) {
            $filterAdminId = (int) $cSelf['admin_id'];
            $cashierName = (string) $cSelf['cashier_name'];
            $_SESSION['cashier_name'] = $cashierName;
        }
    }

    if ($error === '') {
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
                WHERE ts.cashier_id = :cashier_id
                  AND ts.admin_id = :admin_id";

        $params = [
            ':cashier_id' => $filterCashierId,
            ':admin_id'   => $filterAdminId,
        ];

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
}

if ($cashierName === '') {
    $cashierName = 'Cashier';
}

$totalSalesAmount = 0.0;
$totalItemsSold = 0;
foreach ($transactions as $tx) {
    $totalSalesAmount += (float) $tx['total_sale'];
    $totalItemsSold += (int) $tx['quantity_sold'];
}
$totalSalesAmount = round($totalSalesAmount, 2);

if ($exportCsv && $error === '') {
    $safeCashierSlug = preg_replace('/[^A-Za-z0-9_-]+/', '_', $cashierName);
    $rangeSlug = ($fromDate !== '' || $toDate !== '')
        ? '_' . ($fromDate !== '' ? $fromDate : 'start') . '_to_' . ($toDate !== '' ? $toDate : 'end')
        : '_all_dates';
    $filename = 'transaction_history_' . $safeCashierSlug . $rangeSlug . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, ['No.', 'Cashier', 'Product Name', 'Category', 'Unit', 'Unit Price (₱)', 'Quantity Sold', 'Total Sale (₱)', 'Date']);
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

$baseParams = [];
if ($targetCashierId > 0) {
    $baseParams['cashier_id'] = $targetCashierId;
}

$resetUrl = 'cashier_transaction_history.php' . (!empty($baseParams) ? '?' . http_build_query($baseParams) : '');

$csvParams = array_merge($baseParams, [
    'from_date' => $fromDate,
    'to_date'   => $toDate,
    'export'    => 'csv',
]);
$csvUrl = 'cashier_transaction_history.php?' . http_build_query($csvParams);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cashier Transaction History</title>
    <link rel="stylesheet" href="/Capstone_final_IIMS/Cashier/CSS/cashier_transaction_history.css">
</head>
<body>
    <div class="side">
        <h2><?= htmlspecialchars($cashierName, ENT_QUOTES, 'UTF-8') ?></h2>
        <div>
            <ul>
                <li><a href="/Capstone_final_IIMS/Cashier/Dashboard/index.php">Dashboard</a></li>
                <li><a href="/Capstone_final_IIMS/Cashier/Dashboard/cashier_transaction_history.php">Transaction History</a></li>
                <li><a href="/Capstone_final_IIMS/logout.php">Log out</a></li>
            </ul>
        </div>
    </div>

    <div class="main">
        <h1>Transaction History</h1>

        <form class="history_filter_bar" method="GET" action="cashier_transaction_history.php">
            <?php if ($targetCashierId > 0): ?>
                <input type="hidden" name="cashier_id" value="<?= htmlspecialchars((string) $targetCashierId, ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>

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
            <a href="<?= htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') ?>">Reset</a>
            <a href="<?= htmlspecialchars($csvUrl, ENT_QUOTES, 'UTF-8') ?>">Download CSV</a>
        </form>

        <?php if ($error !== ''): ?>
            <p style="color: red;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <?php if (empty($transactions)): ?>
            <p>No transactions found.</p>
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
                        <th>Cashier</th>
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
                            <td><?= htmlspecialchars($tx['cashier_name'], ENT_QUOTES, 'UTF-8') ?></td>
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
    </div>
</body>
</html>