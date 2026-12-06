<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AsetDokumen;
use App\Models\AsetFileOperation;
use App\Models\AuditLog;
use App\Support\AsetFileOperationRecovery;
use App\Support\AsetFileStorage;
use App\Support\ProfilSekolah;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class AdminAsetController extends Controller
{
    /* ---------- Info sekolah ---------- */

    public function updateProfil(Request $request)
    {
        $data = $request->validate([
            'nama' => ['required', 'string', 'max:150'],
            'npsn' => ['required', 'regex:/^\d{8}$/'],
            'status' => ['required', Rule::in(['Negeri', 'Swasta'])],
            'jenjang' => ['required', 'string', 'max:100'],
            'pendirian_mulai' => ['nullable', 'string', 'max:100'],
            'pendirian_sk_nomor' => ['nullable', 'string', 'max:100'],
            'pendirian_sk_tanggal' => ['nullable', 'string', 'max:100'],
            'akreditasi_peringkat' => ['nullable', Rule::in(['A', 'B', 'C', 'Belum terakreditasi'])],
            'akreditasi_sk_nomor' => ['nullable', 'string', 'max:100'],
            'akreditasi_tahun' => ['nullable', 'digits:4'],
            'akreditasi_berlaku_sampai' => ['nullable', 'string', 'max:100'],
            'akreditasi_lembaga' => ['nullable', 'string', 'max:150'],
            'lokasi_alamat' => ['required', 'string', 'max:300'],
            'lokasi_peta' => ['required', 'string', 'max:1000', function ($atribut, $nilai, $gagal) {
                // Boleh teks pencarian, atau alamat "Sematkan peta" dari Google Maps. Alamat lain ditolak.
                if (preg_match('#^https?://#i', $nilai) && !preg_match('#^https://www\.google\.com/maps/embed\?#', $nilai)) {
                    $gagal('Isi nama tempat/alamat, atau tempel alamat dari Google Maps > Bagikan > Sematkan peta (diawali https://www.google.com/maps/embed).');
                }
            }],
            'sumber_label' => ['nullable', 'string', 'max:100'],
            'sumber_url' => ['nullable', 'url:https', 'max:300'],
        ], [
            'npsn.regex' => 'NPSN harus 8 digit angka.',
            'akreditasi_tahun.digits' => 'Tahun harus 4 digit.',
            'sumber_url.url' => 'Tautan harus diawali https://',
        ]);

        $hasil = ProfilSekolah::simpan($data);
        AuditLog::catat('aset_profil_ubah', 'Ubah informasi sekolah (halaman Aset).');

        return response()->json($hasil);
    }

    /* ---------- Dokumen ---------- */

    public function dokumen()
    {
        return response()->json(
            AsetDokumen::urut()->get()->map(fn ($d) => $d->tampil(true))->values()
        );
    }

    public function store(
        Request $request,
        AsetFileStorage $files,
        AsetFileOperationRecovery $recovery
    ) {
        $data = $this->validasi($request, true);
        $file = $request->file('file');
        $fingerprint = $files->inspectUploaded($file);
        $target = $files->reservePath();
        $operation = AsetFileOperation::create([
            'operation' => AsetFileOperation::OPERATION_UPLOAD,
            'status' => AsetFileOperation::STATUS_PENDING,
            'target_path' => $target,
            'target_sha256' => $fingerprint['sha256'],
            'target_size' => $fingerprint['size'],
        ]);

        try {
            $files->storeUploaded($file, $target, $fingerprint);
            $fileData = $this->metadataFile($file, $fingerprint);

            $document = DB::transaction(function () use ($data, $fileData, $target, $operation) {
                $created = AsetDokumen::create(
                    $this->isi($data) + ['file_path' => $target] + $fileData
                );

                if (!$operation->forceFill(['document_id' => $created->id])->save()) {
                    throw new RuntimeException('Aset file operation journal could not be updated.');
                }

                return $created;
            });

            $document = AsetDokumen::query()->findOrFail($document->id);

            if ($document->file_path !== $target || !$files->matches($target, $fingerprint)) {
                throw new RuntimeException('Aset upload verification failed.');
            }

            $completed = $recovery->recover($operation->fresh(), $files);

            if (!$files->matches($target, $fingerprint)) {
                throw new RuntimeException('Aset upload changed during recovery.');
            }

            AuditLog::catat(
                'aset_dokumen_tambah',
                "Tambah dokumen aset: {$document->judul}",
                null,
                'aset_dokumen',
                $document->id
            );

            return response()->json($this->documentPayload($document, !$completed), 201);
        } catch (Throwable $exception) {
            $document = $this->recoverAfterFailure($operation, $recovery, $files, $exception);

            if ($this->documentMatchesTarget($document, $target, $fingerprint, $files)) {
                AuditLog::catat(
                    'aset_dokumen_tambah',
                    "Tambah dokumen aset: {$document->judul}",
                    null,
                    'aset_dokumen',
                    $document->id
                );

                return response()->json($this->documentPayload($document, true), 201);
            }

            $completed = $this->operationStatus($operation) === AsetFileOperation::STATUS_COMPLETED;

            return response()->json([
                'message' => $completed
                    ? 'Dokumen tidak dapat disimpan.'
                    : 'Dokumen tidak dapat disimpan; pemulihan file masih tertunda.',
            ], $completed ? 500 : 503);
        }
    }

    /** Ubah isian dan/atau ganti file. Peran selalu ditimpa sesuai kiriman formulir. */
    public function update(
        Request $request,
        AsetDokumen $dokumen,
        AsetFileStorage $files,
        AsetFileOperationRecovery $recovery
    ) {
        $data = $this->validasi($request, false);
        $isi = $this->isi($data);

        if (!$request->hasFile('file')) {
            $documentId = $dokumen->id;
            DB::transaction(function () use ($documentId, $isi): void {
                $locked = AsetDokumen::query()->lockForUpdate()->findOrFail($documentId);
                $locked->fill($isi);

                if (!$locked->save()) {
                    throw new RuntimeException('Aset metadata could not be updated.');
                }
            });

            $document = AsetDokumen::query()->findOrFail($documentId);
            AuditLog::catat(
                'aset_dokumen_ubah',
                "Ubah dokumen aset: {$document->judul}",
                null,
                'aset_dokumen',
                $document->id
            );

            return response()->json($document->tampil(true));
        }

        $file = $request->file('file');
        $fingerprint = $files->inspectUploaded($file);
        $target = $files->reservePath();
        $source = $dokumen->file_path;
        $sourceFingerprint = $files->fingerprint($source);
        $operation = AsetFileOperation::create([
            'operation' => AsetFileOperation::OPERATION_REPLACE,
            'status' => AsetFileOperation::STATUS_PENDING,
            'document_id' => $dokumen->id,
            'source_path' => $source,
            'target_path' => $target,
            'source_sha256' => $sourceFingerprint['sha256'] ?? null,
            'source_size' => $sourceFingerprint['size'] ?? null,
            'target_sha256' => $fingerprint['sha256'],
            'target_size' => $fingerprint['size'],
            'document_snapshot' => [
                'judul' => $dokumen->judul,
                'kategori' => $dokumen->kategori,
                'nomor' => $dokumen->nomor,
                'keterangan' => $dokumen->keterangan,
                'file_path' => $source,
                'file_nama' => $dokumen->file_nama,
                'file_mime' => $dokumen->file_mime,
                'file_ukuran' => $dokumen->file_ukuran,
                'peran' => $dokumen->peran,
            ],
        ]);

        try {
            $files->storeUploaded($file, $target, $fingerprint);
            $fileData = $this->metadataFile($file, $fingerprint);

            DB::transaction(function () use ($dokumen, $source, $target, $isi, $fileData): void {
                $locked = AsetDokumen::query()->lockForUpdate()->findOrFail($dokumen->id);

                if ($locked->file_path !== $source) {
                    throw new RuntimeException('Aset document changed during replacement.');
                }

                $locked->fill($isi + ['file_path' => $target] + $fileData);

                if (!$locked->save()) {
                    throw new RuntimeException('Aset document replacement could not be saved.');
                }
            });

            $document = AsetDokumen::query()->findOrFail($dokumen->id);

            if ($document->file_path !== $target || !$files->matches($target, $fingerprint)) {
                throw new RuntimeException('Aset replacement verification failed.');
            }

            $completed = $recovery->recover($operation->fresh(), $files);

            if (!$files->matches($target, $fingerprint)) {
                throw new RuntimeException('Aset replacement changed during recovery.');
            }

            AuditLog::catat(
                'aset_dokumen_ubah',
                "Ubah dokumen aset: {$document->judul}",
                null,
                'aset_dokumen',
                $document->id
            );

            return response()->json($this->documentPayload($document, !$completed));
        } catch (Throwable $exception) {
            $document = $this->recoverAfterFailure($operation, $recovery, $files, $exception);

            if ($this->documentMatchesTarget($document, $target, $fingerprint, $files)) {
                AuditLog::catat(
                    'aset_dokumen_ubah',
                    "Ubah dokumen aset: {$document->judul}",
                    null,
                    'aset_dokumen',
                    $document->id
                );

                return response()->json($this->documentPayload($document, true));
            }

            $pending = $this->operationStatus($operation) !== AsetFileOperation::STATUS_COMPLETED;

            return response()->json([
                'message' => $pending
                    ? 'Perubahan dokumen belum selesai; pemulihan file masih tertunda.'
                    : 'File dokumen tidak dapat diproses.',
            ], $pending ? 503 : 500);
        }
    }

    public function destroy(
        AsetDokumen $dokumen,
        AsetFileStorage $files,
        AsetFileOperationRecovery $recovery
    ) {
        try {
            $source = $dokumen->file_path;
            $sourceFingerprint = $files->fingerprint($source);
            $backup = $sourceFingerprint === null ? null : $files->reservePath();
        } catch (Throwable $exception) {
            Log::warning('Aset document could not be prepared for deletion.', [
                'document_id' => $dokumen->id,
                'exception' => $exception::class,
            ]);

            return response()->json([
                'message' => 'File dokumen tidak dapat diverifikasi; penghapusan belum dilakukan.',
            ], 503);
        }

        try {
            $operation = AsetFileOperation::create([
                'operation' => AsetFileOperation::OPERATION_DELETE,
                'status' => AsetFileOperation::STATUS_PENDING,
                'document_id' => $dokumen->id,
                'source_path' => $source,
                'target_path' => $backup,
                'source_sha256' => $sourceFingerprint['sha256'] ?? null,
                'source_size' => $sourceFingerprint['size'] ?? null,
                'target_sha256' => $sourceFingerprint['sha256'] ?? null,
                'target_size' => $sourceFingerprint['size'] ?? null,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Aset document deletion journal could not be created.', [
                'document_id' => $dokumen->id,
                'exception' => $exception::class,
            ]);

            return response()->json([
                'message' => 'Penghapusan belum dimulai karena jurnal pemulihan tidak tersedia.',
            ], 503);
        }

        try {
            $completed = $recovery->recover($operation, $files);
            $remaining = AsetDokumen::query()->find($dokumen->id);

            if ($completed && !$remaining) {
                AuditLog::catat(
                    'aset_dokumen_hapus',
                    "Hapus dokumen aset: {$dokumen->judul}",
                    null,
                    'aset_dokumen',
                    $dokumen->id
                );

                return response()->json(['message' => 'Dokumen dihapus.']);
            }

            if (!$remaining) {
                AuditLog::catat(
                    'aset_dokumen_hapus',
                    "Hapus dokumen aset: {$dokumen->judul}",
                    null,
                    'aset_dokumen',
                    $dokumen->id
                );

                return response()->json([
                    'message' => 'Dokumen dihapus; pembersihan file masih tertunda.',
                    'cleanup_pending' => true,
                ], 202);
            }

            $fileVerified = false;

            try {
                if ($remaining->file_path === $source || $remaining->file_path === $backup) {
                    $fileVerified = $files->matches($remaining->file_path, $sourceFingerprint);
                }
            } catch (Throwable $exception) {
                Log::warning('Aset document file status could not be verified.', [
                    'document_id' => $dokumen->id,
                    'exception' => $exception::class,
                ]);
            }

            return response()->json([
                'message' => $fileVerified
                    ? 'Penghapusan belum selesai; dokumen tetap tersedia.'
                    : 'Penghapusan belum selesai; keberadaan file belum dapat dipastikan.',
                'cleanup_pending' => true,
            ], 503);
        } catch (Throwable $exception) {
            Log::warning('Aset document deletion remains pending.', [
                'document_id' => $dokumen->id,
                'exception' => $exception::class,
            ]);

            return response()->json([
                'message' => 'Penghapusan belum selesai; status file sedang menunggu pemulihan.',
                'cleanup_pending' => true,
            ], 503);
        }
    }

    /* ---------- Bantuan ---------- */

    private function validasi(Request $request, bool $baru): array
    {
        return $request->validate([
            'judul' => ['required', 'string', 'max:150'],
            'kategori' => ['nullable', 'string', 'max:60'],
            'nomor' => ['nullable', 'string', 'max:100'],
            'keterangan' => ['nullable', 'string', 'max:255'],
            'peran' => ['nullable', 'array'],
            'peran.*' => ['string', Rule::in(AsetDokumen::PERAN)],
            'file' => [$baru ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [
            'judul.required' => 'Judul wajib diisi.',
            'file.required' => 'File wajib dipilih.',
            'file.mimes' => 'File harus berformat PDF, JPG, atau PNG.',
            'file.max' => 'Ukuran file maksimal 10 MB.',
            'file.uploaded' => 'File gagal diunggah. Ukuran mungkin melebihi batas server.',
            'peran.*.in' => 'Peran tidak dikenal.',
        ]);
    }

    private function isi(array $data): array
    {
        return [
            'judul' => trim($data['judul']),
            'kategori' => $data['kategori'] ?? null,
            'nomor' => $data['nomor'] ?? null,
            'keterangan' => $data['keterangan'] ?? null,
            'peran' => array_values(array_unique($data['peran'] ?? [])),
        ];
    }

    /**
     * @param array{size: int, sha256: string, mime: string} $fingerprint
     * @return array{file_nama: string, file_mime: string, file_ukuran: int}
     */
    private function metadataFile(UploadedFile $f, array $fingerprint): array
    {
        $nama = preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '', $f->getClientOriginalName()) ?? '';

        return [
            'file_nama' => Str::limit(trim($nama) ?: 'dokumen', 150, ''),
            'file_mime' => $fingerprint['mime'],
            'file_ukuran' => $fingerprint['size'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function documentPayload(AsetDokumen $document, bool $cleanupPending): array
    {
        $payload = $document->tampil(true);

        if ($cleanupPending) {
            $payload['cleanup_pending'] = true;
        }

        return $payload;
    }

    private function recoverAfterFailure(
        AsetFileOperation $operation,
        AsetFileOperationRecovery $recovery,
        AsetFileStorage $files,
        Throwable $exception
    ): ?AsetDokumen {
        Log::warning('Aset file operation failed.', [
            'operation_id' => $operation->id,
            'operation' => $operation->operation,
            'exception' => $exception::class,
        ]);

        try {
            $currentOperation = AsetFileOperation::query()->find($operation->id);

            if ($currentOperation && $currentOperation->status !== AsetFileOperation::STATUS_COMPLETED) {
                $recovery->recover($currentOperation, $files);
            }

            $documentId = $currentOperation?->document_id;

            return $documentId ? AsetDokumen::query()->find($documentId) : null;
        } catch (Throwable $recoveryException) {
            Log::warning('Aset file operation recovery remains pending.', [
                'operation_id' => $operation->id,
                'exception' => $recoveryException::class,
            ]);

            return null;
        }
    }

    private function operationStatus(AsetFileOperation $operation): ?string
    {
        try {
            return $operation->fresh()?->status;
        } catch (Throwable $exception) {
            Log::warning('Aset file operation status could not be confirmed.', [
                'operation_id' => $operation->id,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    /**
     * @param array{size: int, sha256: string} $fingerprint
     */
    private function documentMatchesTarget(
        ?AsetDokumen $document,
        string $target,
        array $fingerprint,
        AsetFileStorage $files
    ): bool {
        if (!$document || $document->file_path !== $target) {
            return false;
        }

        try {
            return $files->matches($target, $fingerprint);
        } catch (Throwable $exception) {
            Log::warning('Aset file verification remains pending.', [
                'document_id' => $document->id,
                'exception' => $exception::class,
            ]);

            return false;
        }
    }
}