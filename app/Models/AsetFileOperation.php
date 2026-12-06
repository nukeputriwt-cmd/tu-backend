<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AsetFileOperation extends Model
{
    public const OPERATION_UPLOAD = 'upload';
    public const OPERATION_REPLACE = 'replace';
    public const OPERATION_DELETE = 'delete';

    public const STATUS_PENDING = 'pending';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_REVIEW_REQUIRED = 'review_required';

    protected $fillable = [
        'operation',
        'status',
        'document_id',
        'source_path',
        'target_path',
        'source_sha256',
        'source_size',
        'target_sha256',
        'target_size',
        'document_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'source_size' => 'integer',
            'target_size' => 'integer',
            'document_snapshot' => 'array',
        ];
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }
}
