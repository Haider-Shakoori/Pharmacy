        abort_if(StockMovement::query()->where('idempotency_key', $key)->exists(), 409);

        return $this->adjustments->post($batch, (string) $delta, $data['reason_code'], $data['reason'], $user->id, $key)->id;
    }

    private function returnSale(array $payload, StockLocation $location, User $user, string $key): string
    {
        $data = Validator::make($payload, [
            'sale_id' => ['required', 'ulid'],
            'business_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.sale_line_id' => ['required', 'ulid', 'distinct:strict'],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            // Older mobile clients did not send expected_due; bind that
            // compatibility field to the locked sale balance below.
            'expected_due' => ['sometimes', 'numeric', 'decimal:0,4', 'min:0'],
            'refunds' => ['sometimes', 'array', 'max:4'],
            'refunds.*.method' => ['required', Rule::in(['cash', 'bank', 'mobile', 'credit'])],
            'refunds.*.amount' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'refunds.*.reference' => ['nullable', 'string', 'max:160'],
        ])->validate();
        $sale = Sale::query()->where('stock_location_id', $location->id)->where('status', 'completed')
            ->lockForUpdate()->findOrFail($data['sale_id']);
        $data['expected_due'] ??= (string) $sale->due_total;
        if ($data['business_date'] !== $this->closing->businessDate() || $sale->currency !== 'AFN'
            || ! BigDecimal::of($sale->due_total)->isEqualTo($data['expected_due'])) {
            throw ValidationException::withMessages(['sale_id' => 'Sale balance or business date changed. Refresh before returning.']);
        }
        $lineIds = collect($data['lines'])->pluck('sale_line_id');
        $lines = $sale->lines()->whereIn('id', $lineIds)->lockForUpdate()->get();
        abort_unless($lines->count() === $lineIds->count(), 403);
        $returnTotal = BigDecimal::zero();
        foreach ($lines as $line) {
            $input = collect($data['lines'])->firstWhere('sale_line_id', $line->id);
            $returnTotal = $returnTotal->plus(BigDecimal::of($line->line_total)
                ->dividedBy($line->quantity, 8, RoundingMode::HalfUp)
                ->multipliedBy($input['quantity'])->toScale(4, RoundingMode::HalfUp));
            foreach ($line->allocations()->lockForUpdate()->get() as $allocation) {
                ProductBatch::query()->where('stock_location_id', $location->id)
                    ->where('branch_id', $location->branch_id)->lockForUpdate()->findOrFail($allocation->product_batch_id);
            }
        }
        $refunded = SaleReturn::query()->where('sale_id', $sale->id)->where('status', 'completed')->sum('refund_total');
        if (BigDecimal::of($refunded)->plus($returnTotal)->isGreaterThan($sale->grand_total)) {
            throw ValidationException::withMessages(['refunds' => 'Refund exceeds original sale amount.']);
        }
        abort_if(SaleReturn::query()->where('idempotency_key', $key)->exists(), 409);

        $available = ['cash' => BigDecimal::zero()->minus($sale->change_total), 'bank' => BigDecimal::zero(), 'mobile' => BigDecimal::zero()];
        foreach ($sale->payments()->lockForUpdate()->get() as $payment) {
