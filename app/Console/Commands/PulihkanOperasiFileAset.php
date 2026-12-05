<?php

namespace App\Console\Commands;

use App\Models\AsetFileOperation;
use App\Support\AsetFileOperationRecovery;
use App\Support\AsetFileStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class PulihkanOperasiFileAset extends Command
{
    protected $signature = 'aset:file-recover
        {--dry-run : Periksa operasi tertunda tanpa mengubah file atau database}
        {--apply : Terapkan pemulihan operasi file Aset tertunda}';

    protected $description = 'Periksa atau pulihkan operasi file Aset yang tertunda.';

    public function handle(AsetFileOperationRecovery $recovery, AsetFileStorage $files): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && $this->option('dry-run')) {
            $this->error('Pilih hanya satu mode: --dry-run atau --apply.');

            return self::FAILURE;
        }

        $operations = AsetFileOperation::query()
            ->pending()
            ->orderBy('id')
            ->get();
        $reviewRequiredIds = AsetFileOperation::query()
            ->where('status', AsetFileOperation::STATUS_REVIEW_REQUIRED)
            ->orderBy('id')
            ->pluck('id');

        if (!$apply) {
            $this->info('Dry-run: '.$operations->count().' operasi tertunda diperiksa; tidak ada file atau database yang diubah.');
            if ($reviewRequiredIds->isNotEmpty()) {
                $this->warn($reviewRequiredIds->count().' operasi memerlukan peninjauan manual dan tidak akan diproses otomatis.');
                foreach ($reviewRequiredIds as $operationId) {
                    $this->line("Operasi {$operationId}: perlu peninjauan manual");
                }
            }

            $failed = false;

            foreach ($operations as $operation) {
                try {
                    $summary = $recovery->preview($operation, $files);
                } catch (Throwable $exception) {
                    Log::warning('Aset file recovery preview failed.', [
                        'operation_id' => $operation->id,
                        'operation' => $operation->operation,
                        'exception' => $exception::class,
                    ]);
                    $summary = 'status tidak dapat dipastikan';
                    $failed = true;
                }

                $this->line("Operasi {$operation->id}: {$summary}");
            }

            return $failed || $reviewRequiredIds->isNotEmpty() ? self::FAILURE : self::SUCCESS;
        }

        $failed = false;

        foreach ($operations as $operation) {
            try {
                $completed = $recovery->recover($operation, $files);
                $status = $operation->fresh()?->status;
            } catch (Throwable $exception) {
                Log::warning('Aset file recovery failed.', [
                    'operation_id' => $operation->id,
                    'operation' => $operation->operation,
                    'exception' => $exception::class,
                ]);
                $completed = false;
                $status = null;
            }

            if ($completed || $status !== AsetFileOperation::STATUS_REVIEW_REQUIRED) {
                $this->line("Operasi {$operation->id}: ".($completed ? 'selesai' : 'masih tertunda'));
            }
            $failed = $failed || !$completed;
        }

        $reviewRequiredIds = AsetFileOperation::query()
            ->where('status', AsetFileOperation::STATUS_REVIEW_REQUIRED)
            ->orderBy('id')
            ->pluck('id');

        if ($reviewRequiredIds->isNotEmpty()) {
            $this->warn($reviewRequiredIds->count().' operasi memerlukan peninjauan manual dan file tak terverifikasi dipertahankan.');
            foreach ($reviewRequiredIds as $operationId) {
                $this->line("Operasi {$operationId}: perlu peninjauan manual");
            }

            $failed = true;
        }

        if ($failed) {
            $this->error('Sebagian operasi belum dapat dipulihkan; periksa status dan file yang dipertahankan.');

            return self::FAILURE;
        }

        $this->info('Pemulihan operasi file Aset selesai.');

        return self::SUCCESS;
    }
}
