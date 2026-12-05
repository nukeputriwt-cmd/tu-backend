<?php

namespace Tests\Feature;

use App\Models\Pengajuan;
use App\Models\PengajuanLampiran;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class PengajuanLampiranResponseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:' . base64_encode(str_repeat('t', 32))]);
        Storage::fake('lampiran_private');
        Storage::fake('public');
    }

    public function test_unencrypted_pdf_and_image_are_streamed_with_private_no_store(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $files = [
            [
                'path' => 'lampiran-private/pengajuan/test/file.pdf',
                'name' => 'dokumen.pdf',
                'contents' => "%PDF-1.7\nfixture\n",
                'content_type' => 'application/pdf',
            ],
            [
                'path' => 'lampiran-private/pengajuan/test/image.png',
                'name' => 'gambar.png',
                'contents' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lN8AAAAASUVORK5CYII='),
                'content_type' => 'image/png',
            ],
        ];

        foreach ($files as $file) {
            Storage::disk('lampiran_private')->put($file['path'], $file['contents']);
            $lampiran = $this->makeLampiran($user, [
                'nama_asli' => $file['name'],
                'path' => $file['path'],
                'ukuran' => strlen($file['contents']),
            ]);

            $response = $this->get('/api/pengajuan/lampiran/' . $lampiran->id);

            $response->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('Content-Type', $file['content_type'])
                ->assertStreamedContent($file['contents']);

            $this->assertStringContainsString(
                $file['name'],
                (string) $response->headers->get('Content-Disposition')
            );
        }
    }

    public function test_existing_laravel_encrypted_payload_remains_openable(): void
    {
        $user = $this->makeUser();
        $path = 'tamu/legacy.bin';
        $contents = "%PDF-1.7\nlegacy fixture\n";
        Storage::disk('public')->put($path, Crypt::encryptString($contents));
        $lampiran = $this->makeLampiran($user, [
            'nama_asli' => 'lampiran.pdf',
            'path' => $path,
            'ukuran' => strlen($contents),
            'terenkripsi' => true,
        ]);
        Sanctum::actingAs($user);

        $response = $this->get('/api/pengajuan/lampiran/' . $lampiran->id);

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertContent($contents)
            ->assertNotStreamed();
    }

    public function test_missing_and_deleted_files_keep_their_generic_errors_and_no_store(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $missing = $this->makeLampiran($user, [
            'path' => 'lampiran-private/pengajuan/test/missing.pdf',
        ]);

        $this->getJson('/api/pengajuan/lampiran/' . $missing->id)
            ->assertNotFound()
            ->assertJsonPath('message', 'File tidak ditemukan.')
            ->assertHeader('Cache-Control', 'no-store, private');

        $deleted = $this->makeLampiran($user, [
            'dihapus_pada' => now(),
        ]);

        $this->getJson('/api/pengajuan/lampiran/' . $deleted->id)
            ->assertStatus(410)
            ->assertJsonPath('message', 'Lampiran sudah dihapus sesuai kebijakan retensi.')
            ->assertHeader('Cache-Control', 'no-store, private');

        $notJsonMissing = $this->get('/api/pengajuan/lampiran/' . $missing->id, [
            'Accept' => 'text/html',
        ]);
        $notJsonMissing->assertNotFound()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString(
            'application/json',
            (string) $notJsonMissing->headers->get('Content-Type')
        );

        $notJsonDeleted = $this->get('/api/pengajuan/lampiran/' . $deleted->id, [
            'Accept' => 'text/html',
        ]);
        $notJsonDeleted->assertStatus(410)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString(
            'application/json',
            (string) $notJsonDeleted->headers->get('Content-Type')
        );
    }

    public function test_non_owner_is_still_denied_and_response_is_not_cached(): void
    {
        $owner = $this->makeUser();
        $viewer = $this->makeUser();
        $lampiran = $this->makeLampiran($owner);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/pengajuan/lampiran/' . $lampiran->id)
            ->assertForbidden()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_tu_with_pengajuan_permission_can_still_open_a_file(): void
    {
        $tu = $this->makeUser([
            'role' => 'tu',
            'is_admin' => false,
            'izin' => ['pengajuan'],
        ]);
        $path = 'lampiran-private/pengajuan/test/tu.pdf';
        $contents = "%PDF-1.7\nTU fixture\n";
        Storage::disk('lampiran_private')->put($path, $contents);
        $lampiran = $this->makeLampiran($this->makeUser(), ['path' => $path]);
        Sanctum::actingAs($tu);

        $this->get('/api/pengajuan/lampiran/' . $lampiran->id)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertStreamedContent($contents);
    }

    public function test_metadata_failure_returns_a_sanitized_error_when_debug_is_enabled(): void
    {
        config(['app.debug' => true]);
        $user = $this->makeUser();
        $lampiran = $this->makeLampiran($user, ['nama_asli' => 'dokumen.pdf']);
        Sanctum::actingAs($user);

        $disk = Mockery::mock();
        $disk->shouldReceive('exists')->once()->with($lampiran->path)->andReturn(true);
        $disk->shouldReceive('response')
            ->once()
            ->with($lampiran->path, $lampiran->nama_asli)
            ->andThrow(new RuntimeException('internal storage location'));
        Storage::shouldReceive('disk')->once()->with('lampiran_private')->andReturn($disk);
        Log::shouldReceive('warning')
            ->once()
            ->with('lampiran.response_failed', ['exception' => RuntimeException::class]);

        $response = $this->getJson('/api/pengajuan/lampiran/' . $lampiran->id);

        $response->assertStatus(500)
            ->assertExactJson(['message' => 'File tidak dapat dibuka.'])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('internal storage location', $response->getContent());
    }

    public function test_stream_open_failure_returns_a_sanitized_error(): void
    {
        $user = $this->makeUser();
        $lampiran = $this->makeLampiran($user, ['nama_asli' => 'dokumen.pdf']);
        Sanctum::actingAs($user);

        $disk = Mockery::mock();
        $disk->shouldReceive('exists')->once()->with($lampiran->path)->andReturn(true);
        $disk->shouldReceive('response')
            ->once()
            ->with($lampiran->path, $lampiran->nama_asli)
            ->andReturn(new StreamedResponse());
        $disk->shouldReceive('readStream')
            ->once()
            ->with($lampiran->path)
            ->andThrow(new RuntimeException('internal storage location'));
        Storage::shouldReceive('disk')->once()->with('lampiran_private')->andReturn($disk);
        Log::shouldReceive('warning')
            ->once()
            ->with('lampiran.response_failed', ['exception' => RuntimeException::class]);

        $response = $this->getJson('/api/pengajuan/lampiran/' . $lampiran->id);

        $response->assertStatus(500)
            ->assertExactJson(['message' => 'File tidak dapat dibuka.'])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('internal storage location', $response->getContent());
    }

    public function test_stream_callback_does_not_emit_read_errors_into_the_body(): void
    {
        $user = $this->makeUser();
        $lampiran = $this->makeLampiran($user, ['nama_asli' => 'dokumen.pdf']);
        Sanctum::actingAs($user);

        if (!in_array('lampiran-failing', stream_get_wrappers(), true)) {
            stream_wrapper_register('lampiran-failing', LampiranFailingReadStream::class);
        }

        LampiranFailingReadStream::$closed = false;
        $stream = fopen('lampiran-failing://read-failure', 'r');
        $this->assertIsResource($stream);

        $disk = Mockery::mock();
        $disk->shouldReceive('exists')->once()->with($lampiran->path)->andReturn(true);
        $disk->shouldReceive('response')
            ->once()
            ->with($lampiran->path, $lampiran->nama_asli)
            ->andReturn(new StreamedResponse());
        $disk->shouldReceive('readStream')
            ->once()
            ->with($lampiran->path)
            ->andReturn($stream);
        Storage::shouldReceive('disk')->once()->with('lampiran_private')->andReturn($disk);
        Log::shouldReceive('warning')->once()->with(
            'lampiran.response_failed',
            Mockery::on(fn (array $context): bool => array_keys($context) === ['exception']
                && is_string($context['exception']))
        );

        $response = $this->get('/api/pengajuan/lampiran/' . $lampiran->id);

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertStreamedContent('');
        $this->assertFalse(is_resource($stream), 'The callback must close the stream it opened.');
        $this->assertTrue(LampiranFailingReadStream::$closed);
    }

    public function test_other_routes_do_not_receive_attachment_cache_control(): void
    {
        $response = $this->get('/up');

        $this->assertNotSame('private, no-store', $response->headers->get('Cache-Control'));
    }

    public function test_authentication_error_receives_attachment_cache_control(): void
    {
        $user = $this->makeUser();
        $lampiran = $this->makeLampiran($user);

        $this->getJson('/api/pengajuan/lampiran/' . $lampiran->id)
            ->assertUnauthorized()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    private function makeUser(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'role' => 'siswa',
            'is_active' => true,
            'wajib_ganti_sandi' => false,
        ]);
    }

    private function makeLampiran(User $user, array $attributes = []): PengajuanLampiran
    {
        $pengajuan = Pengajuan::create([
            'user_id' => $user->id,
            'jenis' => 'Permohonan',
            'perihal' => 'Permohonan dokumen',
            'tanggal_dibutuhkan' => now()->toDateString(),
        ]);

        $lampiran = (new PengajuanLampiran())->forceFill($attributes + [
            'pengajuan_id' => $pengajuan->id,
            'jenis' => 'pemohon',
            'nama_asli' => 'lampiran.pdf',
            'path' => 'lampiran-private/pengajuan/test/lampiran.pdf',
            'ukuran' => 0,
            'mime' => 'application/pdf',
            'terenkripsi' => false,
            'dihapus_pada' => null,
        ]);
        $lampiran->save();

        return $lampiran;
    }
}

final class LampiranFailingReadStream
{
    public $context;

    public static bool $closed = false;

    public function stream_open($path, $mode, $options, &$openedPath): bool
    {
        return true;
    }

    public function stream_read($count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        self::$closed = true;
    }
}
