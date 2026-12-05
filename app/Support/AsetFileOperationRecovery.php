<?php

namespace App\Support;

use App\Models\AsetDokumen;
use App\Models\AsetFileOperation;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class AsetFileOperationRecovery
{
    public function preview(AsetFileOperation $operation, AsetFileStorage $files): string
    {
        if ($operation->status === AsetFileOperation::STATUS_COMPLETED) {
            return 'sudah selesai';
        }

        if ($operation->status === AsetFileOperation::STATUS_REVIEW_REQUIRED) {
            return 'perlu peninjauan manual; tidak diproses otomatis';
        }

        return match ($operation->operation) {
            AsetFileOperation::OPERATION_UPLOAD => $this->previewUpload($operation, $files),
            AsetFileOperation::OPERATION_REPLACE => $this->previewReplacement($operation, $files),
            AsetFileOperation::OPERATION_DELETE => $this->previewDeletion($operation, $files),
            default => 'jenis operasi tidak dikenal',
        };
    }

    public function recover(AsetFileOperation $operation, AsetFileStorage $files): bool
    {
        if ($operation->status === AsetFileOperation::STATUS_COMPLETED) {
            return true;
        }

        if ($operation->status === AsetFileOperation::STATUS_REVIEW_REQUIRED) {
            return false;
        }

        return match ($operation->operation) {
            AsetFileOperation::OPERATION_UPLOAD => $this->recoverUpload($operation, $files),
            AsetFileOperation::OPERATION_REPLACE => $this->recoverReplacement($operation, $files),
            AsetFileOperation::OPERATION_DELETE => $this->recoverDeletion($operation, $files),
            default => false,
        };
    }

    private function previewUpload(AsetFileOperation $operation, AsetFileStorage $files): string
    {
        $target = $operation->target_path;
        $expected = $this->targetFingerprint($operation);

        if (!$target || !$expected) {
            return 'metadata fingerprint tidak lengkap';
        }

        if ($this->isPathReferenced($target)) {
            return $files->matches($target, $expected)
                ? 'file terverifikasi dan dirujuk record'
                : 'fingerprint file berbeda; perlu ditinjau';
        }

        if (!$files->fingerprint($target)) {
            return 'file staging sudah tidak ada';
        }

        return $files->matches($target, $expected)
            ? 'file staging terverifikasi; dapat dibersihkan dengan --apply'
            : 'fingerprint file berbeda; file akan dipertahankan';
    }

    private function previewReplacement(AsetFileOperation $operation, AsetFileStorage $files): string
    {
        $target = $operation->target_path;
        $source = $operation->source_path;
        $expected = $this->targetFingerprint($operation);

        if (!$target || !$source || !$expected) {
            return 'metadata fingerprint tidak lengkap';
        }

        $documentPath = $operation->document_id
            ? AsetDokumen::query()->whereKey($operation->document_id)->value('file_path')
            : null;

        if ($documentPath === $target) {
            return $files->matches($target, $expected)
                ? 'file pengganti terverifikasi; cleanup sumber dapat dilanjutkan'
                : 'file pengganti tidak cocok; record perlu dipulihkan';
        }

        if (!$files->fingerprint($target)) {
            return 'file staging sudah tidak ada';
        }

        if ($documentPath !== null && $documentPath !== $source) {
            return 'record berubah; file akan dipertahankan';
        }

        return $files->matches($target, $expected)
            ? 'file staging terverifikasi; dapat dibersihkan dengan --apply'
            : 'fingerprint file berbeda; file akan dipertahankan';
    }

    private function previewDeletion(AsetFileOperation $operation, AsetFileStorage $files): string
    {
        $source = $operation->source_path;
        $backup = $operation->target_path;
        $expectedBackup = $this->targetFingerprint($operation);

        if (!$source || !$operation->document_id) {
            return 'metadata pemulihan tidak lengkap';
        }

        if (!$backup || !$this->sourceFingerprint($operation) || !$expectedBackup) {
            $paths = array_values(array_unique(array_filter([$source, $backup])));
            $hasFiles = false;

            foreach ($paths as $path) {
                $hasFiles = $hasFiles || $files->fingerprint($path) !== null;
            }

            if ($hasFiles) {
                return 'fingerprint metadata tidak lengkap; file akan dipertahankan dan perlu ditinjau';
            }

            $document = AsetDokumen::query()->find($operation->document_id);

            if ($document && !in_array($document->file_path, $paths, true)) {
                return 'record berubah; file akan dipertahankan';
            }

            return 'sumber dan backup tidak ada; penghapusan record dapat diselesaikan dengan --apply';
        }

        $document = AsetDokumen::query()->find($operation->document_id);

        if (!$document) {
            return $this->filesAreUnreferenced([$source, $backup])
                ? 'record sudah tidak ada; cleanup dapat dilanjutkan dengan --apply'
                : 'file masih dirujuk record lain; file akan dipertahankan';
        }

        if ($document->file_path === $source && $this->isPathReferenced($source, $operation->document_id)) {
            return 'file sumber dipakai record lain; record ini dapat dihapus tanpa menghapus file';
        }

        if ($document->file_path === $source || $document->file_path === $backup) {
            return (
                $files->matches($backup, $expectedBackup)
                || $files->matches($source, $this->sourceFingerprint($operation))
            )
                ? 'pasangan file dan record dapat dipulihkan dengan --apply'
                : 'fingerprint sumber/backup tidak cocok; record dan file akan dipertahankan';
        }

        return 'record berubah; file akan dipertahankan';
    }

    private function recoverUpload(AsetFileOperation $operation, AsetFileStorage $files): bool
    {
        $target = $operation->target_path;
        $expected = $this->targetFingerprint($operation);

        if (!$target || !$expected) {
            return $this->requireReview($operation);
        }

        if ($this->isPathReferenced($target)) {
            if (!$files->matches($target, $expected)) {
                if ($files->fingerprint($target) === null) {
                    $document = $operation->document_id
                        ? AsetDokumen::query()->find($operation->document_id)
                        : null;

                    if (
                        !$document
                        || $document->file_path !== $target
                        || $this->isPathReferenced($target, $operation->document_id)
                    ) {
                        return $this->requireReview($operation);
                    }

                    try {
                        DB::transaction(function () use ($operation, $target): void {
                            $locked = AsetDokumen::query()->lockForUpdate()->find($operation->document_id);

                            if (!$locked || $locked->file_path !== $target) {
                                throw new RuntimeException('Aset upload record changed during recovery.');
                            }

                            if (!$locked->delete()) {
                                throw new RuntimeException('Aset upload record could not be removed.');
                            }
                        });
                    } catch (Throwable) {
                        return false;
                    }

                    return $this->complete($operation);
                }

                return $this->requireReview($operation);
            }

            return $this->complete($operation);
        }

        if (!$this->deleteIfVerifiedOrRequireReview($target, $expected, $files, $operation)) {
            return false;
        }

        return $this->complete($operation);
    }

    private function recoverReplacement(AsetFileOperation $operation, AsetFileStorage $files): bool
    {
        $target = $operation->target_path;
        $source = $operation->source_path;
        $expectedTarget = $this->targetFingerprint($operation);

        if (!$target || !$source || !$expectedTarget) {
            return $this->requireReview($operation);
        }

        $documentPath = $operation->document_id
            ? AsetDokumen::query()->whereKey($operation->document_id)->value('file_path')
            : null;

        if ($documentPath === $target) {
            if (!$files->matches($target, $expectedTarget)) {
                $snapshot = $operation->document_snapshot;
                $expectedSource = $this->sourceFingerprint($operation);

                if (
                    !is_array($snapshot)
                    || !$source
                    || !$files->matches($source, $expectedSource)
                ) {
                    return $this->requireReview($operation);
                }

                try {
                    DB::transaction(function () use ($operation, $target, $snapshot): void {
                        $locked = AsetDokumen::query()->lockForUpdate()->find($operation->document_id);

                        if (!$locked || $locked->file_path !== $target) {
                            throw new RuntimeException('Aset document changed during recovery.');
                        }

                        $locked->fill(array_intersect_key($snapshot, array_flip([
                            'judul',
                            'kategori',
                            'nomor',
                            'keterangan',
                            'file_path',
                            'file_nama',
                            'file_mime',
                            'file_ukuran',
                            'peran',
                        ])));

                        if (!$locked->save()) {
                            throw new RuntimeException('Aset document could not be restored.');
                        }
                    });
                } catch (Throwable) {
                    return false;
                }

                $restored = AsetDokumen::query()->find($operation->document_id);

                if (!$restored || $restored->file_path !== $source) {
                    return false;
                }

                if (!$files->matches($source, $expectedSource)) {
                    return $this->requireReview($operation);
                }

                if ($files->fingerprint($target) === null) {
                    return $this->complete($operation);
                }

                if (!$files->matches($target, $expectedTarget)) {
                    return $this->requireReview($operation);
                }

                if (
                    !$this->isPathReferenced($target)
                    && !$this->deleteIfVerifiedOrRequireReview($target, $expectedTarget, $files, $operation)
                ) {
                    return false;
                }

                return $this->complete($operation);
            }

            if (!$this->isPathReferenced($source, $operation->document_id)) {
                $expectedSource = $this->sourceFingerprint($operation);

                if (!$this->deleteIfVerifiedOrRequireReview($source, $expectedSource, $files, $operation)) {
                    return false;
                }
            }

            return $this->complete($operation);
        }

        if ($documentPath === $source) {
            $expectedSource = $this->sourceFingerprint($operation);

            if (!$files->matches($source, $expectedSource)) {
                return $this->requireReview($operation);
            }

            if (
                !$this->isPathReferenced($target)
                && !$this->deleteIfVerifiedOrRequireReview($target, $expectedTarget, $files, $operation)
            ) {
                return false;
            }

            return $this->complete($operation);
        }

        if (
            !$this->isPathReferenced($target)
            && !$this->deleteIfVerifiedOrRequireReview($target, $expectedTarget, $files, $operation)
        ) {
            return false;
        }

        $expectedSource = $this->sourceFingerprint($operation);

        if (
            !$this->isPathReferenced($source)
            && !$this->deleteIfVerifiedOrRequireReview($source, $expectedSource, $files, $operation)
        ) {
            return false;
        }

        return $this->complete($operation);
    }

    private function recoverDeletion(AsetFileOperation $operation, AsetFileStorage $files): bool
    {
        $source = $operation->source_path;
        $backup = $operation->target_path;
        $expectedSource = $this->sourceFingerprint($operation);
        $expectedBackup = $this->targetFingerprint($operation);

        if (!$source || !$operation->document_id) {
            return false;
        }

        if (!$backup || !$expectedSource || !$expectedBackup) {
            return $this->recoverDeletionWithoutFiles($operation, $files, $source, $backup);
        }

        if ($files->fingerprint($source) === null && $files->fingerprint($backup) === null) {
            return $this->recoverDeletionWithoutFiles($operation, $files, $source, $backup);
        }

        $document = AsetDokumen::query()->find($operation->document_id);

        if (!$document) {
            if (
                !$this->isPathReferenced($source)
                && !$this->deleteIfVerifiedOrRequireReview($source, $expectedSource, $files, $operation)
            ) {
                return false;
            }

            if (
                !$this->isPathReferenced($backup)
                && !$this->deleteIfVerifiedOrRequireReview($backup, $expectedBackup, $files, $operation)
            ) {
                return false;
            }

            return $this->complete($operation);
        }

        if ($document->file_path !== $source && $document->file_path !== $backup) {
            return false;
        }

        if ($document->file_path === $source) {
            if ($this->isPathReferenced($source, $operation->document_id)) {
                return $this->deleteSharedDocument($operation);
            }

            if (!$files->matches($source, $expectedSource)) {
                return $this->requireReview($operation);
            }

            $backupFingerprint = $files->fingerprint($backup);

            if ($backupFingerprint !== null && !$files->matches($backup, $expectedBackup)) {
                return $this->requireReview($operation);
            }

            if ($backupFingerprint === null) {
                try {
                    $files->copyToPath($source, $backup, $expectedSource);
                } catch (RuntimeException) {
                    return false;
                }
            }

            if (!$files->matches($backup, $expectedBackup)) {
                if ($files->fingerprint($backup) !== null) {
                    return $this->requireReview($operation);
                }

                return false;
            }

            try {
                DB::transaction(function () use ($operation, $source, $backup): void {
                    $locked = AsetDokumen::query()->lockForUpdate()->find($operation->document_id);

                    if (!$locked || $locked->file_path !== $source) {
                        throw new RuntimeException('Aset document changed during recovery.');
                    }

                    $locked->file_path = $backup;
                    if (!$locked->save()) {
                        throw new RuntimeException('Aset document backup path could not be saved.');
                    }
                });
            } catch (Throwable) {
                return false;
            }

            $document = AsetDokumen::query()->find($operation->document_id);
        }

        if (!$document || $document->file_path !== $backup) {
            return false;
        }

        if (!$files->matches($backup, $expectedBackup)) {
            return $files->fingerprint($backup) === null
                ? false
                : $this->requireReview($operation);
        }

        if (!$this->isPathReferenced($source)) {
            if (!$this->deleteIfVerifiedOrRequireReview($source, $expectedSource, $files, $operation)) {
                return false;
            }
        }

        try {
            DB::transaction(function () use ($operation, $backup): void {
                $locked = AsetDokumen::query()->lockForUpdate()->find($operation->document_id);

                if (!$locked || $locked->file_path !== $backup) {
                    throw new RuntimeException('Aset document changed during deletion recovery.');
                }

                if (!$locked->delete()) {
                    throw new RuntimeException('Aset document could not be deleted.');
                }
            });
        } catch (Throwable) {
            return false;
        }

        if ($this->isPathReferenced($backup)) {
            return $this->complete($operation);
        }

        if (!$this->deleteIfVerifiedOrRequireReview($backup, $expectedBackup, $files, $operation)) {
            return false;
        }

        return $this->complete($operation);
    }

    private function recoverDeletionWithoutFiles(
        AsetFileOperation $operation,
        AsetFileStorage $files,
        string $source,
        ?string $backup
    ): bool {
        $paths = array_values(array_unique(array_filter([$source, $backup])));

        foreach ($paths as $path) {
            if ($files->fingerprint($path) !== null) {
                return $this->requireReview($operation);
            }
        }

        return DB::transaction(function () use ($operation, $files, $paths): bool {
            $lockedOperation = AsetFileOperation::query()->lockForUpdate()->find($operation->id);

            if (!$lockedOperation) {
                return false;
            }

            if ($lockedOperation->status === AsetFileOperation::STATUS_COMPLETED) {
                return true;
            }

            if ($lockedOperation->status !== AsetFileOperation::STATUS_PENDING) {
                return false;
            }

            foreach ($paths as $path) {
                if ($files->fingerprint($path) !== null) {
                    return $this->requireReview($lockedOperation);
                }
            }

            $document = AsetDokumen::query()->lockForUpdate()->find($operation->document_id);

            if ($document && !in_array($document->file_path, $paths, true)) {
                return $this->requireReview($lockedOperation);
            }

            if ($document && !$document->delete()) {
                throw new RuntimeException('Aset document could not be deleted.');
            }

            return $this->complete($lockedOperation);
        });
    }

    private function deleteSharedDocument(AsetFileOperation $operation): bool
    {
        try {
            DB::transaction(function () use ($operation): void {
                $locked = AsetDokumen::query()->lockForUpdate()->find($operation->document_id);

                if (!$locked || $locked->file_path !== $operation->source_path) {
                    throw new RuntimeException('Aset document changed during deletion recovery.');
                }

                if (!$locked->delete()) {
                    throw new RuntimeException('Aset document could not be deleted.');
                }
            });
        } catch (Throwable) {
            return false;
        }

        return $this->complete($operation);
    }

    private function complete(AsetFileOperation $operation): bool
    {
        return $operation->forceFill([
            'status' => AsetFileOperation::STATUS_COMPLETED,
        ])->save();
    }

    private function requireReview(AsetFileOperation $operation): bool
    {
        return $operation->forceFill([
            'status' => AsetFileOperation::STATUS_REVIEW_REQUIRED,
        ])->save();
    }

    private function deleteIfVerifiedOrRequireReview(
        string $path,
        ?array $expected,
        AsetFileStorage $files,
        AsetFileOperation $operation
    ): bool {
        $actual = $files->fingerprint($path);

        if ($actual === null) {
            return true;
        }

        if (!$files->matches($path, $expected)) {
            $this->requireReview($operation);

            return false;
        }

        if ($files->deleteIfMatches($path, $expected)) {
            return true;
        }

        $afterFailure = $files->fingerprint($path);

        if ($afterFailure !== null && !$files->matches($path, $expected)) {
            $this->requireReview($operation);
        }

        return false;
    }

    private function isPathReferenced(string $path, ?int $exceptId = null): bool
    {
        $query = AsetDokumen::query()->where('file_path', $path);

        if ($exceptId !== null) {
            $query->whereKeyNot($exceptId);
        }

        return $query->exists();
    }

    /**
     * @param list<string> $paths
     */
    private function filesAreUnreferenced(array $paths): bool
    {
        foreach (array_unique($paths) as $path) {
            if ($this->isPathReferenced($path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{size: int, sha256: string}|null
     */
    private function sourceFingerprint(AsetFileOperation $operation): ?array
    {
        if (!is_int($operation->source_size) || !is_string($operation->source_sha256)) {
            return null;
        }

        return ['size' => $operation->source_size, 'sha256' => $operation->source_sha256];
    }

    /**
     * @return array{size: int, sha256: string}|null
     */
    private function targetFingerprint(AsetFileOperation $operation): ?array
    {
        if (!is_int($operation->target_size) || !is_string($operation->target_sha256)) {
            return null;
        }

        return ['size' => $operation->target_size, 'sha256' => $operation->target_sha256];
    }
}
