<?php

namespace App\Services;

use App\Models\ClientPackage;
use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class BillingService
{
    public function mrr(?string $period = null): float
    {
        return (float) ClientPackage::query()
            ->currentlyActiveJoined()
            ->sum('packages.price_monthly');
    }

    public function generateInvoices(string $periodStart, string $periodEnd): int
    {
        $start = Carbon::parse($periodStart)->startOfMonth()->toDateString();
        $end = Carbon::parse($periodEnd)->startOfMonth()->endOfMonth()->toDateString();
        $packagesByClient = ClientPackage::query()
            ->currentlyActiveJoined()
            ->select('client_packages.client_id', 'packages.id as package_id', 'packages.name', 'packages.price_monthly')
            ->get()
            ->groupBy('client_id');

        $existingClientIds = Invoice::whereIn('client_id', $packagesByClient->keys()->all())
            ->whereDate('period_start', $start)
            ->pluck('client_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $count = 0;
        foreach ($packagesByClient as $clientId => $pkgs) {
            if (in_array((int) $clientId, $existingClientIds, true)) {
                continue;
            }

            $subtotal = $pkgs->sum(fn ($p) => (float) $p->price_monthly);
            DB::transaction(function () use ($clientId, $start, $end, $subtotal, $pkgs) {
                $inv = Invoice::create([
                    'client_id' => $clientId,
                    'period_start' => $start,
                    'period_end' => $end,
                    'subtotal' => $subtotal,
                    'total' => $subtotal,
                    'status' => 'issued',
                    'issued_at' => now(),
                    'due_at' => now()->addDays(14),
                ]);

                foreach ($pkgs as $p) {
                    $inv->lines()->create([
                        'package_id' => $p->package_id,
                        'description' => $p->name,
                        'qty' => 1,
                        'unit_price' => $p->price_monthly,
                        'amount' => $p->price_monthly,
                    ]);
                }
            });
            $count++;
        }

        return $count;
    }

    public function markPaid(Invoice $inv): void
    {
        $inv->update(['status' => 'paid', 'paid_at' => now()]);
    }
}
