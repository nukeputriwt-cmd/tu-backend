<?php

namespace Tests\Feature\Commands;

use App\Console\Commands\MigrasikanLampiranPrivat;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MigrasikanLampiranPrivatTest extends TestCase
{
    use RefreshDatabase;

    private const PRIVATE_PREFIX = 'lampiran-private/';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:' . base64_encode(str_repeat('t', 32))]);
        Storage::fake('public');
        Storage::fake('lampiran_private');
    }

    public function test_it_migrates_guest_ciphertext_without_changing_attachment_metadata(): void
    {
        $fixtures = $this->seedCandidates();
        $metadataBefore = $this->attachmentMetadata(3);
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(0);

        $targetContents = Storage::disk('lampiran_private')->get($fixtures[3]['target']);

        $this->assertSame($fixtures[3]['contents'], $targetContents);
        $this->assertSame('fixture payload for record 3', Crypt::decryptString($targetContents));
        $this->assertSame(self::PRIVATE_PREFIX . $fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($metadataBefore, $this->attachmentMetadata(3));
        $this->assertFalse(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_it_leaves_the_record_unchanged_when_the_source_is_missing(): void
    {
        $fixtures = $this->seedCandidates([3]);
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($fixtures[3]['target']));
    }

    public function test_it_reuses_an_identical_existing_target_without_copying_over_it(): void
    {
        $fixtures = $this->seedCandidates();
        Storage::disk('lampiran_private')->put($fixtures[3]['target'], $fixtures[3]['contents']);
        $this->bindCommand($fixtures, targetOpenOverride: function ($disk, string $target) use ($fixtures): void {
            if ($target === $fixtures[3]['target']) {
                throw new \RuntimeException('An identical existing target must not be opened for writing.');
            }
        });

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(0);

        $this->assertSame($fixtures[3]['contents'], Storage::disk('lampiran_private')->get($fixtures[3]['target']));
        $this->assertSame(self::PRIVATE_PREFIX . $fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertFalse(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_it_reports_a_conflicting_target_without_overwriting_or_updating_the_record(): void
    {
        $fixtures = $this->seedCandidates();
        $conflictingContents = 'different private target';
        Storage::disk('lampiran_private')->put($fixtures[3]['target'], $conflictingContents);
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($conflictingContents, Storage::disk('lampiran_private')->get($fixtures[3]['target']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_it_keeps_the_public_source_when_the_private_target_changes_after_the_database_update(): void
    {
        $fixtures = $this->seedCandidates();
        $changedTarget = 'target changed after database update';
        $this->bindCommand($fixtures, updatePathOverride: function (
            int $id,
            string $expectedPath,
            string $targetPath
        ) use ($changedTarget): void {
            if ($id === 3) {
                Storage::disk('lampiran_private')->put($targetPath, $changedTarget);
            }
        });

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->expectsOutput('Record #3: cleanup sumber publik tertunda (private_target_fingerprint_mismatch)')
            ->assertExitCode(1);

        $this->assertSame(self::PRIVATE_PREFIX . $fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($changedTarget, Storage::disk('lampiran_private')->get($fixtures[3]['target']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_it_keeps_a_public_source_whose_fingerprint_changes_before_cleanup(): void
    {
        $fixtures = $this->seedCandidates();
        $changedSource = 'source changed after database update';
        $this->bindCommand($fixtures, updatePathOverride: function (
            int $id,
            string $expectedPath,
            string $targetPath
        ) use ($changedSource): void {
            if ($id === 3) {
                Storage::disk('public')->put($expectedPath, $changedSource);
            }
        });

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->expectsOutput('Record #3: cleanup sumber publik tertunda (public_source_fingerprint_mismatch)')
            ->assertExitCode(1);

        $this->assertSame(self::PRIVATE_PREFIX . $fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($fixtures[3]['contents'], Storage::disk('lampiran_private')->get($fixtures[3]['target']));
        $this->assertSame($changedSource, Storage::disk('public')->get($fixtures[3]['source']));
    }

    public function test_it_keeps_the_public_source_if_another_record_references_it_before_cleanup(): void
    {
        $fixtures = $this->seedCandidates();
        $this->bindCommand($fixtures, updatePathOverride: function (
            int $id,
            string $expectedPath,
            string $targetPath
        ) use ($fixtures): void {
            if ($id === 3 && !DB::table('pengajuan_lampiran')->where('id', 20)->exists()) {
                $this->insertAttachment(20, $fixtures[3]['source'], 'tamu', 'image/png', true);
            }
        });

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->expectsOutput('Record #3: cleanup sumber publik tertunda (public_source_still_referenced)')
            ->assertExitCode(1);

        $this->assertSame(self::PRIVATE_PREFIX . $fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(20));
        $this->assertSame($fixtures[3]['contents'], Storage::disk('lampiran_private')->get($fixtures[3]['target']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_it_reports_failed_public_cleanup_without_reverting_the_private_record(): void
    {
        $fixtures = $this->seedCandidates();
        $this->bindCommand($fixtures, deleteOverride: function (string $sourcePath) use ($fixtures): bool {
            if ($sourcePath === $fixtures[3]['source']) {
                return false;
            }

            return Storage::disk('public')->delete($sourcePath);
        });

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->expectsOutput('Record #3: cleanup sumber publik tertunda (public_source_delete_failed)')
            ->assertExitCode(1);

        $this->assertSame(self::PRIVATE_PREFIX . $fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($fixtures[3]['contents'], Storage::disk('lampiran_private')->get($fixtures[3]['target']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_it_does_not_overwrite_a_different_target_that_appears_before_exclusive_creation(): void
    {
        $fixtures = $this->seedCandidates();
        $racingContents = 'target created by another process';
        $this->bindCommand(
            $fixtures,
            targetOpenOverride: function ($disk, string $targetPath) use ($fixtures, $racingContents): void {
                if ($targetPath === $fixtures[3]['target']) {
                    Storage::disk('lampiran_private')->put($targetPath, $racingContents);
                }
            }
        );

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($racingContents, Storage::disk('lampiran_private')->get($fixtures[3]['target']));
    }

    public function test_it_retains_a_partial_target_when_stream_copy_fails(): void
    {
        $fixtures = $this->seedCandidates();
        $failFirstCopy = true;
        Log::spy();
        $this->bindCommand($fixtures, copyOverride: function ($sourceStream, $targetStream) use (&$failFirstCopy): int|false {
            if ($failFirstCopy) {
                $failFirstCopy = false;
                fwrite($targetStream, 'partial copy');

                return false;
            }

            return stream_copy_to_stream($sourceStream, $targetStream);
        });

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame('partial copy', Storage::disk('lampiran_private')->get($fixtures[3]['target']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_it_rolls_back_the_path_and_retains_a_new_target_when_database_update_fails(): void
    {
        $fixtures = $this->seedCandidates();
        $targetPath = $fixtures[3]['target'];
        $queryFailed = false;

        DB::listen(function (QueryExecuted $query) use ($targetPath, &$queryFailed): void {
            if (
                !$queryFailed
                && str_contains(strtolower($query->sql), 'update')
                && str_contains(strtolower($query->sql), 'pengajuan_lampiran')
                && in_array($targetPath, $query->bindings, true)
            ) {
                $queryFailed = true;
                throw new \RuntimeException('Simulated database update failure.');
            }
        });
        Log::spy();
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertTrue($queryFailed);
        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($fixtures[3]['contents'], Storage::disk('lampiran_private')->get($targetPath));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_an_existing_identical_target_is_preserved_when_database_update_fails(): void
    {
        $fixtures = $this->seedCandidates();
        $targetPath = $fixtures[3]['target'];
        Storage::disk('lampiran_private')->put($targetPath, $fixtures[3]['contents']);
        $queryFailed = false;

        DB::listen(function (QueryExecuted $query) use ($targetPath, &$queryFailed): void {
            if (
                !$queryFailed
                && str_contains(strtolower($query->sql), 'update')
                && str_contains(strtolower($query->sql), 'pengajuan_lampiran')
                && in_array($targetPath, $query->bindings, true)
            ) {
                $queryFailed = true;
                throw new \RuntimeException('Simulated database update failure.');
            }
        });
        Log::spy();
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertTrue($queryFailed);
        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($fixtures[3]['contents'], Storage::disk('lampiran_private')->get($targetPath));
    }

    public function test_a_target_referenced_by_another_record_during_rollback_is_retained(): void
    {
        $fixtures = $this->seedCandidates();
        $targetPath = $fixtures[3]['target'];
        $queryFailed = false;

        DB::listen(function (QueryExecuted $query) use ($targetPath, &$queryFailed): void {
            if (
                !$queryFailed
                && str_contains(strtolower($query->sql), 'update')
                && str_contains(strtolower($query->sql), 'pengajuan_lampiran')
                && in_array($targetPath, $query->bindings, true)
            ) {
                $queryFailed = true;
                throw new \LogicException('Simulated original database failure.');
            }
        });
        Log::spy();
        $this->bindCommand($fixtures, referenceCheckOverride: function (string $path) use ($targetPath): void {
            if ($path === $targetPath && !DB::table('pengajuan_lampiran')->where('id', 20)->exists()) {
                $this->insertAttachment(20, $targetPath, 'tamu', 'image/png', true);
            }
        });

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertTrue($queryFailed);
        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertSame($targetPath, $this->attachmentPath(20));
        $this->assertSame($fixtures[3]['contents'], Storage::disk('lampiran_private')->get($targetPath));
    }

    public function test_reference_check_failure_retains_the_target_and_logs_a_warning(): void
    {
        $fixtures = $this->seedCandidates();
        $targetPath = $fixtures[3]['target'];
        $queryFailed = false;

        DB::listen(function (QueryExecuted $query) use ($targetPath, &$queryFailed): void {
            if (
                !$queryFailed
                && str_contains(strtolower($query->sql), 'update')
                && str_contains(strtolower($query->sql), 'pengajuan_lampiran')
                && in_array($targetPath, $query->bindings, true)
            ) {
                $queryFailed = true;
                throw new \LogicException('Simulated original database failure.');
            }
        });
        Log::spy();
        $this->bindCommand($fixtures, referenceCheckOverride: function (string $path) use ($targetPath): void {
            if ($path === $targetPath) {
                $this->insertAttachment(20, $targetPath, 'tamu', 'image/png', true);
                throw new \RuntimeException('Simulated reference-lock failure.');
            }
        });

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->expectsOutput('Record #3: gagal (LogicException); target dipertahankan untuk keamanan')
            ->assertExitCode(1);

        $this->assertTrue($queryFailed);
        $this->assertSame($targetPath, $this->attachmentPath(20));
        $this->assertSame($fixtures[3]['contents'], Storage::disk('lampiran_private')->get($targetPath));
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => $message === 'Target privat dipertahankan setelah rollback untuk menghindari penghapusan yang tidak aman.'
                && $context['record_id'] === 3
                && $context['reference_check_exception'] === \RuntimeException::class
        )->once();
    }

    public function test_it_fails_closed_when_private_disk_is_not_a_local_filesystem(): void
    {
        $fixtures = $this->seedCandidates();
        $this->bindCommand($fixtures);
        config(['filesystems.disks.lampiran_private.driver' => 's3']);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($fixtures[3]['target']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_it_is_safe_to_run_again_after_a_successful_migration(): void
    {
        $fixtures = $this->seedCandidates();
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(0);
        $firstPath = $this->attachmentPath(3);
        $firstContents = Storage::disk('lampiran_private')->get($fixtures[3]['target']);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(0);

        $this->assertSame($firstPath, $this->attachmentPath(3));
        $this->assertSame($firstContents, Storage::disk('lampiran_private')->get($fixtures[3]['target']));
        $this->assertFalse(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_dry_run_does_not_copy_files_or_update_paths(): void
    {
        $fixtures = $this->seedCandidates();
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($fixtures[3]['target']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_records_outside_the_allowlist_are_not_changed(): void
    {
        $fixtures = $this->seedCandidates();
        $extraPath = 'pengajuan/unlisted-fixture.pdf';
        $this->insertAttachment(20, $extraPath, 'akun', null, false);
        Storage::disk('public')->put($extraPath, '%PDF-1.4 unlisted');
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(0);

        $this->assertSame($extraPath, $this->attachmentPath(20));
        $this->assertTrue(Storage::disk('public')->exists($extraPath));
        $this->assertFalse(Storage::disk('lampiran_private')->exists(self::PRIVATE_PREFIX . $extraPath));
    }

    public function test_it_rejects_a_source_path_referenced_by_a_record_outside_the_allowlist(): void
    {
        $fixtures = $this->seedCandidates();
        $this->insertAttachment(20, $fixtures[3]['source'], 'tamu', 'image/png', true);
        $this->bindCommand($fixtures);

        $this->artisan('lampiran:migrasi-privat', ['--apply' => true])
            ->assertExitCode(1);

        $this->assertSame($fixtures[3]['source'], $this->attachmentPath(3));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($fixtures[3]['target']));
        $this->assertTrue(Storage::disk('public')->exists($fixtures[3]['source']));
    }

    public function test_production_candidate_ids_are_the_four_audited_records(): void
    {
        $command = new class extends MigrasikanLampiranPrivat
        {
            public function candidateIdsForTest(): array
            {
                return $this->candidateIds();
            }
        };

        $this->assertSame([3, 4, 6, 9], $command->candidateIdsForTest());
    }

    private function seedCandidates(array $withoutSource = []): array
    {
        $fixtures = [];
        $metadata = [
            3 => ['jalur' => 'tamu', 'mime' => 'image/png', 'encrypted' => true],
            4 => ['jalur' => 'tamu', 'mime' => 'image/jpeg', 'encrypted' => true],
            6 => ['jalur' => 'akun', 'mime' => null, 'encrypted' => false],
            9 => ['jalur' => 'tamu', 'mime' => 'application/pdf', 'encrypted' => true],
        ];

        foreach ($metadata as $id => $details) {
            $source = $id === 6
                ? 'pengajuan/fixture-account-6.pdf'
                : "tamu/fixture-{$id}.bin";
            $contents = $details['encrypted']
                ? Crypt::encryptString("fixture payload for record {$id}")
                : "%PDF-1.4\nfixture payload for record {$id}";
            $target = self::PRIVATE_PREFIX . $source;

            $this->insertAttachment($id, $source, $details['jalur'], $details['mime'], $details['encrypted']);

            if (!in_array($id, $withoutSource, true)) {
                Storage::disk('public')->put($source, $contents);
            }

            $fixtures[$id] = [
                'source' => $source,
                'target' => $target,
                'contents' => $contents,
            ];
        }

        return $fixtures;
    }

    private function insertAttachment(int $id, string $path, string $jalur, ?string $mime, bool $encrypted): void
    {
        $pengajuanId = 1000 + $id;
        $timestamp = '2025-01-01 00:00:00';

        DB::table('pengajuan')->insert([
            'id' => $pengajuanId,
            'nomor' => 'TEST-' . $id,
            'user_id' => null,
            'jalur' => $jalur,
            'jenis' => 'fixture',
            'perihal' => 'Fixture',
            'tanggal_dibutuhkan' => '2025-01-01',
            'status' => 'Menunggu',
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        DB::table('pengajuan_lampiran')->insert([
            'id' => $id,
            'pengajuan_id' => $pengajuanId,
            'jenis' => 'pemohon',
            'nama_asli' => 'fixture-' . $id,
            'path' => $path,
            'ukuran' => 500 + $id,
            'mime' => $mime,
            'terenkripsi' => $encrypted,
            'dihapus_pada' => null,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
    }

    private function bindCommand(
        array $fixtures,
        ?Closure $targetOpenOverride = null,
        ?Closure $copyOverride = null,
        ?Closure $referenceCheckOverride = null,
        ?Closure $updatePathOverride = null,
        ?Closure $deleteOverride = null
    ): void
    {
        $pathHashes = [];

        foreach ($fixtures as $id => $fixture) {
            $pathHashes[$id] = hash('sha256', $fixture['source']);
        }

        $command = new class($pathHashes, $targetOpenOverride, $copyOverride, $referenceCheckOverride, $updatePathOverride, $deleteOverride) extends MigrasikanLampiranPrivat
        {
            public function __construct(
                private array $pathHashOverrides,
                private ?Closure $targetOpenOverride,
                private ?Closure $copyOverride,
                private ?Closure $referenceCheckOverride,
                private ?Closure $updatePathOverride,
                private ?Closure $deleteOverride
            ) {
                parent::__construct();
            }

            protected function auditedPathHashes(): array
            {
                return array_replace(parent::auditedPathHashes(), $this->pathHashOverrides);
            }

            protected function openExclusiveTarget($disk, string $targetPath)
            {
                if ($this->targetOpenOverride !== null) {
                    ($this->targetOpenOverride)($disk, $targetPath);
                }

                return parent::openExclusiveTarget($disk, $targetPath);
            }

            protected function copyStreamToTarget($sourceStream, $targetStream): int|false
            {
                if ($this->copyOverride !== null) {
                    return ($this->copyOverride)($sourceStream, $targetStream);
                }

                return parent::copyStreamToTarget($sourceStream, $targetStream);
            }

            protected function pathIsReferencedForRollback(string $path): bool
            {
                if ($this->referenceCheckOverride !== null) {
                    ($this->referenceCheckOverride)($path);
                }

                return parent::pathIsReferencedForRollback($path);
            }

            protected function updatePath(int $id, string $expectedPath, string $targetPath): void
            {
                parent::updatePath($id, $expectedPath, $targetPath);

                if ($this->updatePathOverride !== null) {
                    ($this->updatePathOverride)($id, $expectedPath, $targetPath);
                }
            }

            protected function deletePublicSource(string $sourcePath): bool
            {
                if ($this->deleteOverride !== null) {
                    return ($this->deleteOverride)($sourcePath);
                }

                return parent::deletePublicSource($sourcePath);
            }
        };

        $this->app->instance(MigrasikanLampiranPrivat::class, $command);
    }

    private function attachmentPath(int $id): string
    {
        return (string) DB::table('pengajuan_lampiran')->where('id', $id)->value('path');
    }

    private function attachmentMetadata(int $id): array
    {
        return (array) DB::table('pengajuan_lampiran')
            ->where('id', $id)
            ->first([
                'pengajuan_id',
                'jenis',
                'nama_asli',
                'ukuran',
                'mime',
                'terenkripsi',
                'dihapus_pada',
                'created_at',
                'updated_at',
            ]);
    }
}
