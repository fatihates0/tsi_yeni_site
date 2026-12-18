<?php

namespace Database\Factories;

use App\Models\StorageTransfer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StorageTransfer> */
class StorageTransferFactory extends Factory
{
    public function definition(): array
    {
        return [
            'source_name' => 'Kaynak',
            'target_name' => 'Hedef',
            'source_root' => hash('sha256', 'source'),
            'target_root' => hash('sha256', 'target'),
            'status' => 'queued',
        ];
    }
}
