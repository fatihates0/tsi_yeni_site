<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KbAttachment extends Model
{
    protected $fillable = [
        'kb_article_id',
        'title',
        'original_name',
        'disk',
        'path',
        'mime_type',
        'size',
        'download_count',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'download_count' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(KbArticle::class, 'kb_article_id');
    }
}
