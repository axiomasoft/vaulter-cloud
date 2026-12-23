<?php

declare(strict_types=1);

namespace App\Providers;

use PDO;

final class AppServiceProvider
{
    public static function connection(): PDO
    {
        $config = require __DIR__.'/../../config/database.php';

        return new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $config['host'], $config['port'], $config['database']),
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
    }

    public static function migrate(PDO $db): void
    {
        foreach (glob(__DIR__.'/../../database/migrations/*.php') as $file) {
            foreach ((require $file)['up'] as $statement) {
                $db->exec($statement);
            }
        }
    }
}
