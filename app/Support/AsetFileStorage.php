<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class AsetFileStorage
{
    public const DISK = 'local';
    private const DIRECTORY = 'aset-dokumen';

    public function reservePath(): string
    {
        $path = self::DIRECTORY.'/'.Str::uuid();

        if (Storage::disk(self::DISK)->exists($path)) {
            throw new RuntimeException('Aset file target is already present.');
        }

        return $path;
    }

    /**
     * @return array{size: int, sha256: string, mime: string}
     */
    public function inspectUploaded(UploadedFile $file): array
    {
        $realPath = $file->getRealPath();
        $size = $file->getSize();
        $sha256 = is_string($realPath) ? hash_file('sha256', $realPath) : false;
        $mime = $file->getMimeType();

        if (!is_int($size) || $size < 0 || !is_string($sha256)) {
            throw new RuntimeException('Uploaded Aset file cannot be verified.');
        }

        return [
            'size' => $size,
            'sha256' => $sha256,
            'mime' => is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream',
        ];
    }

    /**
     * @param array{size: int, sha256: string} $expected
     */
    public function storeUploaded(UploadedFile $file, string $path, array $expected): void
    {
        $this->assertManagedTarget($path);

        $disk = Storage::disk(self::DISK);

        if ($disk->exists($path)) {
            throw new RuntimeException('Aset file target is already present.');
        }

        $storedPath = $disk->putFileAs(self::DIRECTORY, $file, basename($path));

        if ($storedPath === false && !$this->matches($path, $expected)) {
            throw new RuntimeException('Aset file could not be stored.');
        }

        if (!$this->matches($path, $expected)) {
            throw new RuntimeException('Stored Aset file verification failed.');
        }
    }

    /**
     * @return array{size: int, sha256: string}|null
     */
    public function fingerprint(string $path): ?array
    {
        if ($path === '') {
            return null;
        }

        $disk = Storage::disk(self::DISK);

        if (!$disk->exists($path)) {
            return null;
        }

        $stream = $disk->readStream($path);

        if (!is_resource($stream)) {
            throw new RuntimeException('Aset file could not be read for verification.');
        }

        try {
            $context = hash_init('sha256');
            $bytesRead = hash_update_stream($context, $stream);

            if ($bytesRead === false) {
                throw new RuntimeException('Aset file could not be fingerprinted.');
            }

            $sha256 = hash_final($context);
        } finally {
            fclose($stream);
        }

        $size = $disk->size($path);

        if (!is_int($size) || $size !== $bytesRead) {
            throw new RuntimeException('Aset file size verification failed.');
        }

        return ['size' => $size, 'sha256' => $sha256];
    }

    /**
     * @param array{size: int, sha256: string}|null $expected
     */
    public function matches(string $path, ?array $expected): bool
    {
        if (
            $expected === null
            || !isset($expected['size'], $expected['sha256'])
            || !is_int($expected['size'])
            || !is_string($expected['sha256'])
        ) {
            return false;
        }

        $actual = $this->fingerprint($path);

        return $actual !== null
            && $actual['size'] === $expected['size']
            && hash_equals($expected['sha256'], $actual['sha256']);
    }

    /**
     * @param array{size: int, sha256: string} $expected
     */
    public function copyToPath(string $source, string $target, array $expected): void
    {
        $this->assertManagedTarget($target);

        if (!$this->matches($source, $expected)) {
            throw new RuntimeException('Aset source file verification failed.');
        }

        $disk = Storage::disk(self::DISK);

        if ($disk->exists($target)) {
            if ($this->matches($target, $expected)) {
                return;
            }

            throw new RuntimeException('Aset file target fingerprint does not match.');
        }

        $disk->copy($source, $target);

        if (!$this->matches($target, $expected)) {
            throw new RuntimeException('Copied Aset file verification failed.');
        }
    }

    /**
     * Missing files are already clean. Existing files are deleted only when their
     * fingerprint is known and matches the expected value.
     *
     * @param array{size: int, sha256: string}|null $expected
     */
    public function deleteIfMatches(string $path, ?array $expected): bool
    {
        if ($path === '') {
            return true;
        }

        $actual = $this->fingerprint($path);

        if ($actual === null) {
            return true;
        }

        if (!$this->matchesFingerprint($actual, $expected)) {
            return false;
        }

        Storage::disk(self::DISK)->delete($path);

        return !Storage::disk(self::DISK)->exists($path);
    }

    /**
     * @param array{size: int, sha256: string}|null $expected
     */
    private function matchesFingerprint(array $actual, ?array $expected): bool
    {
        return $expected !== null
            && isset($expected['size'], $expected['sha256'])
            && is_int($expected['size'])
            && is_string($expected['sha256'])
            && $actual['size'] === $expected['size']
            && hash_equals($expected['sha256'], $actual['sha256']);
    }

    private function assertManagedTarget(string $path): void
    {
        $prefix = self::DIRECTORY.'/';

        if (!str_starts_with($path, $prefix)) {
            throw new RuntimeException('Invalid Aset storage target.');
        }

        $filename = substr($path, strlen($prefix));

        if (
            $filename === ''
            || str_contains($filename, '/')
            || str_contains($filename, '\\')
            || str_contains($filename, "\0")
            || $filename === '.'
            || $filename === '..'
        ) {
            throw new RuntimeException('Invalid Aset storage target.');
        }
    }
}
