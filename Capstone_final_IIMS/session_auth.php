<?php
function requireAuthenticatedRole(string $requiredRole): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    $roleLoginPaths = [
        'admin' => '/Capstone_final_IIMS/Admin/admin_LogIn_form.php',
        'super_admin' => '/Capstone_final_IIMS/Admin/admin_LogIn_form.php',
        'cashier' => '/Capstone_final_IIMS/Cashier/cashier_logIn_form.php',
    ];
    $identityKeys = [
        'admin' => 'admin_id',
        'super_admin' => 'super_admin_id',
        'cashier' => 'cashier_id',
    ];

    if (
        !isset($roleLoginPaths[$requiredRole], $identityKeys[$requiredRole])
        || ($_SESSION['role'] ?? '') !== $requiredRole
        || (int) ($_SESSION[$identityKeys[$requiredRole]] ?? 0) <= 0
    ) {
        $loginPath = $roleLoginPaths[$requiredRole] ?? '/Capstone_final_IIMS/';
        header('Location: ' . $loginPath);
        exit;
    }
}
