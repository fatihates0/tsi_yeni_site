<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactMessage extends Model
{
    use HasFactory;

    public const string STATUS_UNREAD = 'unread';

    public const string STATUS_READ = 'read';

    public const string STATUS_ARCHIVED = 'archived';

    /** @var list<string> */
    public const array ALLOWED_STATUSES = [
        self::STATUS_UNREAD,
        self::STATUS_READ,
        self::STATUS_ARCHIVED,
    ];

    protected $fillable = [
        'first_name',
        'last_name',
        'phone',
        'email',
        'message',
        'status',
        'ip_address',
        'user_agent',
        'read_at',
        'read_by',
        'admin_note',
    ];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
        ];
    }

    public function readByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'read_by');
    }
}
