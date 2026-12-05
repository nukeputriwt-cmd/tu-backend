<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DokumenAnggaran;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

class AnggaranController extends Controller
{
    /** Pengunjung biasa hanya melihat dokumen publik. Akun yang login melihat semuanya. */
    public function index(Request $request)
    {
        $masuk = $this->masuk($request);
        $kategori = $request->query('kategori') === 'laporan' ? 'laporan' : 'regulasi';

        $q = DokumenAnggaran::where('kategori', $kategori);
        $tersembunyi = 0;

        if (!$masuk) {
            $tersembunyi = (clone $q)->where('akses', 'login')->count();
            $q->where('akses', 'publik');
        }

        $data = $q->orderByDesc('tahun')->orderBy('periode')->orderByDesc('id')->get()->map(fn ($d) => [
            'id' => $d->id,
            'kategori' => $d->kategori,
            'judul' => $d->judul,
            'nomor' => $d->nomor,
            'sumber_dana' => $d->sumber_dana,
            'penerbit' => $d->penerbit,
            'tahun' => $d->tahun,
            'periode' => $d->periode,
            'akses' => $d->akses,
            'file' => $d->file_path ? "/anggaran/{$d->id}/berkas" : null,
        ]);

        return response()->json(['data' => $data, 'tersembunyi' => $tersembunyi]);
    }

    /** Buka PDF. Dokumen khusus login ditolak untuk pengunjung biasa. */
    public function berkas(Request $request, DokumenAnggaran $dok)
    {
        if ($dok->akses === 'login' && !$this->masuk($request)) {
            abort(403, 'Dokumen ini khusus akun yang sudah masuk.');
        }

        try {
            $diskName = $dok->storageDiskName();
        } catch (InvalidArgumentException $exception) {
            abort(404, 'File tidak ditemukan.');
        }

        try {
            $disk = Storage::disk($diskName);
            $exists = $dok->file_path && $disk->exists($dok->file_path);
        } catch (Throwable $exception) {
            Log::error('Anggaran file lookup failed.', [
                'document_id' => $dok->id,
                'exception' => get_class($exception),
            ]);

            return response()->json(['message' => 'File tidak dapat dibuka.'], 500);
        }

        abort_unless($exists, 404, 'File tidak ditemukan.');

        $stream = null;

        try {
            $mimeType = $disk->mimeType($dok->file_path);
            $size = $disk->size($dok->file_path);
            $stream = $disk->readStream($dok->file_path);

            if (!is_string($mimeType) || !is_int($size) || !is_resource($stream)) {
                throw new RuntimeException('File metadata or stream is unavailable.');
            }

            $filename = (Str::slug($dok->judul) ?: 'dokumen') . '.pdf';
            $disposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $filename);

            $response = response()->stream(function () use ($stream, $size, $dok): void {
                try {
                    $sent = fpassthru($stream);

                    if ($sent === false || $sent !== $size) {
                        Log::error('Anggaran file stream was incomplete.', [
                            'document_id' => $dok->id,
                        ]);
                    }
                } catch (Throwable $exception) {
                    Log::error('Anggaran file stream failed.', [
                        'document_id' => $dok->id,
                        'exception' => get_class($exception),
                    ]);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }, 200, [
                'Content-Type' => $mimeType,
                'Content-Length' => $size,
                'Content-Disposition' => $disposition,
            ]);

            $stream = null;

            return $response;
        } catch (Throwable $exception) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            Log::error('Anggaran file response failed.', [
                'document_id' => $dok->id,
                'exception' => get_class($exception),
            ]);

            return response()->json(['message' => 'File tidak dapat dibuka.'], 500);
        }
    }

    private function masuk(Request $request): bool
    {
        $u = $request->user('sanctum');

        return $u && $u->is_active;
    }
}