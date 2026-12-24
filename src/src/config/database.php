<?php

define('DB_HOST', getenv('DB_HOST'));
define('DB_PORT', getenv('DB_PORT') ?: '4000');
define('DB_NAME', getenv('DB_NAME') ?: 'uniportal');
define('DB_USER', getenv('DB_USER'));
define('DB_PASS', getenv('DB_PASS'));
define('DB_CHARSET', 'utf8mb4');

function get_db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            DB_HOST,
            DB_PORT,
            DB_NAME,
            DB_CHARSET
        );

        try {
            $pdo = new PDO(
                $dsn,
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE =>
                        PDO::ERRMODE_EXCEPTION,

                    PDO::ATTR_DEFAULT_FETCH_MODE =>
                        PDO::FETCH_ASSOC,

                    PDO::ATTR_EMULATE_PREPARES =>
                        false,

                    PDO::MYSQL_ATTR_SSL_CA =>
                        '/etc/ssl/certs/ca-certificates.crt',

                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT =>
                        true
                ]
            );

            $pdo->exec("SET time_zone = '+07:00'");

        } catch (PDOException $e) {

            error_log(
                'Database connection failed. SQLSTATE: '
                . $e->getCode()
            );

            http_response_code(500);

            exit('Database connection failed.');
        }
    }

    return $pdo;
}