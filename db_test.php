<?php
require_once __DIR__ . '/config.php';

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = db();

    foreach (['users', 'forms', 'attempts'] as $table) {
        echo "\n=== $table ===\n";

        $columns = $pdo->query("DESCRIBE `$table`")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($columns as $column) {
            echo $column['Field'] . ' | '
                . $column['Type'] . ' | '
                . $column['Null'] . ' | '
                . ($column['Key'] ?: '-') . ' | '
                . ($column['Default'] ?? 'NULL') . "\n";
        }
    }
} catch (Throwable $e) {
    echo 'ОШИБКА: ' . $e->getMessage();
}