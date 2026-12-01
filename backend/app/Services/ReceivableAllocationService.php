<?php

namespace App\Services;

use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

class ReceivableAllocationService
{
    /**
     * @param  list<int>  $invoiceIds
     * @return array<int, array<int, int>> Invoice id => customer id => gross amount in cents.
     */
    public function grossByInvoice(int $storeId, array $invoiceIds): array
    {
        $invoiceIds = array_values(array_unique(array_map('intval', $invoiceIds)));
        if ($invoiceIds === []) {
            return [];
        }

        $invoices = DB::table('receivable_invoices')
            ->where('store_id', $storeId)
            ->whereIn('id', $invoiceIds)
            ->where('status', '<>', 'cancelled')
            ->get(['id', 'tax_amount']);
        $saleBases = [];
        foreach (DB::table('receivable_invoice_lines')
            ->whereIn('invoice_id', $invoices->pluck('id'))
            ->get(['invoice_id', 'customer_id', 'amount']) as $line) {
            $saleBases[(int) $line->invoice_id][(int) $line->customer_id] =
                ($saleBases[(int) $line->invoice_id][(int) $line->customer_id] ?? 0)
                + Decimal::money((string) $line->amount);
        }
        $openingBases = [];
        foreach (DB::table('receivable_invoice_opening_lines')
            ->whereIn('invoice_id', $invoices->pluck('id'))
            ->get(['invoice_id', 'customer_id', 'amount']) as $line) {
            $openingBases[(int) $line->invoice_id][(int) $line->customer_id] =
                ($openingBases[(int) $line->invoice_id][(int) $line->customer_id] ?? 0)
                + Decimal::money((string) $line->amount);
        }

        $grossByInvoice = [];
        foreach ($invoices as $invoice) {
            $invoiceId = (int) $invoice->id;
            $saleWeights = $saleBases[$invoiceId] ?? [];
            $taxAllocation = $this->allocateProportionally(
                Decimal::money((string) $invoice->tax_amount),
                $saleWeights,
            );
            $gross = [];
            foreach ($saleWeights as $customerId => $amount) {
                $gross[$customerId] = $amount + ($taxAllocation[$customerId] ?? 0);
            }
            foreach ($openingBases[$invoiceId] ?? [] as $customerId => $amount) {
                $gross[$customerId] = ($gross[$customerId] ?? 0) + $amount;
            }
            $grossByInvoice[$invoiceId] = $gross;
        }

        return $grossByInvoice;
    }

    /**
     * @param  list<int>  $customerIds
     * @return array<int, int> Customer id => current outstanding amount in cents.
     */
    public function outstandingByCustomer(int $storeId, array $customerIds): array
    {
        $customerIds = array_values(array_unique(array_map('intval', $customerIds)));
        if ($customerIds === []) {
            return [];
        }

        $invoiceIds = DB::table('receivable_invoices as i')
            ->where('i.store_id', $storeId)
            ->where('i.status', '<>', 'cancelled')
            ->where(function ($query) use ($customerIds): void {
                $query->whereExists(function ($subquery) use ($customerIds): void {
                    $subquery->selectRaw('1')
                        ->from('receivable_invoice_lines as l')
                        ->whereColumn('l.invoice_id', 'i.id')
                        ->whereIn('l.customer_id', $customerIds);
                })->orWhereExists(function ($subquery) use ($customerIds): void {
                    $subquery->selectRaw('1')
                        ->from('receivable_invoice_opening_lines as l')
                        ->whereColumn('l.invoice_id', 'i.id')
                        ->whereIn('l.customer_id', $customerIds);
                });
            })
            ->pluck('i.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $outstanding = array_fill_keys($customerIds, 0);
        if ($invoiceIds !== []) {
            $grossByInvoice = $this->grossByInvoice($storeId, $invoiceIds);
            $paidByInvoice = DB::table('invoice_payments')
                ->whereIn('invoice_id', $invoiceIds)
                ->where('received_at', '<=', now('UTC')->format('Y-m-d H:i:s.v'))
                ->groupBy('invoice_id')
                ->selectRaw('invoice_id, COALESCE(SUM(amount), 0) as paid')
                ->pluck('paid', 'invoice_id');

            foreach ($grossByInvoice as $invoiceId => $gross) {
                $gross = array_filter($gross, static fn (int $amount): bool => $amount > 0);
                $paid = min(
                    Decimal::money((string) ($paidByInvoice->get($invoiceId) ?? '0')),
                    array_sum($gross),
                );
                $paidAllocation = $this->allocateProportionally($paid, $gross);
                foreach ($gross as $customerId => $amount) {
                    if (array_key_exists($customerId, $outstanding)) {
                        $outstanding[$customerId] += max(0, $amount - ($paidAllocation[$customerId] ?? 0));
                    }
                }
            }
        }

        $unbilledOpening = DB::table('customer_opening_receivables as r')
            ->where('r.store_id', $storeId)
            ->whereIn('r.customer_id', $customerIds)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('receivable_invoice_opening_lines as l')
                    ->join('receivable_invoices as i', 'i.id', '=', 'l.invoice_id')
                    ->whereColumn('l.opening_receivable_id', 'r.id')
                    ->where('i.status', '<>', 'cancelled');
            })
            ->groupBy('r.customer_id')
            ->selectRaw('r.customer_id, SUM(r.amount) as amount')
            ->pluck('amount', 'customer_id');

        foreach ($unbilledOpening as $customerId => $amount) {
            $outstanding[(int) $customerId] += Decimal::money((string) $amount);
        }

        return $outstanding;
    }

    /**
     * @param  array<int, int>  $weights
     * @return array<int, int>
     */
    public function allocateProportionally(int $amount, array $weights): array
    {
        $weightTotal = array_sum($weights);
        if ($weightTotal <= 0 || $weights === []) {
            return [];
        }

        $allocation = [];
        $remainders = [];
        $allocatedTotal = 0;
        foreach ($weights as $key => $weight) {
            [$allocated, $remainder] = $this->multiplyDivideRemainder($amount, $weight, $weightTotal);
            $allocation[$key] = $allocated;
            $allocatedTotal += $allocated;
            $remainders[] = ['key' => $key, 'remainder' => $remainder];
        }

        usort($remainders, static fn (array $a, array $b) => $b['remainder'] <=> $a['remainder'] ?: $a['key'] <=> $b['key']);
        $remaining = $amount - $allocatedTotal;
        for ($index = 0; $index < $remaining; $index++) {
            $allocation[$remainders[$index]['key']]++;
        }

        return $allocation;
    }

    /** @return array{int, int} */
    private function multiplyDivideRemainder(int $amount, int $weight, int $weightTotal): array
    {
        $bits = [];
        for ($remaining = $weight; $remaining > 0; $remaining = intdiv($remaining, 2)) {
            $bits[] = $remaining % 2;
        }

        $quotient = 0;
        $remainder = 0;
        foreach (array_reverse($bits) as $bit) {
            if ($remainder >= $weightTotal - $remainder) {
                $remainder -= $weightTotal - $remainder;
                $quotient = $quotient * 2 + 1;
            } else {
                $remainder *= 2;
                $quotient *= 2;
            }

            if ($bit === 1) {
                $quotient += intdiv($amount, $weightTotal);
                $addRemainder = $amount % $weightTotal;
                if ($remainder >= $weightTotal - $addRemainder) {
                    $remainder -= $weightTotal - $addRemainder;
                    $quotient++;
                } else {
                    $remainder += $addRemainder;
                }
            }
        }

        return [$quotient, $remainder];
    }
}
