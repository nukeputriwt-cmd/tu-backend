<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pengajuan;
use App\Models\PengajuanLampiran;
use App\Support\FormSurat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PengajuanController extends Controller
{
    private const MAKS_LAMPIRAN = 5;

    /** Daftar pengajuan milik pengguna yang login. */
    public function index(Request $request)
    {
        return Pengajuan::with('user')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->get()
            ->map->tampil(false)
            ->values();
    }

    /** Kirim pengajuan baru. */
    public function store(Request $request)
    {
        $data = $this->validasi($request, true);
        $user = $request->user();
        $filePrivatTersimpan = [];

        try {
            $pengajuan = DB::transaction(function () use ($data, $request, $user, &$filePrivatTersimpan) {
                $p = Pengajuan::create([
                    'user_id' => $user->id,
                    'jenis' => $data['jenis'],
                    'perihal' => trim($data['perihal']),
                    'tanggal_dibutuhkan' => $data['tanggal'],
                    'keterangan' => $data['keterangan'] ?? null,
                    'data' => $data['data'] ?? null,
                ]);

                $p->update(['nomor' => sprintf('TU-%s-%05d', now()->format('Y'), $p->id)]);
                $this->simpanLampiran($p, $request->file('lampiran', []), $filePrivatTersimpan);
                $p->catat('Pengajuan terkirim', 'Menunggu', $user->name);

                return $p;
            });
        } catch (\Throwable $e) {
            $this->hapusFilePrivatGagal($filePrivatTersimpan);
            throw $e;
        }

        return response()->json($pengajuan->fresh(['user', 'riwayat', 'lampiran'])->tampil(), 201);
    }

    /** Detail pengajuan (pemiliknya atau petugas TU). */
    public function show(Request $request, Pengajuan $pengajuan)
    {
        $this->izinkan($request, $pengajuan);

        return response()->json($pengajuan->load(['user', 'riwayat', 'lampiran'])->tampil());
    }

    /** Pemohon memperbaiki isian lalu mengirim ulang. */
    public function kirimUlang(Request $request, Pengajuan $pengajuan)
    {
        abort_unless($pengajuan->user_id === $request->user()->id, 403, 'Anda tidak memiliki akses.');

        if ($pengajuan->status !== 'Perlu Perbaikan') {
            return response()->json(['message' => 'Pengajuan ini tidak sedang menunggu perbaikan.'], 422);
        }

        $data = $this->validasi($request, false);

        $tetap = array_map('intval', $data['lampiran_tetap'] ?? []);
        $baru = $request->file('lampiran', []);
        $adaTetap = $pengajuan->lampiran->filter(fn ($l) => in_array($l->id, $tetap, true));
        $jumlah = $adaTetap->count() + count($baru);

        if ($jumlah > self::MAKS_LAMPIRAN) {
            return response()->json(['message' => 'Maksimal ' . self::MAKS_LAMPIRAN . ' lampiran.'], 422);
        }

if (FormSurat::wajibLampiran($request->user()->role, $data['jenis']) && $jumlah < 1) {
    return response()->json(['message' => 'Jenis surat ini wajib melampirkan dokumen pendukung.'], 422);
}

        $hapusLampiran = [];
        $filePrivatTersimpan = [];

        try {
            DB::transaction(function () use ($pengajuan, $data, $request, $tetap, $baru, &$hapusLampiran, &$filePrivatTersimpan) {
                $pengajuan->update([
                    'jenis' => $data['jenis'],
                    'perihal' => trim($data['perihal']),
                    'tanggal_dibutuhkan' => $data['tanggal'],
                    'keterangan' => $data['keterangan'] ?? null,
                    'data' => $data['data'] ?? null,
                    'status' => 'Menunggu',
                    'catatan_field' => null,
                    'revisi' => $pengajuan->revisi + 1,
                ]);

                foreach ($pengajuan->lampiran as $l) {
                    if (!in_array($l->id, $tetap, true)) {
                        $hapusLampiran[] = $l;
                        $l->delete();
                    }
                }

                $this->simpanLampiran($pengajuan, $baru, $filePrivatTersimpan);
                $pengajuan->catat('Dikirim ulang', 'Menunggu', $request->user()->name);
            });
        } catch (\Throwable $e) {
            $this->hapusFilePrivatGagal($filePrivatTersimpan);
            throw $e;
        }

        foreach ($hapusLampiran as $lampiran) {
            Storage::disk($lampiran->storageDiskName())->delete($lampiran->path);
        }

        return response()->json($pengajuan->fresh(['user', 'riwayat', 'lampiran'])->tampil());
    }

    /** Buka file lampiran (hanya pemilik pengajuan atau petugas TU berizin). */
    public function lampiran(Request $request, PengajuanLampiran $lampiran)
    {
        $this->izinkan($request, $lampiran->pengajuan);

        abort_if($lampiran->dihapus_pada, 410, 'Lampiran sudah dihapus sesuai kebijakan retensi.');

        try {
            $disk = Storage::disk($lampiran->storageDiskName());
            $fileTersedia = $disk->exists($lampiran->path);
        } catch (\Throwable $exception) {
            $this->logLampiranFailure($exception);

            return response()->json(['message' => 'File tidak dapat dibuka.'], 500);
        }

        abort_unless($fileTersedia, 404, 'File tidak ditemukan.');

        if ($lampiran->terenkripsi) {
            try {
                $isi = Crypt::decryptString($disk->get($lampiran->path));
            } catch (\Throwable $exception) {
                $this->logLampiranFailure($exception);

                return response()->json(['message' => 'File tidak dapat dibuka.'], 500);
            }

            return response($isi, 200, [
                'Content-Type' => $lampiran->mime ?: 'application/octet-stream',
                'Content-Disposition' => 'inline; filename="lampiran-' . $lampiran->id . '"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $stream = null;

        try {
            $response = $disk->response($lampiran->path, $lampiran->nama_asli);
            if (!$response instanceof StreamedResponse) {
                throw new \RuntimeException('Respons file bukan streamed response.');
            }

            $stream = $disk->readStream($lampiran->path);
            if (!is_resource($stream)) {
                throw new \RuntimeException('Stream file tidak dapat dibuka.');
            }

            $response->setCallback(function () use ($stream): void {
                try {
                    while (true) {
                        $chunk = @fread($stream, 64 * 1024);

                        if ($chunk === false) {
                            throw new \RuntimeException('Pembacaan stream file gagal.');
                        }

                        if ($chunk === '') {
                            if (@feof($stream)) {
                                break;
                            }

                            throw new \RuntimeException('Stream file berhenti sebelum EOF.');
                        }

                        echo $chunk;
                    }
                } catch (\Throwable $exception) {
                    $this->logLampiranFailure($exception);
                } finally {
                    if (is_resource($stream)) {
                        @fclose($stream);
                    }
                }
            });

            return $response;
        } catch (\Throwable $exception) {
            if (is_resource($stream)) {
                @fclose($stream);
            }

            $this->logLampiranFailure($exception);

            return response()->json(['message' => 'File tidak dapat dibuka.'], 500);
        }
    }

    private function logLampiranFailure(\Throwable $exception): void
    {
        Log::warning('lampiran.response_failed', [
            'exception' => class_basename($exception),
        ]);
    }

/** Guru/tendik dan siswa: form khusus per jenis surat. */
private function validasi(Request $request, bool $baru): array
{
    $role = $request->user()->role;

    if (FormSurat::adaForm($role)) {
        $jenis = $request->validate([
            'jenis' => ['required', Rule::in(FormSurat::JENIS[$role])],
        ])['jenis'];

        $aturan = $this->aturan($baru);
        unset($aturan['jenis'], $aturan['perihal'], $aturan['tanggal'], $aturan['keterangan']);

        if ($baru && FormSurat::wajibLampiran($role, $jenis)) {
            $aturan['lampiran'] = 'required|array|min:1|max:' . self::MAKS_LAMPIRAN;
        }

        $valid = $request->validate($aturan + FormSurat::aturan($role, $jenis));

        return FormSurat::olah($role, $jenis, $valid);
    }

    return $request->validate($this->aturan($baru));
}

    private function aturan(bool $baru): array
    {
        $aturan = [
            'jenis' => 'required|string|max:100',
            'perihal' => 'required|string|min:5|max:255',
            'tanggal' => 'required|date',
            'keterangan' => 'nullable|string|max:2000',
            'lampiran' => 'nullable|array|max:' . self::MAKS_LAMPIRAN,
            'lampiran.*' => 'file|mimes:pdf,jpg,jpeg,png|max:2048',
        ];

        if (!$baru) {
            $aturan['lampiran_tetap'] = 'nullable|array';
            $aturan['lampiran_tetap.*'] = 'integer';
        }

        return $aturan;
    }

    private function izinkan(Request $request, Pengajuan $pengajuan): void
    {
        $u = $request->user();

        abort_unless($u->punyaIzin('pengajuan') || $pengajuan->user_id === $u->id, 403, 'Anda tidak memiliki akses.');
    }

    private function simpanLampiran(Pengajuan $p, array $files, array &$filePrivatTersimpan): void
    {
        foreach ($files as $f) {
            $path = $f->store(PengajuanLampiran::PRIVATE_PATH_PREFIX . "pengajuan/{$p->id}", 'lampiran_private');
            if (!is_string($path) || trim($path) === '') {
                throw new \RuntimeException('Gagal menyimpan file lampiran.');
            }

            $filePrivatTersimpan[] = $path;
            if (!str_starts_with($path, PengajuanLampiran::PRIVATE_PATH_PREFIX)) {
                throw new \RuntimeException('Path file lampiran privat tidak valid.');
            }

            $p->lampiran()->create([
                'nama_asli' => $f->getClientOriginalName(),
                'path' => $path,
                'ukuran' => $f->getSize(),
            ]);
        }
    }

    private function hapusFilePrivatGagal(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if (!Storage::disk('lampiran_private')->delete($path)) {
                    Log::error('Gagal membersihkan file lampiran privat setelah transaksi gagal.', [
                        'path' => $path,
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Gagal membersihkan file lampiran privat setelah transaksi gagal.', [
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}