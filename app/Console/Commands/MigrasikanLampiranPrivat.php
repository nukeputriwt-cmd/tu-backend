<?php

namespace App\Console\Commands;

use App\Models\PengajuanLampiran;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class MigrasikanLampiranPrivat extends Command
{
    protected $signature = 'lampiran:migrasi-privat
        {--dry-run : Periksa kandidat tanpa menyalin file atau mengubah database}
        {--apply : Salin dan alihkan path kandidat ke disk privat}';

    protected $description = 'Migrasikan empat lampiran lama yang telah diaudit ke disk privat.';

    private const CANDIDATES = [
        3 => [
            'path_sha256' => 'a6d2f1a61c8a88eb08e88af0e722ac780a54fd34f0d8034830d6f1da699ec239',
            'jalur' => 'tamu',
            'jenis' => 'pemohon',
            'mime' => 'image/png',
            'extension' => 'bin',
            'encrypted' => true,
        ],
        4 => [
            'path_sha256' => '5406726e72746dd48dd8ecd62cd63ad03cde9f5ef54565b50ca6b6acfd932052',
            'jalur' => 'tamu',
            'jenis' => 'pemohon',
            'mime' => 'image/jpeg',
            'extension' => 'bin',
            'encrypted' => true,
        ],
        6 => [
            'path_sha256' => 'a0919c3ce88aba27c89502edcb8e5a52bc1d2c1c9310fbfd620dd325bd2d2d40',
            'jalur' => 'akun',
            'jenis' => 'pemohon',
            'mime' => null,
            'extension' => 'pdf',
            'encrypted' => false,
        ],
        9 => [
            'path_sha256' => '72e96897125adad20570d0e6fc7749ae508c5c1dfe62f4b8d06b2aca64631264',
            'jalur' => 'tamu',
            'jenis' => 'pemohon',
            'mime' => 'application/pdf',
            'extension' => 'bin',
            'encrypted' => true,
        ],
    ];

    protected function auditedPathHashes(): array
    {
        return array_map(
            static fn (array $candidate): string => $candidate['path_sha256'],
            self::CANDIDATES
        );
    }

    protected function candidateIds(): array
    {
        return array_keys(self::CANDIDATES);
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $apply = (bool) $this->option('apply');

        if ($dryRun === $apply) {
            $this->error('Pilih tepat satu mode: --dry-run atau --apply.');

            return self::FAILURE;
        }

        $pathHashes = $this->auditedPathHashes();
        $hasFailures = false;

        foreach ($this->candidateIds() as $id) {
            $result = $this->migrateCandidate(
                $id,
                $pathHashes[$id] ?? null,
                $apply
            );

            $this->line("Record #{$id}: {$result['status']}");
            $hasFailures = $hasFailures || !$result['success'];
        }

        if ($hasFailures) {
            $this->error('Migrasi dihentikan dengan satu atau lebih kandidat yang belum berhasil.');

            return self::FAILURE;
        }

        $this->info($dryRun ? 'Pemeriksaan dry-run selesai.' : 'Migrasi kandidat selesai.');

        return self::SUCCESS;
    }

    private function migrateCandidate(int $id, ?string $expectedPathHash, bool $apply): array
    {
        if (!is_string($expectedPathHash) || !preg_match('/\A[a-f0-9]{64}\z/', $expectedPathHash)) {
            return ['success' => false, 'status' => 'fingerprint allowlist tidak tersedia'];
        }

        $createdTargetPaths = [];

        try {
            $result = DB::transaction(function () use ($id, $expectedPathHash, $apply, &$createdTargetPaths): array {
                $attachment = PengajuanLampiran::query()
                    ->lockForUpdate()
                    ->find($id);

                if (!$attachment) {
                    return ['success' => false, 'status' => 'record tidak ditemukan'];
                }

                if ($attachment->dihapus_pada !== null) {
                    return ['success' => false, 'status' => 'record tidak aktif'];
                }

                $pengajuan = $attachment->pengajuan()->lockForUpdate()->first();
                $candidate = self::CANDIDATES[$id];
                $currentPath = (string) $attachment->path;
                $alreadyPrivate = str_starts_with($currentPath, PengajuanLampiran::PRIVATE_PATH_PREFIX);
                $sourcePath = $alreadyPrivate
                    ? substr($currentPath, strlen(PengajuanLampiran::PRIVATE_PATH_PREFIX))
                    : $currentPath;

                if (!hash_equals($expectedPathHash, hash('sha256', $sourcePath))) {
                    return ['success' => false, 'status' => 'path berbeda dari hasil audit'];
                }

                if (!$this->isSafeRelativePath($sourcePath)) {
                    return ['success' => false, 'status' => 'path sumber tidak valid'];
                }

                if (!$pengajuan || !$this->matchesCandidateMetadata($attachment, $pengajuan->jalur, $sourcePath, $candidate)) {
                    return ['success' => false, 'status' => 'metadata kandidat berubah'];
                }

                $targetPath = PengajuanLampiran::PRIVATE_PATH_PREFIX . $sourcePath;

                if ($alreadyPrivate && $currentPath !== $targetPath) {
                    return ['success' => false, 'status' => 'path privat tidak cocok dengan kandidat'];
                }

                if ($this->pathIsReferencedByAnotherRecord($targetPath, $id)) {
                    return ['success' => false, 'status' => 'path target dipakai record lain'];
                }

                $publicDisk = Storage::disk('public');
                $privateDisk = Storage::disk('lampiran_private');

                if ($alreadyPrivate) {
                    if (!$privateDisk->exists($targetPath)) {
                        return ['success' => false, 'status' => 'file privat yang dirujuk tidak ditemukan'];
                    }

                    $targetFingerprint = $this->fingerprint($privateDisk, $targetPath);

                    if (!$publicDisk->exists($sourcePath)) {
                        return ['success' => true, 'status' => 'sudah dimigrasikan; sumber publik tidak ada'];
                    }

                    $sourceFingerprint = $this->fingerprint($publicDisk, $sourcePath);

                    if (!$this->fingerprintsMatch($sourceFingerprint, $targetFingerprint)) {
                        return ['success' => false, 'status' => 'file privat berbeda dari sumber'];
                    }

                    if (!$apply) {
                        return ['success' => true, 'status' => 'sudah privat; sumber publik masih ada'];
                    }

                    return [
                        'success' => true,
                        'status' => 'sudah privat; pembersihan sumber publik dijalankan',
                        'cleanup' => [
                            'source_path' => $sourcePath,
                            'target_path' => $targetPath,
                            'fingerprint' => $sourceFingerprint,
                        ],
                    ];
                }

                if ($this->pathIsReferencedByAnotherRecord($sourcePath, $id)) {
                    return ['success' => false, 'status' => 'path sumber dipakai record lain'];
                }

                if (!$publicDisk->exists($sourcePath)) {
                    return ['success' => false, 'status' => 'file sumber tidak ditemukan'];
                }

                $sourceFingerprint = $this->fingerprint($publicDisk, $sourcePath);

                if ($privateDisk->exists($targetPath)) {
                    $targetFingerprint = $this->fingerprint($privateDisk, $targetPath);

                    if (!$this->fingerprintsMatch($sourceFingerprint, $targetFingerprint)) {
                        return ['success' => false, 'status' => 'konflik: target memiliki checksum berbeda'];
                    }

                    if (!$apply) {
                        return ['success' => true, 'status' => 'siap; target identik akan digunakan kembali'];
                    }

                    $this->updatePath($id, $sourcePath, $targetPath);

                    return [
                        'success' => true,
                        'status' => 'path diperbarui; target identik digunakan kembali',
                        'cleanup' => [
                            'source_path' => $sourcePath,
                            'target_path' => $targetPath,
                            'fingerprint' => $sourceFingerprint,
                        ],
                    ];
                }

                if (!$apply) {
                    if (!$this->supportsAtomicExclusiveCreate()) {
                        return ['success' => false, 'status' => 'disk tidak mendukung finalisasi tanpa overwrite'];
                    }

                    return ['success' => true, 'status' => 'siap dimigrasikan'];
                }

                if (!$this->supportsAtomicExclusiveCreate()) {
                    return ['success' => false, 'status' => 'disk tidak mendukung finalisasi tanpa overwrite'];
                }

                $createdTarget = $this->copySourceToExclusiveTarget(
                    $privateDisk,
                    $sourcePath,
                    $targetPath,
                    $createdTargetPaths
                );

                if (!$createdTarget) {
                    if (!$privateDisk->exists($targetPath)) {
                        throw new \RuntimeException('Target tidak dapat dibuat secara eksklusif.');
                    }

                    $targetFingerprint = $this->fingerprint($privateDisk, $targetPath);

                    if (!$this->fingerprintsMatch($sourceFingerprint, $targetFingerprint)) {
                        return ['success' => false, 'status' => 'konflik: target muncul dengan checksum berbeda'];
                    }

                    $this->updatePath($id, $sourcePath, $targetPath);

                    return [
                        'success' => true,
                        'status' => 'path diperbarui; target identik digunakan kembali',
                        'cleanup' => [
                            'source_path' => $sourcePath,
                            'target_path' => $targetPath,
                            'fingerprint' => $sourceFingerprint,
                        ],
                    ];
                }

                $targetFingerprint = $this->fingerprint($privateDisk, $targetPath);

                if (!$this->fingerprintsMatch($sourceFingerprint, $targetFingerprint)) {
                    throw new \RuntimeException('Verifikasi target privat gagal.');
                }

                $this->updatePath($id, $sourcePath, $targetPath);

                return [
                    'success' => true,
                    'status' => 'berhasil dimigrasikan',
                    'cleanup' => [
                        'source_path' => $sourcePath,
                        'target_path' => $targetPath,
                        'fingerprint' => $sourceFingerprint,
                    ],
                ];
            }, 1);
        } catch (Throwable $exception) {
            $this->preserveRollbackTargets($createdTargetPaths, $id);
            $this->logMigrationFailure($id, $exception);

            return [
                'success' => false,
                'status' => 'gagal (' . class_basename($exception) . ')'
                    . ($createdTargetPaths === [] ? '' : '; target dipertahankan untuk keamanan'),
            ];
        }

        if ($apply && $result['success'] && isset($result['cleanup'])) {
            $cleanup = $result['cleanup'];

            return $this->cleanupPublicSource(
                $id,
                $cleanup['source_path'],
                $cleanup['target_path'],
                $cleanup['fingerprint']
            );
        }

        return $result;
    }

    private function supportsAtomicExclusiveCreate(): bool
    {
        return config('filesystems.disks.lampiran_private.driver') === 'local';
    }

    private function cleanupPublicSource(int $id, string $sourcePath, string $targetPath, array $expectedFingerprint): array
    {
        try {
            $result = DB::transaction(function () use ($id, $sourcePath, $targetPath, $expectedFingerprint): array {
                $attachment = PengajuanLampiran::query()
                    ->lockForUpdate()
                    ->find($id);

                if (!$attachment || $attachment->path !== $targetPath) {
                    return $this->cleanupPending($id, 'database_path_changed');
                }

                $privateDisk = Storage::disk('lampiran_private');
                $publicDisk = Storage::disk('public');

                if (!$privateDisk->exists($targetPath)) {
                    return $this->cleanupPending($id, 'private_target_missing');
                }

                if (!$this->fingerprintsMatch($expectedFingerprint, $this->fingerprint($privateDisk, $targetPath))) {
                    return $this->cleanupPending($id, 'private_target_fingerprint_mismatch');
                }

                if (!$publicDisk->exists($sourcePath)) {
                    return ['success' => true, 'status' => 'sudah dimigrasikan; sumber publik tidak ada'];
                }

                if ($this->pathIsReferencedByAnotherRecord($sourcePath, $id)) {
                    return $this->cleanupPending($id, 'public_source_still_referenced');
                }

                if (!$this->fingerprintsMatch($expectedFingerprint, $this->fingerprint($publicDisk, $sourcePath))) {
                    return $this->cleanupPending($id, 'public_source_fingerprint_mismatch');
                }

                try {
                    $this->deletePublicSource($sourcePath);
                } catch (Throwable $exception) {
                    if (!$publicDisk->exists($sourcePath)) {
                        return ['success' => true, 'status' => 'berhasil dimigrasikan; sumber publik dihapus'];
                    }

                    return $this->cleanupPending($id, 'public_source_delete_failed', $exception);
                }

                if ($publicDisk->exists($sourcePath)) {
                    return $this->cleanupPending($id, 'public_source_delete_failed');
                }

                return ['success' => true, 'status' => 'berhasil dimigrasikan; sumber publik dihapus'];
            }, 1);
        } catch (Throwable $exception) {
            return $this->cleanupPending($id, 'cleanup_exception', $exception);
        }

        return $result;
    }

    private function cleanupPending(int $id, string $reason, ?Throwable $exception = null): array
    {
        try {
            Log::warning('Pembersihan sumber publik lampiran tertunda.', [
                'record_id' => $id,
                'reason' => $reason,
                'exception' => $exception ? get_class($exception) : null,
            ]);
        } catch (Throwable $loggingException) {
            $this->warn('Pembersihan sumber publik tertunda; log peringatan gagal (' . class_basename($loggingException) . ').');
        }

        return [
            'success' => false,
            'status' => 'cleanup sumber publik tertunda (' . $reason . ')',
        ];
    }

    protected function deletePublicSource(string $sourcePath): bool
    {
        return Storage::disk('public')->delete($sourcePath);
    }

    private function copySourceToExclusiveTarget($disk, string $sourcePath, string $targetPath, array &$createdTargetPaths): bool
    {
        $targetAbsolutePath = $disk->path($targetPath);
        $targetDirectory = dirname($targetAbsolutePath);

        if (!is_dir($targetDirectory) && !@mkdir($targetDirectory, 0755, true) && !is_dir($targetDirectory)) {
            throw new \RuntimeException('Direktori target privat tidak dapat dibuat.');
        }

        $targetStream = $this->openExclusiveTarget($disk, $targetPath);

        if (!is_resource($targetStream)) {
            return false;
        }

        $createdTargetPaths[] = $targetPath;
        $sourceStream = Storage::disk('public')->readStream($sourcePath);

        if (!is_resource($sourceStream)) {
            fclose($targetStream);
            throw new \RuntimeException('Stream sumber tidak dapat dibuka.');
        }

        try {
            if ($this->copyStreamToTarget($sourceStream, $targetStream) === false || !fflush($targetStream)) {
                throw new \RuntimeException('Penyalinan stream ke target privat gagal.');
            }
        } finally {
            fclose($sourceStream);
            fclose($targetStream);
        }

        return true;
    }

    protected function openExclusiveTarget($disk, string $targetPath)
    {
        return @fopen($disk->path($targetPath), 'x+b');
    }

    protected function copyStreamToTarget($sourceStream, $targetStream): int|false
    {
        return stream_copy_to_stream($sourceStream, $targetStream);
    }

    private function matchesCandidateMetadata(PengajuanLampiran $attachment, string $jalur, string $sourcePath, array $candidate): bool
    {
        return $attachment->jenis === $candidate['jenis']
            && $jalur === $candidate['jalur']
            && $attachment->mime === $candidate['mime']
            && (bool) $attachment->terenkripsi === $candidate['encrypted']
            && strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)) === $candidate['extension'];
    }

    private function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0") || str_contains($path, ':')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function pathIsReferencedByAnotherRecord(string $path, int $id): bool
    {
        return PengajuanLampiran::query()
            ->where('path', $path)
            ->where('id', '<>', $id)
            ->lockForUpdate()
            ->first() !== null;
    }

    private function fingerprint($disk, string $path): array
    {
        $size = $disk->size($path);

        if (!is_numeric($size) || (int) $size < 0) {
            throw new \RuntimeException('Ukuran file tidak dapat dibaca.');
        }

        $stream = $disk->readStream($path);

        if (!is_resource($stream)) {
            throw new \RuntimeException('Stream file tidak dapat dibaca.');
        }

        $hash = hash_init('sha256');
        $bytesRead = 0;

        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);

                if ($chunk === false) {
                    throw new \RuntimeException('Pembacaan stream file gagal.');
                }

                if ($chunk === '') {
                    if (feof($stream)) {
                        break;
                    }

                    throw new \RuntimeException('Stream file berhenti sebelum EOF.');
                }

                hash_update($hash, $chunk);
                $bytesRead += strlen($chunk);
            }
        } finally {
            fclose($stream);
        }

        if ($bytesRead !== (int) $size) {
            throw new \RuntimeException('Ukuran fisik file tidak konsisten.');
        }

        return ['size' => $bytesRead, 'sha256' => hash_final($hash)];
    }

    private function fingerprintsMatch(array $left, array $right): bool
    {
        return $left['size'] === $right['size']
            && hash_equals($left['sha256'], $right['sha256']);
    }

    protected function updatePath(int $id, string $expectedPath, string $targetPath): void
    {
        $updated = DB::table('pengajuan_lampiran')
            ->where('id', $id)
            ->where('path', $expectedPath)
            ->update(['path' => $targetPath]);

        if ($updated !== 1) {
            throw new \RuntimeException('Path record berubah sebelum pembaruan.');
        }
    }

    private function preserveRollbackTargets(array $paths, int $id): void
    {
        $disk = Storage::disk('lampiran_private');

        foreach (array_unique($paths) as $path) {
            try {
                if (!$disk->exists($path)) {
                    continue;
                }

                $referenced = $this->pathIsReferencedForRollback($path);
                $this->logRetainedTarget($id, $referenced, null);
            } catch (Throwable $exception) {
                $this->logRetainedTarget($id, null, $exception);
            }
        }
    }

    protected function pathIsReferencedForRollback(string $path): bool
    {
        return DB::transaction(
            fn (): bool => PengajuanLampiran::query()
                ->where('path', $path)
                ->lockForUpdate()
                ->exists(),
            1
        );
    }

    private function logRetainedTarget(int $id, ?bool $referenced, ?Throwable $exception): void
    {
        try {
            Log::warning('Target privat dipertahankan setelah rollback untuk menghindari penghapusan yang tidak aman.', [
                'record_id' => $id,
                'referenced' => $referenced,
                'reference_check_exception' => $exception ? get_class($exception) : null,
            ]);
        } catch (Throwable $loggingException) {
            $this->warn('Target privat dipertahankan; log peringatan gagal (' . class_basename($loggingException) . ').');
        }
    }

    private function logMigrationFailure(int $id, Throwable $exception): void
    {
        try {
            Log::error('Migrasi lampiran privat gagal.', [
                'record_id' => $id,
                'exception' => get_class($exception),
            ]);
        } catch (Throwable $loggingException) {
            $this->warn('Log kegagalan migrasi tidak dapat ditulis (' . class_basename($loggingException) . ').');
        }
    }

}
