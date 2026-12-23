<?php

declare(strict_types=1);

$app = require __DIR__.'/../bootstrap/app.php';
header('Content-Type: application/json');
echo json_encode(['status' => 'ok', 'service' => 'vaulter-cloud']);
