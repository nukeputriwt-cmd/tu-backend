<?php

namespace Tests\Feature;

use App\Models\AsetDokumen;
use App\Models\AsetFileOperation;
use App\Models\User;
use App\Support\AsetFileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AsetPrivateStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Storage::fake('local');
        Storage::fake('public');
        Cache::flush();
    }

    public function test_recovery_command_defaults_to_a_read_only_dry_run(): void
    {
        $contents = "private Aset fixture\n";
        $path = 'aset-dokumen/staged-upload';
        Storage::disk('local')->put($path, $contents);

        $operation = $this->makePendingOperation(
            AsetFileOperation::OPERATION_UPLOAD,
            targetPath: $path,
            targetContents: $contents,
        );

        $this->artisan('aset:file-recover')
            ->assertSuccessful()
            ->expectsOutputToContain('Dry-run')
            ->expectsOutputToContain('dapat dibersihkan dengan --apply')
            ->doesntExpectOutputToContain($path);

        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertSame(AsetFileOperation::STATUS_PENDING, $operation->fresh()->status);
    }

    public function test_apply_cleans_an_unreferenced_verified_upload_and_is_safe_to_rerun(): void
    {
        $contents = "unreferenced Aset fixture\n";
        $path = 'aset-dokumen/staged-upload';
        Storage::disk('local')->put($path, $contents);

        $operation = $this->makePendingOperation(
            AsetFileOperation::OPERATION_UPLOAD,
            targetPath: $path,
            targetContents: $contents,
        );

        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(AsetFileOperation::STATUS_COMPLETED, $operation->fresh()->status);

        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertSuccessful();

        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(AsetFileOperation::STATUS_COMPLETED, $operation->fresh()->status);
    }

    public function test_recovery_keeps_a_referenced_upload_and_marks_it_completed(): void
    {
        $contents = "referenced Aset fixture\n";
        $path = 'aset-dokumen/committed-upload';
        Storage::disk('local')->put($path, $contents);

        $document = AsetDokumen::create([
            'judul' => 'Fixture',
            'file_path' => $path,
            'file_nama' => 'fixture.pdf',
            'file_mime' => 'application/pdf',
            'file_ukuran' => strlen($contents),
            'peran' => [],
        ]);
        $operation = $this->makePendingOperation(
            AsetFileOperation::OPERATION_UPLOAD,
            documentId: $document->id,
            targetPath: $path,
            targetContents: $contents,
        );

        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertSame($path, $document->fresh()->file_path);
        $this->assertSame(AsetFileOperation::STATUS_COMPLETED, $operation->fresh()->status);
    }

    public function test_recovery_preserves_a_file_with_an_unexpected_fingerprint(): void
    {
        $actualContents = "unexpected Aset fixture\n";
        $expectedContents = "different Aset fixture\n";
        $path = 'aset-dokumen/unexpected';
        Storage::disk('local')->put($path, $actualContents);

        $operation = $this->makePendingOperation(
            AsetFileOperation::OPERATION_UPLOAD,
            targetPath: $path,
            targetContents: $expectedContents,
        );

        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertExitCode(1)
            ->doesntExpectOutputToContain($path);

        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertSame($actualContents, Storage::disk('local')->get($path));
        $this->assertSame(AsetFileOperation::STATUS_REVIEW_REQUIRED, $operation->fresh()->status);
        $this->artisan('aset:file-recover')
            ->assertExitCode(1)
            ->expectsOutputToContain('memerlukan peninjauan manual');
    }

    public function test_conflicting_modes_are_rejected_without_processing_operations(): void
    {
        $contents = "Aset fixture\n";
        $path = 'aset-dokumen/pending';
        Storage::disk('local')->put($path, $contents);

        $operation = $this->makePendingOperation(
            AsetFileOperation::OPERATION_UPLOAD,
            targetPath: $path,
            targetContents: $contents,
        );

        $this->artisan('aset:file-recover', ['--apply' => true, '--dry-run' => true])
            ->assertExitCode(1);

        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertSame(AsetFileOperation::STATUS_PENDING, $operation->fresh()->status);
    }

    public function test_admin_upload_persists_verified_file_and_metadata_on_the_private_disk(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $contents = "%PDF-1.7\nAset upload fixture\n";

        $response = $this->postJson('/api/admin/aset/dokumen', $this->validPayload(
            UploadedFile::fake()->createWithContent('legal.pdf', $contents)
        ));

        $response->assertCreated();
        $document = AsetDokumen::query()->findOrFail($response->json('id'));

        $this->assertStringStartsWith('aset-dokumen/', $document->file_path);
        $this->assertSame($contents, Storage::disk('local')->get($document->file_path));
        $this->assertFalse(Storage::disk('public')->exists($document->file_path));
        $this->assertSame(strlen($contents), $document->file_ukuran);
        $this->assertArrayNotHasKey('cleanup_pending', $response->json());
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_UPLOAD,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_upload_storage_failure_does_not_create_a_document(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('storeUploaded')->once()->andThrow(new RuntimeException('simulated write failure'));
        $this->app->instance(AsetFileStorage::class, $files);

        $response = $this->postJson('/api/admin/aset/dokumen', $this->validPayload(
            UploadedFile::fake()->createWithContent('legal.pdf', "%PDF-1.7\nwrite failure\n")
        ));

        $response->assertStatus(500)->assertDontSee('aset-dokumen/');
        $this->assertDatabaseCount('aset_dokumen', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'operation' => AsetFileOperation::OPERATION_UPLOAD,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_upload_verification_failure_does_not_create_a_record_and_keeps_a_recovery_journal(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('storeUploaded')
            ->once()
            ->andReturnUsing(function (UploadedFile $file, string $path): void {
                Storage::disk('local')->put($path, "%PDF-1.7\nmismatched fixture\n");
                throw new RuntimeException('simulated fingerprint mismatch');
            });
        $this->app->instance(AsetFileStorage::class, $files);

        $response = $this->postJson('/api/admin/aset/dokumen', $this->validPayload(
            UploadedFile::fake()->createWithContent('legal.pdf', "%PDF-1.7\nexpected fixture\n")
        ));

        $response->assertStatus(503)->assertDontSee('aset-dokumen/');
        $this->assertDatabaseCount('aset_dokumen', 0);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'operation' => AsetFileOperation::OPERATION_UPLOAD,
            'status' => AsetFileOperation::STATUS_REVIEW_REQUIRED,
        ]);
    }

    public function test_post_commit_upload_fingerprint_mismatch_preserves_files_for_manual_review(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $contents = "%PDF-1.7\npost-commit upload fixture\n";
        $realStorage = new AsetFileStorage();
        $target = null;
        $targetChecks = 0;
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('reservePath')
            ->once()
            ->andReturnUsing(function () use ($realStorage, &$target): string {
                return $target = $realStorage->reservePath();
            });
        $changedContents = "%PDF-1.7\nchanged upload fixture\n";
        $files->shouldReceive('matches')
            ->andReturnUsing(function (string $path, ?array $expected) use (
                $realStorage,
                &$target,
                &$targetChecks,
                $changedContents
            ): bool {
                if ($path === $target && ++$targetChecks === 2) {
                    Storage::disk('local')->put($target, $changedContents);
                    return false;
                }

                return $realStorage->matches($path, $expected);
            });
        $this->app->instance(AsetFileStorage::class, $files);

        $response = $this->postJson('/api/admin/aset/dokumen', $this->validPayload(
            UploadedFile::fake()->createWithContent('legal.pdf', $contents)
        ));

        $response->assertStatus(503)->assertDontSee('aset-dokumen/');
        $this->assertDatabaseCount('aset_dokumen', 1);
        $this->assertSame($changedContents, Storage::disk('local')->get($target));
        $this->assertDatabaseHas('aset_file_operations', [
            'operation' => AsetFileOperation::OPERATION_UPLOAD,
            'status' => AsetFileOperation::STATUS_REVIEW_REQUIRED,
        ]);

        $this->app->instance(AsetFileStorage::class, $realStorage);
        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertExitCode(1)
            ->expectsOutputToContain('memerlukan peninjauan manual');
        $this->assertSame([$target], Storage::disk('local')->allFiles());
    }

    public function test_upload_database_failure_cleans_the_verified_staged_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        DB::unprepared("CREATE TRIGGER aset_test_reject_insert BEFORE INSERT ON aset_dokumen BEGIN SELECT RAISE(FAIL, 'simulated insert failure'); END");

        $response = $this->postJson('/api/admin/aset/dokumen', $this->validPayload(
            UploadedFile::fake()->createWithContent('legal.pdf', "%PDF-1.7\ndatabase failure\n")
        ));

        $response->assertStatus(500)->assertDontSee('simulated insert failure');
        $this->assertDatabaseCount('aset_dokumen', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'operation' => AsetFileOperation::OPERATION_UPLOAD,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_replacement_verifies_new_file_before_removing_the_old_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $oldPath = 'aset-dokumen/old-document';
        $oldContents = "%PDF-1.7\nold document\n";
        $newContents = "%PDF-1.7\nreplacement document\n";
        Storage::disk('local')->put($oldPath, $oldContents);
        $document = $this->makeDocument($oldPath);

        $response = $this->postJson(
            '/api/admin/aset/dokumen/'.$document->id,
            $this->validPayload(UploadedFile::fake()->createWithContent('replacement.pdf', $newContents))
        );

        $response->assertOk();
        $document->refresh();
        $this->assertNotSame($oldPath, $document->file_path);
        $this->assertSame($newContents, Storage::disk('local')->get($document->file_path));
        $this->assertFalse(Storage::disk('local')->exists($oldPath));
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_replacement_storage_failure_preserves_the_original_record_and_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $oldPath = 'aset-dokumen/old-document';
        $oldContents = "%PDF-1.7\nold document\n";
        Storage::disk('local')->put($oldPath, $oldContents);
        $document = $this->makeDocument($oldPath);
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('storeUploaded')->once()->andThrow(new RuntimeException('simulated write failure'));
        $this->app->instance(AsetFileStorage::class, $files);

        $response = $this->postJson(
            '/api/admin/aset/dokumen/'.$document->id,
            $this->validPayload(UploadedFile::fake()->createWithContent('replacement.pdf', "%PDF-1.7\nnew\n"))
        );

        $response->assertStatus(500);
        $document->refresh();
        $this->assertSame($oldPath, $document->file_path);
        $this->assertSame($oldContents, Storage::disk('local')->get($oldPath));
        $this->assertSame([$oldPath], Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_replacement_fingerprint_mismatch_preserves_files_for_manual_review(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $oldPath = 'aset-dokumen/old-document';
        $oldContents = "%PDF-1.7\nold document\n";
        Storage::disk('local')->put($oldPath, $oldContents);
        $document = $this->makeDocument($oldPath);
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('storeUploaded')
            ->once()
            ->andReturnUsing(function (UploadedFile $file, string $path): void {
                Storage::disk('local')->put($path, "%PDF-1.7\nmismatched fixture\n");
                throw new RuntimeException('simulated fingerprint mismatch');
            });
        $this->app->instance(AsetFileStorage::class, $files);

        $response = $this->postJson(
            '/api/admin/aset/dokumen/'.$document->id,
            $this->validPayload(UploadedFile::fake()->createWithContent('replacement.pdf', "%PDF-1.7\nexpected\n"))
        );

        $response->assertStatus(503)->assertDontSee('aset-dokumen/');
        $document->refresh();
        $this->assertSame($oldPath, $document->file_path);
        $this->assertSame($oldContents, Storage::disk('local')->get($oldPath));
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_REVIEW_REQUIRED,
        ]);

        $this->app->instance(AsetFileStorage::class, new AsetFileStorage());
        $this->artisan('aset:file-recover', ['--dry-run' => true])
            ->assertExitCode(1)
            ->expectsOutputToContain('memerlukan peninjauan manual');
        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertExitCode(1)
            ->expectsOutputToContain('memerlukan peninjauan manual');

        $this->assertSame($oldContents, Storage::disk('local')->get($oldPath));
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertSame($oldPath, $document->fresh()->file_path);
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_REVIEW_REQUIRED,
        ]);
    }

    public function test_post_commit_replacement_fingerprint_mismatch_restores_record_and_flags_file_for_review(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $oldPath = 'aset-dokumen/old-document';
        $oldContents = "%PDF-1.7\nold document\n";
        $newContents = "%PDF-1.7\nnew document\n";
        Storage::disk('local')->put($oldPath, $oldContents);
        $document = $this->makeDocument($oldPath, [
            'judul' => 'Original title',
            'kategori' => 'original category',
            'nomor' => 'ORIGINAL',
            'keterangan' => 'Original description',
            'file_nama' => 'original.pdf',
            'file_ukuran' => strlen($oldContents),
            'peran' => ['siswa'],
        ]);
        $realStorage = new AsetFileStorage();
        $target = null;
        $targetChecks = 0;
        $changedContents = "%PDF-1.7\nchanged replacement fixture\n";
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('reservePath')
            ->once()
            ->andReturnUsing(function () use ($realStorage, &$target): string {
                return $target = $realStorage->reservePath();
            });
        $files->shouldReceive('matches')
            ->andReturnUsing(function (string $path, ?array $expected) use (
                $realStorage,
                &$target,
                &$targetChecks,
                $changedContents
            ): bool {
                if ($path === $target && ++$targetChecks === 2) {
                    Storage::disk('local')->put($target, $changedContents);
                    return false;
                }

                return $realStorage->matches($path, $expected);
            });
        $this->app->instance(AsetFileStorage::class, $files);

        $response = $this->postJson(
            '/api/admin/aset/dokumen/'.$document->id,
            $this->validPayload(UploadedFile::fake()->createWithContent('replacement.pdf', $newContents))
        );

        $response->assertStatus(503)->assertDontSee('aset-dokumen/');
        $document->refresh();
        $this->assertSame($oldPath, $document->file_path);
        $this->assertSame('Original title', $document->judul);
        $this->assertSame('original category', $document->kategori);
        $this->assertSame('ORIGINAL', $document->nomor);
        $this->assertSame('Original description', $document->keterangan);
        $this->assertSame('original.pdf', $document->file_nama);
        $this->assertSame(['siswa'], $document->peran);
        $this->assertSame($oldContents, Storage::disk('local')->get($oldPath));
        $this->assertSame($changedContents, Storage::disk('local')->get($target));
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_REVIEW_REQUIRED,
        ]);

        $this->app->instance(AsetFileStorage::class, $realStorage);
        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertExitCode(1)
            ->expectsOutputToContain('memerlukan peninjauan manual');
        $this->assertSame($changedContents, Storage::disk('local')->get($target));
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_recovery_restores_replacement_snapshot_and_flags_changed_target_in_one_pass(): void
    {
        $source = 'aset-dokumen/original-file';
        $target = 'aset-dokumen/replacement-file';
        $sourceContents = "%PDF-1.7\nverified original\n";
        $expectedTarget = "%PDF-1.7\nexpected replacement\n";
        $changedTarget = "%PDF-1.7\nunverified replacement\n";
        Storage::disk('local')->put($source, $sourceContents);
        Storage::disk('local')->put($target, $changedTarget);

        $document = $this->makeDocument($target, [
            'judul' => 'Changed title',
            'kategori' => 'changed category',
            'nomor' => 'CHANGED',
            'keterangan' => 'Changed description',
            'file_nama' => 'changed.pdf',
            'file_mime' => 'application/pdf',
            'file_ukuran' => strlen($expectedTarget),
            'peran' => ['guru'],
        ]);
        $operation = AsetFileOperation::create([
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_PENDING,
            'document_id' => $document->id,
            'source_path' => $source,
            'target_path' => $target,
            'source_sha256' => hash('sha256', $sourceContents),
            'source_size' => strlen($sourceContents),
            'target_sha256' => hash('sha256', $expectedTarget),
            'target_size' => strlen($expectedTarget),
            'document_snapshot' => [
                'judul' => 'Original title',
                'kategori' => 'original category',
                'nomor' => 'ORIGINAL',
                'keterangan' => 'Original description',
                'file_path' => $source,
                'file_nama' => 'original.pdf',
                'file_mime' => 'application/pdf',
                'file_ukuran' => strlen($sourceContents),
                'peran' => ['siswa'],
            ],
        ]);

        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertExitCode(1)
            ->doesntExpectOutputToContain($target);

        $document->refresh();
        $this->assertSame($source, $document->file_path);
        $this->assertSame('Original title', $document->judul);
        $this->assertSame('original category', $document->kategori);
        $this->assertSame('ORIGINAL', $document->nomor);
        $this->assertSame('Original description', $document->keterangan);
        $this->assertSame('original.pdf', $document->file_nama);
        $this->assertSame(['siswa'], $document->peran);
        $this->assertSame($sourceContents, Storage::disk('local')->get($source));
        $this->assertSame($changedTarget, Storage::disk('local')->get($target));
        $this->assertSame(AsetFileOperation::STATUS_REVIEW_REQUIRED, $operation->fresh()->status);
    }

    public function test_replacement_database_failure_preserves_the_original_record_and_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $oldPath = 'aset-dokumen/old-document';
        $oldContents = "%PDF-1.7\nold document\n";
        Storage::disk('local')->put($oldPath, $oldContents);
        $document = $this->makeDocument($oldPath);
        DB::unprepared("CREATE TRIGGER aset_test_reject_update BEFORE UPDATE ON aset_dokumen BEGIN SELECT RAISE(FAIL, 'simulated update failure'); END");

        $response = $this->postJson(
            '/api/admin/aset/dokumen/'.$document->id,
            $this->validPayload(UploadedFile::fake()->createWithContent('replacement.pdf', "%PDF-1.7\nnew\n"))
        );

        $response->assertStatus(500)->assertDontSee('simulated update failure');
        $document->refresh();
        $this->assertSame($oldPath, $document->file_path);
        $this->assertSame($oldContents, Storage::disk('local')->get($oldPath));
        $this->assertSame([$oldPath], Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_failed_old_file_cleanup_is_reported_without_invalidating_the_new_document(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $oldPath = 'aset-dokumen/old-document';
        $oldContents = "%PDF-1.7\nold document\n";
        Storage::disk('local')->put($oldPath, $oldContents);
        $document = $this->makeDocument($oldPath);
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('deleteIfMatches')->once()->andReturn(false);
        $this->app->instance(AsetFileStorage::class, $files);

        $response = $this->postJson(
            '/api/admin/aset/dokumen/'.$document->id,
            $this->validPayload(UploadedFile::fake()->createWithContent('replacement.pdf', "%PDF-1.7\nnew\n"))
        );

        $response->assertOk()->assertJsonPath('cleanup_pending', true);
        $document->refresh();
        $this->assertNotSame($oldPath, $document->file_path);
        $this->assertTrue(Storage::disk('local')->exists($document->file_path));
        $this->assertSame($oldContents, Storage::disk('local')->get($oldPath));
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_PENDING,
        ]);
    }

    public function test_delete_removes_a_unique_file_and_its_record(): void
    {
        $this->actingAsAdminWithDeletionConfirmation();
        $path = 'aset-dokumen/document-to-delete';
        Storage::disk('local')->put($path, "%PDF-1.7\ndelete fixture\n");
        $document = $this->makeDocument($path);

        $this->deleteJson('/api/admin/aset/dokumen/'.$document->id)
            ->assertOk()
            ->assertExactJson(['message' => 'Dokumen dihapus.']);

        $this->assertDatabaseMissing('aset_dokumen', ['id' => $document->id]);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_DELETE,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_delete_without_password_reconfirmation_preserves_the_document_and_file(): void
    {
        Sanctum::actingAs($this->makeAdmin());
        $path = 'aset-dokumen/document-to-delete';
        $contents = "%PDF-1.7\ndelete fixture\n";
        Storage::disk('local')->put($path, $contents);
        $document = $this->makeDocument($path);

        $this->deleteJson('/api/admin/aset/dokumen/'.$document->id)
            ->assertStatus(428);

        $this->assertDatabaseHas('aset_dokumen', ['id' => $document->id, 'file_path' => $path]);
        $this->assertSame($contents, Storage::disk('local')->get($path));
        $this->assertDatabaseCount('aset_file_operations', 0);
    }

    public function test_delete_storage_failure_keeps_a_verified_file_referenced_by_the_document(): void
    {
        $this->actingAsAdminWithDeletionConfirmation();
        $path = 'aset-dokumen/document-to-delete';
        $contents = "%PDF-1.7\ndelete fixture\n";
        Storage::disk('local')->put($path, $contents);
        $document = $this->makeDocument($path);
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('deleteIfMatches')->once()->andReturn(false);
        $this->app->instance(AsetFileStorage::class, $files);

        $this->deleteJson('/api/admin/aset/dokumen/'.$document->id)
            ->assertStatus(503)
            ->assertJsonPath('cleanup_pending', true);

        $document->refresh();
        $this->assertNotSame($path, $document->file_path);
        $this->assertTrue(Storage::disk('local')->exists($document->file_path));
        $this->assertSame($contents, Storage::disk('local')->get($document->file_path));
        $this->assertSame($contents, Storage::disk('local')->get($path));
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_DELETE,
            'status' => AsetFileOperation::STATUS_PENDING,
        ]);
    }

    public function test_delete_backup_cleanup_failure_is_reported_and_recoverable(): void
    {
        $this->actingAsAdminWithDeletionConfirmation();
        $path = 'aset-dokumen/document-to-delete';
        $contents = "%PDF-1.7\ndelete fixture\n";
        Storage::disk('local')->put($path, $contents);
        $document = $this->makeDocument($path);
        $realStorage = new AsetFileStorage();
        $backupPath = null;
        $files = Mockery::mock(AsetFileStorage::class)->makePartial();
        $files->shouldReceive('reservePath')
            ->once()
            ->andReturnUsing(function () use ($realStorage, &$backupPath): string {
                return $backupPath = $realStorage->reservePath();
            });
        $files->shouldReceive('deleteIfMatches')
            ->andReturnUsing(function (string $target, ?array $expected) use (
                $realStorage,
                &$backupPath
            ): bool {
                return $target === $backupPath
                    ? false
                    : $realStorage->deleteIfMatches($target, $expected);
            });
        $this->app->instance(AsetFileStorage::class, $files);

        $this->deleteJson('/api/admin/aset/dokumen/'.$document->id)
            ->assertStatus(202)
            ->assertJsonPath('cleanup_pending', true);

        $this->assertDatabaseMissing('aset_dokumen', ['id' => $document->id]);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame($contents, Storage::disk('local')->get($backupPath));
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_DELETE,
            'status' => AsetFileOperation::STATUS_PENDING,
        ]);

        $this->app->instance(AsetFileStorage::class, $realStorage);
        $this->artisan('aset:file-recover', ['--apply' => true])->assertSuccessful();

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_DELETE,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_delete_completes_when_source_file_is_already_missing(): void
    {
        $this->actingAsAdminWithDeletionConfirmation();
        $path = 'aset-dokumen/missing-document';
        $document = $this->makeDocument($path);

        $this->deleteJson('/api/admin/aset/dokumen/'.$document->id)
            ->assertOk()
            ->assertExactJson(['message' => 'Dokumen dihapus.']);

        $this->assertDatabaseMissing('aset_dokumen', ['id' => $document->id]);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_DELETE,
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ]);
    }

    public function test_delete_preserves_a_file_that_reappears_without_a_known_fingerprint(): void
    {
        $path = 'aset-dokumen/reappeared-document';
        $document = $this->makeDocument($path);
        $operation = AsetFileOperation::create([
            'operation' => AsetFileOperation::OPERATION_DELETE,
            'status' => AsetFileOperation::STATUS_PENDING,
            'document_id' => $document->id,
            'source_path' => $path,
        ]);
        $unknownContents = "%PDF-1.7\nunverified file\n";
        Storage::disk('local')->put($path, $unknownContents);

        $this->artisan('aset:file-recover', ['--apply' => true])
            ->assertExitCode(1)
            ->expectsOutputToContain('memerlukan peninjauan manual');

        $this->assertDatabaseHas('aset_dokumen', ['id' => $document->id, 'file_path' => $path]);
        $this->assertSame($unknownContents, Storage::disk('local')->get($path));
        $this->assertSame(AsetFileOperation::STATUS_REVIEW_REQUIRED, $operation->fresh()->status);
    }

    public function test_delete_database_failure_leaves_the_record_pointing_to_a_verified_backup(): void
    {
        $this->actingAsAdminWithDeletionConfirmation();
        $path = 'aset-dokumen/document-to-delete';
        $contents = "%PDF-1.7\ndelete fixture\n";
        Storage::disk('local')->put($path, $contents);
        $document = $this->makeDocument($path);
        DB::unprepared("CREATE TRIGGER aset_test_reject_delete BEFORE DELETE ON aset_dokumen BEGIN SELECT RAISE(FAIL, 'simulated delete failure'); END");

        $this->deleteJson('/api/admin/aset/dokumen/'.$document->id)
            ->assertStatus(503)
            ->assertJsonPath('cleanup_pending', true);

        $document->refresh();
        $backupPath = $document->file_path;
        $this->assertNotSame($path, $backupPath);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame($contents, Storage::disk('local')->get($backupPath));
        $this->assertDatabaseHas('aset_file_operations', [
            'document_id' => $document->id,
            'operation' => AsetFileOperation::OPERATION_DELETE,
            'status' => AsetFileOperation::STATUS_PENDING,
        ]);

        DB::unprepared('DROP TRIGGER aset_test_reject_delete');
        $this->artisan('aset:file-recover', ['--apply' => true])->assertSuccessful();

        $this->assertDatabaseMissing('aset_dokumen', ['id' => $document->id]);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->artisan('aset:file-recover', ['--apply' => true])->assertSuccessful();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_delete_does_not_remove_a_file_still_referenced_by_another_document(): void
    {
        $this->actingAsAdminWithDeletionConfirmation();
        $path = 'aset-dokumen/shared-document';
        $contents = "%PDF-1.7\nshared fixture\n";
        Storage::disk('local')->put($path, $contents);
        $first = $this->makeDocument($path);
        $second = $this->makeDocument($path);

        $this->deleteJson('/api/admin/aset/dokumen/'.$first->id)->assertOk();

        $this->assertDatabaseMissing('aset_dokumen', ['id' => $first->id]);
        $this->assertDatabaseHas('aset_dokumen', ['id' => $second->id, 'file_path' => $path]);
        $this->assertSame($contents, Storage::disk('local')->get($path));
    }

    public function test_document_list_and_file_endpoint_require_authentication(): void
    {
        $path = 'aset-dokumen/private-document';
        $contents = "%PDF-1.7\nprivate fixture\n";
        Storage::disk('local')->put($path, $contents);
        $document = $this->makeDocument($path, ['peran' => ['siswa']]);

        $this->getJson('/api/aset/dokumen')->assertUnauthorized();
        $response = $this->getJson('/api/aset/dokumen/'.$document->id.'/file');

        $response->assertUnauthorized()->assertDontSee($contents);
        $this->assertFalse(str_contains((string) $response->getContent(), '%PDF-'));
    }

    public function test_inactive_account_cannot_read_a_document_file(): void
    {
        $path = 'aset-dokumen/private-document';
        $contents = "%PDF-1.7\nprivate fixture\n";
        Storage::disk('local')->put($path, $contents);
        $document = $this->makeDocument($path, ['peran' => ['siswa']]);
        Sanctum::actingAs($this->makeUser(['is_active' => false]));

        $response = $this->getJson('/api/aset/dokumen/'.$document->id.'/file');

        $response->assertUnauthorized()->assertDontSee($contents);
        $this->assertFalse(str_contains((string) $response->getContent(), '%PDF-'));
    }

    public function test_document_file_access_remains_limited_to_configured_roles(): void
    {
        $path = 'aset-dokumen/student-document';
        $contents = "%PDF-1.7\nstudent fixture\n";
        Storage::disk('local')->put($path, $contents);
        $document = $this->makeDocument($path, ['peran' => ['siswa']]);

        Sanctum::actingAs($this->makeUser(['role' => 'siswa']));
        $this->getJson('/api/aset/dokumen')
            ->assertOk()
            ->assertJsonCount(1);
        $this->get('/api/aset/dokumen/'.$document->id.'/file')
            ->assertOk()
            ->assertStreamedContent($contents);

        Sanctum::actingAs($this->makeUser(['role' => 'guru']));
        $this->getJson('/api/aset/dokumen')
            ->assertOk()
            ->assertJsonCount(0);
        $this->getJson('/api/aset/dokumen/'.$document->id.'/file')->assertForbidden();
    }

    public function test_tu_without_asset_permission_cannot_manage_documents(): void
    {
        Sanctum::actingAs($this->makeUser([
            'role' => 'tu',
            'is_admin' => false,
            'izin' => [],
        ]));

        $this->getJson('/api/admin/aset/dokumen')->assertForbidden();
        $this->postJson('/api/admin/aset/dokumen', $this->validPayload(
            UploadedFile::fake()->createWithContent('legal.pdf', "%PDF-1.7\nunauthorized\n")
        ))->assertForbidden();

        $this->assertDatabaseCount('aset_dokumen', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function makePendingOperation(
        string $type,
        ?int $documentId = null,
        ?string $targetPath = null,
        ?string $targetContents = null,
    ): AsetFileOperation {
        return AsetFileOperation::create([
            'operation' => $type,
            'status' => AsetFileOperation::STATUS_PENDING,
            'document_id' => $documentId,
            'target_path' => $targetPath,
            'target_sha256' => $targetContents === null ? null : hash('sha256', $targetContents),
            'target_size' => $targetContents === null ? null : strlen($targetContents),
        ]);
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

    private function actingAsAdminWithDeletionConfirmation(): User
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);

        $request = Request::create('/api/admin/aset/dokumen', 'DELETE');
        $request->setUserResolver(static fn () => $admin);
        Cache::put(\App\Http\Controllers\Api\KonfirmasiSandiController::kunci($request), true);

        return $admin;
    }

    private function makeDocument(string $path, array $attributes = []): AsetDokumen
    {
        return AsetDokumen::create($attributes + [
            'judul' => 'Fixture',
            'kategori' => 'legal',
            'nomor' => null,
            'keterangan' => null,
            'file_path' => $path,
            'file_nama' => 'fixture.pdf',
            'file_mime' => 'application/pdf',
            'file_ukuran' => 20,
            'peran' => [],
        ]);
    }

    private function validPayload(UploadedFile $file): array
    {
        return [
            'judul' => 'Surat uji',
            'kategori' => 'legal',
            'nomor' => '001/TEST',
            'keterangan' => 'Fixture pengujian',
            'peran' => ['tu'],
            'file' => $file,
        ];
    }
}
