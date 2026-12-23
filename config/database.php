<?php

declare(strict_types=1);

return [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('DB_PORT') ?: 5432),
    'database' => getenv('DB_DATABASE') ?: 'vaulter_cloud',
    'username' => getenv('DB_USERNAME') ?: 'vaulter_cloud',
    'password' => getenv('DB_PASSWORD') ?: '',
];
