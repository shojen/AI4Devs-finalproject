<?php

namespace Database\Factories;

use App\Enums\InvoiceLineKind;
use App\Models\InvoiceLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvoiceLine>
 */
class InvoiceLineFactory extends Factory
{
    /**
     * Define the model's default state: one item line on a fresh standard invoice, no order line.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_id' => InvoiceFactory::new()->standard(),
            'order_item_id' => null,
            'position' => 1,
            'kind' => InvoiceLineKind::Item,
            'description' => fake()->words(3, true),
            'sku' => strtoupper(fake()->bothify('??-####')),
            'quantity' => 2,
            'unit_price' => '50.00',
            'tax_rate' => '21.000',
            'line_subtotal' => '100.00',
            'tax_amount' => '21.00',
            'line_total' => '121.00',
        ];
    }

    /**
     * A concept (adjustment) line of the given signed base amount, quantity 1 and no tax.
     */
    public function adjustment(string $base): static
    {
        return $this->state(fn (): array => [
            'kind' => InvoiceLineKind::Adjustment,
            'order_item_id' => null,
            'sku' => null,
            'quantity' => 1,
            'unit_price' => $base,
            'tax_rate' => null,
            'line_subtotal' => $base,
            'tax_amount' => '0.00',
            'line_total' => $base,
        ]);
    }

    /**
     * A line settling one refund row (story 0107, FD-5; the `refund_id` column ships with the story).
     */
    public function forRefund(string $refundId): static
    {
        return $this->state(fn (): array => ['refund_id' => $refundId]);
    }
}
