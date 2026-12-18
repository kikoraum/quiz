<?php
declare(strict_types=1);

/*
 * Case 5 — совместимость старой схемы quiz_builder с текущим api.php.
 * Существующие таблицы и данные не удаляются.
 */
const DB_HOST = 'mysql-8.4';
const DB_NAME = 'quiz_builder';
const DB_USER = 'root';
const DB_PASS = '';

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // Добавляем только отсутствующие поля. Старые поля login/pass сохраняются.
    $migrations = [
        'users' => [
            'name' => "ALTER TABLE users ADD COLUMN name VARCHAR(100) NULL",
            'email' => "ALTER TABLE users ADD COLUMN email VARCHAR(190) NULL",
            'password_hash' => "ALTER TABLE users ADD COLUMN password_hash VARCHAR(255) NULL",
        ],
        'forms' => [
            'created_at' => "ALTER TABLE forms ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP",
            'updated_at' => "ALTER TABLE forms ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
        ],
    ];

    foreach ($migrations as $table => $columns) {
        foreach ($columns as $column => $sql) {
            $check = $pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
            );
            $check->execute([$table, $column]);
            if ((int)$check->fetchColumn() === 0) {
                $pdo->exec($sql);
            }
        }
    }

    // Токен в старой таблице был ограничен 16 символами.
    // Увеличиваем длину, не меняя существующие значения.
    $tokenInfo = $pdo->query(
        "SELECT CHARACTER_MAXIMUM_LENGTH
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'forms'
           AND COLUMN_NAME = 'token'"
    )->fetchColumn();

    if ($tokenInfo !== false && (int)$tokenInfo < 64) {
        $pdo->exec("ALTER TABLE forms MODIFY token VARCHAR(64) NULL");
    }

    // Уникальность email нужна регистрации. Несколько NULL допустимы в MySQL.
    $emailIndex = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'users'
           AND COLUMN_NAME = 'email'
           AND NON_UNIQUE = 0"
    )->fetchColumn();

    if ((int)$emailIndex === 0) {
        $pdo->exec("ALTER TABLE users ADD UNIQUE KEY uq_users_email (email)");
    }

    return $pdo;
}
