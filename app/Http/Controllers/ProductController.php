<?php

namespace App\Http\Controllers;

use App\Mail\ProductInquiryMail;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductCustomization;
use App\Models\ProductImage;
use App\Models\ProductWholesale;
use App\Models\GeneralContent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Traits\FindObject;
use App\Traits\ApiResponse;
use App\Traits\Auditable;
use App\Services\EtiquetaService;
use App\Services\ProductPriceService;
use Str;

class ProductController extends Controller
{
    use FindObject, ApiResponse, Auditable;

    /**
     * Relación tag para el eager load: en rutas públicas (api/v1/*)
     * excluye las etiquetas desactivadas (status_id = 2).
     */
    private function tagRelation(Request $request): array
    {
        if (!$request->is('api/v1/*')) {
            return ['tag:id,name,color'];
        }

        return [
            'tag' => function ($q) {
                $q->select('id', 'name', 'color')->where('status_id', '!=', 2);
            },
        ];
    }

    public function index(Request $request)
    {
        $perPage = $request->query('quantity');
        $page = $request->query('page', 1);
        //status_id defaul 2
        $query = Product::query()
            ->select([
                'id',
                'name',
                'sku',
                'slug',
                'price',
                'discounted_price',
                'discounted_start',
                'discounted_end',
                'stock_quantity',
                'wholesale_price',
                'wholesale_min_amount',
                'tag_id',
                'meta_data',
                'stock_channels',
                'is_feature',
                'is_customizable',
                'is_sale',
                'is_wholesale',
                'product_type_id',
                'product_status_id',
                'product_stock_status_id',
            ])
            ->with([
                'type:id,name',
                'status:id,name',
                'stockStatus:id,name',
                'categories:id,name',
                'attributes:id,name,type',
                'attributeValues:id,value,attribute_id,metadata',
                ...$this->tagRelation($request),
                'theme:id,name,colors',
                'images:id,product_id,img,is_main',
            ]);
        if ($request->has('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        if ($request->has('status_id')) {
            $query->where('product_status_id', $request->query('status_id'));
        } else {
            // Por defecto, solo mostrar productos publicados (status_id = 2)
            $query->where('product_status_id', 2);
        }

        if ($request->has('category_id')) {
            $categoryId = $request->query('category_id');
            $query->whereHas('categories', function ($q) use ($categoryId) {
                $q->where('categories.id', $categoryId);
            });
        }

        if ($request->has('stock_status_id')) {
            $query->where('product_stock_status_id', $request->query('stock_status_id'));
        }

        if ($request->has('tag_id')) {
            $query->where('tag_id', $request->query('tag_id'));
        }

        if ($request->has('product_type_id')) {
            $query->where('product_type_id', $request->query('product_type_id'));
        }

        if ($request->has('is_feature')) {
            $query->where('is_feature', $request->query('is_feature'));
        }
        if ($request->has('is_customizable')) {
            $query->where('is_customizable', $request->query('is_customizable'));
        }
        if ($request->has('is_sale')) {
            $query->where('is_sale', $request->query('is_sale'));
        }
        if ($request->has('is_wholesale')) {
            if ($request->query('is_wholesale')) {
                $query->whereJsonContains('stock_channels', ['channel' => 4]);
            } else {
                $query->whereJsonDoesntContain('stock_channels', ['channel' => 4]);
            }
        }
        if ($request->has('has_seo')) {
            $hasSeo = $request->query('has_seo');
            if ($hasSeo) {
                $query->whereNotNull('meta_data')->where('meta_data', '!=', '[]');
            } else {
                $query->whereNull('meta_data')->orWhere('meta_data', '[]');
            }
        }

        $isWholesaleClient = optional(auth('client')->user())->client_type_id === 2;

        if ($isWholesaleClient) {
            $clientId = auth('client')->user()->id;
            $query->whereJsonContains('stock_channels', ['channel' => 4])
                ->where('wholesale_hidden', false)
                ->whereDoesntHave('excludedClients', function ($q) use ($clientId) {
                    $q->where('clients.id', $clientId);
                });
        } else {
            // 🔹 Filtro por canal
            if ($request->has('channel_id')) {
                $channelId = $request->query('channel_id');
                $query->whereJsonContains('stock_channels', ['channel' => (int)$channelId]);
            }
        }

        $query->orderBy('name', 'asc')->orderBy('id', 'asc');
        if (!$perPage) {
            $products = $query->get();
            return $this->success($products, 'Productos obtenidos');
        }

        $products = $query->paginate($perPage, ['*'], 'page', $page);
        $metaData = [
            'current_page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
            'per_page' => $products->perPage(),
            'total' => $products->total(),
            'from' => $products->firstItem(),
            'to' => $products->lastItem(),
        ];
        return $this->success($products->items(), 'Productos obtenidos', $metaData);
    }

    public function featured(Request $request)
    {
        $perPage = $request->query('quantity', 20);
        $page = $request->query('page', 1);

        $isWholesaleClient = optional(auth('client')->user())->client_type_id === 2;

        $query = Product::query()
            ->select([
                'id',
                'name',
                'sku',
                'slug',
                'price',
                'discounted_price',
                'discounted_start',
                'discounted_end',
                'wholesale_price',
                'wholesale_min_amount',
                'tag_id',
                'meta_data',
                'stock_quantity',
                'stock_channels',
                'is_feature',
                'is_customizable',
                'is_sale',
                'is_wholesale',
                'product_type_id',
                'product_status_id',
                'product_stock_status_id',
            ])
            ->with([
                'type:id,name',
                'status:id,name',
                'stockStatus:id,name',
                'categories:id,name',
                'attributes:id,name,type',
                'attributeValues:id,value,attribute_id,metadata',
                ...$this->tagRelation($request),
                'theme:id,name,colors',
                'images:id,product_id,img,is_main',
            ])
            ->where('is_feature', true)
            ->where('product_status_id', 2);

        if ($isWholesaleClient) {
            $clientId = auth('client')->user()->id;
            $query->whereJsonContains('stock_channels', ['channel' => 4])
                ->where('wholesale_hidden', false)
                ->whereDoesntHave('excludedClients', function ($q) use ($clientId) {
                    $q->where('clients.id', $clientId);
                });
        } else {
            $query->whereJsonContains('stock_channels', ['channel' => 1]);
        }

        $query->orderBy('name', 'asc')->orderBy('id', 'asc');

        if (!$perPage) {
            $products = $query->get();
            return $this->success($products, 'Productos destacados obtenidos');
        }

        $products = $query->paginate($perPage, ['*'], 'page', $page);
        $metaData = [
            'current_page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
            'per_page' => $products->perPage(),
            'total' => $products->total(),
            'from' => $products->firstItem(),
            'to' => $products->lastItem(),
        ];
        return $this->success($products->items(), 'Productos destacados obtenidos', $metaData);
    }

    public function bestSellers(Request $request)
    {
        $perPage = $request->query('quantity', 20);
        $page = $request->query('page', 1);
        $query = Product::query()
            ->select([
                'id',
                'name',
                'sku',
                'slug',
                'price',
                'discounted_price',
                'discounted_start',
                'discounted_end',
                'wholesale_price',
                'wholesale_min_amount',
                'tag_id',
                'meta_data',
                'stock_channels',
                'is_feature',
                'is_customizable',
                'is_sale',
                'is_wholesale',
                'product_type_id',
                'product_status_id',
                'product_stock_status_id',
            ])
            ->with([
                'type:id,name',
                'status:id,name',
                'stockStatus:id,name',
                'categories:id,name',
                'attributes:id,name,type',
                'attributeValues:id,value,attribute_id,metadata',
                ...$this->tagRelation($request),
                'theme:id,name,colors',
                'images:id,product_id,img,is_main',
            ]);
        if ($request->has('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        if ($request->has('status_id')) {
            $query->where('product_status_id', $request->query('status_id'));
        } else {
            // Por defecto, solo mostrar productos publicados (status_id = 2)
            $query->where('product_status_id', 2);
        }

        if ($request->has('category_id')) {
            $categoryId = $request->query('category_id');
            $query->whereHas('categories', function ($q) use ($categoryId) {
                $q->where('categories.id', $categoryId);
            });
        }

        if ($request->has('stock_status_id')) {
            $query->where('product_stock_status_id', $request->query('stock_status_id'));
        }

        if ($request->has('tag_id')) {
            $query->where('tag_id', $request->query('tag_id'));
        }

        if ($request->has('product_type_id')) {
            $query->where('product_type_id', $request->query('product_type_id'));
        }

        $isWholesaleClient = optional(auth('client')->user())->client_type_id === 2;

        if ($isWholesaleClient) {
            $clientId = auth('client')->user()->id;
            $query->whereJsonContains('stock_channels', ['channel' => 4])
                ->where('wholesale_hidden', false)
                ->whereDoesntHave('excludedClients', function ($q) use ($clientId) {
                    $q->where('clients.id', $clientId);
                });
        } else {
            // 🔹 Filtro por canal
            if ($request->has('channel_id')) {
                $channelId = $request->query('channel_id');
                $query->whereJsonContains('stock_channels', ['channel' => (int)$channelId]);
            } else {
                // Por defecto, solo mostrar productos del canal web (channel_id = 1)
                $query->whereJsonContains('stock_channels', ['channel' => 1]);
            }
        }

        // cambiado el orden para los productos más vendidos
        $query->orderBy('name', 'asc')->orderBy('id', 'asc');
        if (!$perPage) {
            $products = $query->get();
            return $this->success($products, 'Productos obtenidos');
        }

        $products = $query->paginate($perPage, ['*'], 'page', $page);
        $metaData = [
            'current_page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
            'per_page' => $products->perPage(),
            'total' => $products->total(),
            'from' => $products->firstItem(),
            'to' => $products->lastItem(),
        ];
        return $this->success($products->items(), 'Productos obtenidos', $metaData);
    }

    public function show(Request $request, string $id)
    {
        $product = $this->findObject(Product::class, $id);
        // Si no se encuentra el producto, retornar error 404
        if (!$product) {
            return $this->error('Producto no encontrado', 404);
        }

        // Si es una petición pública (sin autenticación), validar que esté publicado
        if (!$request->user() && $product->product_status_id != 2) {
            return $this->error('Producto no encontrado', 404);
        }

        $isWholesaleClient = optional(auth('client')->user())->client_type_id === 2;

        if ($isWholesaleClient) {
            if ($product->wholesale_hidden) {
                return $this->error('Producto no encontrado', 404);
            }
            $clientId = auth('client')->user()->id;
            $isExcluded = $product->excludedClients()->where('clients.id', $clientId)->exists();
            if ($isExcluded) {
                return $this->error('Producto no encontrado', 404);
            }
        }

        $product->load([
            'type:id,name',
            'status:id,name',
            'stockStatus:id,name',
            'categories:id,name',
            'attributes:id,name,type',
            'attributeValues:id,value,attribute_id,metadata',
            ...$this->tagRelation($request),
            'images:id,product_id,img,is_main',
            'costs:id,name,price',
            'customization',
            'wholesales:id,product_id,amount,discount',
            'relatedProducts' => function ($query) use ($isWholesaleClient) {
                $query->select('products.id', 'name', 'sku', 'slug', 'price', 'discounted_price', 'discounted_start', 'discounted_end', 'product_type_id', 'product_status_id', 'product_stock_status_id', 'stock_quantity', 'stock_channels', 'is_sale')
                    ->where('products.product_status_id', 2); // Solo productos publicados
                if ($isWholesaleClient) {
                    $clientId = auth('client')->user()->id;
                    $query->whereJsonContains('products.stock_channels', ['channel' => 4])
                        ->whereDoesntHave('excludedClients', function ($q) use ($clientId) {
                            $q->where('clients.id', $clientId);
                        });
                }
            },
            'relatedProducts.images:id,product_id,img,is_main',
            'relatedProducts.tag:id,name,color',
            'relatedProducts.stockStatus:id,name',
            'variants',
            'pdfDesigns:id,label_shape_id,name,data,fill_mode',
            'pdfDesigns.labelShape:id,name,shape_type,width_cm,height_cm,data',
        ])->makeHidden([
                    'created_at',
                    'updated_at'
                ]);

        $product->setRelation('variants', $product->variants->sortBy(fn($v) => $v->variant['order'] ?? 0)->values());
        $this->resolvePdfDesignsPreview($product);
        $this->filterPdfDesignsByPivotPage($product);
        return $this->success($product, 'Producto obtenido exitosamente');
    }

    /**
     * Un producto puede estar vinculado a UNA SOLA página puntual de un
     * diseño ajeno (product_pdf_design_products.page_id), no al diseño
     * entero — exactamente lo mismo que ya hace
     * EtiquetaService::generarEtiquetasDesdeDesignsMultiples() al generar el
     * PDF real de una venta (filtra data.pages por ese page_id). Acá hace
     * falta lo mismo: sin este filtro, pdfDesigns trae el `data` COMPLETO
     * del diseño ajeno (todas sus páginas/hojas), aunque el producto solo
     * haya elegido una — pivot.page_id === null sigue significando "el
     * diseño entero", no se toca en ese caso.
     */
    private function filterPdfDesignsByPivotPage(Product $product): void
    {
        foreach ($product->pdfDesigns as $design) {
            $pageId = $design->pivot->page_id ?? null;
            if (!$pageId || empty($design->data['pages'])) {
                continue;
            }
            $data = $design->data;
            $data['pages'] = array_values(array_filter($data['pages'], fn($p) => ($p['id'] ?? null) === $pageId));
            $design->data = $data;
        }
    }

    /**
     * `pdfDesigns:id,label_shape_id,name,data` trae `data` tal cual está en la
     * columna — una página "prestada" (data.pages[].source = {designId,
     * pageId}) llega sin elements/sheet propios (solo se persiste la
     * referencia `source`). Sin esto, la web de clientes arma una vista previa
     * en blanco — mismo problema que ya se arregló en el editor admin
     * (ProductPdfDesignController::show()/resolveSourcePages()) y en
     * EtiquetaService para el PDF real. Va ANTES de filterPdfDesignsByPivotPage
     * (que filtra por id de página, no depende de que el contenido ya esté resuelto).
     */
    /**
     * Interruptor global en general_content.content.configuracion
     * (mostrar_preview_pdf_acumulable) que decide si la web debe renderizar
     * la vista previa de los diseños acumulables. Default true para no
     * romper el comportamiento actual si todavía no se guardó la clave.
     */
    private function mostrarPreviewPdfAcumulable(): bool
    {
        $content = optional(GeneralContent::first())->content ?? [];
        return (bool) ($content['configuracion']['mostrar_preview_pdf_acumulable'] ?? true);
    }

    private function resolvePdfDesignsPreview(Product $product): void
    {
        $mostrarPreviewAcumulable = $this->mostrarPreviewPdfAcumulable();

        foreach ($product->pdfDesigns as $design) {
            $design->es_acumulable = $design->esAcumulable();
            $design->mostrar_preview_pdf_acumulable = $mostrarPreviewAcumulable;

            $data = $design->data;
            if (empty($data['pages']) || !is_array($data['pages'])) {
                continue;
            }
            $data['pages'] = EtiquetaService::resolverPaginasPrestadas($data['pages']);
            $design->data = $data;
        }
    }

    public function slug(Request $request, string $slug)
    {
        $product = Product::where('slug', $slug)
            ->where('product_status_id', 2) // Solo productos publicados
            ->first();

        // Si no se encuentra el producto, retornar error 404
        if (!$product) {
            return $this->error('Producto no encontrado', 404);
        }

        $isWholesaleClient = optional(auth('client')->user())->client_type_id === 2;

        if ($isWholesaleClient) {
            if ($product->wholesale_hidden) {
                return $this->error('Producto no encontrado', 404);
            }
            $clientId = auth('client')->user()->id;
            $isExcluded = $product->excludedClients()->where('clients.id', $clientId)->exists();
            if ($isExcluded) {
                return $this->error('Producto no encontrado', 404);
            }
        }

        $product->load([
            'type:id,name',
            'status:id,name',
            'stockStatus:id,name',
            'categories:id,name',
            'attributes:id,name,type',
            'attributeValues:id,value,attribute_id,metadata',
            ...$this->tagRelation($request),
            'images:id,product_id,img,is_main',
            'costs:id,name',
            'customization',
            'wholesales:id,product_id,amount,discount',
            'relatedProducts' => function ($query) use ($isWholesaleClient) {
                $query->select('products.id', 'name', 'sku', 'slug', 'price', 'discounted_price', 'discounted_start', 'discounted_end', 'product_type_id', 'product_status_id', 'product_stock_status_id', 'stock_quantity', 'stock_channels', 'is_sale')
                    ->where('products.product_status_id', 2); // Solo productos publicados
                if ($isWholesaleClient) {
                    $clientId = auth('client')->user()->id;
                    $query->whereJsonContains('products.stock_channels', ['channel' => 4])
                        ->whereDoesntHave('excludedClients', function ($q) use ($clientId) {
                            $q->where('clients.id', $clientId);
                        });
                }
            },
            'relatedProducts.images:id,product_id,img,is_main',
            'relatedProducts.tag:id,name,color',
            'relatedProducts.stockStatus:id,name',
            'variants',
            'pdfDesigns:id,label_shape_id,name,data,fill_mode',
            'pdfDesigns.labelShape:id,name,shape_type,width_cm,height_cm,data',
        ])->makeHidden([
                    'created_at',
                    'updated_at'
                ]);

        $product->setRelation('variants', $product->variants->sortBy(fn($v) => $v->variant['order'] ?? 0)->values());
        $this->resolvePdfDesignsPreview($product);
        $this->filterPdfDesignsByPivotPage($product);

        return $this->success($product, 'Producto obtenido exitosamente');
    }

    protected function validateProductRequest(Request $request)
    {
        $rules = [
            'name' => 'required|string|max:255',
            'sku' => ['nullable', 'string', 'max:255', Rule::unique('products', 'sku')],
            'product_type_id' => 'required|integer|exists:product_types,id',
            'price' => 'required|numeric',
            'discounted_price' => 'nullable|numeric|lt:price',
            'discounted_start' => 'nullable|date',
            'discounted_end' => 'nullable|date',
            'product_stock_status_id' => 'required|integer|exists:product_stock_statuses,id',
            'stock_quantity' => 'nullable|integer',
            'stock_alert' => 'nullable|integer|min:0',
            'wholesale_price' => 'nullable|numeric',
            'wholesale_min_amount' => 'nullable|integer|min:0',
            'tag_id' => 'nullable|exists:configuration_tags,id',
            'theme_id' => 'nullable|exists:pdf_themes,id',
            'costs' => 'nullable|array',
            'costs.*' => 'exists:costs,id',
            'categories' => 'required|array|min:1',
            'categories.*' => 'exists:categories,id',
            'wholesales' => 'nullable|array',
            'wholesales.*.amount' => 'required_with:wholesales|numeric|min:0',
            'wholesales.*.discount' => 'required_with:wholesales|numeric|min:0',
            'description' => 'nullable|string',
            'shortDescription' => 'nullable|string',
            'shipping_text' => 'nullable|string',
            'shipping_time_text' => 'nullable|string',
            'notifications_text' => 'nullable|string',
            'tutorial_link' => 'nullable|url|max:2048',
            'is_customizable' => 'nullable|boolean',
            'is_feature' => 'nullable|boolean',
            'is_sale' => 'nullable|boolean',
            'is_wholesale' => 'nullable|boolean',
            'wholesale_hidden' => 'nullable|in:0,1,true,false',
            'product_status_id' => 'required|integer|exists:product_statuses,id',
            'related_products' => 'nullable|array',
            'related_products.*' => 'exists:products,id',
            'attributes' => 'nullable|array',
            'attributes.*.id' => 'required_with:attributes.*|integer|exists:attributes,id',
            'attributes.*.order' => 'nullable|integer',
            'attributes_values' => 'nullable|array',
            'attributes_values.*.id' => 'nullable|integer|exists:attribute_values,id',
            'attributes_values.*.metadata_override' => 'nullable|array',
            'variants' => 'nullable|array',
            'variants.*.attributesvalues' => 'nullable|array',
            'variants.*.attributesvalues.*.id' => 'nullable|numeric',
            'variants.*.name' => 'nullable|string|max:255',
            'variants.*.sku' => ['nullable', 'string', 'max:255'],
            'variants.*.price' => 'nullable|numeric',
            'variants.*.discounted_price' => 'nullable|numeric',
            'variants.*.discounted_start' => 'nullable|date',
            'variants.*.discounted_end' => 'nullable|date',
            'variants.*.stock_status' => 'nullable|integer|exists:product_stock_statuses,id',
            'variants.*.stock_quantity' => 'nullable|integer',
            'variants.*.stock_alert' => 'nullable|integer|min:0',
            'variants.*.is_heritable' => 'nullable|integer|in:0,1',
            'variants.*.wholesale_price' => 'nullable|numeric',
            'variants.*.wholesale_min_amount' => 'nullable|integer|min:0',
            'variants.*.order' => 'nullable|integer|min:0',
            'variants.*.img' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'variants.*.stock_channels' => 'nullable|json',
            'meta_data' => 'nullable|json',
            'stock_channels' => 'nullable|json',
            'customization' => 'nullable|json',
            'images' => 'nullable|array',
            'images.*.img' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'images.*.position' => 'nullable|integer|min:0',
            'main_image_index' => 'nullable|integer|min:0',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Product Validation Fail (Initial)', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        $decodedData = $request->all();
        $jsonFieldsToDecode = ['meta_data', 'customization', 'stock_channels'];
        foreach ($jsonFieldsToDecode as $field) {
            if ($request->has($field) && is_string($request->input($field))) {
                $decodedValue = json_decode($request->input($field), true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $decodedData[$field] = is_array($decodedValue)
                        ? $this->normalizeEmptyStringsToNull($decodedValue)
                        : $decodedValue;
                } else {
                    $validator->errors()->add($field, 'El campo ' . $field . ' no es un JSON válido después de la decodificación.');
                    $this->logAudit(Auth::user(), 'Product Validation Fail (JSON Decode Error)', $request->all(), $validator->errors());
                    return $this->validationError($validator->errors());
                }
            }
        }

        $internalJsonRules = [
            'customization' => 'nullable|array',
            'customization.is_details_active' => 'nullable|integer|in:0,1',
            'customization.is_colors_active' => 'nullable|integer|in:0,1',
            'customization.is_icons_active' => 'nullable|integer|in:0,1',
            'customization.is_name_active' => 'nullable|integer|in:0,1',
            'customization.is_last_name_active' => 'nullable|integer|in:0,1',
            'customization.is_text_active' => 'nullable|integer|in:0,1',
            'customization.is_list_active' => 'nullable|integer|in:0,1',
            'customization.text' => 'nullable|string',
            'customization.name_max_characters' => 'nullable|integer|min:1',
            'customization.is_name_mandatory' => 'nullable|integer|in:0,1',
            'customization.last_name_max_characters' => 'nullable|integer|min:1',
            'customization.is_last_name_mandatory' => 'nullable|integer|in:0,1',
            'customization.text_max_characters' => 'nullable|integer|min:1',
            'customization.is_text_mandatory' => 'nullable|integer|in:0,1',
            'customization.is_list_mandatory' => 'nullable|integer|in:0,1',
            'customization.colors' => 'nullable|array',
            'customization.colors.*' => 'integer|exists:personalization_colors,id',
            'customization.icons' => 'nullable|array',
            'customization.icons.*' => 'integer|exists:personalization_icons,id',
            'meta_data' => 'nullable|array',
            'meta_data.title' => 'nullable|string|max:255',
            'meta_data.description' => 'nullable|string',
            'stock_channels' => 'nullable|array',
            'stock_channels.*.channel' => 'integer|exists:channels,id',
            'stock_channels.*.channel_name' => 'string|max:255',
            'stock_channels.*.stock_status' => 'integer|exists:product_stock_statuses,id',
            'stock_channels.*.stock_status_name' => 'string|max:100',
            'stock_channels.*.stock_quantity' => 'nullable|integer',
            'stock_channels.*.stock_alert' => 'nullable|integer|min:0',
            'stock_channels.*.is_heritable' => 'nullable|integer|in:0,1',
        ];
        $internalValidator = Validator::make($decodedData, $internalJsonRules);
        if ($internalValidator->fails()) {
            $this->logAudit(Auth::user(), 'Product Validation Fail (Internal JSON)', $decodedData, $internalValidator->errors());
            return $this->validationError($internalValidator->errors());
        }

        return null;
    }

    protected function prepareProductData(Request $request): array
    {
        $productData = $request->except([
            'categories',
            'variants',
            'images',
            'main_image_index',
            'costs',
            'attributes',
            'customization',
            'wholesales',
            'related_products',
        ]);

        $productData['is_feature'] = (bool) ($request->input('is_feature', false));
        $productData['is_customizable'] = (bool) ($request->input('is_customizable', false));
        $productData['is_sale'] = (bool) ($request->input('is_sale', true));
        $productData['is_wholesale'] = (bool) ($request->input('is_wholesale', false));
        $productData['wholesale_hidden'] = filter_var($request->input('wholesale_hidden', false), FILTER_VALIDATE_BOOLEAN);

        // Decodificar JSON de campos como meta_data y customization
        $jsonFields = ['meta_data', 'stock_channels'];
        foreach ($jsonFields as $field) {
            if ($request->has($field)) {
                $value = $request->input($field);
                if (is_string($value)) {
                    $decodedValue = json_decode($value, true);
                    $productData[$field] = (json_last_error() === JSON_ERROR_NONE) ? $decodedValue : null;
                } else {
                    $productData[$field] = $value;
                }
            } else {
                $productData[$field] = null;
            }
        }

        return $productData;
    }

    protected function normalizeEmptyStringsToNull(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->normalizeEmptyStringsToNull($value);
            } elseif ($value === '') {
                $data[$key] = null;
            }
        }
        return $data;
    }

    protected function syncProductRelations(Product $product, Request $request)
    {
        if ($request->has('categories')) {
            $categories = collect($request->categories)
                ->filter(fn($id) => is_numeric($id))
                ->map(fn($id) => (int) $id)
                ->toArray();
            $product->categories()->sync($categories);
        } else {
            $product->categories()->detach();
        }

        if ($request->has('costs')) {
            $costs = collect($request->costs)
                ->filter(fn($id) => is_numeric($id))
                ->map(fn($id) => (int) $id)
                ->toArray();
            $product->costs()->sync($costs);

            // Calcular y guardar porcentajes después de sincronizar costos
            $priceService = new ProductPriceService();
            $product->refresh(); // Recargar para tener los costos actualizados
            $product->load('costs');
            $priceService->calculateAndSavePercentages($product);
            $product->save();
        } else {
            $product->costs()->detach();
        }

        if ($request->has('related_products')) {
            $relatedProducts = collect($request->related_products)
                ->filter(fn($id) => is_numeric($id))
                ->map(fn($id) => (int) $id)
                ->toArray();
            $product->relatedProducts()->sync($relatedProducts);
        } else {
            $product->relatedProducts()->detach();
        }

        if ($request->has('attributes')) {
            $attributes = $request->input('attributes');

            // Si es un string JSON (ej: '["6"]'), decodificarlo
            if (is_string($attributes)) {
                $attributes = json_decode($attributes, true);
            }

            Log::info("Syncing attributes for product ID {$product->id}: ", $attributes);

            // Soporta tanto array de IDs como array de objetos {id, order}
            $syncData = [];
            foreach ($attributes as $index => $item) {
                if (is_array($item) && isset($item['id'])) {
                    $syncData[(int) $item['id']] = ['order' => (int) ($item['order'] ?? $index)];
                } else {
                    $syncData[(int) $item] = ['order' => $index];
                }
            }
            $product->attributes()->sync($syncData);
        } else {
            $product->attributes()->detach();
        }

        if ($request->has('attributes_values')) {
            $syncData = $this->buildAttributeValuesSyncData($request->input('attributes_values'), $request->file('attributes_values') ?? [], $product);
            $product->attributeValues()->sync($syncData);
        } else {
            $product->attributeValues()->detach();
        }
    }

    protected function createProductWholesales(Product $product, Request $request)
    {
        if ($request->has('wholesales') && is_array($request->input('wholesales'))) {
            $wholesalesData = $request->input('wholesales');
            $productWholesales = [];
            foreach ($wholesalesData as $wholesale) {
                if (!is_array($wholesale)) {
                    Log::error("Wholesale data element is not an array: " . json_encode($wholesale));
                    throw ValidationException::withMessages(['wholesales' => 'Cada elemento de la venta al por mayor debe ser un objeto.']);
                }
                $productWholesales[] = new ProductWholesale([
                    'amount' => $wholesale['amount'],
                    'discount' => $wholesale['discount'],
                ]);
            }
            $product->wholesales()->saveMany($productWholesales);
        }
    }

    protected function createOrUpdateProductCustomization(Product $product, Request $request)
    {
        if ($request->has('customization')) {
            $customizationData = $request->input('customization');
            $decodedCustomization = json_decode($customizationData, true);
            if (!is_array($decodedCustomization)) {
                Log::error("Customization data is not a valid JSON object: " . json_encode($customizationData));
                throw ValidationException::withMessages(['customization' => 'El formato de personalización no es un JSON válido.']);
            }
            $product->customization()->updateOrCreate(
                [],
                ['customization' => $decodedCustomization]
            );
        } else {
            $product->customization()->delete();
        }
    }

    protected function createProductImages(Product $product, Request $request)
    {
        $imagesCollection = collect($request->file('images'));

        if ($imagesCollection->isNotEmpty()) {
            foreach ($imagesCollection as $index => $imageArray) {
                $imageFile = (is_array($imageArray) && isset($imageArray['img'])) ? $imageArray['img'] : null;

                if ($imageFile instanceof \Illuminate\Http\UploadedFile && $imageFile->isValid()) {
                    $imageName = 'images/products/' . uniqid('img_') . '.' . $imageFile->getClientOriginalExtension();
                    Storage::disk('public_uploads')->put($imageName, file_get_contents($imageFile->getRealPath()));
                    ProductImage::create([
                        'product_id' => $product->id,
                        'img' => $imageName,
                        'is_main' => ((int) $request->input('main_image_index') === $index) ? 1 : 0,
                        'position' => $index,
                    ]);
                }
            }
        }
    }

    protected function createProductVariants(Product $product, Request $request): array
    {
        $variantDbIds = [];

        if ($request->has('variants') && is_array($request->input('variants'))) {
            $variantsArray = $request->input('variants');

            foreach ($variantsArray as $index => $variantData) {
                if (!is_array($variantData)) {
                    Log::error("createProductVariants: Variant data at index $index is not an array: " . json_encode($variantData));
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "variants.$index" => ['Los datos de la variante no son válidos.'],
                    ]);
                }

                if (!empty($variantData['stock_channels']) && is_string($variantData['stock_channels'])) {
                    $decoded = json_decode($variantData['stock_channels'], true);

                    if (json_last_error() === JSON_ERROR_NONE) {
                        $variantData['stock_channels'] = $this->normalizeEmptyStringsToNull($decoded);
                    } else {
                        Log::error("createProductVariants: Error al decodificar JSON en stock_channels para variante $index: " . json_last_error_msg());
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "variants.$index.stock_channels" => ['El formato de stock_channels no es un JSON válido.'],
                        ]);
                    }
                }

