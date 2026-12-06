<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PengajuanLampiran extends Model
{
    protected $table = 'pengajuan_lampiran';

    public const PRIVATE_PATH_PREFIX = 'lampiran-private/';

    protected $fillable = ['pengajuan_id', 'jenis', 'nama_asli', 'path', 'ukuran'];

    public function pengajuan(): BelongsTo
    {
        return $this->belongsTo(Pengajuan::class);
    }

    public function storageDiskName(): string
    {
        return str_starts_with((string) $this->path, self::PRIVATE_PATH_PREFIX)
            ? 'lampiran_private'
            : 'public';
    }
}