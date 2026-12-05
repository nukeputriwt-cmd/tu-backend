<?php

namespace Tests\Feature\Commands;

use App\Console\Commands\MigrasikanAnggaranPrivat;
use App\Models\DokumenAnggaran;
use App\Support\AnggaranFileStorage;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class MigrasikanAnggaranPrivatTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'anggaran/legacy-test.pdf';
    private const CONTENTS = "%PDF-1.7\nlegacy fixture\n";
    private const AUDITED_MANIFEST = [
        1 => ['path_sha256' => 'db822bdad3ea80e1be4b905d8bc4ed35d13d0c271d6dc8376a86b3cac5650564', 'size' => 196843, 'sha256' => 'b6f6d0feb48187cdf65ffd49a5b861e76b3e4d197767c766aae20df9c8cc9a6e'],
        2 => ['path_sha256' => 'fa46ecb10314b2077eecd45f4f6b21b2ff2715b16385cf2083e2f2ff5ddece36', 'size' => 202742, 'sha256' => '0729cb89301147a4094639bfbb840d70395dfd1bdb6d1f1e9291e5a9ca6c70fb'],
        3 => ['path_sha256' => 'f59b71f2bb0fcde8fa53880e8954c8e921ea1c744118f1cfd41ea86d8659f76d', 'size' => 197095, 'sha256' => '3e7cc9566abefbe55495885c07091e243d70b1f2bc84f62b1b1154a856dcca69'],
        4 => ['path_sha256' => 'e1653d8d47da61bffec460d84109fdef53c14ec92c37974cfc5e7cf8eccf1fb1', 'size' => 202953, 'sha256' => '504ee64d3c0af0b908bc57d91925bc51a2d461085021bbf490a4e31d7bb737f6'],
        5 => ['path_sha256' => 'e5010c428e64cce4ff0eb0273a680681e4afd33db4451d625065b4acca663e98', 'size' => 198402, 'sha256' => '9ad15600fbc0ce88a53c79d580720399a462c189ab4150ca380c110daef08d29'],
        6 => ['path_sha256' => '9798a407845419d20ee55b74844fd99e24f56829843ed763c0c2f85d36bafbc3', 'size' => 204064, 'sha256' => '045eaff447e6074085cf60bca165dea36319d8972ac61ca87f49d87b85dc3e74'],
        7 => ['path_sha256' => 'e76d7eff7e5bdb69cc87e213f1823f15a7f34841fbf8dc6fb160cda4dcab17c3', 'size' => 196920, 'sha256' => '35962f126c332c6020fdb2edbd309d82f782e30b422be8c7cf175adeef9693f8'],
        8 => ['path_sha256' => '56bbdab5a4fac32aaaa781954bb4c562f8c556183501b743b300bdd1b3760c00', 'size' => 202812, 'sha256' => '37009ea460ff729793306e5ad9e1f3f5b89b036b9b3de65249eade99efce3ac1'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('lampiran_private');
        Log::spy();
    }

    public function test_default_and_explicit_dry_runs_do_not_change_files_or_database(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);

        [$exitCode, $output] = $this->runCommand([], [1 => $this->manifest(self::SOURCE, self::CONTENTS)]);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('ID 1: siap dimigrasikan', $output);
        $this->assertStringNotContainsString(self::SOURCE, $output);
        $this->assertStringNotContainsString($this->targetPath(self::SOURCE), $output);

        [$exitCode] = $this->runCommand(['--dry-run' => true], [1 => $this->manifest(self::SOURCE, self::CONTENTS)]);
        $this->assertSame(0, $exitCode);

        $this->assertSame(self::SOURCE, $this->documentPath(1));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($this->targetPath(self::SOURCE)));
    }

    public function test_apply_copies_verifies_updates_and_then_removes_public_source(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);
        $metadataBefore = DB::table('dokumen_anggaran')
            ->select(['kategori', 'judul', 'tahun', 'periode', 'akses', 'created_at', 'updated_at'])
            ->where('id', 1)
            ->first();

        [$exitCode, $output] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('ID 1: berhasil dimigrasikan', $output);

        $target = $this->targetPath(self::SOURCE);
        $this->assertSame($target, $this->documentPath(1));
        $this->assertSame(self::CONTENTS, Storage::disk('lampiran_private')->get($target));
        $this->assertFalse(Storage::disk('public')->exists(self::SOURCE));
        $this->assertEquals(
            $metadataBefore,
            DB::table('dokumen_anggaran')
                ->select(['kategori', 'judul', 'tahun', 'periode', 'akses', 'created_at', 'updated_at'])
                ->where('id', 1)
                ->first()
        );
    }

    public function test_source_fingerprint_mismatch_leaves_record_and_files_unchanged(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, 'source data');
        $expected = $this->manifest(self::SOURCE, 'source data');
        $expected['sha256'] = hash('sha256', 'other data');

        [$exitCode] = $this->runCommand(['--apply' => true], [1 => $expected]);
        $this->assertSame(1, $exitCode);

        $this->assertSame(self::SOURCE, $this->documentPath(1));
        $this->assertSame('source data', Storage::disk('public')->get(self::SOURCE));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($this->targetPath(self::SOURCE)));
    }

    public function test_path_that_differs_from_the_audited_path_is_not_processed(): void
    {
        $changedPath = 'anggaran/changed-name.pdf';
        $this->seedDocument(1, $changedPath);
        Storage::disk('public')->put($changedPath, self::CONTENTS);

        [$exitCode, $output] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('ID 1: path berbeda dari audit', $output);

        $this->assertSame($changedPath, $this->documentPath(1));
        $this->assertTrue(Storage::disk('public')->exists($changedPath));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($this->targetPath($changedPath)));
    }

    public function test_access_change_stops_processing_without_touching_files(): void
    {
        $this->seedDocument(1, self::SOURCE, 'publik');
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);

        [$exitCode, $output] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('ID 1: akses bukan login', $output);

        $this->assertSame(self::SOURCE, $this->documentPath(1));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($this->targetPath(self::SOURCE)));
    }

    public function test_existing_private_target_with_different_fingerprint_is_not_overwritten(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);
        Storage::disk('lampiran_private')->put($this->targetPath(self::SOURCE), 'different target');

        [$exitCode, $output] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('ID 1: konflik fingerprint tujuan privat', $output);

        $this->assertSame(self::SOURCE, $this->documentPath(1));
        $this->assertSame('different target', Storage::disk('lampiran_private')->get($this->targetPath(self::SOURCE)));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
    }

    public function test_partial_copy_failure_keeps_source_and_rerun_refuses_conflicting_target(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);
        $target = $this->targetPath(self::SOURCE);
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('copyToPath')
            ->once()
            ->with('public', self::SOURCE, 'lampiran_private', $target)
            ->andReturnUsing(function () use ($target): void {
                Storage::disk('lampiran_private')->put($target, 'partial destination');
                throw new RuntimeException('simulated copy failure after partial write');
            });
        $this->app->instance(AnggaranFileStorage::class, $files);

        [$exitCode] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(1, $exitCode);

        $this->assertSame(self::SOURCE, $this->documentPath(1));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
        $this->assertSame(self::CONTENTS, Storage::disk('public')->get(self::SOURCE));
        $this->assertSame('partial destination', Storage::disk('lampiran_private')->get($target));

        $this->app->instance(AnggaranFileStorage::class, new AnggaranFileStorage());
        [$retryExitCode, $retryOutput] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );

        $this->assertSame(1, $retryExitCode);
        $this->assertStringContainsString('ID 1: konflik fingerprint tujuan privat', $retryOutput);
        $this->assertSame(self::SOURCE, $this->documentPath(1));
        $this->assertSame(self::CONTENTS, Storage::disk('public')->get(self::SOURCE));
        $this->assertSame('partial destination', Storage::disk('lampiran_private')->get($target));
    }

    public function test_database_update_failure_keeps_source_and_verified_target_and_can_be_retried(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);
        $target = $this->targetPath(self::SOURCE);
        $updateFailed = false;

        DB::listen(function (QueryExecuted $query) use ($target, &$updateFailed): void {
            if (
                !$updateFailed
                && str_starts_with(strtolower(ltrim($query->sql)), 'update')
                && str_contains(strtolower($query->sql), 'dokumen_anggaran')
                && in_array($target, $query->bindings, true)
            ) {
                $updateFailed = true;
                throw new RuntimeException('simulated database update failure');
            }
        });

        [$exitCode] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(1, $exitCode);

        $this->assertTrue($updateFailed);
        $this->assertSame(self::SOURCE, $this->documentPath(1));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
        $this->assertSame(self::CONTENTS, Storage::disk('lampiran_private')->get($target));

        [$exitCode] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(0, $exitCode);

        $this->assertSame($target, $this->documentPath(1));
        $this->assertFalse(Storage::disk('public')->exists(self::SOURCE));
    }

    public function test_record_path_change_before_locked_update_stops_without_copying_or_deleting(): void
    {
        $changedPath = 'anggaran/concurrent-change.pdf';
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $changed = false;
        $files->shouldReceive('fingerprint')->andReturnUsing(
            function (string $diskName, string $path) use ($realFiles, $changedPath, &$changed): array {
                $fingerprint = $realFiles->fingerprint($diskName, $path);

                if (!$changed && $diskName === 'public' && $path === self::SOURCE) {
                    DB::table('dokumen_anggaran')->where('id', 1)->update(['file_path' => $changedPath]);
                    $changed = true;
                }

                return $fingerprint;
            }
        );
        $this->app->instance(AnggaranFileStorage::class, $files);

        [$exitCode, $output] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('ID 1: record berubah sebelum update', $output);

        $this->assertSame($changedPath, $this->documentPath(1));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($this->targetPath(self::SOURCE)));
    }

    public function test_database_status_lookup_failure_keeps_public_source_and_private_target(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);
        $target = $this->targetPath(self::SOURCE);
        $updateSeen = false;
        $lookupFailed = false;
        $baseTransactionLevel = DB::transactionLevel();

        DB::listen(function (QueryExecuted $query) use (&$updateSeen, &$lookupFailed, $baseTransactionLevel): void {
            $sql = strtolower(ltrim($query->sql));

            if (str_starts_with($sql, 'update') && str_contains($sql, 'dokumen_anggaran')) {
                $updateSeen = true;
            }

            if (
                $updateSeen
                && !$lookupFailed
                && DB::transactionLevel() === $baseTransactionLevel
                && str_starts_with($sql, 'select')
                && str_contains($sql, 'dokumen_anggaran')
            ) {
                $lookupFailed = true;
                throw new RuntimeException('simulated post-update status lookup failure');
            }
        });

        [$exitCode] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );

        $this->assertSame(1, $exitCode);
        $this->assertTrue($lookupFailed);
        $this->assertSame($target, $this->documentPath(1));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
        $this->assertSame(self::CONTENTS, Storage::disk('lampiran_private')->get($target));
    }

    public function test_public_delete_failure_reports_pending_cleanup_and_rerun_finishes_it(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);
        $realFiles = new AnggaranFileStorage();
        $files = Mockery::mock(AnggaranFileStorage::class)->makePartial();
        $files->shouldReceive('delete')
            ->once()
            ->with('public', self::SOURCE)
            ->andThrow(new RuntimeException('simulated public deletion failure'));
        $this->app->instance(AnggaranFileStorage::class, $files);

        [$exitCode, $output] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('ID 1: privat terverifikasi; pembersihan publik tertunda', $output);

        $this->assertSame($this->targetPath(self::SOURCE), $this->documentPath(1));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
        $this->assertSame(self::CONTENTS, Storage::disk('lampiran_private')->get($this->targetPath(self::SOURCE)));

        $this->app->instance(AnggaranFileStorage::class, $realFiles);
        [$exitCode] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(0, $exitCode);

        $this->assertFalse(Storage::disk('public')->exists(self::SOURCE));
        $this->assertSame($this->targetPath(self::SOURCE), $this->documentPath(1));
    }

    public function test_private_target_referenced_by_another_record_is_not_overwritten_or_deleted(): void
    {
        $target = $this->targetPath(self::SOURCE);
        $this->seedDocument(1, self::SOURCE);
        $this->seedDocument(20, $target);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);
        Storage::disk('lampiran_private')->put($target, 'referenced private file');

        [$exitCode, $output] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('ID 1: tujuan privat dirujuk record lain', $output);

        $this->assertSame(self::SOURCE, $this->documentPath(1));
        $this->assertSame($target, $this->documentPath(20));
        $this->assertSame('referenced private file', Storage::disk('lampiran_private')->get($target));
        $this->assertTrue(Storage::disk('public')->exists(self::SOURCE));
    }

    public function test_rerun_for_an_already_private_record_is_idempotent(): void
    {
        $this->seedDocument(1, self::SOURCE);
        Storage::disk('public')->put(self::SOURCE, self::CONTENTS);

        [$exitCode] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(0, $exitCode);
        $targetContents = Storage::disk('lampiran_private')->get($this->targetPath(self::SOURCE));

        [$exitCode, $output] = $this->runCommand(
            ['--apply' => true],
            [1 => $this->manifest(self::SOURCE, self::CONTENTS)]
        );
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('ID 1: sudah privat', $output);

        $this->assertSame($targetContents, Storage::disk('lampiran_private')->get($this->targetPath(self::SOURCE)));
        $this->assertSame($this->targetPath(self::SOURCE), $this->documentPath(1));
    }

    public function test_document_outside_the_eight_audited_ids_is_not_processed(): void
    {
        $source = 'anggaran/outside-scope.pdf';
        $this->seedDocument(9, $source);
        Storage::disk('public')->put($source, self::CONTENTS);

        [$exitCode] = $this->runCommand();
        $this->assertSame(1, $exitCode);

        $this->assertSame($source, $this->documentPath(9));
        $this->assertTrue(Storage::disk('public')->exists($source));
        $this->assertFalse(Storage::disk('lampiran_private')->exists($this->targetPath($source)));
    }

    public function test_audited_manifest_matches_all_fixed_fingerprints_for_the_eight_ids(): void
    {
        $command = new class extends MigrasikanAnggaranPrivat {
            public function candidatesForTest(): array
            {
                return $this->auditedCandidates();
            }
        };

        $this->assertSame(range(1, 8), array_keys($command->candidatesForTest()));
        $this->assertSame(self::AUDITED_MANIFEST, $command->candidatesForTest());
    }

    private function runCommand(array $options = [], ?array $candidates = null): array
    {
        $command = $candidates === null
            ? new MigrasikanAnggaranPrivat()
            : new class($candidates) extends MigrasikanAnggaranPrivat {
                public function __construct(private array $testCandidates)
                {
                    parent::__construct();
                }

                protected function auditedCandidates(): array
                {
                    return $this->testCandidates;
                }
            };

        $command->setLaravel($this->app);
        $input = new ArrayInput($options, $command->getDefinition());
        $output = new BufferedOutput();

        return [$command->run($input, $output), $output->fetch()];
    }

    private function manifest(string $sourcePath, string $contents): array
    {
        return [
            'path_sha256' => hash('sha256', $sourcePath),
            'size' => strlen($contents),
            'sha256' => hash('sha256', $contents),
        ];
    }

    private function seedDocument(int $id, string $path, string $access = 'login'): void
    {
        DB::table('dokumen_anggaran')->insert([
            'id' => $id,
            'kategori' => 'laporan',
            'judul' => 'Fixture ' . $id,
            'tahun' => 2026,
            'periode' => 'TW1',
            'akses' => $access,
            'file_path' => $path,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function documentPath(int $id): ?string
    {
        return DB::table('dokumen_anggaran')->where('id', $id)->value('file_path');
    }

    private function targetPath(string $sourcePath): string
    {
        return DokumenAnggaran::PRIVATE_PATH_PREFIX . $sourcePath;
    }
}
