<?php

namespace App\Console\Commands;

use App\Models\DokumenAnggaran;
use App\Support\AnggaranFileStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class MigrasikanAnggaranPrivat extends Command
{
    protected $signature = 'anggaran:migrasi-privat
        {--dry-run : Periksa delapan dokumen tanpa menyalin atau mengubah data}
        {--apply : Salin dokumen dan alihkan path ke penyimpanan privat}';

    protected $description = 'Migrasikan delapan dokumen Anggaran login yang telah diaudit.';

    private const CANDIDATES = [
        1 => ['path_sha256' => 'db822bdad3ea80e1be4b905d8bc4ed35d13d0c271d6dc8376a86b3cac5650564', 'size' => 196843, 'sha256' => 'b6f6d0feb48187cdf65ffd49a5b861e76b3e4d197767c766aae20df9c8cc9a6e'],
        2 => ['path_sha256' => 'fa46ecb10314b2077eecd45f4f6b21b2ff2715b16385cf2083e2f2ff5ddece36', 'size' => 202742, 'sha256' => '0729cb89301147a4094639bfbb840d70395dfd1bdb6d1f1e9291e5a9ca6c70fb'],
        3 => ['path_sha256' => 'f59b71f2bb0fcde8fa53880e8954c8e921ea1c744118f1cfd41ea86d8659f76d', 'size' => 197095, 'sha256' => '3e7cc9566abefbe55495885c07091e243d70b1f2bc84f62b1b1154a856dcca69'],
        4 => ['path_sha256' => 'e1653d8d47da61bffec460d84109fdef53c14ec92c37974cfc5e7cf8eccf1fb1', 'size' => 202953, 'sha256' => '504ee64d3c0af0b908bc57d91925bc51a2d461085021bbf490a4e31d7bb737f6'],
        5 => ['path_sha256' => 'e5010c428e64cce4ff0eb0273a680681e4afd33db4451d625065b4acca663e98', 'size' => 198402, 'sha256' => '9ad15600fbc0ce88a53c79d580720399a462c189ab4150ca380c110daef08d29'],
        6 => ['path_sha256' => '9798a407845419d20ee55b74844fd99e24f56829843ed763c0c2f85d36bafbc3', 'size' => 204064, 'sha256' => '045eaff447e6074085cf60bca165dea36319d8972ac61ca87f49d87b85dc3e74'],
        7 => ['path_sha256' => 'e76d7eff7e5bdb69cc87e213f1823f15a7f34841fbf8dc6fb160cda4dcab17c3', 'size' => 196920, 'sha256' => '35962f126c332c6020fdb2edbd309d82f782e30b422be8c7cf175adeef9693f8'],
        8 => ['path_sha256' => '56bbdab5a4fac32aaaa781954bb4c562f8c556183501b743b300bdd1b3760c00', 'size' => 202812, 'sha256' => '37009ea460ff729793306e5ad9e1f3f5b89b036b9b3de65249eade99efce3ac1'],
    ];

    protected function auditedCandidates(): array
    {
        return self::CANDIDATES;
    }

    public function handle(AnggaranFileStorage $files): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && $this->option('dry-run')) {
            $this->error('Pilih hanya satu mode: --dry-run atau --apply.');

            return self::FAILURE;
        }

        $hasFailures = false;

        foreach ($this->auditedCandidates() as $id => $expected) {
            $result = $this->migrateCandidate((int) $id, $expected, $apply, $files);
            $this->line("ID {$id}: {$result['status']}");
            $hasFailures = $hasFailures || !$result['success'];
        }

        if ($hasFailures) {
            $this->error('Satu atau lebih dokumen belum berhasil diproses.');

            return self::FAILURE;
        }

        $this->info($apply ? 'Migrasi Anggaran selesai.' : 'Dry-run Anggaran selesai.');

        return self::SUCCESS;
    }

    private function migrateCandidate(
        int $id,
        array $expected,
        bool $apply,
        AnggaranFileStorage $files
    ): array {
        try {
            $candidate = $this->inspectCandidate($id, $expected, $files);

            if (!$candidate['success']) {
                return $candidate;
            }

            if (!$apply) {
                return [
                    'success' => true,
                    'status' => $candidate['already_private']
                        ? ($candidate['source_exists'] ? 'siap membersihkan sumber publik' : 'sudah privat')
                        : ($candidate['target_exists'] ? 'siap menggunakan salinan identik' : 'siap dimigrasikan'),
                ];
            }

            if (!$candidate['already_private']) {
                $updateStatus = $this->copyAndUpdateRecordPath(
                    $id,
                    $candidate['source_path'],
                    $candidate['target_path'],
                    $expected,
                    $files
                );

                if ($updateStatus !== null) {
                    return ['success' => false, 'status' => $updateStatus];
                }
            }

            $current = DB::table('dokumen_anggaran')
                ->select(['id', 'akses', 'file_path'])
                ->where('id', $id)
                ->first();

            if (
                !$current
                || $current->akses !== 'login'
                || $current->file_path !== $candidate['target_path']
                || DokumenAnggaran::storageDiskNameForPath((string) $current->file_path) !== 'lampiran_private'
            ) {
                return ['success' => false, 'status' => 'status database privat belum dapat dipastikan'];
            }

            if (!$this->matchesExpected(
                $files->fingerprint('lampiran_private', $candidate['target_path']),
                $expected
            )) {
                return ['success' => false, 'status' => 'fingerprint privat tidak sesuai'];
            }

            $cleanupStatus = $this->deletePublicSourceIfSafe(
                $id,
                $candidate['source_path'],
                $candidate['target_path'],
                $expected,
                $files
            );

            if ($cleanupStatus !== null) {
                return ['success' => false, 'status' => $cleanupStatus];
            }

            return [
                'success' => true,
                'status' => $candidate['already_private']
                    ? ($candidate['source_exists'] ? 'sudah privat; sumber publik dibersihkan' : 'sudah privat')
                    : 'berhasil dimigrasikan',
            ];
        } catch (Throwable $exception) {
            Log::error('Migrasi dokumen Anggaran gagal.', [
                'document_id' => $id,
                'exception' => get_class($exception),
            ]);

            return ['success' => false, 'status' => 'gagal (' . class_basename($exception) . ')'];
        }
    }

    private function inspectCandidate(int $id, array $expected, AnggaranFileStorage $files): array
    {
        if (!$this->validManifestEntry($expected)) {
            return ['success' => false, 'status' => 'manifest audit tidak valid'];
        }

        $record = DB::table('dokumen_anggaran')
            ->select(['id', 'akses', 'file_path'])
            ->where('id', $id)
            ->first();

        if (!$record) {
            return ['success' => false, 'status' => 'record tidak ditemukan'];
        }

        if ($record->akses !== 'login') {
            return ['success' => false, 'status' => 'akses bukan login'];
        }

        $currentPath = is_string($record->file_path) ? $record->file_path : '';

        try {
            $currentDisk = DokumenAnggaran::storageDiskNameForPath($currentPath);
        } catch (Throwable) {
            return ['success' => false, 'status' => 'path tidak sesuai resolver'];
        }

        if ($currentDisk === 'public') {
            $sourcePath = $currentPath;
            $alreadyPrivate = false;
        } elseif (
            $currentDisk === 'lampiran_private'
            && str_starts_with($currentPath, DokumenAnggaran::PRIVATE_PATH_PREFIX)
        ) {
            $sourcePath = substr($currentPath, strlen(DokumenAnggaran::PRIVATE_PATH_PREFIX));
            $alreadyPrivate = true;
        } else {
            return ['success' => false, 'status' => 'path tidak sesuai resolver'];
        }

        if (!hash_equals($expected['path_sha256'], hash('sha256', $sourcePath))) {
            return ['success' => false, 'status' => 'path berbeda dari audit'];
        }

        $targetPath = DokumenAnggaran::PRIVATE_PATH_PREFIX . $sourcePath;

        if (
            DokumenAnggaran::storageDiskNameForPath($targetPath) !== 'lampiran_private'
            || ($alreadyPrivate && $currentPath !== $targetPath)
        ) {
            return ['success' => false, 'status' => 'path privat tidak sesuai resolver'];
        }

        if (!$alreadyPrivate && $this->isReferencedByAnotherRecord($sourcePath, $id)) {
            return ['success' => false, 'status' => 'sumber publik dirujuk record lain'];
        }

        if (!$alreadyPrivate && $this->isReferencedByAnotherRecord($targetPath, $id)) {
            return ['success' => false, 'status' => 'tujuan privat dirujuk record lain'];
        }

        $currentDiskName = $alreadyPrivate ? 'lampiran_private' : 'public';
        $currentFilePath = $alreadyPrivate ? $targetPath : $sourcePath;

        if (!$files->exists($currentDiskName, $currentFilePath)) {
            return [
                'success' => false,
                'status' => $alreadyPrivate ? 'file privat tidak ditemukan' : 'file sumber tidak ditemukan',
            ];
        }

        if (!$this->matchesExpected($files->fingerprint($currentDiskName, $currentFilePath), $expected)) {
            return [
                'success' => false,
                'status' => $alreadyPrivate ? 'fingerprint privat berbeda dari audit' : 'fingerprint sumber berbeda dari audit',
            ];
        }

        $targetExists = $files->exists('lampiran_private', $targetPath);

        if ($targetExists && !$this->matchesExpected(
            $files->fingerprint('lampiran_private', $targetPath),
            $expected
        )) {
            return ['success' => false, 'status' => 'konflik fingerprint tujuan privat'];
        }

        if ($alreadyPrivate && !$targetExists) {
            return ['success' => false, 'status' => 'file privat yang dirujuk tidak ditemukan'];
        }

        $sourceExists = $files->exists('public', $sourcePath);

        if ($alreadyPrivate && $sourceExists) {
            if (!$this->matchesExpected($files->fingerprint('public', $sourcePath), $expected)) {
                return ['success' => false, 'status' => 'fingerprint sumber publik berbeda dari audit'];
            }

            if ($this->isReferencedByAnotherRecord($sourcePath, $id)) {
                return ['success' => false, 'status' => 'sumber publik dirujuk record lain; pembersihan ditunda'];
            }
        }

        return [
            'success' => true,
            'already_private' => $alreadyPrivate,
            'source_exists' => $sourceExists,
            'source_path' => $sourcePath,
            'target_path' => $targetPath,
            'target_exists' => $targetExists,
        ];
    }

    private function copyAndUpdateRecordPath(
        int $id,
        string $sourcePath,
        string $targetPath,
        array $expected,
        AnggaranFileStorage $files
    ): ?string
    {
        return DB::transaction(function () use ($id, $sourcePath, $targetPath, $expected, $files): ?string {
            $locked = DokumenAnggaran::query()->lockForUpdate()->find($id);

            if (!$locked || $locked->akses !== 'login' || $locked->file_path !== $sourcePath) {
                return 'record berubah sebelum update';
            }

            if ($locked->storageDiskName() !== 'public') {
                return 'disk sumber berubah sebelum update';
            }

            if ($this->isReferencedByAnotherRecord($targetPath, $id)) {
                return 'tujuan privat dirujuk record lain';
            }

            if (!$files->exists('public', $sourcePath)) {
                return 'file sumber tidak ditemukan';
            }

            if (!$this->matchesExpected($files->fingerprint('public', $sourcePath), $expected)) {
                return 'fingerprint sumber berbeda dari audit';
            }

            $targetExists = $files->exists('lampiran_private', $targetPath);

            if ($targetExists && !$this->matchesExpected(
                $files->fingerprint('lampiran_private', $targetPath),
                $expected
            )) {
                return 'konflik fingerprint tujuan privat';
            }

            if (!$targetExists) {
                $files->copyToPath('public', $sourcePath, 'lampiran_private', $targetPath);
            }

            if (
                !$this->matchesExpected($files->fingerprint('public', $sourcePath), $expected)
                || !$this->matchesExpected($files->fingerprint('lampiran_private', $targetPath), $expected)
            ) {
                return 'fingerprint berubah sebelum update';
            }

            $updated = DB::table('dokumen_anggaran')
                ->where('id', $id)
                ->where('akses', 'login')
                ->where('file_path', $sourcePath)
                ->update(['file_path' => $targetPath]);

            if ($updated !== 1) {
                return 'record berubah sebelum update';
            }

            $updatedRecord = DB::table('dokumen_anggaran')
                ->select(['id', 'akses', 'file_path'])
                ->where('id', $id)
                ->first();

            if (
                !$updatedRecord
                || $updatedRecord->akses !== 'login'
                || $updatedRecord->file_path !== $targetPath
                || DokumenAnggaran::storageDiskNameForPath((string) $updatedRecord->file_path) !== 'lampiran_private'
            ) {
                throw new \RuntimeException('Updated private record could not be verified.');
            }

            return null;
        }, 1);
    }

    private function deletePublicSourceIfSafe(
        int $id,
        string $sourcePath,
        string $targetPath,
        array $expected,
        AnggaranFileStorage $files
    ): ?string {
        return DB::transaction(function () use ($id, $sourcePath, $targetPath, $expected, $files): ?string {
            $current = DokumenAnggaran::query()->lockForUpdate()->find($id);

            if (
                !$current
                || $current->akses !== 'login'
                || $current->file_path !== $targetPath
                || $current->storageDiskName() !== 'lampiran_private'
            ) {
                return 'status database privat belum dapat dipastikan';
            }

            if (!$this->matchesExpected($files->fingerprint('lampiran_private', $targetPath), $expected)) {
                return 'fingerprint privat tidak sesuai';
            }

            if (!$files->exists('public', $sourcePath)) {
                return null;
            }

            if (!$this->matchesExpected($files->fingerprint('public', $sourcePath), $expected)) {
                return 'sumber publik berubah; pembersihan ditunda';
            }

            if ($this->isReferencedByAnotherRecord($sourcePath, $id)) {
                return 'sumber publik dirujuk record lain; pembersihan ditunda';
            }

            try {
                $files->delete('public', $sourcePath);
            } catch (Throwable $exception) {
                if ($files->exists('public', $sourcePath)) {
                    Log::warning('Pembersihan sumber publik Anggaran tertunda.', [
                        'document_id' => $id,
                        'exception' => get_class($exception),
                    ]);

                    return 'privat terverifikasi; pembersihan publik tertunda';
                }
            }

            return $files->exists('public', $sourcePath)
                ? 'privat terverifikasi; pembersihan publik tertunda'
                : null;
        }, 1);
    }

    private function isReferencedByAnotherRecord(string $path, int $id): bool
    {
        return DB::table('dokumen_anggaran')
            ->where('file_path', $path)
            ->where('id', '<>', $id)
            ->lockForUpdate()
            ->exists();
    }

    private function validManifestEntry(array $expected): bool
    {
        return isset($expected['path_sha256'], $expected['size'], $expected['sha256'])
            && is_string($expected['path_sha256'])
            && preg_match('/\A[a-f0-9]{64}\z/', $expected['path_sha256']) === 1
            && is_int($expected['size'])
            && $expected['size'] >= 0
            && is_string($expected['sha256'])
            && preg_match('/\A[a-f0-9]{64}\z/', $expected['sha256']) === 1;
    }

    private function matchesExpected(array $actual, array $expected): bool
    {
        return $actual['size'] === $expected['size']
            && hash_equals($expected['sha256'], $actual['sha256']);
    }
}
