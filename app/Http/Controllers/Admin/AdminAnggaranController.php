<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DokumenAnggaran;
use App\Support\AnggaranFileStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AdminAnggaranController extends Controller
{
    public function store(Request $request, AnggaranFileStorage $files)
    {
        $data = $this->validasi($request);
        $newPath = null;
        $diskName = $files->diskForAccess($data['akses']);

        try {
            if ($request->hasFile('file')) {
                $newPath = $files->storeUploaded($request->file('file'), $data['akses']);
                $data['file_path'] = $newPath;
            }

            $dok = DB::transaction(fn () => DokumenAnggaran::create($data));
        } catch (Throwable $exception) {
            if (is_string($newPath)) {
                $this->hapusJikaTidakDireferensikan($files, $diskName, $newPath);
            }

            return $this->gagalMemprosesFile('store', null, $exception);
        }

        AuditLog::catat('anggaran_tambah', "Tambah dokumen anggaran: {$dok->judul}.", null, 'anggaran', $dok->id);

        return response()->json(['id' => $dok->id], 201);
    }

    public function update(Request $request, DokumenAnggaran $dok, AnggaranFileStorage $files)
    {
        $data = $this->validasi($request);
        $oldPath = $dok->file_path;
        $oldDiskName = null;
        $targetDiskName = $files->diskForAccess($data['akses']);
        $hasUpload = $request->hasFile('file');
        $accessChanged = $data['akses'] !== $dok->akses;
        $moveExistingFile = false;
        $pathChanged = false;
        $newPath = $oldPath;
        $backupPath = null;
        $publicSourceExisted = false;

        try {
            $oldDiskName = $dok->storageDiskName();
            $moveExistingFile = !$hasUpload
                && $oldPath
                && $accessChanged
                && $oldDiskName !== $targetDiskName;

            if ($hasUpload) {
                $newPath = $files->storeUploaded($request->file('file'), $data['akses']);
            } elseif ($moveExistingFile) {
                $newPath = $files->copyToDisk($oldDiskName, $oldPath, $targetDiskName);
            }

            $pathChanged = $newPath !== $oldPath;
            $publicSourceExisted = $oldPath
                && $pathChanged
                && $oldDiskName === 'public'
                && $files->exists('public', $oldPath);

            if ($publicSourceExisted) {
                if ($this->direferensikanDokumenLain($oldPath, $dok->id)) {
                    throw new RuntimeException('The source file is shared by another document.');
                }

                if ($moveExistingFile && $targetDiskName === 'lampiran_private') {
                    $backupPath = $newPath;
                } else {
                    $backupPath = $files->copyToDisk('public', $oldPath, 'lampiran_private');
                }
            }

            if ($pathChanged) {
                $data['file_path'] = $newPath;
            }

            DB::transaction(function () use (
                $dok,
                $oldPath,
                $oldDiskName,
                $pathChanged,
                $publicSourceExisted,
                $data,
                $files
            ): void {
                $locked = DokumenAnggaran::query()->lockForUpdate()->findOrFail($dok->id);

                if ($locked->file_path !== $oldPath || $locked->akses !== $dok->akses) {
                    throw new RuntimeException('Document changed during file operation.');
                }

                if ($pathChanged && $publicSourceExisted && $oldDiskName === 'public') {
                    if ($this->direferensikanDokumenLain($oldPath, $dok->id)) {
                        throw new RuntimeException('The source file is shared by another document.');
                    }

                    $files->delete('public', $oldPath);
                }

                if (!$locked->update($data)) {
                    throw new RuntimeException('Document update failed.');
                }
            });
        } catch (Throwable $exception) {
            $recordStateKnown = false;
            $recordUsesNewPath = false;
            $publicStateSafe = false;

            try {
                DB::transaction(function () use (
                    $dok,
                    $oldPath,
                    $oldDiskName,
                    $newPath,
                    $targetDiskName,
                    $publicSourceExisted,
                    $backupPath,
                    $files,
                    &$recordStateKnown,
                    &$recordUsesNewPath,
                    &$publicStateSafe
                ): void {
                    $currentRecord = $this->dokumenAktual($dok->id);
                    $currentPath = $currentRecord ? $currentRecord->file_path : null;
                    $currentDiskName = $currentRecord ? $currentRecord->storageDiskName() : null;
                    $recordUsesNewPath = $currentRecord !== null
                        && $currentPath === $newPath
                        && $currentDiskName === $targetDiskName;
                    $recordStillUsesOldPath = $currentRecord !== null
                        && $currentPath === $oldPath
                        && $currentDiskName === $oldDiskName;
                    $recordStateKnown = true;
                    $publicStateSafe = !$publicSourceExisted || !is_string($backupPath);

                    if ($publicSourceExisted && is_string($backupPath)) {
                        $publicStateSafe = $this->recoverPublicSourceForUpdate(
                            $files,
                            $oldPath,
                            $backupPath,
                            $recordStillUsesOldPath
                        );
                    }
                });
            } catch (Throwable $stateException) {
                $recordStateKnown = false;
                $publicStateSafe = false;
                Log::warning('Anggaran update state could not be safely resolved.', [
                    'document_id' => $dok->id,
                    'exception' => get_class($stateException),
                ]);
            }

            if ($recordStateKnown && !$recordUsesNewPath && $publicStateSafe && is_string($newPath) && $newPath !== $oldPath) {
                $this->hapusJikaTidakDireferensikan($files, $targetDiskName, $newPath);
            }

            if (
                $recordStateKnown
                &&
                is_string($backupPath)
                && $backupPath !== $newPath
                && $publicStateSafe
            ) {
                $this->hapusJikaTidakDireferensikan($files, 'lampiran_private', $backupPath);
            }

            return $this->gagalMemprosesFile('update', $dok->id, $exception);
        }

        $cleanupFailed = false;

        try {
            $dok->refresh();

            if (
                $pathChanged
                && $oldPath
                && $oldDiskName === 'lampiran_private'
                && !$this->direferensikanDokumenLain($oldPath, $dok->id)
            ) {
                $files->delete($oldDiskName, $oldPath);
            }

            if (is_string($backupPath) && $backupPath !== $newPath) {
                $files->delete('lampiran_private', $backupPath);
            }
        } catch (Throwable $exception) {
            $cleanupFailed = true;
            Log::error('Anggaran post-update cleanup failed.', [
                'document_id' => $dok->id,
                'exception' => get_class($exception),
            ]);
        }

        AuditLog::catat('anggaran_ubah', "Ubah dokumen anggaran: {$dok->judul}.", null, 'anggaran', $dok->id);

        if ($cleanupFailed) {
            return response()->json([
                'message' => 'Dokumen tersimpan, tetapi pembersihan file lama tertunda. Hubungi administrator.',
            ], 500);
        }

        return response()->json(['id' => $dok->id]);
    }

    public function destroy(DokumenAnggaran $dok, AnggaranFileStorage $files)
    {
        $oldPath = $dok->file_path;
        $diskName = null;
        $backupPath = null;
        $sourceExisted = false;

        try {
            $diskName = $dok->storageDiskName();
            $sourceExisted = is_string($oldPath)
                && $oldPath !== ''
                && $files->exists($diskName, $oldPath)
                && !$this->direferensikanDokumenLain($oldPath, $dok->id);

            if ($sourceExisted) {
                $backupPath = $files->copyToDisk($diskName, $oldPath, 'lampiran_private');
            }

            DB::transaction(function () use (
                $dok,
                $oldPath,
                $diskName,
                $sourceExisted,
                $backupPath,
                $files
            ): void {
                $locked = DokumenAnggaran::query()->lockForUpdate()->findOrFail($dok->id);

                if ($locked->file_path !== $oldPath) {
                    throw new RuntimeException('Document changed during file operation.');
                }

                if (
                    $sourceExisted
                    && !$this->direferensikanDokumenLain($oldPath, $dok->id)
                    && $files->exists($diskName, $oldPath)
                ) {
                    if (
                        !is_string($backupPath)
                        || !$files->hasSameFingerprint(
                            $diskName,
                            $oldPath,
                            'lampiran_private',
                            $backupPath
                        )
                    ) {
                        throw new RuntimeException('Source file changed during deletion.');
                    }

                    $files->delete($diskName, $oldPath);
                }

                if (!$locked->delete()) {
                    throw new RuntimeException('Document deletion failed.');
                }
            });
        } catch (Throwable $exception) {
            $recordStateKnown = false;
            $sourceStateSafe = false;

            try {
                DB::transaction(function () use (
                    $dok,
                    $diskName,
                    $oldPath,
                    $sourceExisted,
                    $backupPath,
                    $files,
                    &$recordStateKnown,
                    &$sourceStateSafe
                ): void {
                    $currentRecord = $this->dokumenAktual($dok->id);
                    $recordStillUsesSource = $currentRecord !== null
                        && $currentRecord->file_path === $oldPath
                        && $currentRecord->storageDiskName() === $diskName;
                    $recordStateKnown = true;
                    $sourceStateSafe = !$sourceExisted;

                    if ($sourceExisted && is_string($backupPath)) {
                        $sourceStateSafe = $this->recoverDeletedSource(
                            $files,
                            $diskName,
                            $oldPath,
                            $backupPath,
                            $recordStillUsesSource
                        );
                    }
                });
            } catch (Throwable $stateException) {
                $recordStateKnown = false;
                $sourceStateSafe = false;
                Log::warning('Anggaran delete state could not be safely resolved.', [
                    'document_id' => $dok->id,
                    'exception' => get_class($stateException),
                ]);
            }

            if (is_string($backupPath) && $recordStateKnown && $sourceStateSafe) {
                $this->hapusJikaTidakDireferensikan($files, 'lampiran_private', $backupPath);
            }

            return $this->gagalMemprosesFile('destroy', $dok->id, $exception);
        }

        try {
            if (is_string($backupPath)) {
                $files->delete('lampiran_private', $backupPath);
            }
        } catch (Throwable $exception) {
            Log::error('Anggaran post-delete cleanup failed.', [
                'document_id' => $dok->id,
                'exception' => get_class($exception),
            ]);

            return response()->json([
                'message' => 'Dokumen dihapus, tetapi pembersihan file tertunda. Hubungi administrator.',
            ], 500);
        }

        AuditLog::catat('anggaran_hapus', "Hapus dokumen anggaran: {$dok->judul}.", null, 'anggaran', $dok->id);

        return response()->json(['message' => 'Dokumen dihapus.']);
    }

    private function dokumenAktual(int $documentId): ?DokumenAnggaran
    {
        return DokumenAnggaran::query()->lockForUpdate()->find($documentId);
    }

    private function recoverPublicSourceForUpdate(
        AnggaranFileStorage $files,
        string $sourcePath,
        string $backupPath,
        bool $recordStillUsesSource
    ): bool {
        $sourceExists = $files->exists('public', $sourcePath);

        if ($sourceExists && !$files->hasSameFingerprint(
            'public',
            $sourcePath,
            'lampiran_private',
            $backupPath
        )) {
            return false;
        }

        if ($recordStillUsesSource) {
            if ($sourceExists) {
                return true;
            }

            $files->copyToPath('lampiran_private', $backupPath, 'public', $sourcePath);

            return $files->exists('public', $sourcePath)
                && $files->hasSameFingerprint(
                    'public',
                    $sourcePath,
                    'lampiran_private',
                    $backupPath
                );
        }

        if (!$sourceExists) {
            return !$this->direferensikanPath($sourcePath);
        }

        if ($this->direferensikanPath($sourcePath)) {
            return true;
        }

        $files->delete('public', $sourcePath);

        return !$files->exists('public', $sourcePath);
    }

    private function recoverDeletedSource(
        AnggaranFileStorage $files,
        string $diskName,
        string $sourcePath,
        string $backupPath,
        bool $recordStillUsesSource
    ): bool {
        $sourceExists = $files->exists($diskName, $sourcePath);

        if ($recordStillUsesSource) {
            if (!$sourceExists) {
                $files->copyToPath('lampiran_private', $backupPath, $diskName, $sourcePath);
                $sourceExists = $files->exists($diskName, $sourcePath);
            }

            return $sourceExists
                && $files->hasSameFingerprint(
                    $diskName,
                    $sourcePath,
                    'lampiran_private',
                    $backupPath
                );
        }

        if (!$sourceExists) {
            return !$this->direferensikanPath($sourcePath);
        }

        if (!$files->hasSameFingerprint(
            $diskName,
            $sourcePath,
            'lampiran_private',
            $backupPath
        )) {
            return false;
        }

        if ($this->direferensikanPath($sourcePath)) {
            return true;
        }

        $files->delete($diskName, $sourcePath);

        return !$files->exists($diskName, $sourcePath);
    }

    private function direferensikanDokumenLain(string $path, int $documentId): bool
    {
        return DokumenAnggaran::query()
            ->where('file_path', $path)
            ->where('id', '!=', $documentId)
            ->exists();
    }

    private function direferensikanPath(string $path): bool
    {
        return DokumenAnggaran::query()->where('file_path', $path)->exists();
    }

    private function hapusJikaTidakDireferensikan(
        AnggaranFileStorage $files,
        string $diskName,
        string $path
    ): void {
        try {
            if (!$this->direferensikanPath($path)) {
                $files->delete($diskName, $path);
            }
        } catch (Throwable $exception) {
            Log::warning('Anggaran staged file cleanup failed.', [
                'disk' => $diskName,
                'exception' => get_class($exception),
            ]);
        }
    }

    private function gagalMemprosesFile(string $operation, ?int $documentId, Throwable $exception)
    {
        Log::error('Anggaran file operation failed.', [
            'operation' => $operation,
            'document_id' => $documentId,
            'exception' => get_class($exception),
        ]);

        return response()->json(['message' => 'File Anggaran tidak dapat diproses.'], 500);
    }

    private function validasi(Request $request): array
    {
        $data = $request->validate([
            'kategori' => 'required|in:regulasi,laporan',
            'judul' => 'required|string|max:255',
            'nomor' => 'nullable|string|max:100',
            'sumber_dana' => 'nullable|in:APBN,APBD,BOP,Lainnya',
            'penerbit' => 'nullable|string|max:150',
            'tahun' => 'required|integer|min:1990|max:2100',
            'periode' => 'required_if:kategori,laporan|nullable|in:TW1,TW2,TW3,TW4',
            'akses' => 'required|in:publik,login',
            'file' => 'nullable|file|mimes:pdf|max:10240',
        ]);

        unset($data['file']);

        if ($data['kategori'] === 'regulasi') {
            $data['periode'] = null;
        }

        return $data;
    }
}