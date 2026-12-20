<?php

function getDatabaseConnection(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=sql100.infinityfree.com;port=3306;dbname=if0_43729080_CapstoneIMS;charset=utf8mb4';

        $pdo = new PDO($dsn, 'if0_43729080', 'Lem192004', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    return $pdo;
}