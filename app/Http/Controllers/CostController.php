<?php

namespace App\Http\Controllers;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Cost;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Traits\FindObject;
use App\Traits\ApiResponse;
use App\Traits\Auditable;
use App\Services\ProductPriceService; 

class CostController extends Controller
{
    use FindObject, ApiResponse, Auditable;
    
    public function index(Request $request)
    {
        $perPage = $request->query('quantity');
        $page = $request->query('page', 1);
        $search = $request->query('search');
        $statusId = $request->query('statusId');
        $query = Cost::query()->with('generalStatus');
        if ($search) {
            $query->where('name', 'like', "%{$search}%");
        }

        if ($statusId) {
            $query->where('statusId', $statusId);
        }

        $query->orderBy('name', 'asc');
        if (!$perPage) {
            $costs = $query->get();
            return $this->success($costs, 'Costos obtenidos');
        }

        $costs = $query->paginate($perPage, ['*'], 'page', $page);
        $metaData = [
            'current_page' => $costs->currentPage(),
            'last_page' => $costs->lastPage(),
            'per_page' => $costs->perPage(),
            'total' => $costs->total(),
            'from' => $costs->firstItem(),
            'to' => $costs->lastItem(),
        ];        
        return $this->success($costs->items(), 'Costos obtenidos', $metaData);
    }       

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|unique:costs',
            'price' => 'required|numeric|min:0',
            'statusId' => 'nullable|in:1,2',
        ]);
        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Store Cost', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        $cost = Cost::create([
            'name' => $request->name,
            'price' => $request->price,
            'status_id' => $request->statusId ?? 1,
        ]);
        $this->logAudit(Auth::user(), 'Store Cost', $request->all(), $cost);
        return $this->success($cost, 'Costo creado');
    }

    public function show($id)
    {
        $cost = $this->findObject(Cost::class, $id);
        $cost->load('generalStatus', 'prices');
        $this->logAudit(Auth::user(), 'Get Cost Details', $id, $cost);
        return $this->success($cost, 'Detalles del costo obtenidos');
    }

    public function update(Request $request, $id)
    {
        $cost = $this->findObject(Cost::class, $id);
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|unique:costs,name,' . $cost->id,
            'price' => 'required|numeric|min:0',
            'statusId' => 'nullable|in:1,2',
        ]);
        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Update Cost', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        $oldPrice = $cost->price;

        $cost->update([
            'name' => $request->name,
            'price' => $request->price,
            'status_id' => $request->statusId ?? 1,
        ]);

        // Si el precio cambió, actualizar precios de productos que usan este costo
        if ($oldPrice != $request->price) {
            $priceService = new ProductPriceService();
            $updatedProducts = $priceService->updateProductsUsingCost($cost->id);

            $this->logAudit(Auth::user(), 'Update Cost', $request->all(), [
                'cost' => $cost,
                'products_updated' => $updatedProducts,
            ]);

            return $this->success([
                'cost' => $cost,
                'products_updated' => $updatedProducts,
            ], "Costo actualizado. Se actualizaron los precios de {$updatedProducts} productos.");
        }

        $this->logAudit(Auth::user(), 'Update Cost', $request->all(), $cost);
        return $this->success($cost, 'Costo actualizado');
    }

    /**
     * Vista previa de "Aplicar a productos": productos alcanzados por el costo
     * con su costo total actual y los precios del producto y de cada variante.
     * scope=with_cost → solo los que tienen el costo; scope=all → todos.
     */
    public function productsPreview(Request $request, $id)
    {
        $cost = $this->findObject(Cost::class, $id);
        $validator = Validator::make($request->all(), [
            'scope' => 'required|in:with_cost,all',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $query = Product::query()
            ->select('id', 'name', 'sku', 'price', 'discounted_price', 'wholesale_price')
            ->with([
                'costs:id,price',
                'variants:id,product_id,variant',
            ])
            ->orderBy('name', 'asc');

        if ($request->query('scope') === 'with_cost') {
            $query->whereHas('costs', fn($q) => $q->where('costs.id', $cost->id));
        }

        $products = $query->get();
        $variantNames = $this->buildVariantNames($products->pluck('variants')->flatten());

        $data = $products->map(function (Product $product) use ($cost, $variantNames) {
            $variants = $product->variants
                ->sortBy(fn($v) => [(int) ($v->variant['order'] ?? PHP_INT_MAX), $v->id])
                ->values()
                ->map(fn(ProductVariant $variant) => [
                    'id' => $variant->id,
                    'sku' => in_array($variant->variant['sku'] ?? null, [null, '', 'null'], true) ? null : $variant->variant['sku'],
                    'name' => $variantNames[$variant->id] ?? null,
                    'price' => $this->nullablePrice($variant->variant['price'] ?? null),
                    'discounted_price' => $this->nullablePrice($variant->variant['discounted_price'] ?? null),
                    'wholesale_price' => $this->nullablePrice($variant->variant['wholesale_price'] ?? null),
                ]);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'has_cost' => $product->costs->contains('id', $cost->id),
                'total_cost' => (float) $product->costs->sum('price'),
                'price' => $this->nullablePrice($product->price),
                'discounted_price' => $this->nullablePrice($product->discounted_price),
                'wholesale_price' => $this->nullablePrice($product->wholesale_price),
                'variants' => $variants,
            ];
        })->values();

        return $this->success($data, 'OK');
    }

    /**
     * Aplica el costo: actualiza su valor, lo asocia (scope=all) a los productos
     * enviados y guarda los precios finales calculados por el front para cada
     * producto y sus variantes. Todo en una transacción.
     */
    public function apply(Request $request, $id)
    {
        $cost = $this->findObject(Cost::class, $id);
        $validator = Validator::make($request->all(), [
            'cost_price' => 'required|numeric|min:0',
            'scope' => 'required|in:with_cost,all',
            'products' => 'present|array',
            'products.*.id' => 'required|integer|distinct|exists:products,id,deleted_at,NULL',
            'products.*.price' => 'nullable|numeric|min:0',
            'products.*.discounted_price' => 'nullable|numeric|min:0',
            'products.*.wholesale_price' => 'nullable|numeric|min:0',
            'products.*.variants' => 'nullable|array',
            'products.*.variants.*.id' => 'required|integer',
            'products.*.variants.*.price' => 'nullable|numeric|min:0',
            'products.*.variants.*.discounted_price' => 'nullable|numeric|min:0',
            'products.*.variants.*.wholesale_price' => 'nullable|numeric|min:0',
        ]);

        $validator->after(function ($validator) use ($request, $cost) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $productsInput = $request->input('products', []);
            $productIds = collect($productsInput)->pluck('id')->map(fn($v) => (int) $v);

            if ($request->input('scope') === 'with_cost') {
                $withCost = DB::table('cost_product')
                    ->where('cost_id', $cost->id)
                    ->whereIn('product_id', $productIds)
                    ->pluck('product_id')
                    ->map(fn($v) => (int) $v)
                    ->flip();
                foreach ($productsInput as $i => $p) {
                    if (!$withCost->has((int) $p['id'])) {
                        $validator->errors()->add("products.$i.id", "El producto {$p['id']} no tiene asociado este costo.");
                    }
                }
            }

            $variantIds = collect($productsInput)->pluck('variants')->flatten(1)->pluck('id')->filter();
            $variantOwners = ProductVariant::whereIn('id', $variantIds)->pluck('product_id', 'id');
            foreach ($productsInput as $i => $p) {
                foreach ($p['variants'] ?? [] as $j => $v) {
                    $owner = $variantOwners[$v['id']] ?? null;
                    if ($owner === null || (int) $owner !== (int) $p['id']) {
                        $validator->errors()->add("products.$i.variants.$j.id", "La variante {$v['id']} no existe o no pertenece al producto {$p['id']}.");
                    }
                }
            }
        });

        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Apply Cost', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        $productsInput = collect($request->input('products', []));
        $priceService = new ProductPriceService();

        try {
            DB::transaction(function () use ($cost, $request, $productsInput, $priceService) {
                $cost->update(['price' => $request->input('cost_price')]);

                $products = Product::whereIn('id', $productsInput->pluck('id'))
                    ->with('variants')
                    ->get()
                    ->keyBy('id');

                if ($request->input('scope') === 'all') {
                    foreach ($products as $product) {
                        $product->costs()->syncWithoutDetaching([$cost->id]);
                    }
                }

                // Costo total con el nuevo valor (incluye el costo recién asociado)
                $totals = DB::table('cost_product')
                    ->join('costs', 'costs.id', '=', 'cost_product.cost_id')
                    ->whereNull('costs.deleted_at')
                    ->whereIn('cost_product.product_id', $products->keys())
                    ->groupBy('cost_product.product_id')
                    ->select('cost_product.product_id', DB::raw('SUM(costs.price) as total'))
                    ->pluck('total', 'product_id');

                foreach ($productsInput as $input) {
                    $product = $products[$input['id']];
                    $totalCosts = (float) ($totals[$product->id] ?? 0);

                    $product->price = $this->nullablePrice($input['price'] ?? null);
                    $product->discounted_price = $this->nullablePrice($input['discounted_price'] ?? null);
                    $product->wholesale_price = $this->nullablePrice($input['wholesale_price'] ?? null);
                    // Mantener los porcentajes derivados en línea con los precios nuevos
                    $product->profit_percentage = $product->price
                        ? $priceService->calculateProfitPercentage($product->price, $totalCosts)
                        : null;
                    $product->discount_percentage = $product->price
                        ? $priceService->calculateDiscountPercentage($product->price, $product->discounted_price)
                        : null;
                    $product->save();

                    $variants = $product->variants->keyBy('id');
                    foreach ($input['variants'] ?? [] as $variantInput) {
                        $variant = $variants[$variantInput['id']];
                        $data = $variant->variant ?? [];
                        $data['price'] = $this->nullablePrice($variantInput['price'] ?? null);
                        $data['discounted_price'] = $this->nullablePrice($variantInput['discounted_price'] ?? null);
                        $data['wholesale_price'] = $this->nullablePrice($variantInput['wholesale_price'] ?? null);
                        $data['profit_percentage'] = $data['price']
                            ? $priceService->calculateProfitPercentage($data['price'], $totalCosts)
                            : null;
                        $data['discount_percentage'] = $data['price']
                            ? $priceService->calculateDiscountPercentage($data['price'], $data['discounted_price'])
                            : null;
                        $variant->variant = $data;
                        $variant->save();
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::error("Error aplicando costo {$cost->id}: " . $e->getMessage());
            $this->logAudit(Auth::user(), 'Apply Cost', $request->all(), $e->getMessage());
            return $this->error('No se pudo aplicar el costo: ' . $e->getMessage(), 422);
        }

        $cost->refresh()->load('generalStatus');
        $count = $productsInput->count();
        $this->logAudit(Auth::user(), 'Apply Cost', $request->all(), $cost);
        return $this->success($cost, "Costo aplicado a {$count} " . ($count === 1 ? 'producto' : 'productos'));
    }

    /**
     * Arma el nombre legible de cada variante a partir de sus valores de atributo:
     * "Cantidad: 50 · Tamaño: Chica", y "Atributo: Todos" para los comodines.
     */
    private function buildVariantNames($variants): array
    {
        $valueIds = $variants->flatMap(fn($v) => collect($v->variant['attributesvalues'] ?? [])->pluck('id'))
            ->filter()->unique();
        $values = AttributeValue::whereIn('id', $valueIds)->with('attribute:id,name')->get()->keyBy('id');

        $attributeIds = $variants->flatMap(fn($v) => collect($v->variant['available_attributes'] ?? [])->pluck('attribute_id'))
            ->filter()->unique();
        $attributes = Attribute::whereIn('id', $attributeIds)->pluck('name', 'id');

        $names = [];
        foreach ($variants as $variant) {
            $parts = [];
            foreach ($variant->variant['attributesvalues'] ?? [] as $val) {
                $value = $values[$val['id'] ?? null] ?? null;
                if ($value) {
                    $parts[] = ($value->attribute->name ?? 'Atributo') . ': ' . $value->value;
                }
            }
            foreach ($variant->variant['available_attributes'] ?? [] as $entry) {
                $parts[] = ($attributes[$entry['attribute_id'] ?? null] ?? 'Atributo') . ': Todos';
            }
            $names[$variant->id] = $parts
                ? implode(' · ', $parts)
                : ($variant->variant['name'] ?? $variant->variant['sku'] ?? "Variante #{$variant->id}");
        }

        return $names;
    }

    private function nullablePrice($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        return (float) $value;
    }

    public function delete($id)
    {
        $cost = $this->findObject(Cost::class, $id);
        $cost->delete();
        $this->logAudit(Auth::user(), 'Delete Cost', $id, $cost);
        return $this->success($cost, 'Costo eliminado');
    }
}