                // 1️⃣ Validación
                $singleVariantValidator = Validator::make($variantData, [
                    'attributes' => 'nullable|array',
                    'attributes.*.attribute_id' => 'required|integer|exists:attributes,id',
                    'attributesvalues' => 'nullable|array',
                    'attributesvalues.*.id' => 'nullable|numeric|exists:attribute_values,id',
                    'attributesvalues.*.attribute_id' => 'nullable|integer|exists:attributes,id',
                    'name' => 'nullable|string|max:255',
                    'sku' => ['nullable', 'string', 'max:255'],
                    'price' => 'nullable|numeric',
                    'discounted_price' => 'nullable|numeric|lt:price',
                    'discounted_start' => 'nullable|date',
                    'discounted_end' => 'nullable|date',
                    'stock_status' => 'nullable|integer|exists:product_stock_statuses,id',
                    'stock_quantity' => 'nullable|integer',
                    'stock_alert' => 'nullable|integer|min:0',
                    'wholesale_price' => 'nullable|numeric',
                    'wholesale_min_amount' => 'nullable|integer|min:0',
                    'order' => 'nullable|integer|min:0',
                    'theme_id' => 'nullable|integer|exists:pdf_themes,id',
                    'stock_channels' => 'nullable|array',
                    'stock_channels.*.channel' => 'integer|exists:channels,id',
                    'stock_channels.*.channel_name' => 'string|max:255',
                    'stock_channels.*.stock_status' => 'integer|exists:product_stock_statuses,id',
                    'stock_channels.*.stock_status_name' => 'string|max:100',
                    'stock_channels.*.stock_quantity' => 'nullable|integer',
                    'stock_channels.*.stock_alert' => 'nullable|integer|min:0',
                    'img' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                ]);
                if ($singleVariantValidator->fails()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "variants.$index" => $singleVariantValidator->errors()->all(),
                    ]);
                }

                // 🔹 Valores puntuales (fijos) de esta variante
                $fixedValues = $this->collectFixedAttributeValues($variantData, $index);

                // 🔹 Atributos "Todos": NO explota — arma 1 sola variante con el listado
                // de valores disponibles para cada atributo marcado, guardado aparte.
                $availableAttributes = $this->collectAvailableAttributes($product, $variantData, $index);

                // 🔹 Si hay atributos "Todos", que no se solape con una variante puntual
                // ya existente dentro de ese rango.
                if (!empty($availableAttributes)) {
                    $conflict = $this->findOverlappingPunctualVariant($product, $availableAttributes, $fixedValues);
                    if ($conflict) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "variants.$index" => ["Ya existe una variante puntual (ID {$conflict->id}) dentro del rango de esta edición \"Todos\". Eliminá o editá esa variante puntual antes de crear el comodín."],
                        ]);
                    }
                }

                $variantDataCopy = $variantData;
                $variantDataCopy['attributesvalues'] = $fixedValues;
                $variantDataCopy['available_attributes'] = $availableAttributes;
                unset($variantDataCopy['attributes']);

                // Guardar imagen
                $imagePath = null;
                $variantImageFile = $request->file("variants.$index.img");
                if ($variantImageFile instanceof \Illuminate\Http\UploadedFile && $variantImageFile->isValid()) {
                    $imageName = 'images/product_variants/' . uniqid('img_') . '.' . $variantImageFile->getClientOriginalExtension();
                    Storage::disk('public_uploads')->put($imageName, file_get_contents($variantImageFile->getRealPath()));
                    $imagePath = $imageName;
                }

                // Calcular porcentajes de la variante
                $priceService = new ProductPriceService();
                $product->load('costs');
                $totalCosts = $product->costs ? $product->costs->sum('price') : 0;

                $variantPrice = $variantData['price'] ?? null;
                $variantDiscountedPrice = $variantData['discounted_price'] ?? null;

                if ($variantPrice && $totalCosts > 0) {
                    $variantDataCopy['profit_percentage'] = $priceService->calculateProfitPercentage($variantPrice, $totalCosts);
                }

                if ($variantPrice && $variantDiscountedPrice) {
                    $variantDataCopy['discount_percentage'] = $priceService->calculateDiscountPercentage($variantPrice, $variantDiscountedPrice);
                }

                $newVariant = ProductVariant::create([
                    'product_id' => $product->id,
                    'variant' => $variantDataCopy,
                    'sku' => $variantData['sku'] ?? null,
                    'name' => $variantData['name'] ?? null,
                    'price' => $variantData['price'] ?? null,
                    'discounted_price' => $variantData['discounted_price'] ?? null,
                    'discounted_start' => $variantData['discounted_start'] ?? null,
                    'discounted_end' => $variantData['discounted_end'] ?? null,
                    'stock_status' => $variantData['stock_status'] ?? null,
                    'stock_quantity' => $variantData['stock_quantity'] ?? null,
                    'wholesale_price' => $variantData['wholesale_price'] ?? null,
                    'wholesale_min_amount' => $variantData['wholesale_min_amount'] ?? null,
                    'order' => $variantData['order'] ?? null,
                    'theme_id' => $variantData['theme_id'] ?? null,
                    'stock_channels' => $variantData['stock_channels'] ?? null,
                    'img' => $imagePath ?? null,
                ]);

                $variantDbIds[] = $newVariant->id;
            }
        }

        return $variantDbIds;
    }

    /**
     * Recolecta los valores puntuales (fijos) de attributesvalues, con id concreto.
     * Rechaza el formato viejo (attribute_id sin id), que era para la variante
     * comodín que se dio de baja.
     */
    private function collectFixedAttributeValues(array $variantData, $index): array
    {
        $fixedValues = [];

        if (!empty($variantData['attributesvalues'])) {
            foreach ($variantData['attributesvalues'] as $val) {
                if (isset($val['id']) && $val['id']) {
                    $fixedValues[] = ['id' => (int) $val['id']];
                } elseif (isset($val['attribute_id']) && $val['attribute_id']) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "variants.$index.attributesvalues" => ["Formato inválido: para \"Todos\" en un atributo hay que mandarlo en variants[$index][attributes][][attribute_id], no en attributesvalues. attributesvalues solo acepta valores puntuales con \"id\"."],
                    ]);
                }
            }
        }

        return $fixedValues;
    }

    /**
     * Recolecta, por cada atributo marcado como "Todos" en `attributes`, los
     * attribute_value_id que el producto tiene asociados para ese atributo. No
     * explota en combinaciones — esta lista se guarda tal cual en la variante.
     */
    private function collectAvailableAttributes(Product $product, array $variantData, $index): array
    {
        $availableAttributes = [];

        if (!empty($variantData['attributes'])) {
            foreach ($variantData['attributes'] as $attr) {
                if (isset($attr['attribute_id']) && $attr['attribute_id']) {
                    $availableValueIds = $product->attributeValues()
                        ->where('attribute_values.attribute_id', $attr['attribute_id'])
                        ->pluck('attribute_values.id')
                        ->map(fn($id) => (int) $id)
                        ->values()
                        ->all();

                    if (empty($availableValueIds)) {
                        $attributeName = Attribute::find($attr['attribute_id'])->name ?? "ID {$attr['attribute_id']}";
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "variants.$index.attributes" => ["El producto no tiene valores asociados para el atributo \"$attributeName\". Asociá primero sus attribute_values al producto antes de usar \"Todos\" con ese atributo."],
                        ]);
                    }

                    $availableAttributes[] = [
                        'attribute_id' => (int) $attr['attribute_id'],
                        'available_value_ids' => $availableValueIds,
                    ];
                }
            }
        }

        return $availableAttributes;
    }

    /**
     * Chequea si alguna variante puntual (sin atributos "Todos") ya existente del
     * producto cae dentro del rango que cubriría esta edición "Todos" — expande el
     * producto cartesiano de los valores disponibles + los fijos, y busca una
     * variante existente cuya combinación exacta matchee alguna de esas.
     */
    private function findOverlappingPunctualVariant(Product $product, array $availableAttributes, array $fixedValues, array $excludeVariantIds = [])
    {
        $groups = array_map(fn($a) => $a['available_value_ids'], $availableAttributes);
        $fixedIds = collect($fixedValues)->pluck('id')->map(fn($id) => (int) $id)->all();

        $combinations = [[]];
        foreach ($groups as $group) {
            $tmp = [];
            foreach ($combinations as $comb) {
                foreach ($group as $valueId) {
                    $tmp[] = array_merge($comb, [$valueId]);
                }
            }
            $combinations = $tmp;
        }

        $excludeVariantIds = array_filter(array_map('intval', $excludeVariantIds));

        $existingVariants = $product->variants()
            ->when(!empty($excludeVariantIds), fn($q) => $q->whereNotIn('id', $excludeVariantIds))
            ->get();

        foreach ($combinations as $combination) {
            $targetIds = collect(array_merge($combination, $fixedIds))
                ->map(fn($id) => (int) $id)->sort()->values()->all();

            foreach ($existingVariants as $existing) {
                if (!empty($existing->variant['available_attributes'] ?? [])) {
                    continue; // es otra variante comodín, no puntual — no cuenta como conflicto
                }

                $existingIds = collect($existing->variant['attributesvalues'] ?? [])
                    ->pluck('id')->filter()->map(fn($id) => (int) $id)->sort()->values()->all();

                if ($existingIds === $targetIds) {
                    return $existing;
                }
            }
        }

        return null;
    }

    /**
     * Genera el producto cartesiano de un array de arrays
     */
    private function cartesianProduct(array $arrays): array
    {
        $result = [[]];
        foreach ($arrays as $propertyValues) {
            $tmp = [];
            foreach ($result as $resultItem) {
                foreach ($propertyValues as $propertyValue) {
                    $tmp[] = array_merge($resultItem, [$propertyValue]);
                }
            }
            $result = $tmp;
        }
        return $result;
    }

    public function store(Request $request)
    {
        $validationResponse = $this->validateProductRequest($request);
        if ($validationResponse) {
            return $validationResponse;
        }
        DB::beginTransaction();
        $productData = $this->prepareProductData($request);
        $product = Product::create($productData);
        // Generamos SKU si no viene enviado
        if (!$request->filled('sku')) {
            $words = explode(' ', $request->input('name'));
            $initials = '';
            foreach ($words as $word) {
                $initials .= strtoupper(mb_substr($word, 0, 1));
            }
            $productData['sku'] = $initials . '-' . ($product->id ?? uniqid());
            $product->sku = $productData['sku'];
            $product->save();
        } else {
            $productData['sku'] = $request->input('sku');
            $product->sku = $productData['sku'];
            $product->save();
        }
        // Generar slug si no viene enviado
        if (!$request->filled('slug')) {
            $product->slug = Str::slug($product->name) . '-' . $product->id;
            $product->save();
        }
        $this->syncProductRelations($product, $request);
        $variantDbIds = $this->createProductVariants($product, $request);
        $this->createProductWholesales($product, $request);
        $this->createOrUpdateProductCustomization($product, $request);
        $this->createProductImages($product, $request);
        DB::commit();
        $this->logAudit(Auth::user(), 'Product Created', $request->all(), $product);
        $product->load([
            'type',
            'status',
            'stockStatus',
            'categories',
            'attributes',
            'attributeValues',
            'variants',
            'tag',
            'theme',
            'images',
            'costs',
            'customization',
            'wholesales',
            'relatedProducts',
        ]);
        \App\Services\StockAlertService::checkAndNotify($product);
        return $this->success($product, 'Producto creado exitosamente', 201);
    }

    protected function validateProductUpdateRequest(Request $request, int $productId)
    {
        $rules = [
            'name' => 'required|string|max:255',
            'sku' => ['nullable', 'string', 'max:255', Rule::unique('products', 'sku')->ignore($productId)],
            'product_type_id' => 'required|integer|exists:product_types,id',
            'price' => 'required|numeric',
            'discounted_price' => 'nullable|numeric|lt:price',
            'discounted_start' => 'nullable|date',
            'discounted_end' => 'nullable|date',
            'product_stock_status_id' => 'required|integer|exists:product_stock_statuses,id',
            'stock_quantity' => 'nullable|integer',
            'stock_alert' => 'nullable|integer|min:0',
            'wholesale_price' => 'nullable|numeric',
            'wholesale_min_amount' => 'nullable|integer|min:0',
            'tag_id' => 'nullable|exists:configuration_tags,id',
            'theme_id' => 'nullable|exists:pdf_themes,id',
            'costs' => 'nullable|array',
            'costs.*' => 'integer|exists:costs,id',
            'categories' => 'required|array|min:1',
            'categories.*' => 'exists:categories,id',
            'wholesales' => 'nullable|array',
            'wholesales.*.amount' => 'required_with:wholesales|numeric|min:0',
            'wholesales.*.discount' => 'required_with:wholesales|numeric|min:0',
            'wholesales.*.id' => 'nullable|integer|exists:product_wholesales,id',
            'description' => 'nullable|string',
            'shortDescription' => 'nullable|string',
            'shipping_text' => 'nullable|string',
            'shipping_time_text' => 'nullable|string',
            'notifications_text' => 'nullable|string',
            'tutorial_link' => 'nullable|url|max:2048',
            'is_customizable' => 'nullable|boolean',
            'is_feature' => 'nullable|boolean',
            'is_sale' => 'nullable|boolean',
            'is_wholesale' => 'nullable|boolean',
            'wholesale_hidden' => 'nullable|in:0,1,true,false',
            'product_status_id' => 'required|integer|exists:product_statuses,id',
            'related_products' => 'nullable|array',
            'related_products.*' => 'integer|exists:products,id',
            'attributes' => 'nullable|array',
            'attributes.*.id' => 'required_with:attributes.*|integer|exists:attributes,id',
            'attributes.*.order' => 'nullable|integer',
            'attributes_values' => 'nullable|array',
            'attributes_values.*.id' => 'nullable|integer|exists:attribute_values,id',
            'attributes_values.*.metadata_override' => 'nullable|array',
            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|integer|exists:product_variants,id',
            'variants.*.attributesvalues' => 'nullable|array',
            'variants.*.attributesvalues.*.attribute_id' => 'nullable|integer|exists:attributes,id',
            'variants.*.attributesvalues.*.id' => 'nullable|numeric',
            'variants.*.sku' => ['nullable', 'string', 'max:255'],
            'variants.*.name' => 'nullable|string|max:255',
            'variants.*.price' => 'nullable|numeric',
            'variants.*.discounted_price' => 'nullable|numeric',
            'variants.*.discounted_start' => 'nullable|date',
            'variants.*.discounted_end' => 'nullable|date',
            'variants.*.stock_status' => 'nullable|integer|exists:product_stock_statuses,id',
            'variants.*.stock_quantity' => 'nullable|integer',
            'variants.*.stock_alert' => 'nullable|integer|min:0',
            'variants.*.is_heritable' => 'nullable|integer|in:0,1',
            'variants.*.wholesale_price' => 'nullable|numeric',
            'variants.*.wholesale_min_amount' => 'nullable|integer|min:0',
            'variants.*.order' => 'nullable|integer|min:0',
            'variants.*.stock_channels' => 'nullable|json',
            'variants.*.img' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'variants.*.delete_img' => 'nullable|boolean',
            'meta_data' => 'nullable|json',
            'stock_channels' => 'nullable|json',
            'customization' => 'nullable|json',
            'images' => 'nullable|array',
            'images.*.id' => 'nullable|integer|exists:product_images,id',
            'images.*.img' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'images.*.position' => 'nullable|integer|min:0',
            'main_image_index' => 'nullable|integer|min:0',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Product Update Validation Fail (Initial)', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        $decodedData = $request->all();
        $jsonFieldsToDecode = ['meta_data', 'customization', 'stock_channels'];

        foreach ($jsonFieldsToDecode as $field) {
            if ($request->has($field) && is_string($request->input($field))) {
                $decodedValue = json_decode($request->input($field), true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $decodedData[$field] = is_array($decodedValue)
                        ? $this->normalizeEmptyStringsToNull($decodedValue)
                        : $decodedValue;
                } else {
                    $validator->errors()->add($field, 'El campo ' . $field . ' no es un JSON válido después de la decodificación.');
                    $this->logAudit(Auth::user(), 'Product Update Validation Fail (JSON Decode Error)', $request->all(), $validator->errors());
                    return $this->validationError($validator->errors());
                }
            }
        }
        $internalJsonRules = [
            'customization' => 'nullable|array',
            'customization.is_details_active' => 'nullable|integer|in:0,1',
            'customization.is_colors_active' => 'nullable|integer|in:0,1',
            'customization.is_icons_active' => 'nullable|integer|in:0,1',
            'customization.is_name_active' => 'nullable|integer|in:0,1',
            'customization.is_last_name_active' => 'nullable|integer|in:0,1',
            'customization.is_text_active' => 'nullable|integer|in:0,1',
            'customization.is_list_active' => 'nullable|integer|in:0,1',
            'customization.text' => 'nullable|string',
            'customization.name_max_characters' => 'nullable|integer|min:1',
            'customization.is_name_mandatory' => 'nullable|integer|in:0,1',
            'customization.last_name_max_characters' => 'nullable|integer|min:1',
            'customization.is_last_name_mandatory' => 'nullable|integer|in:0,1',
            'customization.text_max_characters' => 'nullable|integer|min:1',
            'customization.is_text_mandatory' => 'nullable|integer|in:0,1',
            'customization.is_list_mandatory' => 'nullable|integer|in:0,1',
            'customization.colors' => 'nullable|array',
            'customization.colors.*' => 'integer|exists:personalization_colors,id',
            'customization.icons' => 'nullable|array',
            'customization.icons.*' => 'integer|exists:personalization_icons,id',
            'meta_data' => 'nullable|array',
            'meta_data.title' => 'nullable|string|max:255',
            'meta_data.description' => 'nullable|string',
            'stock_channels' => 'nullable|array',
            'stock_channels.*.channel' => 'integer|exists:channels,id',
            'stock_channels.*.channel_name' => 'string|max:255',
            'stock_channels.*.stock_status' => 'integer|exists:product_stock_statuses,id',
            'stock_channels.*.stock_status_name' => 'string|max:100',
            'stock_channels.*.stock_quantity' => 'nullable|integer',
            'stock_channels.*.stock_alert' => 'nullable|integer|min:0',
            'stock_channels.*.is_heritable' => 'nullable|integer|in:0,1',
        ];
        $internalValidator = Validator::make($decodedData, $internalJsonRules);
        if ($internalValidator->fails()) {
            $this->logAudit(Auth::user(), 'Product Update Validation Fail (Internal JSON)', $decodedData, $internalValidator->errors());
            return $this->validationError($internalValidator->errors());
        }

        return null;
    }

    protected function prepareProductUpdateData(Request $request, Product $product): array
    {
        $productData = $request->except([
            'categories',
            'variants',
            'images',
            'main_image_index',
            'variants_image',
            'costs',
            'attributes',
            'wholesales',
            'customization',
            'related_products',
        ]);
        $productData['is_feature'] = (bool) ($request->input('is_feature', false));
        $productData['is_customizable'] = (bool) ($request->input('is_customizable', false));
        $productData['is_sale'] = (bool) ($request->input('is_sale', true));
        $productData['is_wholesale'] = (bool) ($request->input('is_wholesale', false));
        $productData['wholesale_hidden'] = filter_var($request->input('wholesale_hidden', false), FILTER_VALIDATE_BOOLEAN);

        if ($request->filled('name') && $request->input('name') !== $product->name) {
            $productData['slug'] = $this->generateUniqueSlug($request->input('name'), $product->id);
        }

        // solo actualizar SKU si viene en request o si no existe
        if ($request->filled('sku')) {
            $productData['sku'] = $request->input('sku');
        } elseif (empty($product->sku)) {
            $words = explode(' ', $request->input('name'));
            $initials = '';
            foreach ($words as $word) {
                $initials .= strtoupper(mb_substr($word, 0, 1));
            }
            $productData['sku'] = $initials . '-' . ($product->id ?? uniqid());
        }

        $jsonFields = ['meta_data', 'stock_channels'];
        foreach ($jsonFields as $field) {
            if ($request->has($field)) {
                $value = $request->input($field);
                if (is_string($value)) {
                    $decodedValue = json_decode($value, true);
                    $productData[$field] = (json_last_error() === JSON_ERROR_NONE) ? $decodedValue : null;
                } else {
                    $productData[$field] = $value;
                }
            } else {
                $productData[$field] = null;
            }
        }

        if (!$request->filled('discounted_start')) {
            $productData['discounted_start'] = null;
        }
        if (!$request->filled('discounted_end')) {
            $productData['discounted_end'] = null;
        }

        return $productData;
    }

    protected function syncProductUpdateRelations(Product $product, Request $request)
    {
        if ($request->has('categories')) {
            $categories = collect($request->categories)
                ->filter(fn($id) => is_numeric($id))
                ->map(fn($id) => (int) $id)
                ->toArray();
            $product->categories()->sync($categories);
        } else {
            $product->categories()->detach();
        }

        if ($request->has('costs')) {
            $costs = collect($request->costs)
                ->filter(fn($id) => is_numeric($id))
                ->map(fn($id) => (int) $id)
                ->toArray();
            $product->costs()->sync($costs);

            // Calcular y guardar porcentajes después de sincronizar costos
            $priceService = new ProductPriceService();
            $product->refresh(); // Recargar para tener los costos actualizados
            $product->load('costs');
            $priceService->calculateAndSavePercentages($product);
            $product->save();
        } else {
            $product->costs()->detach();
        }

        if ($request->has('attributes')) {
            $attributes = $request->input('attributes');

            // Si es un string JSON (ej: '["6"]'), decodificarlo
            if (is_string($attributes)) {
                $attributes = json_decode($attributes, true);
            }

            Log::info("Syncing attributes for product ID {$product->id}: ", $attributes);

            // Soporta tanto array de IDs como array de objetos {id, order}
            $syncData = [];
            foreach ($attributes as $index => $item) {
                if (is_array($item) && isset($item['id'])) {
                    $syncData[(int) $item['id']] = ['order' => (int) ($item['order'] ?? $index)];
                } else {
                    $syncData[(int) $item] = ['order' => $index];
                }
            }
            $product->attributes()->sync($syncData);

        } else {
            $product->attributes()->detach();
        }

        if ($request->has('related_products')) {
            $relatedProducts = collect($request->related_products)
                ->filter(fn($id) => is_numeric($id))
                ->map(fn($id) => (int) $id)
                ->toArray();
            $product->relatedProducts()->sync($relatedProducts);
        } else {
            $product->relatedProducts()->detach();
        }

        if ($request->has('attributes_values')) {
            $syncData = $this->buildAttributeValuesSyncData($request->input('attributes_values'), $request->file('attributes_values') ?? [], $product);
            $product->attributeValues()->sync($syncData);
        } else {
            $product->attributeValues()->detach();
        }
    }

    protected function updateProductVariants(Product $product, Request $request): array
    {
        $variantDbIds = [];

        // si no existen variantes eliminamos las existentes
        if (!$request->has('variants') || !is_array($request->input('variants'))) {
            $product->variants()->delete();
            return $variantDbIds;
        }

        if ($request->has('variants') && is_array($request->input('variants'))) {
            $variantsArray = $request->input('variants');

            // Variantes existentes que este mismo request va a eliminar (no vienen
            // mencionadas por id en ningún ítem de `variants[]`) — no cuentan como
            // conflicto para la validación de solapamiento de "Todos", porque van a
            // dejar de existir apenas termine de procesarse este mismo save.
            $explicitIds = collect($variantsArray)
                ->pluck('id')->filter()->map(fn($id) => (int) $id)->values()->all();
            $idsBeingRemoved = $product->variants()
                ->whereNotIn('id', $explicitIds ?: [0])
                ->pluck('id')
                ->all();

            foreach ($variantsArray as $index => $variantData) {
                if (!is_array($variantData)) {
                    Log::error("updateProductVariants: Variant data at index $index is not an array: " . json_encode($variantData));
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "variants.$index" => ['Los datos de la variante no son válidos (cada variante debe ser un objeto).'],
                    ]);
                }

                // 🔄 Convertir stock_channels de JSON string a array si es necesario
                if (!empty($variantData['stock_channels']) && is_string($variantData['stock_channels'])) {
                    $decoded = json_decode($variantData['stock_channels'], true);

                    if (json_last_error() === JSON_ERROR_NONE) {
                        $variantData['stock_channels'] = $this->normalizeEmptyStringsToNull($decoded);
                    } else {
                        Log::error("updateProductVariants: Error al decodificar JSON en stock_channels para variante $index: " . json_last_error_msg());
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "variants.$index.stock_channels" => ['El formato de stock_channels no es un JSON válido.'],
                        ]);
                    }
                }

                // 🔹 Validación básica
                $singleVariantValidator = Validator::make($variantData, [
                    'id' => 'nullable|exists:product_variants,id',
                    'attributes' => 'nullable|array',
                    'attributes.*.attribute_id' => 'required|integer|exists:attributes,id',
                    'attributesvalues' => 'nullable|array',
                    'attributesvalues.*.id' => 'nullable|numeric',
                    'attributesvalues.*.attribute_id' => 'nullable|integer|exists:attributes,id',
                    'sku' => ['nullable', 'string', 'max:255'],
                    'name' => 'nullable|string|max:255',
                    'price' => 'nullable|numeric',
                    'discounted_price' => 'nullable|numeric|lt:price',
                    'discounted_start' => 'nullable|date',
                    'discounted_end' => 'nullable|date',
                    'stock_status' => 'nullable|integer|exists:product_stock_statuses,id',
                    'stock_quantity' => 'nullable|integer',
                    'stock_alert' => 'nullable|integer|min:0',
                    'wholesale_price' => 'nullable|numeric',
                    'wholesale_min_amount' => 'nullable|integer|min:0',
                    'order' => 'nullable|integer|min:0',
                    'theme_id' => 'nullable|integer|exists:pdf_themes,id',
                    'stock_channels' => 'nullable|array',
                    'stock_channels.*.channel' => 'integer|exists:channels,id',
                    'stock_channels.*.channel_name' => 'string|max:255',
                    'stock_channels.*.stock_status' => 'integer|exists:product_stock_statuses,id',
                    'stock_channels.*.stock_status_name' => 'string|max:100',
                    'stock_channels.*.stock_quantity' => 'nullable|integer',
                    'stock_channels.*.stock_alert' => 'nullable|integer|min:0',
                    'img' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                ]);

                if ($singleVariantValidator->fails()) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "variants.$index" => $singleVariantValidator->errors()->all(),
                    ]);
                }

                // 🔹 Valores puntuales (fijos) de esta variante
                $fixedValues = $this->collectFixedAttributeValues($variantData, $index);

                // 🔹 Atributos "Todos": NO explota — arma 1 sola variante con el listado
                // de valores disponibles para cada atributo marcado, guardado aparte.
                $availableAttributes = $this->collectAvailableAttributes($product, $variantData, $index);

                // 🔹 Si hay atributos "Todos", que no se solape con una variante puntual
                // ya existente dentro de ese rango. Se excluyen: la propia variante (si se
                // está editando una que ya es comodín) y las que este mismo request va a
                // borrar por no venir mencionadas (ej. sacar 4 variantes puntuales del
                // formulario y crear el comodín que las reemplaza, en el mismo guardado).
                if (!empty($availableAttributes)) {
                    $excludeIds = array_merge([$variantData['id'] ?? null], $idsBeingRemoved);
                    $conflict = $this->findOverlappingPunctualVariant($product, $availableAttributes, $fixedValues, $excludeIds);
                    if ($conflict) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "variants.$index" => ["Ya existe una variante puntual (ID {$conflict->id}) dentro del rango de esta edición \"Todos\". Eliminá o editá esa variante puntual antes de crear el comodín."],
                        ]);
                    }
                }

                $variantDataCopy = $variantData;
                $variantDataCopy['attributesvalues'] = $fixedValues;
                $variantDataCopy['available_attributes'] = $availableAttributes;
                unset($variantDataCopy['attributes']);

                // Calcular porcentajes de la variante
                $priceService = new ProductPriceService();
                $product->load('costs');
                $totalCosts = $product->costs ? $product->costs->sum('price') : 0;

                $variantPrice = $variantData['price'] ?? null;
                $variantDiscountedPrice = $variantData['discounted_price'] ?? null;

                if ($variantPrice && $totalCosts > 0) {
                    $variantDataCopy['profit_percentage'] = $priceService->calculateProfitPercentage($variantPrice, $totalCosts);
                }

                if ($variantPrice && $variantDiscountedPrice) {
                    $variantDataCopy['discount_percentage'] = $priceService->calculateDiscountPercentage($variantPrice, $variantDiscountedPrice);
                }

                $variantImageFile = $request->file("variants.$index.img");
                $imagePath = null;
                $variant = null;

                if (!empty($variantData['id'])) {
                    $variant = ProductVariant::find($variantData['id']);
                }

                if ($variant) {
                    // 🔹 Update
                    if (!empty($variantData['delete_img']) && $variantData['delete_img']) {
                        // 🔹 Solo borrar si se pidió explícitamente eliminar
                        if ($variant->img && Storage::disk('public_uploads')->exists($variant->img)) {
                            Storage::disk('public_uploads')->delete($variant->img);
                        }
                        $imagePath = null;
                    } elseif ($variantImageFile instanceof \Illuminate\Http\UploadedFile && $variantImageFile->isValid()) {
                        // 🔹 Solo reemplazar si se sube una imagen nueva
                        if ($variant->img && Storage::disk('public_uploads')->exists($variant->img)) {
                            Storage::disk('public_uploads')->delete($variant->img);
                        }
                        $imageName = 'images/product_variants/' . uniqid('img_') . '.' . $variantImageFile->getClientOriginalExtension();
                        Storage::disk('public_uploads')->put($imageName, file_get_contents($variantImageFile->getRealPath()));
                        $imagePath = $imageName;
                    } else {
                        // 🔹 Mantener la imagen actual
                        $imagePath = $variant->img;
                    }

                    $variant->update([
                        'variant' => $variantDataCopy,
                        'sku' => $variantData['sku'] ?? null,
                        'name' => $variantData['name'] ?? null,
                        'price' => $variantData['price'] ?? null,
                        'discounted_price' => $variantData['discounted_price'] ?? null,
                        'discounted_start' => $variantData['discounted_start'] ?? null,
                        'discounted_end' => $variantData['discounted_end'] ?? null,
                        'stock_status' => $variantData['stock_status'] ?? null,
                        'stock_quantity' => $variantData['stock_quantity'] ?? null,
                        'wholesale_price' => $variantData['wholesale_price'] ?? null,
                        'wholesale_min_amount' => $variantData['wholesale_min_amount'] ?? null,
                        'order' => $variantData['order'] ?? null,
                        'theme_id' => $variantData['theme_id'] ?? null,
                        'stock_channels' => $variantData['stock_channels'] ?? null,
                        'img' => $imagePath,
                    ]);
                } else {
                    // 🔹 Create
                    if ($variantImageFile instanceof \Illuminate\Http\UploadedFile && $variantImageFile->isValid()) {
                        $imageName = 'images/product_variants/' . uniqid('img_') . '.' . $variantImageFile->getClientOriginalExtension();
                        Storage::disk('public_uploads')->put($imageName, file_get_contents($variantImageFile->getRealPath()));
                        $imagePath = $imageName;
                    }

                    $variant = ProductVariant::create([
                        'product_id' => $product->id,
                        'variant' => $variantDataCopy,
                        'sku' => $variantData['sku'] ?? null,
                        'name' => $variantData['name'] ?? null,
                        'price' => $variantData['price'] ?? null,
                        'discounted_price' => $variantData['discounted_price'] ?? null,
                        'discounted_start' => $variantData['discounted_start'] ?? null,
                        'discounted_end' => $variantData['discounted_end'] ?? null,
                        'stock_status' => $variantData['stock_status'] ?? null,
                        'stock_quantity' => $variantData['stock_quantity'] ?? null,
                        'wholesale_price' => $variantData['wholesale_price'] ?? null,
                        'wholesale_min_amount' => $variantData['wholesale_min_amount'] ?? null,
                        'order' => $variantData['order'] ?? null,
                        'theme_id' => $variantData['theme_id'] ?? null,
                        'stock_channels' => $variantData['stock_channels'] ?? null,
                        'img' => $imagePath,
                    ]);
                }

                $variantDbIds[] = $variant->id;
            }

            // 🔹 Eliminar las variantes que no llegaron en el request
            $product->variants()
                ->whereNotIn('id', $variantDbIds)
                ->get()
                ->each(function ($variant) {
                    if ($variant->img && Storage::disk('public_uploads')->exists($variant->img)) {
                        Storage::disk('public_uploads')->delete($variant->img);
                    }
                    $variant->delete();
                });
        }

        return $variantDbIds;
    }

    protected function updateProductImages(Product $product, Request $request)
    {
        $currentImageIds = $product->images->pluck('id')->toArray();
        $incomingImageIds = [];
        $mainImageIndex = (int) $request->input('main_image_index', 0);
        $mainImageCandidateId = null;

        // Usamos $request->all() para traer TODO (inputs + archivos)
        $allIncomingImagesData = $request->all()['images'] ?? null;
        $imageFiles = $request->file('images', []);
        $imagesCollection = collect($imageFiles);

        if (!is_array($allIncomingImagesData)) {
            Log::info("No se enviaron datos válidos en 'images' del request");
            // Opcional: podés decidir qué hacer si no hay imágenes válidas
            return;
        }

        foreach ($allIncomingImagesData as $index => $imageData) {
            $imageId = $imageData['id'] ?? null;
            $file = $imagesCollection->get($index)['img'] ?? null;

            if ($file instanceof \Illuminate\Http\UploadedFile && $file->isValid()) {
                $filename = 'images/products/' . uniqid('img_') . '.' . $file->getClientOriginalExtension();
                Storage::disk('public_uploads')->put($filename, file_get_contents($file->getRealPath()));

                if ($imageId && in_array($imageId, $currentImageIds)) {
                    // Reemplazar imagen existente
                    $image = ProductImage::find($imageId);
                    if ($image) {
                        if ($image->img && Storage::disk('public_uploads')->exists($image->img)) {
                            Storage::disk('public_uploads')->delete($image->img);
                        }
                        $image->update(['img' => $filename, 'position' => $index]);
                        $incomingImageIds[] = $imageId;
                    }
                } else {
                    // Crear nueva imagen
                    $newImage = ProductImage::create([
                        'product_id' => $product->id,
                        'img' => $filename,
                        'is_main' => 0,
                        'position' => $index,
                    ]);
                    $incomingImageIds[] = $newImage->id;
                    $imageId = $newImage->id; // para marcar como principal
                }
            } elseif ($imageId && in_array($imageId, $currentImageIds)) {
                // No hay archivo nuevo, conservar la imagen existente y actualizar su posición
                ProductImage::where('id', $imageId)->update(['position' => $index]);
                $incomingImageIds[] = $imageId;
            }

            // Marcar la imagen principal según el índice
            if ($mainImageIndex === $index && $imageId) {
                $mainImageCandidateId = $imageId;
            }
        }

        // Eliminar imágenes que no fueron enviadas en la request
        $imagesToDelete = array_diff($currentImageIds, $incomingImageIds);
        foreach ($imagesToDelete as $id) {
            $image = ProductImage::find($id);
            if ($image) {
                if ($image->img && Storage::disk('public_uploads')->exists($image->img)) {
                    Storage::disk('public_uploads')->delete($image->img);
                }
                $image->delete();
            }
        }

        // Actualizar la imagen principal
        if ($mainImageCandidateId) {
            ProductImage::where('product_id', $product->id)->update(['is_main' => 0]);
            ProductImage::where('id', $mainImageCandidateId)->update(['is_main' => 1]);
        }

        Log::info('Final image IDs kept:', $incomingImageIds);
        Log::info('Deleted image IDs:', $imagesToDelete);
    }

    public function updateImagePositions(Request $request, string $productId)
    {
        $product = $this->findObject(Product::class, $productId);

        $validator = Validator::make($request->all(), [
            'positions' => 'required|array|min:1',
            'positions.*.id' => 'required|integer|exists:product_images,id',
            'positions.*.position' => 'required|integer|min:0',
        ]);

        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Update Image Positions', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        foreach ($request->positions as $item) {
            ProductImage::where('id', $item['id'])
                ->where('product_id', $productId)
                ->update(['position' => $item['position']]);
        }

        $this->logAudit(Auth::user(), 'Update Image Positions', $request->all(), 'Success');
        return $this->success(null, 'Posiciones de imágenes actualizadas correctamente');
    }


    protected function updateProductWholesales(Product $product, Request $request)
    {
        $currentWholesaleIds = $product->wholesales->pluck('id')->toArray();
        $incomingWholesaleIds = [];
        if ($request->has('wholesales') && is_array($request->input('wholesales'))) {
            $wholesalesData = $request->input('wholesales');
            foreach ($wholesalesData as $wholesale) {
                $wholesaleId = $wholesale['id'] ?? null;
                if (is_array($wholesale)) {
                    if ($wholesaleId && in_array($wholesaleId, $currentWholesaleIds)) {
                        $wholesaleRecord = ProductWholesale::find($wholesaleId);
                        if ($wholesaleRecord) {
                            $wholesaleRecord->update([
                                'amount' => $wholesale['amount'],
                                'discount' => $wholesale['discount'],
                            ]);
                            $incomingWholesaleIds[] = $wholesaleId;
                        }
                    } else {
                        $newWholesale = new ProductWholesale([
                            'amount' => $wholesale['amount'],
                            'discount' => $wholesale['discount'],
                        ]);
                        $product->wholesales()->save($newWholesale);
                        $incomingWholesaleIds[] = $newWholesale->id;
                    }
                } else {
                    Log::warning('Unexpected type for wholesale data element: ' . gettype($wholesale));
                }
            }
        }

        $wholesalesToDelete = array_diff($currentWholesaleIds, $incomingWholesaleIds);
        if (!empty($wholesalesToDelete)) {
            ProductWholesale::destroy($wholesalesToDelete);
        }
    }

    public function update(Request $request, string $id)
    {
        $product = $this->findObject(Product::class, $id);
        $validationResponse = $this->validateProductUpdateRequest($request, $product->id);
        if ($validationResponse) {
            return $validationResponse;
        }

        DB::beginTransaction();
        $productData = $this->prepareProductUpdateData($request, $product);
        $product->update($productData);
        $this->syncProductUpdateRelations($product, $request);
        $variantDbIds = $this->updateProductVariants($product, $request);
        $this->updateProductImages($product, $request);
        $this->updateProductWholesales($product, $request);
        $this->createOrUpdateProductCustomization($product, $request);
        DB::commit();
        $this->logAudit(Auth::user(), 'Product Updated', $request->all(), $product);
        $product->load([
            'type',
            'status',
            'stockStatus',
            'categories',
            'attributes',
            'attributeValues',
            'variants',
            'tag',
            'theme',
            'images',
            'costs',
            'wholesales',
            'customization',
            'relatedProducts',
        ]);
        \App\Services\StockAlertService::checkAndNotify($product);
        return $this->success($product, 'Producto actualizado exitosamente', 200);
    }

    public function sendProductInquiry(Request $request)
    {
        $rules = [
            'id_product' => 'required|integer|exists:products,id',
            'name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|email|max:150',
            'phone' => 'nullable|string|max:30',
            'amount' => 'required|integer|min:1',
            'text' => 'nullable|string|max:500',
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        DB::beginTransaction();

        try {
            $validated = $validator->validated();

            // Obtener el producto
            $product = Product::find($validated['id_product']);
            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'El producto no fue encontrado.',
                ], 404);
            }

            $notifyEmail = env('MAIL_NOTIFICATION_TO');

            // Enviar el correo
            Mail::to($notifyEmail)
                ->send(new ProductInquiryMail(
                    $validated['name'],
                    $validated['last_name'],
                    $validated['email'],
                    $validated['phone'] ?? null,
                    $validated['amount'],
                    $validated['text'] ?? null,
                    $product->name
                ));

            DB::commit();

            // Registrar auditoría (si existe tu método logAudit)
            if (method_exists($this, 'logAudit')) {
                $this->logAudit(
                    Auth::user(),
                    'Product Inquiry',
                    $request->all(),
                    ['product_id' => $product->id]
                );
            }

            return response()->json([
                'success' => true,
                'message' => 'Consulta enviada correctamente.',
                'product' => $product->only(['id', 'name']),
            ], 200);


        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error en sendProductInquiry: ' . $e->getMessage(), [
                'request' => $request->all(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error inesperado, inténtelo más tarde',
                'data' => [
                    'error' => $e->getMessage(),
                    'type' => get_class($e)
                ]
            ], 500);
        }
    }


    public function sendInquiry(Request $request)
    {
        $rules = [
            'id_product' => 'required|integer|exists:products,id',
            'name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|email|max:150',
            'phone' => 'nullable|string|max:30',
            'amount' => 'required|integer|min:1',
            'text' => 'nullable|string|max:500',
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        DB::beginTransaction();

        try {
            $validated = $validator->validated();

            // Obtener el producto
            $product = Product::find($validated['id_product']);
            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'El producto no fue encontrado.',
                ], 404);
            }

            $notifyEmail = env('MAIL_NOTIFICATION_TO');

            // Enviar el correo
            Mail::to($notifyEmail)
                ->send(new ProductInquiryMail(
                    $validated['name'],
                    $validated['last_name'],
                    $validated['email'],
                    $validated['phone'] ?? null,
                    $validated['amount'],
                    $validated['text'] ?? null,
                    $product->name
                ));

            DB::commit();

            // Registrar auditoría (si existe tu método logAudit)
            if (method_exists($this, 'logAudit')) {
                $this->logAudit(
                    Auth::user(),
                    'Product Inquiry',
                    $request->all(),
                    ['product_id' => $product->id]
                );
            }

            return response()->json([
                'success' => true,
                'message' => 'Consulta enviada correctamente.',
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error en sendProductInquiry: ' . $e->getMessage(), [
                'request' => $request->all(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error inesperado, inténtelo más tarde',
                'data' => [
                    'error' => $e->getMessage(),
                    'type' => get_class($e)
                ]
            ], 500);
        }
    }

    public function delete($id)
    {
        $product = $this->findObject(Product::class, $id);
        $product->delete();
        $this->logAudit(Auth::user(), 'Delete Product', $id, $product);
        return $this->success($product, 'Product eliminado');
    }

    public function bulkDelete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids'   => 'required|array|min:1',
            'ids.*' => 'required|integer|exists:products,id',
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $ids = $request->input('ids');
        $products = Product::whereIn('id', $ids)->get();
        $deletedCount = 0;

        foreach ($products as $product) {
            $product->delete();
            $deletedCount++;
        }

        $this->logAudit(Auth::user(), 'Bulk Delete Products', $ids, ['deleted_count' => $deletedCount]);

        return $this->success(['deleted_count' => $deletedCount], "Se eliminaron {$deletedCount} productos correctamente");
    }

    public function generateUniqueSlug(string $name, $productId = null): string
    {
        // Convertimos el nombre a slug básico
        $slug = Str::slug($name);
        $slug = $slug . '-' . $productId;

        // Guardamos el slug original para usarlo en caso de duplicados
        $originalSlug = $slug;
        $counter = 1;

        // Validamos si ya existe un slug igual
        while (
            Product::where('slug', $slug)
                ->when($productId, fn($query) => $query->where('id', '!=', $productId))
                ->exists()
        ) {
            $slug = $originalSlug . '-' . $counter++;
        }

        Log::info("Generated unique slug: $slug for product name: $name");

        return $slug;
    }

    protected function generateUniqueSku(string $name, int $productId = null): string
    {
        $baseSku = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 8));
        $sku = $baseSku . '-' . $productId;

        while (Product::where('sku', $sku)->when($productId, fn($q) => $q->where('id', '!=', $productId))->exists()) {
            $sku = $baseSku . '-' . $productId;
        }

        return $sku;
    }

    public function bulkAssignCategories(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'product_ids' => 'required|array',
                'product_ids.*' => 'integer|exists:products,id',
                'category_ids' => 'required|array',
                'category_ids.*' => 'integer|exists:categories,id',
                'mode' => 'nullable|string|in:sync,attach,detach',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Datos inválidos',
                    'errors' => $validator->errors(),
                ], 402);
            }

            $productIds = $request->product_ids;
            $categoryIds = $request->category_ids;
            $mode = $request->mode ?? 'sync'; // Por defecto reemplaza todas las categorías

            foreach ($productIds as $productId) {
                $product = Product::find($productId);
                if ($product) {
                    switch ($mode) {
                        case 'attach':
                            $product->categories()->syncWithoutDetaching($categoryIds);
                            break;

                        case 'detach':
                            $product->categories()->detach($categoryIds);
                            break;

                        case 'sync':
                        default:
                            $product->categories()->sync($categoryIds);
                            break;
                    }
                }
            }

            return response()->json([
                'success' => true,
                'message' => match ($mode) {
                    'attach' => 'Categorías agregadas correctamente',
                    'detach' => 'Categorías eliminadas correctamente',
                    default => 'Categorías sincronizadas correctamente',
                }
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error inesperado, inténtelo más tarde',
                'data' => [
                    'error' => $e->getMessage(),
                    'type' => get_class($e)
                ]
            ], 500);
        }
    }

    public function applyTextTemplate(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'product_ids' => 'required|array',
                'product_ids.*' => 'integer|exists:products,id',
                'templates' => 'required|array',
                'templates.notifications_text' => 'nullable|string',
                'templates.shipping_time_text' => 'nullable|string',
                'templates.shipping_text' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Datos inválidos',
                    'errors' => $validator->errors()
                ], 402);
            }

            $productIds = $request->product_ids;
            $templates = $request->templates;

            // Filtramos solo los textos que vienen en el body (para no pisar los ausentes)
            $fieldsToUpdate = array_filter($templates, fn($value) => !is_null($value));

            if (empty($fieldsToUpdate)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se recibió ninguna plantilla para asignar.'
                ], 400);
            }

            // Actualizamos todos los productos seleccionados
            Product::whereIn('id', $productIds)->update($fieldsToUpdate);

            return response()->json([
                'success' => true,
                'message' => 'Plantillas aplicadas correctamente a los productos seleccionados.',
                'updated_fields' => array_keys($fieldsToUpdate),
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Ocurrió un error inesperado, inténtelo más tarde',
                'data' => [
                    'error' => $e->getMessage(),
                    'type' => get_class($e)
                ]
            ], 500);
        }
    }

    /**
     * Sube imágenes como override de un attribute value para un producto específico.
     * Almacena el override en el pivot attribute_value_product.metadata_override
     */
    public function uploadAttributeValueOverrideImages(Request $request, $productId, $attributeValueId)
    {
        $product = $this->findObject(Product::class, $productId);
        $attributeValue = $this->findObject(\App\Models\AttributeValue::class, $attributeValueId);

        $validator = Validator::make($request->all(), [
            'images'   => 'required|array|min:1',
            'images.*' => 'required|file|image|max:5120',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $pivot = $product->attributeValues()->where('attribute_value_id', $attributeValueId)->first();
        if (!$pivot) {
            return $this->error('El attribute value no está asociado a este producto', 404);
        }

        $currentOverride = $pivot->pivot->metadata_override
            ? json_decode($pivot->pivot->metadata_override, true)
            : [];

        // Un producto puede tener varias imágenes por valor: este endpoint agrega.
        $images = $currentOverride['images'] ?? [];
        foreach ($request->file('images') as $file) {
            $path = 'images/attributes/product-overrides/' . uniqid('po_') . '.' . $file->getClientOriginalExtension();
            Storage::disk('public_uploads')->put($path, file_get_contents($file));
            $images[] = $path;
        }

        $currentOverride['images'] = $images;
        $product->attributeValues()->updateExistingPivot($attributeValueId, [
            'metadata_override' => json_encode($currentOverride),
        ]);

        $this->logAudit(Auth::user(), 'Upload Attribute Value Override Images', [
            'product_id' => $productId,
            'attribute_value_id' => $attributeValueId,
        ], $currentOverride);

        return $this->success($currentOverride, 'Imágenes de override subidas correctamente');
    }

    /**
     * Construye el array de sync para attributeValues soportando:
     *   - Nuevo:   [{"id": 1, "metadata_override": {...}}, ...]
     *   - Con img: attributes_values[N][img] = archivo subido
     *   - Legacy:  [1, 2, 3]  (IDs directos, sin override)
     */
    private function buildAttributeValuesSyncData(array $input, array $files = [], ?Product $product = null): array
    {
        // Overrides actuales del producto: si el front no manda img/delete_img/metadata_override
        // para un valor, se conserva el override existente (antes se borraba en cada guardado).
        $currentOverrides = [];
        if ($product && $product->exists) {
            foreach ($product->attributeValues()->get() as $value) {
                $raw = $value->pivot->metadata_override ?? null;
                $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
                $currentOverrides[$value->id] = is_array($decoded) ? $decoded : [];
            }
        }

        $syncData = [];
        $filesToDelete = [];
        foreach ($input as $index => $item) {
            if (is_array($item) && isset($item['id'])) {
                $id       = (int) $item['id'];
                $current  = $currentOverrides[$id] ?? [];
                $override = isset($item['metadata_override']) && is_array($item['metadata_override'])
                    ? $item['metadata_override']
                    : $current;

                // El form del producto maneja solo la imagen principal (images[0], la que se
                // muestra); las demás imágenes del producto para ese valor se conservan.
                $images = array_values($override['images'] ?? []);
                if (!empty($files[$index]['img'])) {
                    $file    = $files[$index]['img'];
                    $path    = 'images/attributes/product-overrides/' . uniqid('po_') . '.' . $file->getClientOriginalExtension();
                    Storage::disk('public_uploads')->put($path, file_get_contents($file));
                    $images[0] = $path;
                } elseif (!empty($item['delete_img'])) {
                    array_shift($images);
                }
                if ($images) {
                    $override['images'] = $images;
                } else {
                    unset($override['images']);
                }

                $filesToDelete = array_merge(
                    $filesToDelete,
                    array_diff($current['images'] ?? [], $override['images'] ?? [])
                );

                $syncData[$id] = [
                    'metadata_override' => !empty($override) ? json_encode($override) : null,
                ];
            } elseif (is_numeric($item)) {
                $id = (int) $item;
                $syncData[$id] = [
                    'metadata_override' => !empty($currentOverrides[$id]) ? json_encode($currentOverrides[$id]) : null,
                ];
            }
        }

        // Valores que se quitaron del producto: limpiar sus imágenes de override
        foreach ($currentOverrides as $id => $override) {
            if (!isset($syncData[$id])) {
                $filesToDelete = array_merge($filesToDelete, $override['images'] ?? []);
            }
        }
        $this->deleteOverrideImageFiles($filesToDelete);

        return $syncData;
    }

    private function deleteOverrideImageFiles(array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            if (is_string($path) && str_starts_with($path, 'images/attributes/product-overrides/')
                && Storage::disk('public_uploads')->exists($path)) {
                Storage::disk('public_uploads')->delete($path);
            }
        }
    }
}
