<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class DokumenAnggaran extends Model
{
    protected $table = 'dokumen_anggaran';

    public const PRIVATE_PATH_PREFIX = 'anggaran-private/';

    protected $fillable = [
        'kategori', 'judul', 'nomor', 'sumber_dana', 'penerbit',
        'tahun', 'periode', 'akses', 'file_path',
    ];

    public function storageDiskName(): string
    {
        if (!is_string($this->file_path) || $this->file_path === '') {
            return 'public';
        }

        return self::storageDiskNameForPath($this->file_path);
    }

    public static function storageDiskNameForPath(string $path): string
    {
        if (preg_match('/\Aanggaran-private\/anggaran\/[A-Za-z0-9][A-Za-z0-9._-]*\.pdf\z/D', $path) === 1) {
            return 'lampiran_private';
        }

        if (preg_match('/\Aanggaran\/[A-Za-z0-9][A-Za-z0-9._-]*\.pdf\z/D', $path) === 1) {
            return 'public';
        }

        throw new InvalidArgumentException('Invalid Anggaran storage path.');
    }
}