<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\Coupon;
use App\Services\SaleCartValidationService;
use App\Services\SaleTotalsValidationService;
use PHPUnit\Framework\TestCase;

class SaleTotalsValidationServiceTest extends TestCase
{
    private function maxDiscount(array $coupon, array $lines, float $shipping = 0, array $categoryIds = []): float
    {
        $model = new Coupon($coupon + ['type' => 'Porcentaje', 'value' => 10, 'applies_to_all_products' => true]);
        $model->setRelation('products', collect());
        $model->setRelation('categories', collect($categoryIds)->map(fn($id) => (new Category())->forceFill(['id' => $id])));

        return (new SaleTotalsValidationService(new SaleCartValidationService()))->maxDiscount($model, $lines, $shipping);
    }

    private function line(float $price, int $quantity = 1, bool $onSale = false, array $categoryIds = []): array
    {
        return ['product_id' => 1, 'category_ids' => $categoryIds, 'unit_price' => $price, 'quantity' => $quantity, 'on_sale' => $onSale];
    }

    public function test_percentage_skips_products_on_sale_unless_allowed(): void
    {
        $lines = [$this->line(1000, 2), $this->line(500, 1, true)];

        $this->assertEqualsWithDelta(200, $this->maxDiscount([], $lines), 0.01);
        $this->assertEqualsWithDelta(250, $this->maxDiscount(['applies_to_sale_price' => true], $lines), 0.01);
    }

    public function test_fixed_discount_never_exceeds_the_products(): void
    {
        $this->assertEqualsWithDelta(1000, $this->maxDiscount(['type' => 'Fijo', 'value' => 60000], [$this->line(1000)]), 0.01);
    }

    public function test_only_eligible_categories_get_the_discount(): void
    {
        $lines = [$this->line(1000, 1, false, [5]), $this->line(3000, 1, false, [6])];

        $this->assertEqualsWithDelta(100, $this->maxDiscount(['applies_to_all_products' => false], $lines, 0, [5]), 0.01);
        $this->assertEqualsWithDelta(0, $this->maxDiscount(['applies_to_all_products' => false], $lines), 0.01);
    }

    public function test_shipping_counts_only_when_the_coupon_includes_it(): void
    {
        $this->assertEqualsWithDelta(100, $this->maxDiscount([], [$this->line(1000)], 500), 0.01);
        $this->assertEqualsWithDelta(150, $this->maxDiscount(['applies_to_shipping' => true], [$this->line(1000)], 500), 0.01);
    }

    public function test_nxn_and_tiered_discounts(): void
    {
        $nxn = ['type' => 'NxN', 'value' => 0, 'nxn_buy' => 3, 'nxn_pay' => 2];
        $this->assertEqualsWithDelta(1000, $this->maxDiscount($nxn, [$this->line(1000, 4)]), 0.01);

        $tiered = ['tiered_discounts_enabled' => true, 'tiered_discounts' => [['min_quantity' => 3, 'type' => 'Porcentaje', 'value' => 20]]];
        $this->assertEqualsWithDelta(200, $this->maxDiscount($tiered, [$this->line(1000, 2)]), 0.01);
        $this->assertEqualsWithDelta(600, $this->maxDiscount($tiered, [$this->line(1000, 3)]), 0.01);
    }
}
