<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\Cloud\Schema\CloudSchema;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        Container::getInstance()->make(CloudSchema::class)->create('cloud_receipt_checkpoints');
    }

    public function down(): void
    {
        Container::getInstance()->make(CloudSchema::class)->drop('cloud_receipt_checkpoints');
    }
};
