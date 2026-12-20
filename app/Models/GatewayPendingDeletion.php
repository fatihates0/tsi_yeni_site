<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GatewayPendingDeletion extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'delete_after' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function gatewayServer(): BelongsTo
    {
        return $this->belongsTo(GatewayServer::class);
    }
}
