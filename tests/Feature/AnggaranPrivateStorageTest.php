<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AdminAnggaranController;
use App\Models\DokumenAnggaran;
use App\Models\User;
use App\Support\AnggaranFileStorage;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AnggaranPrivateStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('lampiran_private');
    }

    public function test_new_login_and_public_uploads_use_their_expected_disks(): void
    {
        Sanctum::actingAs($this->makeAdmin());

        $loginResponse = $this->postJson('/api/admin/anggaran', $this->validPayload('login'));
        $loginResponse->assertCreated();
        $login = DokumenAnggaran::findOrFail($loginResponse->json('id'));

        $this->assertStringStartsWith(DokumenAnggaran::PRIVATE_PATH_PREFIX, $login->file_path);
        $this->assertTrue(Storage::disk('lampiran_private')->exists($login->file_path));
        $this->assertFalse(Storage::disk('public')->exists($login->file_path));
        $this->assertSame("%PDF-1.7\nfixture\n", Storage::disk('lampiran_private')->get($login->file_path));

        $publicResponse = $this->postJson('/api/admin/anggaran', $this->validPayload('publik'));
        $publicResponse->assertCreated();
        $public = DokumenAnggaran::findOrFail($publicResponse->json('id'));

        $this->assertStringStartsNotWith(DokumenAnggaran::PRIVATE_PATH_PREFIX, $public->file_path);
        $this->assertTrue(Storage::disk('public')->exists($public->file_path));
        $this->assertSame("%PDF-1.7\nfixture\n", Storage::disk('public')->get($public->file_path));
    }

    public function test_private_documents_are_served_through_the_existing_authorized_endpoint_and_legacy_public_files_still_work(): void
    {
        $private = $this->makeDocument('login', DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/private.pdf');
        Storage::disk('lampiran_private')->put($private->file_path, "%PDF-1.7\nprivate\n");

        $legacy = $this->makeDocument('login', 'anggaran/legacy.pdf');
        Storage::disk('public')->put($legacy->file_path, "%PDF-1.7\nlegacy\n");
        $public = $this->makeDocument('publik', 'anggaran/public.pdf');
        Storage::disk('public')->put($public->file_path, "%PDF-1.7\npublic\n");

        $this->getJson('/api/anggaran/' . $private->id . '/berkas')->assertForbidden();
        $this->getJson('/api/anggaran/' . $legacy->id . '/berkas')->assertForbidden();
        $this->get('/api/anggaran/' . $public->id . '/berkas')
            ->assertOk()
            ->assertStreamedContent("%PDF-1.7\npublic\n");

        Sanctum::actingAs($this->makeUser(['is_active' => false]));
        $this->getJson('/api/anggaran/' . $private->id . '/berkas')->assertForbidden();
        Sanctum::actingAs($this->makeUser());

        $this->get('/api/anggaran/' . $private->id . '/berkas')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertStreamedContent("%PDF-1.7\nprivate\n");

        $this->get('/api/anggaran/' . $legacy->id . '/berkas')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertStreamedContent("%PDF-1.7\nlegacy\n");
    }

    public function test_private_file_metadata_failure_returns_a_generic_error_without_storage_details(): void
    {
        $document = $this->makeDocument('login', DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/failure.pdf');
        Sanctum::actingAs($this->makeUser());

        $disk = Mockery::mock();
        $disk->shouldReceive('exists')->once()->with($document->file_path)->andReturn(true);
        $disk->shouldReceive('mimeType')
            ->once()
            ->with($document->file_path)
            ->andThrow(new RuntimeException('C:\\private-storage\\secret.pdf'));
        Storage::shouldReceive('disk')->once()->with('lampiran_private')->andReturn($disk);

        $this->getJson('/api/anggaran/' . $document->id . '/berkas')
            ->assertStatus(500)
            ->assertJsonPath('message', 'File tidak dapat dibuka.')
            ->assertDontSee('private-storage')
            ->assertDontSee('secret.pdf');
    }

    public function test_access_changes_without_upload_move_files_but_metadata_edits_do_not_migrate_legacy_files(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $legacy = $this->makeDocument('login', 'anggaran/legacy-login.pdf');
        Storage::disk('public')->put($legacy->file_path, "%PDF-1.7\nlegacy\n");

        $this->postJson('/api/admin/anggaran/' . $legacy->id, $this->validPayload('login', false))
            ->assertOk();

        $legacy->refresh();
        $this->assertSame('anggaran/legacy-login.pdf', $legacy->file_path);
        $this->assertTrue(Storage::disk('public')->exists($legacy->file_path));

        $this->postJson('/api/admin/anggaran/' . $legacy->id, $this->validPayload('publik', false))
            ->assertOk();

        $legacy->refresh();
        $this->assertSame('anggaran/legacy-login.pdf', $legacy->file_path);
        $this->assertSame('publik', $legacy->akses);

        $public = $this->makeDocument('publik', 'anggaran/to-private.pdf');
        Storage::disk('public')->put($public->file_path, "%PDF-1.7\nmove\n");

        $this->postJson('/api/admin/anggaran/' . $public->id, $this->validPayload('login', false))
            ->assertOk();

        $public->refresh();
        $privatePath = $public->file_path;
        $this->assertStringStartsWith(DokumenAnggaran::PRIVATE_PATH_PREFIX, $public->file_path);
        $this->assertSame("%PDF-1.7\nmove\n", Storage::disk('lampiran_private')->get($public->file_path));
        $this->assertFalse(Storage::disk('public')->exists('anggaran/to-private.pdf'));

        $this->postJson('/api/admin/anggaran/' . $public->id, $this->validPayload('publik', false))
            ->assertOk();

        $public->refresh();
        $this->assertSame('publik', $public->akses);
        $this->assertStringStartsNotWith(DokumenAnggaran::PRIVATE_PATH_PREFIX, $public->file_path);
        $this->assertTrue(Storage::disk('public')->exists($public->file_path));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($privatePath));
    }

    public function test_metadata_edit_persists_changed_fields_without_changing_the_existing_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('publik', 'anggaran/metadata-edit.pdf');
        $document->update([
            'kategori' => 'regulasi',
            'judul' => 'Judul awal',
            'tahun' => 2024,
            'periode' => null,
        ]);
        $oldPath = $document->file_path;
        $contents = "%PDF-1.7\nmetadata remains unchanged\n";
        Storage::disk('public')->put($oldPath, $contents);

        $payload = array_replace($this->validPayload('publik', false), [
            'kategori' => 'laporan',
            'judul' => 'Judul setelah edit',
            'tahun' => 2025,
            'periode' => 'TW4',
        ]);

        $this->postJson('/api/admin/anggaran/' . $document->id, $payload)->assertOk();

        $document->refresh();
        $this->assertSame('Judul setelah edit', $document->judul);
        $this->assertSame('laporan', $document->kategori);
        $this->assertSame(2025, $document->tahun);
        $this->assertSame('TW4', $document->periode);
        $this->assertDatabaseHas('dokumen_anggaran', [
            'id' => $document->id,
            'judul' => 'Judul setelah edit',
            'kategori' => 'laporan',
            'tahun' => 2025,
            'periode' => 'TW4',
        ]);
        $this->assertSame($oldPath, $document->file_path);
        $this->assertSame($contents, Storage::disk('public')->get($oldPath));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($oldPath));
    }

    public function test_failed_upload_replacement_keeps_the_existing_file_and_path(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('login', 'anggaran/legacy.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\noriginal\n");

        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('storeUploaded')
            ->once()
            ->andThrow(new RuntimeException('private disk location must not be exposed'));
        $this->app->instance(AnggaranFileStorage::class, $files);

        $this->postJson(
            '/api/admin/anggaran/' . $document->id,
            $this->validPayload('login') + [
                'file' => UploadedFile::fake()->createWithContent('replacement.pdf', "%PDF-1.7\nreplacement\n"),
            ]
        )
            ->assertStatus(500)
            ->assertJsonPath('message', 'File Anggaran tidak dapat diproses.')
            ->assertDontSee('private disk location');

        $document->refresh();
        $this->assertSame('anggaran/legacy.pdf', $document->file_path);
        $this->assertSame("%PDF-1.7\noriginal\n", Storage::disk('public')->get($document->file_path));
    }

    public function test_successful_replacement_verifies_new_private_file_before_removing_legacy_public_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('login', 'anggaran/legacy-replacement.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\noriginal\n");

        $this->postJson('/api/admin/anggaran/' . $document->id, $this->validPayload('login'))
            ->assertOk();

        $document->refresh();
        $this->assertStringStartsWith(DokumenAnggaran::PRIVATE_PATH_PREFIX, $document->file_path);
        $this->assertSame("%PDF-1.7\nfixture\n", Storage::disk('lampiran_private')->get($document->file_path));
        $this->assertFalse(Storage::disk('public')->exists('anggaran/legacy-replacement.pdf'));
    }

    public function test_public_to_login_replacement_stores_new_file_privately_and_removes_old_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('publik', 'anggaran/public-to-login-replacement.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nold public file\n");
        $newContents = "%PDF-1.7\nnew private file\n";
        $payload = array_replace($this->validPayload('login', false), [
            'file' => UploadedFile::fake()->createWithContent('replacement.pdf', $newContents),
        ]);

        $this->postJson('/api/admin/anggaran/' . $document->id, $payload)->assertOk();

        $document->refresh();
        $this->assertSame('login', $document->akses);
        $this->assertDatabaseHas('dokumen_anggaran', [
            'id' => $document->id,
            'akses' => 'login',
            'file_path' => $document->file_path,
        ]);
        $this->assertStringStartsWith(DokumenAnggaran::PRIVATE_PATH_PREFIX, $document->file_path);
        $this->assertSame($newContents, Storage::disk('lampiran_private')->get($document->file_path));
        $this->assertFalse(Storage::disk('public')->exists('anggaran/public-to-login-replacement.pdf'));
        $this->assertSame([$document->file_path], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_login_to_public_replacement_stores_new_file_publicly_and_removes_old_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $oldPath = DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/login-to-public-replacement.pdf';
        $document = $this->makeDocument('login', $oldPath);
        Storage::disk('lampiran_private')->put($oldPath, "%PDF-1.7\nold private file\n");
        $newContents = "%PDF-1.7\nnew public file\n";
        $payload = array_replace($this->validPayload('publik', false), [
            'file' => UploadedFile::fake()->createWithContent('replacement.pdf', $newContents),
        ]);

        $this->postJson('/api/admin/anggaran/' . $document->id, $payload)->assertOk();

        $document->refresh();
        $this->assertSame('publik', $document->akses);
        $this->assertDatabaseHas('dokumen_anggaran', [
            'id' => $document->id,
            'akses' => 'publik',
            'file_path' => $document->file_path,
        ]);
        $this->assertStringStartsNotWith(DokumenAnggaran::PRIVATE_PATH_PREFIX, $document->file_path);
        $this->assertSame($newContents, Storage::disk('public')->get($document->file_path));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($oldPath));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_database_failure_during_public_to_login_replacement_restores_old_file_and_record(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('publik', 'anggaran/public-to-login-rollback.pdf');
        $oldContents = "%PDF-1.7\noriginal public file\n";
        Storage::disk('public')->put($document->file_path, $oldContents);
        $failed = false;

        DB::listen(function (QueryExecuted $query) use (&$failed): void {
            if (
                !$failed
                && str_starts_with(strtolower(ltrim($query->sql)), 'update')
                && str_contains(strtolower($query->sql), 'dokumen_anggaran')
            ) {
                $failed = true;
                throw new RuntimeException('simulated database failure during replacement');
            }
        });

        $payload = array_replace($this->validPayload('login', false), [
            'file' => UploadedFile::fake()->createWithContent(
                'replacement.pdf',
                "%PDF-1.7\nreplacement private file\n"
            ),
        ]);

        $this->postJson('/api/admin/anggaran/' . $document->id, $payload)
            ->assertStatus(500)
            ->assertJsonPath('message', 'File Anggaran tidak dapat diproses.');

        $document->refresh();
        $this->assertTrue($failed);
        $this->assertSame('publik', $document->akses);
        $this->assertSame('anggaran/public-to-login-rollback.pdf', $document->file_path);
        $this->assertSame($oldContents, Storage::disk('public')->get($document->file_path));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_database_failure_during_login_to_public_replacement_keeps_old_private_file_and_record(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $oldPath = DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/login-to-public-rollback.pdf';
        $document = $this->makeDocument('login', $oldPath);
        $oldContents = "%PDF-1.7\noriginal private file\n";
        Storage::disk('lampiran_private')->put($oldPath, $oldContents);
        $failed = false;

        DB::listen(function (QueryExecuted $query) use (&$failed): void {
            if (
                !$failed
                && str_starts_with(strtolower(ltrim($query->sql)), 'update')
                && str_contains(strtolower($query->sql), 'dokumen_anggaran')
            ) {
                $failed = true;
                throw new RuntimeException('simulated database failure during replacement');
            }
        });

        $payload = array_replace($this->validPayload('publik', false), [
            'file' => UploadedFile::fake()->createWithContent(
                'replacement.pdf',
                "%PDF-1.7\nreplacement public file\n"
            ),
        ]);

        $this->postJson('/api/admin/anggaran/' . $document->id, $payload)
            ->assertStatus(500)
            ->assertJsonPath('message', 'File Anggaran tidak dapat diproses.');

        $document->refresh();
        $this->assertTrue($failed);
        $this->assertSame('login', $document->akses);
        $this->assertSame($oldPath, $document->file_path);
        $this->assertSame($oldContents, Storage::disk('lampiran_private')->get($oldPath));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_database_failure_during_public_to_private_change_restores_public_source(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('publik', 'anggaran/transaction-rollback.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nrestore\n");
        $failed = false;

        DB::listen(function (QueryExecuted $query) use (&$failed): void {
            if (
                !$failed
                && str_starts_with(strtolower(ltrim($query->sql)), 'update')
                && str_contains(strtolower($query->sql), 'dokumen_anggaran')
            ) {
                $failed = true;
                throw new RuntimeException('simulated database failure');
            }
        });

        Log::spy();

        $this->postJson('/api/admin/anggaran/' . $document->id, $this->validPayload('login', false))
            ->assertStatus(500)
            ->assertJsonPath('message', 'File Anggaran tidak dapat diproses.');

        $document->refresh();
        $this->assertTrue($failed);
        $this->assertSame('publik', $document->akses);
        $this->assertSame('anggaran/transaction-rollback.pdf', $document->file_path);
        $this->assertSame("%PDF-1.7\nrestore\n", Storage::disk('public')->get($document->file_path));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_update_does_not_restore_the_public_source_after_the_record_changes_path(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('publik', 'anggaran/concurrent-update-old.pdf');
        $otherPath = 'anggaran/concurrent-update-current.pdf';
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nold source\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $concurrentUpdateApplied = false;
        $files->shouldReceive('exists')->andReturnUsing(function (string $diskName, string $path) use (
            $document,
            $otherPath,
            $realFiles,
            &$concurrentUpdateApplied
        ): bool {
            $exists = $realFiles->exists($diskName, $path);

            if (
                !$concurrentUpdateApplied
                && $diskName === 'public'
                && $path === $document->file_path
                && $exists
            ) {
                DB::table('dokumen_anggaran')
                    ->where('id', $document->id)
                    ->update(['file_path' => $otherPath]);
                Storage::disk('public')->delete($path);
                $concurrentUpdateApplied = true;
            }

            return $exists;
        });
        $this->app->instance(AnggaranFileStorage::class, $files);

        $this->postJson(
            '/api/admin/anggaran/' . $document->id,
            $this->validPayload('login', false)
        )
            ->assertStatus(500)
            ->assertJsonPath('message', 'File Anggaran tidak dapat diproses.');

        $document->refresh();
        $this->assertTrue($concurrentUpdateApplied);
        $this->assertSame($otherPath, $document->file_path);
        $this->assertFalse(Storage::disk('public')->exists('anggaran/concurrent-update-old.pdf'));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_update_cleans_staged_file_when_backup_creation_fails(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('publik', 'anggaran/backup-failure-source.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nexisting source\n");
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('copyToDisk')
            ->once()
            ->andThrow(new RuntimeException('simulated backup creation failure'));
        $this->app->instance(AnggaranFileStorage::class, $files);

        $this->postJson(
            '/api/admin/anggaran/' . $document->id,
            $this->validPayload('login')
        )
            ->assertStatus(500)
            ->assertJsonPath('message', 'File Anggaran tidak dapat diproses.');

        $document->refresh();
        $this->assertSame('anggaran/backup-failure-source.pdf', $document->file_path);
        $this->assertSame(
            "%PDF-1.7\nexisting source\n",
            Storage::disk('public')->get($document->file_path)
        );
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_staged_file_is_not_cleaned_when_database_references_it(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $document = $this->makeDocument('publik', 'anggaran/referenced-old.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nold version\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $stagedPath = null;
        $files->shouldReceive('storeUploaded')->once()->andReturnUsing(function (
            UploadedFile $file,
            string $akses
        ) use ($document, $realFiles, &$stagedPath): string {
            $stagedPath = $realFiles->storeUploaded($file, $akses);
            DB::table('dokumen_anggaran')
                ->where('id', $document->id)
                ->update(['file_path' => $stagedPath]);

            return $stagedPath;
        });
        $this->app->instance(AnggaranFileStorage::class, $files);

        $this->postJson(
            '/api/admin/anggaran/' . $document->id,
            $this->validPayload('publik')
        )
            ->assertStatus(500)
            ->assertJsonPath('message', 'File Anggaran tidak dapat diproses.');

        $document->refresh();
        $this->assertIsString($stagedPath);
        $this->assertSame($stagedPath, $document->file_path);
        $this->assertTrue(Storage::disk('public')->exists($stagedPath));
        $this->assertSame("%PDF-1.7\nfixture\n", Storage::disk('public')->get($stagedPath));
        $this->assertFalse(Storage::disk('public')->exists('anggaran/referenced-old.pdf'));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_destroy_removes_files_from_the_resolved_disk(): void
    {
        $private = $this->makeDocument('login', DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/remove.pdf');
        Storage::disk('lampiran_private')->put($private->file_path, "%PDF-1.7\nremove\n");

        $response = app(AdminAnggaranController::class)->destroy($private, app(AnggaranFileStorage::class));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertDatabaseMissing('dokumen_anggaran', ['id' => $private->id]);
        $this->assertFalse(Storage::disk('lampiran_private')->exists($private->file_path));
    }

    public function test_destroy_removes_a_public_file_and_its_database_record(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/public-delete-success.pdf');
        $contents = "%PDF-1.7\npublic delete\n";
        Storage::disk('public')->put($document->file_path, $contents);

        $response = app(AdminAnggaranController::class)->destroy(
            $document,
            app(AnggaranFileStorage::class)
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['message' => 'Dokumen dihapus.'], $response->getData(true));
        $this->assertDatabaseMissing('dokumen_anggaran', ['id' => $document->id]);
        $this->assertFalse(Storage::disk('public')->exists('anggaran/public-delete-success.pdf'));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_destroy_reports_pending_backup_cleanup_after_record_is_deleted(): void
    {
        $oldPath = DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/backup-cleanup-failure.pdf';
        $document = $this->makeDocument('login', $oldPath);
        $contents = "%PDF-1.7\nbackup cleanup\n";
        Storage::disk('lampiran_private')->put($oldPath, $contents);
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $backupPath = null;
        $files->shouldReceive('copyToDisk')->once()->andReturnUsing(function (
            string $sourceDiskName,
            string $sourcePath,
            string $targetDiskName
        ) use ($realFiles, &$backupPath): string {
            $backupPath = $realFiles->copyToDisk($sourceDiskName, $sourcePath, $targetDiskName);

            return $backupPath;
        });
        $files->shouldReceive('delete')->andReturnUsing(function (
            string $diskName,
            string $path
        ) use ($realFiles, &$backupPath): void {
            if ($diskName === 'lampiran_private' && $path === $backupPath) {
                throw new RuntimeException('simulated backup cleanup failure');
            }

            $realFiles->delete($diskName, $path);
        });

        $response = app(AdminAnggaranController::class)->destroy($document, $files);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(
            ['message' => 'Dokumen dihapus, tetapi pembersihan file tertunda. Hubungi administrator.'],
            $response->getData(true)
        );
        $this->assertDatabaseMissing('dokumen_anggaran', ['id' => $document->id]);
        $this->assertFalse(Storage::disk('lampiran_private')->exists($oldPath));
        $this->assertIsString($backupPath);
        $this->assertTrue(Storage::disk('lampiran_private')->exists($backupPath));
        $this->assertSame($contents, Storage::disk('lampiran_private')->get($backupPath));
        $this->assertSame([$backupPath], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_destroy_does_not_restore_a_public_source_after_record_path_changes(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/concurrent-destroy-old.pdf');
        $otherPath = 'anggaran/concurrent-destroy-current.pdf';
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nold source\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('copyToDisk')->once()->andReturnUsing(function (
            string $sourceDiskName,
            string $sourcePath,
            string $targetDiskName
        ) use ($document, $otherPath, $realFiles): string {
            $backupPath = $realFiles->copyToDisk($sourceDiskName, $sourcePath, $targetDiskName);
            DB::table('dokumen_anggaran')
                ->where('id', $document->id)
                ->update(['file_path' => $otherPath]);
            Storage::disk('public')->delete($sourcePath);

            return $backupPath;
        });

        $response = app(AdminAnggaranController::class)->destroy($document, $files);

        $this->assertSame(500, $response->getStatusCode());
        $document->refresh();
        $this->assertSame($otherPath, $document->file_path);
        $this->assertFalse(Storage::disk('public')->exists('anggaran/concurrent-destroy-old.pdf'));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_destroy_does_not_restore_a_public_source_after_record_is_deleted(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/concurrent-destroy-deleted.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nold source\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('copyToDisk')->once()->andReturnUsing(function (
            string $sourceDiskName,
            string $sourcePath,
            string $targetDiskName
        ) use ($document, $realFiles): string {
            $backupPath = $realFiles->copyToDisk($sourceDiskName, $sourcePath, $targetDiskName);
            DB::table('dokumen_anggaran')->where('id', $document->id)->delete();
            Storage::disk('public')->delete($sourcePath);

            return $backupPath;
        });

        $response = app(AdminAnggaranController::class)->destroy($document, $files);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertDatabaseMissing('dokumen_anggaran', ['id' => $document->id]);
        $this->assertFalse(Storage::disk('public')->exists('anggaran/concurrent-destroy-deleted.pdf'));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_private_file_delete_failure_keeps_the_record_and_original_file(): void
    {
        $document = $this->makeDocument('login', DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/private-delete-failure.pdf');
        Storage::disk('lampiran_private')->put($document->file_path, "%PDF-1.7\nprivate original\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('delete')->andReturnUsing(function (string $diskName, string $path) use (
            $document,
            $realFiles
        ): void {
            if ($diskName === 'lampiran_private' && $path === $document->file_path) {
                throw new RuntimeException('simulated private file deletion failure');
            }

            $realFiles->delete($diskName, $path);
        });

        $response = app(AdminAnggaranController::class)->destroy($document, $files);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertDatabaseHas('dokumen_anggaran', ['id' => $document->id]);
        $this->assertSame(
            "%PDF-1.7\nprivate original\n",
            Storage::disk('lampiran_private')->get($document->file_path)
        );
        $this->assertSame([$document->file_path], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_public_file_delete_failure_keeps_record_and_source_and_cleans_verified_backup(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/public-delete-failure.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\npublic original\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('delete')->andReturnUsing(function (string $diskName, string $path) use (
            $document,
            $realFiles
        ): void {
            if ($diskName === 'public' && $path === $document->file_path) {
                throw new RuntimeException('simulated public file deletion failure');
            }

            $realFiles->delete($diskName, $path);
        });

        $response = app(AdminAnggaranController::class)->destroy($document, $files);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertDatabaseHas('dokumen_anggaran', ['id' => $document->id]);
        $this->assertSame(
            "%PDF-1.7\npublic original\n",
            Storage::disk('public')->get($document->file_path)
        );
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_ambiguous_public_delete_is_restored_when_the_record_remains(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/ambiguous-delete.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nambiguous\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('delete')->andReturnUsing(function (string $diskName, string $path) use (
            $document,
            $realFiles
        ): void {
            if ($diskName === 'public' && $path === $document->file_path) {
                Storage::disk('public')->delete($path);
                throw new RuntimeException('simulated ambiguous public deletion result');
            }

            $realFiles->delete($diskName, $path);
        });

        $response = app(AdminAnggaranController::class)->destroy($document, $files);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertDatabaseHas('dokumen_anggaran', ['id' => $document->id]);
        $this->assertSame(
            "%PDF-1.7\nambiguous\n",
            Storage::disk('public')->get($document->file_path)
        );
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_failed_public_source_recovery_retains_the_private_backup(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/recovery-failure.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\nrecovery backup\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $copyCalls = 0;
        $files->shouldReceive('copyToPath')->andReturnUsing(function (
            string $sourceDiskName,
            string $sourcePath,
            string $targetDiskName,
            string $targetPath
        ) use (&$copyCalls, $realFiles): void {
            $copyCalls++;

            if ($copyCalls === 1) {
                $realFiles->copyToPath($sourceDiskName, $sourcePath, $targetDiskName, $targetPath);

                return;
            }

            throw new RuntimeException('simulated source recovery failure');
        });
        $files->shouldReceive('delete')->andReturnUsing(function (string $diskName, string $path) use (
            $document
        ): void {
            if ($diskName === 'public' && $path === $document->file_path) {
                Storage::disk('public')->delete($path);
                throw new RuntimeException('simulated ambiguous public deletion result');
            }
        });

        $response = app(AdminAnggaranController::class)->destroy($document, $files);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertDatabaseHas('dokumen_anggaran', ['id' => $document->id]);
        $this->assertFalse(Storage::disk('public')->exists($document->file_path));
        $privateFiles = Storage::disk('lampiran_private')->allFiles();
        $this->assertCount(1, $privateFiles);
        $this->assertSame(
            "%PDF-1.7\nrecovery backup\n",
            Storage::disk('lampiran_private')->get($privateFiles[0])
        );
    }

    public function test_database_failure_after_private_file_delete_restores_the_original_from_backup(): void
    {
        $document = $this->makeDocument('login', DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/private-rollback.pdf');
        Storage::disk('lampiran_private')->put($document->file_path, "%PDF-1.7\nprivate rollback\n");
        $failed = false;

        DB::listen(function (QueryExecuted $query) use (&$failed): void {
            if (
                !$failed
                && str_starts_with(strtolower(ltrim($query->sql)), 'delete')
                && str_contains(strtolower($query->sql), 'dokumen_anggaran')
            ) {
                $failed = true;
                throw new RuntimeException('simulated database failure');
            }
        });

        $response = app(AdminAnggaranController::class)->destroy($document, app(AnggaranFileStorage::class));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertTrue($failed);
        $this->assertDatabaseHas('dokumen_anggaran', ['id' => $document->id]);
        $this->assertSame(
            "%PDF-1.7\nprivate rollback\n",
            Storage::disk('lampiran_private')->get($document->file_path)
        );
        $this->assertSame([$document->file_path], Storage::disk('lampiran_private')->allFiles());
    }

    public function test_database_state_lookup_failure_retains_the_verified_backup(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/database-state-unknown.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\npreserved backup\n");
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $sourceRemoved = false;
        $stateLookupFailed = false;
        $files->shouldReceive('delete')->andReturnUsing(function (string $diskName, string $path) use (
            $document,
            $realFiles,
            &$sourceRemoved
        ): void {
            if ($diskName === 'public' && $path === $document->file_path) {
                Storage::disk('public')->delete($path);
                $sourceRemoved = true;
                throw new RuntimeException('simulated ambiguous deletion');
            }

            $realFiles->delete($diskName, $path);
        });
        DB::listen(function (QueryExecuted $query) use (&$sourceRemoved, &$stateLookupFailed): void {
            if (
                $sourceRemoved
                && !$stateLookupFailed
                && str_starts_with(strtolower(ltrim($query->sql)), 'select')
                && str_contains(strtolower($query->sql), 'dokumen_anggaran')
            ) {
                $stateLookupFailed = true;
                throw new RuntimeException('simulated database state lookup failure');
            }
        });

        $response = app(AdminAnggaranController::class)->destroy($document, $files);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertTrue($stateLookupFailed);
        $this->assertDatabaseHas('dokumen_anggaran', ['id' => $document->id]);
        $this->assertFalse(Storage::disk('public')->exists($document->file_path));
        $privateFiles = Storage::disk('lampiran_private')->allFiles();
        $this->assertCount(1, $privateFiles);
        $this->assertSame(
            "%PDF-1.7\npreserved backup\n",
            Storage::disk('lampiran_private')->get($privateFiles[0])
        );
    }

    public function test_traversal_paths_are_rejected_by_the_endpoint_and_storage_helper(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/../secret.pdf');

        $this->getJson('/api/anggaran/' . $document->id . '/berkas')
            ->assertNotFound()
            ->assertJsonPath('message', 'File tidak ditemukan.')
            ->assertDontSee('secret.pdf');

        try {
            app(AnggaranFileStorage::class)->delete('public', $document->file_path);
            $this->fail('Traversal path should be rejected before disk access.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('Invalid Anggaran storage path.', $exception->getMessage());
        }

        try {
            app(AnggaranFileStorage::class)->copyToPath(
                'public',
                $document->file_path,
                'lampiran_private',
                DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran/safe.pdf'
            );
            $this->fail('Traversal source should be rejected before copying.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('Invalid Anggaran storage path.', $exception->getMessage());
        }
    }

    public function test_database_failure_during_public_delete_restores_file_and_record(): void
    {
        $document = $this->makeDocument('publik', 'anggaran/delete-rollback.pdf');
        Storage::disk('public')->put($document->file_path, "%PDF-1.7\ndelete\n");
        $failed = false;

        DB::listen(function (QueryExecuted $query) use (&$failed): void {
            if (
                !$failed
                && str_starts_with(strtolower(ltrim($query->sql)), 'delete')
                && str_contains(strtolower($query->sql), 'dokumen_anggaran')
            ) {
                $failed = true;
                throw new RuntimeException('simulated database failure');
            }
        });

        $response = app(AdminAnggaranController::class)->destroy(
            $document,
            app(AnggaranFileStorage::class)
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertTrue($failed);
        $this->assertDatabaseHas('dokumen_anggaran', ['id' => $document->id]);
        $this->assertSame("%PDF-1.7\ndelete\n", Storage::disk('public')->get($document->file_path));
        $this->assertSame([], Storage::disk('lampiran_private')->allFiles());
    }

    private function makeAdmin(): User
    {
        return User::factory()->create([
            'role' => 'tu',
            'is_admin' => true,
            'is_active' => true,
            'wajib_ganti_sandi' => false,
        ]);
    }

    private function makeUser(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'role' => 'siswa',
            'is_active' => true,
            'wajib_ganti_sandi' => false,
        ]);
    }

    private function makeDocument(string $akses, string $path): DokumenAnggaran
    {
        return DokumenAnggaran::create([
            'kategori' => 'laporan',
            'judul' => 'Dokumen uji',
            'nomor' => null,
            'sumber_dana' => 'BOP',
            'penerbit' => null,
            'tahun' => 2026,
            'periode' => 'TW1',
            'akses' => $akses,
            'file_path' => $path,
        ]);
    }

    private function validPayload(string $akses, bool $withFile = true): array
    {
        $payload = [
            'kategori' => 'laporan',
            'judul' => 'Laporan uji',
            'nomor' => '',
            'sumber_dana' => 'BOP',
            'penerbit' => '',
            'tahun' => 2026,
            'periode' => 'TW1',
            'akses' => $akses,
        ];

        if ($withFile) {
            $payload['file'] = UploadedFile::fake()->createWithContent(
                'laporan.pdf',
                "%PDF-1.7\nfixture\n"
            );
        }

        return $payload;
    }
}
