<?php

namespace App\Support;

use App\Models\DokumenAnggaran;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class AnggaranFileStorage
{
    public function diskForAccess(string $akses): string
    {
        return $akses === 'login' ? 'lampiran_private' : 'public';
    }

    public function storeUploaded(UploadedFile $file, string $akses): string
    {
        $diskName = $this->diskForAccess($akses);
        $directory = $diskName === 'lampiran_private'
            ? DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran'
            : 'anggaran';
        $path = null;

        try {
            $expectedHash = hash_file('sha256', $file->getRealPath());
            $expectedSize = filesize($file->getRealPath());

            if (!is_string($expectedHash) || !is_int($expectedSize)) {
                throw new RuntimeException('Uploaded file could not be verified.');
            }

            $path = $file->store($directory, $diskName);

            if (!is_string($path) || $path === '') {
                throw new RuntimeException('Uploaded file could not be stored.');
            }

            $this->assertValidPathForDisk($diskName, $path);
            $this->assertMatches($diskName, $path, $expectedSize, $expectedHash);

            return $path;
        } catch (Throwable $exception) {
            if (is_string($path) && $path !== '') {
                $this->removeCreatedFile($diskName, $path);
            }

            throw $exception;
        }
    }

    public function copyToDisk(string $sourceDiskName, string $sourcePath, string $targetDiskName): string
    {
        $this->assertValidPathForDisk($sourceDiskName, $sourcePath);
        $this->assertSupportedDisk($targetDiskName);
        $sourceDisk = Storage::disk($sourceDiskName);

        if (!$sourceDisk->exists($sourcePath)) {
            throw new RuntimeException('Source file is unavailable.');
        }

        $directory = $targetDiskName === 'lampiran_private'
            ? DokumenAnggaran::PRIVATE_PATH_PREFIX . 'anggaran'
            : 'anggaran';
        $targetDisk = Storage::disk($targetDiskName);
        $targetPath = $directory . '/' . Str::uuid() . '.pdf';
        $this->assertValidPathForDisk($targetDiskName, $targetPath);

        if ($targetDisk->exists($targetPath)) {
            throw new RuntimeException('Unique target path is unavailable.');
        }

        $sourceFingerprint = $this->fingerprint($sourceDiskName, $sourcePath);
        $this->copyToPath($sourceDiskName, $sourcePath, $targetDiskName, $targetPath);

        try {
            $this->assertMatches(
                $targetDiskName,
                $targetPath,
                $sourceFingerprint['size'],
                $sourceFingerprint['sha256']
            );
        } catch (Throwable $exception) {
            $this->removeCreatedFile($targetDiskName, $targetPath);
            throw $exception;
        }

        return $targetPath;
    }

    public function copyToPath(
        string $sourceDiskName,
        string $sourcePath,
        string $targetDiskName,
        string $targetPath
    ): void {
        $this->assertValidPathForDisk($sourceDiskName, $sourcePath);
        $this->assertValidPathForDisk($targetDiskName, $targetPath);
        $sourceFingerprint = $this->fingerprint($sourceDiskName, $sourcePath);
        $targetDisk = Storage::disk($targetDiskName);

        if ($targetDisk->exists($targetPath)) {
            $this->assertMatches(
                $targetDiskName,
                $targetPath,
                $sourceFingerprint['size'],
                $sourceFingerprint['sha256']
            );

            return;
        }

        $sourceStream = Storage::disk($sourceDiskName)->readStream($sourcePath);

        if (!is_resource($sourceStream)) {
            throw new RuntimeException('Source file could not be opened.');
        }

        try {
            if (!$targetDisk->writeStream($targetPath, $sourceStream)) {
                throw new RuntimeException('File copy failed.');
            }
        } catch (Throwable $exception) {
            $this->removeCreatedFile($targetDiskName, $targetPath);
            throw $exception;
        } finally {
            if (is_resource($sourceStream)) {
                fclose($sourceStream);
            }
        }

        try {
            $this->assertMatches(
                $targetDiskName,
                $targetPath,
                $sourceFingerprint['size'],
                $sourceFingerprint['sha256']
            );
        } catch (Throwable $exception) {
            $this->removeCreatedFile($targetDiskName, $targetPath);
            throw $exception;
        }
    }

    public function delete(string $diskName, string $path): void
    {
        $this->assertValidPathForDisk($diskName, $path);
        $disk = Storage::disk($diskName);

        if (!$disk->exists($path)) {
            return;
        }

        try {
            $disk->delete($path);
        } catch (Throwable $exception) {
            if (!$disk->exists($path)) {
                return;
            }

            throw new RuntimeException('File deletion failed.', 0, $exception);
        }

        if ($disk->exists($path)) {
            throw new RuntimeException('File deletion failed.');
        }
    }

    public function exists(string $diskName, string $path): bool
    {
        $this->assertValidPathForDisk($diskName, $path);

        return Storage::disk($diskName)->exists($path);
    }

    public function fingerprint(string $diskName, string $path): array
    {
        $this->assertValidPathForDisk($diskName, $path);
        $disk = Storage::disk($diskName);
        $size = $disk->size($path);

        if (!is_int($size)) {
            throw new RuntimeException('File metadata could not be read.');
        }

        $stream = $disk->readStream($path);

        if (!is_resource($stream)) {
            throw new RuntimeException('File metadata could not be read.');
        }

        $context = hash_init('sha256');

        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 8192);

                if ($chunk === false) {
                    throw new RuntimeException('File could not be read.');
                }

                hash_update($context, $chunk);
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return [
            'size' => $size,
            'sha256' => hash_final($context),
        ];
    }

    public function hasSameFingerprint(
        string $firstDiskName,
        string $firstPath,
        string $secondDiskName,
        string $secondPath
    ): bool {
        $first = $this->fingerprint($firstDiskName, $firstPath);
        $second = $this->fingerprint($secondDiskName, $secondPath);

        return $first['size'] === $second['size']
            && hash_equals($first['sha256'], $second['sha256']);
    }

    private function assertMatches(string $diskName, string $path, int $size, string $sha256): void
    {
        $actual = $this->fingerprint($diskName, $path);

        if ($actual['size'] !== $size || !hash_equals($sha256, $actual['sha256'])) {
            throw new RuntimeException('File verification failed.');
        }
    }

    private function removeCreatedFile(string $diskName, string $path): void
    {
        try {
            $this->delete($diskName, $path);
        } catch (Throwable $exception) {
            Log::warning('Anggaran staged file cleanup failed.', [
                'disk' => $diskName,
                'exception' => get_class($exception),
            ]);
        }
    }

    private function assertValidPathForDisk(string $diskName, string $path): void
    {
        if ($this->diskForPath($path) !== $diskName) {
            throw new InvalidArgumentException('Invalid Anggaran storage path.');
        }
    }

    private function diskForPath(string $path): string
    {
        $diskName = DokumenAnggaran::storageDiskNameForPath($path);
        $this->assertSupportedDisk($diskName);

        return $diskName;
    }

    private function assertSupportedDisk(string $diskName): void
    {
        if (!in_array($diskName, ['public', 'lampiran_private'], true)) {
            throw new InvalidArgumentException('Invalid Anggaran storage disk.');
        }
    }
}
