<?php

namespace Tests\Feature;

use App\Models\LayananPengajuan;
use App\Models\Pengajuan;
use App\Models\PengajuanLampiran;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TamuPengajuanPerbaikanTest extends TestCase
{
    use RefreshDatabase;

    private const PRIVATE_PREFIX = 'lampiran-private/';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.turnstile.secret' => 'test-secret']);
        Http::fake([
            'challenges.cloudflare.com/*' => Http::response(['success' => true]),
        ]);
        Storage::fake('lampiran_private');
    }

    public function test_correction_without_new_attachments_keeps_legacy_attachments_over_current_limits(): void
    {
        $legacyFileSize = 2 * 1024 * 1024 + 1;
        [$pengajuan, $paths] = $this->createCorrectionRequest(
            oldAttachmentCount: 6,
            oldAttachmentSize: $legacyFileSize
        );

        $response = $this->sendCorrection($pengajuan);

        $response->assertOk()
            ->assertJsonPath('status', 'Menunggu');

        $this->assertSame(6, $pengajuan->lampiran()->count());
        $this->assertSame($paths, $pengajuan->lampiran()->pluck('path')->all());

        $metadataSizes = PengajuanLampiran::query()
            ->whereIn('path', $paths)
            ->pluck('ukuran', 'path');

        foreach ($paths as $path) {
            $this->assertTrue(Storage::disk('lampiran_private')->exists($path));
            $this->assertSame($legacyFileSize, Storage::disk('lampiran_private')->size($path));
            $this->assertSame($legacyFileSize, (int) $metadataSizes[$path]);
        }
    }

    public function test_new_attachments_are_limited_to_five_files(): void
    {
        [$pengajuan] = $this->createCorrectionRequest();
        $files = array_map(
            fn (int $index): UploadedFile => $this->pdfUpload('attachment-' . $index . '.pdf', "%PDF-1.4\n"),
            range(1, 6)
        );

        $this->sendCorrection($pengajuan, $files)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lampiran');

        $this->assertSame(0, $pengajuan->lampiran()->count());
    }

    public function test_new_attachments_are_limited_to_two_megabytes_each(): void
    {
        [$pengajuan] = $this->createCorrectionRequest();
        $content = "%PDF-1.4\n" . str_repeat('x', 2 * 1024 * 1024);

        $this->sendCorrection($pengajuan, [
            $this->pdfUpload('oversized.pdf', $content),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('lampiran.0');

        $this->assertSame(0, $pengajuan->lampiran()->count());
    }

    public function test_new_attachments_are_limited_by_the_configured_total_size(): void
    {
        [$pengajuan] = $this->createCorrectionRequest();
        config(['pengajuan.tamu.maks_total_kb' => 4]);
        $content = str_pad("%PDF-1.4\n", 2048, 'x');
        $files = [
            $this->pdfUpload('attachment-1.pdf', $content),
            $this->pdfUpload('attachment-2.pdf', $content),
            $this->pdfUpload('attachment-3.pdf', $content),
        ];

        $this->sendCorrection($pengajuan, $files)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lampiran');

        $this->assertSame(0, $pengajuan->lampiran()->count());
    }

    public function test_new_attachments_replace_old_attachments_normally(): void
    {
        [$pengajuan, $oldPaths] = $this->createCorrectionRequest(oldAttachmentCount: 1);
        $content = "%PDF-1.4\nreplacement";

        $this->sendCorrection($pengajuan, [
            $this->pdfUpload('replacement.pdf', $content),
        ])->assertOk()
            ->assertJsonPath('status', 'Menunggu');

        $this->assertSame(1, $pengajuan->lampiran()->count());
        $this->assertFalse(Storage::disk('lampiran_private')->exists($oldPaths[0]));
        $this->assertNotSame($oldPaths[0], $pengajuan->lampiran()->value('path'));
        $this->assertNotNull(
            PengajuanLampiran::query()->where('path', $oldPaths[0])->value('dihapus_pada')
        );

        $newPath = (string) $pengajuan->lampiran()->value('path');
        $this->assertTrue(Storage::disk('lampiran_private')->exists($newPath));
    }

    private function createCorrectionRequest(int $oldAttachmentCount = 0, int $oldAttachmentSize = 512): array
    {
        $service = LayananPengajuan::query()->create([
            'slug' => 'fixture-' . Str::lower(Str::random(10)),
            'nama' => 'Layanan Test',
            'akses' => 'guest',
            'wajib_lampiran' => true,
            'aktif' => true,
            'urutan' => 1,
        ]);

        $pengajuan = new Pengajuan();
        $pengajuan->forceFill([
            'nomor' => 'PJN-' . strtoupper(Str::random(8)),
            'user_id' => null,
            'jalur' => 'tamu',
            'layanan_id' => $service->id,
            'jenis' => $service->nama,
            'perihal' => $service->nama . ' - Pemohon',
            'tanggal_dibutuhkan' => now()->toDateString(),
            'keterangan' => 'Keterangan permohonan yang cukup panjang.',
            'status' => 'Perlu Perbaikan',
            'revisi' => 0,
            'pin_hash' => Hash::make('123456'),
            'ip_hash' => str_repeat('a', 64),
            'data' => [
                'pemohon_nama' => 'Nama Pemohon',
                'pemohon_wa' => '628123456789',
                'hubungan' => 'siswa',
            ],
        ])->save();

        $paths = [];
        $legacyContents = $oldAttachmentCount > 0
            ? str_repeat('x', $oldAttachmentSize)
            : '';

        for ($index = 1; $index <= $oldAttachmentCount; $index++) {
            $path = self::PRIVATE_PREFIX . 'tamu/legacy-' . $pengajuan->id . '-' . $index . '.bin';
            $paths[] = $path;
            Storage::disk('lampiran_private')->put($path, $legacyContents);

            $attachment = new PengajuanLampiran();
            $attachment->forceFill([
                'pengajuan_id' => $pengajuan->id,
                'jenis' => 'pemohon',
                'nama_asli' => 'legacy-' . $index . '.pdf',
                'path' => $path,
                'ukuran' => $oldAttachmentSize,
                'mime' => 'application/pdf',
                'terenkripsi' => true,
            ])->save();
        }

        return [$pengajuan, $paths];
    }

    private function sendCorrection(Pengajuan $pengajuan, array $files = [])
    {
        $payload = [
            'kode' => $pengajuan->nomor,
            'pin' => '123456',
            'captcha' => 'test-token',
            'pemohon_nama' => 'Nama Pemohon',
            'pemohon_wa' => '08123456789',
            'hubungan' => 'siswa',
            'tanggal' => now()->toDateString(),
            'keterangan' => 'Keterangan permohonan yang cukup panjang.',
        ];

        if ($files !== []) {
            $payload['lampiran'] = $files;
        }

        return $this->post('/api/tamu/perbaikan', $payload, ['Accept' => 'application/json']);
    }

    private function pdfUpload(string $name, string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }
}
