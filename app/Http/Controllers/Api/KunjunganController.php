<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KunjunganController extends Controller
{
    public function catat(Request $request)
    {
        $ua = strtolower((string) $request->userAgent());
        if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|headless|curl|wget/', $ua)) {
            return response()->json(['dicatat' => false]);
        }

        DB::table('kunjungan')->upsert(
            [['tanggal' => today()->toDateString(), 'jumlah' => 1]],
            ['tanggal'],
            ['jumlah' => DB::raw('kunjungan.jumlah + 1')]
        );

        return response()->json(['dicatat' => true]);
    }

    public function ringkas()
    {
        return response()->json([
            'total' => (int) DB::table('kunjungan')->sum('jumlah'),
            'hari_ini' => (int) DB::table('kunjungan')->whereDate('tanggal', today())->value('jumlah'),
        ]);
    }
}