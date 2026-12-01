<?php

namespace App\Http\Controllers\Sewing;

use App\Actions\Sewing\PullPackingWorkOrdersAction;
use App\Actions\Sewing\ReconcilePackingWorkOrdersAction;
use App\Http\Controllers\Controller;
use App\Services\Sewing\PackingWorkOrderClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Throwable;

/** Tombol "Tarik dari Packing" di Daftar WO: cadangan kalau kiriman otomatis packingv2 gagal. */
class PackingWorkOrderPullController extends Controller
{
    public function __invoke(Request $request, PackingWorkOrderClient $client, PullPackingWorkOrdersAction $pull, ReconcilePackingWorkOrdersAction $reconcile): RedirectResponse
    {
        if (! $client->isConfigured()) {
            return Redirect::back()->with('error', 'Integrasi packingv2 belum diatur (PACKINGV2_API_URL / PACKINGV2_API_KEY).');
        }

        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:365']])['days'] ?? 30);

        try {
            $result = $pull->execute($days);
        } catch (Throwable $exception) {
            report($exception);

            return Redirect::back()->with('error', 'Gagal menarik WO dari packing: '.$exception->getMessage());
        }

        // Sekalian samakan WO yang dinonaktifkan di packing, supaya jumlah di tab Semua sama dengan packing.
        try {
            $sync = $reconcile->execute();
        } catch (Throwable $exception) {
            report($exception);
            $sync = null;
        }

        return Redirect::back()->with('status', $this->message($result).$this->reconcileMessage($sync));
    }

    /**
     * @param  array{hidden: list<string>, done: list<string>, restored: list<string>}|null  $sync
     */
    private function reconcileMessage(?array $sync): string
    {
        if ($sync === null) {
            return ' Cek WO nonaktif di packing gagal, coba lagi nanti.';
        }

        $list = fn (array $numbers): string => count($numbers).' WO ('.implode(', ', array_slice($numbers, 0, 5)).(count($numbers) > 5 ? ', …' : '').')';
        $parts = [];

        if ($sync['done'] !== []) {
            $parts[] = $list($sync['done']).' sudah selesai di packing → tab "Selesai di packing"';
        }

        if ($sync['hidden'] !== []) {
            $parts[] = $list($sync['hidden']).' nonaktif di packing → tab "Nonaktif di packing"';
        }

        if ($sync['restored'] !== []) {
            $parts[] = $list($sync['restored']).' aktif lagi di packing';
        }

        return $parts === [] ? '' : ' '.implode(' · ', $parts).'.';
    }

    /**
     * @param  array{created: list<string>, existing: int, skipped: list<string>}  $result
     */
    private function message(array $result): string
    {
        $created = count($result['created']);
        $parts = [];

        $parts[] = $created > 0
            ? "{$created} WO baru masuk (".implode(', ', array_slice($result['created'], 0, 5)).($created > 5 ? ', …' : '').')'
            : 'Tidak ada WO baru';

        if ($result['existing'] > 0) {
            $parts[] = "{$result['existing']} sudah ada";
        }

        if ($result['skipped'] !== []) {
            $parts[] = count($result['skipped']).' dilewati (data tidak lengkap)';
        }

        return implode(' · ', $parts).'.';
    }
}
