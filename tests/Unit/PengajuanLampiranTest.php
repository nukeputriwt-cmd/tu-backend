<?php

namespace Tests\Unit;

use App\Models\PengajuanLampiran;
use PHPUnit\Framework\TestCase;

class PengajuanLampiranTest extends TestCase
{
    public function test_private_path_marker_selects_private_disk(): void
    {
        $lampiran = new PengajuanLampiran([
            'path' => 'lampiran-private/pengajuan/12/file.pdf',
        ]);

        $this->assertSame('lampiran_private', $lampiran->storageDiskName());
    }

    public function test_legacy_paths_continue_to_select_public_disk(): void
    {
        foreach (['pengajuan/12/file.pdf', 'pengajuan/12/hasil/file.pdf', 'tamu/file.bin'] as $path) {
            $lampiran = new PengajuanLampiran(['path' => $path]);

            $this->assertSame('public', $lampiran->storageDiskName());
        }
    }
}
