<?php

namespace App\Http\Controllers;

use App\Models\AbandonedCartLog;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SaleStatusHistory;
use App\Services\BandaService;
use App\Services\CintaCoserService;
use App\Services\CintaPlancharService;
use App\Services\EtiquetaService;
use App\Services\MercadoPagoPaymentService;
use App\Services\ProductPdfResolverService;
use App\Services\SaleCartValidationService;
use App\Services\SelloService;
use App\Services\StockService;
use App\Mail\OrderSummaryMail;
use App\Mail\OrderSummaryMailTo;
use App\Traits\ApiResponse;
use App\Traits\Auditable;
use App\Traits\FindObject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;
use Log;
use Validator;

class MercadoPagoController extends Controller
{
    use FindObject, ApiResponse, Auditable;
    public function createPreference(Request $request)
    {
        $sale = $this->findObject(Sale::class, $request->sale_id);

        $sale->load(['products.product', 'products.variant'])
            ->findOrFail($request->sale_id);

        // si sale no existe, devolver error
        if (!$sale) {
            return response()->json(['error' => 'Venta no encontrada'], 404);
        }

        // si sale_status_id no es 8 (Pendiente de pago), devolver error
        if ($sale->sale_status_id != 8) {
            return response()->json(['error' => 'La venta no esta disponible'], 400);
        }


        // La venta pudo quedar pendiente con precios viejos: nunca se cobra un
        // precio que ya no es el vigente. Las mayoristas no pasan por acá.
        if ($sale->channel_id == 1) {
            $priceErrors = app(SaleCartValidationService::class)->outdatedPrices($sale);
            if ($priceErrors) {
                $this->logAudit(null, 'Preference Rejected - Outdated Prices', $request->all(), $priceErrors);
                $message = 'Algunos productos del carrito cambiaron. Revisalo antes de confirmar la compra.';
                return response()->json([
                    'error' => $message,
                    'message' => $message,
                    'code' => SaleCartValidationService::ERROR_CODE,
                    'data' => ['code' => SaleCartValidationService::ERROR_CODE, 'errors' => $priceErrors],
                ], 422);
            }
        }

        // Preparar items
        $items = [];

        if ($sale) {
            foreach ($sale->products as $salesProduct) {
                Log::info('Processing SaleProduct variant: ' . ($salesProduct->variant ? $salesProduct->variant->name : 'No variant'));
                $items[] = [
                    'id' => $salesProduct->id,
                    'title' => $salesProduct->product ? $salesProduct->product->name : 'Producto',
                    'description' => $salesProduct->comment ?? '',
                    'quantity' => $salesProduct->quantity,
                    'unit_price' => (float) $salesProduct->unit_price,
                    'currency_id' => 'ARS'
                ];
            }

            if (!empty($sale->shipping_cost) && $sale->shipping_cost > 0) {
                $items[] = [
                    'id' => 'shipping',
                    'title' => 'Costo de envío',
                    'description' => 'Envío de la venta',
                    'quantity' => 1,
                    'unit_price' => (float) $sale->shipping_cost,
                    'currency_id' => 'ARS'
                ];
            }
        };

        // Aplicar descuento si llega discount_amount
        $discountAmount = (float) ($sale->discount_amount ?? 0);

        if ($discountAmount > 0) {
            $items[] = [
                'id' => 'discount',
                'title' => 'Descuento',
                'description' => 'Descuento aplicado a la compra',
                'quantity' => 1,
                'unit_price' => -$discountAmount, // valor negativo para restar
                'currency_id' => 'ARS'
            ];
        }

        // Mercado Pago no acepta preferencias con monto 0: las ventas sin cargo
        // se aprueban en POST /sales (cupón con allows_free_checkout) y no
        // deberían llegar acá.
        $preferenceTotal = collect($items)->sum(fn($i) => $i['unit_price'] * $i['quantity']);
        if ($preferenceTotal <= 0) {
            return response()->json([
                'error' => 'La venta no tiene monto a pagar',
                'code' => 'NO_PAYMENT_REQUIRED',
            ], 422);
        }

        $url_front = config('services.front_url');

        $backUrls = [
            "success" => $url_front . "/payment/success",
            "failure" => $url_front . "/payment/success",
            "pending" => $url_front . "/payment/success",
        ];

        Log::info('Back URLs: ' . json_encode($backUrls));

        $platformId = config('services.mercadopago.platform_id');

        Log::info('mercado pago platform id' . $platformId);

        $preferenceData = [
            "items" => $items,
            "back_urls" => $backUrls,
            "auto_return" => "approved",
            "external_reference" => (string) $sale->id,
        ];

        // Crear preferencia vía HTTP
        $response = Http::withToken(config('services.mercadopago.token'))
            ->withHeaders([
                'X-Platform-Id' => $platformId
            ])
            ->post('https://api.mercadopago.com/checkout/preferences', $preferenceData);

        $data = $response->json();

        if (!$response->successful() || empty($data['init_point'])) {
            Log::error('Error creando preferencia en Mercado Pago', [
                'sale_id' => $sale->id,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            return response()->json([
                'error' => 'No se pudo generar el pago. Intentá nuevamente.',
                'code' => 'PREFERENCE_ERROR',
            ], 502);
        }

        return response()->json([
            'message' => 'Información de pago creada',
            'data' => [
                'init_point' => $data['init_point'] ?? null
            ]
        ]);
    }

    public function success(Request $request)
    {
        return response()->json([
            'message' => 'Pago aprobado',
            'query' => $request->all(),
        ]);
    }

    public function failure(Request $request)
    {
        return response()->json([
            'message' => 'Pago fallido',
            'query' => $request->all(),
        ]);
    }

    public function pending(Request $request)
    {
        return response()->json([
            'message' => 'Pago pendiente',
            'query' => $request->all(),
        ]);
    }

    /**
     * Webhook de Mercado Pago para recibir notificaciones de pagos
     * Documentación: https://www.mercadopago.com.ar/developers/es/docs/checkout-pro/additional-content/your-integrations/notifications/webhooks
     */
    public function webhook(Request $request)
    {
        try {
            // Log de la notificación recibida
            Log::info('Webhook MercadoPago recibido', [
                'headers' => $request->headers->all(),
                'body' => $request->all()
            ]);

            // Verificar que sea una notificación de tipo payment
            $type = $request->input('type');
            $action = $request->input('action');

            if ($type !== 'payment') {
                Log::info('Webhook ignorado: no es tipo payment', ['type' => $type]);
                return response()->json(['status' => 'ignored'], 200);
            }

            // Obtener el ID del pago desde la notificación
            $paymentId = $request->input('data.id');

            if (!$paymentId) {
                Log::warning('Webhook sin payment ID');
                return response()->json(['error' => 'Missing payment ID'], 400);
            }

            // Consultar el pago a la API de Mercado Pago para obtener detalles
            $payments = app(MercadoPagoPaymentService::class);
            $paymentData = $payments->find($paymentId);

            if (!$paymentData) {
                Log::error('Error al consultar pago en MP', ['payment_id' => $paymentId]);
                return response()->json(['error' => 'Payment not found'], 404);
            }

            Log::info('Datos del pago obtenidos', [
                'payment_id' => $paymentId,
                'status' => $paymentData['status'] ?? null,
                'external_reference' => $paymentData['external_reference'] ?? null,
                'payment_type_id' => $paymentData['payment_type_id'] ?? null,
                'payment_method_id' => $paymentData['payment_method_id'] ?? null
            ]);

            // Obtener el external_reference (ID de nuestra venta)
            $saleId = $paymentData['external_reference'] ?? null;
            $paymentStatus = $paymentData['status'] ?? null;
            $paymentTypeId = $paymentData['payment_type_id'] ?? null;
            $paymentMethodId = $paymentData['payment_method_id'] ?? null;

            if (!$saleId) {
                Log::warning('Webhook sin external_reference (sale_id)');
                return response()->json(['error' => 'Missing external reference'], 400);
            }

            // Buscar la venta
            $sale = Sale::find($saleId);

            if (!$sale) {
                Log::error('Venta no encontrada', ['sale_id' => $saleId]);
                return response()->json(['error' => 'Sale not found'], 404);
            }

            // IMPORTANTE: Validar que el estado de la venta permita procesar el webhook
            // Estados válidos:
            // - 8: Pendiente de pago (permite procesar approved y rejected)
            // - 9: Pago rechazado (permite procesar approved para reintentos exitosos)
            $validStatuses = [8, 9]; // Pendiente de pago, Pago rechazado

            if (!in_array($sale->sale_status_id, $validStatuses)) {
                Log::info('Venta ignorada: no está en estado válido para procesar webhook', [
                    'sale_id' => $sale->id,
                    'current_status' => $sale->sale_status_id,
                    'payment_status' => $paymentStatus
                ]);
                return response()->json([
                    'status' => 'ignored',
                    'message' => 'Sale is not in a valid status for payment processing'
                ], 200);
            }

            // Si la venta está en "Pago rechazado" (9), solo procesar si el nuevo estado es "approved"
            // Esto evita cambiar de "Pago rechazado" a "Pago rechazado" en reintentos fallidos
            if ($sale->sale_status_id == 9 && $paymentStatus !== 'approved') {
                Log::info('Venta en estado rechazado: solo se procesan pagos aprobados', [
                    'sale_id' => $sale->id,
                    'current_status' => $sale->sale_status_id,
                    'payment_status' => $paymentStatus
                ]);
                return response()->json([
                    'status' => 'ignored',
                    'message' => 'Sale already rejected, only approved payments are processed'
                ], 200);
            }

            // ⚡ REGLA ESPECIAL: Aprobación automática para ventas mayoristas con pago en efectivo
            // Si es venta mayorista (channel_id = 4) y el pago es en efectivo (rapipago o pagofacil)
            // se aprueba automáticamente sin esperar confirmación del pago
            $isWholesale = $sale->channel_id === 4;
            $isCashPayment = $paymentTypeId === 'ticket' &&
                            in_array($paymentMethodId, ['rapipago', 'pagofacil']);

            if ($isWholesale && $isCashPayment && $paymentStatus === 'pending') {
                Log::info('Auto-aprobando venta mayorista con pago en efectivo', [
                    'sale_id' => $sale->id,
                    'channel_id' => $sale->channel_id,
                    'payment_method' => $paymentMethodId,
                    'payment_type' => $paymentTypeId
                ]);

                // Forzar el estado a 'approved' para procesamiento automático
                $paymentStatus = 'approved';
            }

            // Procesar según el estado del pago
            if ($paymentStatus === 'approved') {
                // 🔒 IMPORTANTE: Verificar que la venta NO haya sido aprobada anteriormente
                if ($sale->hasBeenApproved()) {
                    Log::info('Webhook recibido para venta ya aprobada, se ignora', [
                        'sale_id' => $sale->id,
                        'payment_id' => $paymentId
                    ]);

                    // Continuar sin procesar, pero responder exitosamente para evitar reintentos del webhook
                    $this->logAudit(null, 'Webhook MercadoPago - Already Approved', $request->all(), $sale);

                    return response()->json([
                        'status' => 'success',
                        'message' => 'Sale already approved previously',
                        'sale_id' => $sale->id
                    ], 200);
                }

                // 🔒 El monto pagado tiene que cubrir el total de la venta.
                if (!$payments->covers($paymentData, $sale)) {
                    Log::error('Pago menor al total de la venta: no se aprueba', [
                        'sale_id' => $sale->id,
                        'payment_id' => $paymentId,
                        'paid' => $paymentData['transaction_amount'] ?? null,
                        'expected' => $payments->expectedAmount($sale),
                    ]);
                    $this->logAudit(null, 'Webhook MercadoPago - Amount Mismatch', $request->all(), $sale);

                    return response()->json([
                        'status' => 'ignored',
                        'message' => 'Paid amount does not cover the sale total'
                    ], 200);
                }

                Log::info('Pago aprobado, cambiando estado de venta', ['sale_id' => $sale->id]);

                // Cambiar estado a "Aprobado" (1)
                if (!$sale->claimApproval()) {
                    return response()->json([
                        'status' => 'success',
                        'message' => 'Sale already approved previously',
                        'sale_id' => $sale->id
                    ], 200);
                }

                // Guardar historial de estado
                SaleStatusHistory::create([
                    'sale_id' => $sale->id,
                    'sale_status_id' => 1,
                    'date' => Carbon::now(),
                ]);

                AbandonedCartLog::markConvertedForSale($sale);

                // Enviar evento Purchase a Meta Conversions API
                Log::channel('meta_capi')->info('[webhook MP] Venta aprobada → disparando CAPI', ['sale_id' => $sale->id]);
                $this->sendMetaCapiPurchaseEvent($sale);

                // Cargar relaciones necesarias
                $sale->load(['client', 'products.product', 'products.variant', 'shippingMethod', 'locality']);

                // Enviar emails de confirmación
                try {
                    $notifyEmail = env('MAIL_NOTIFICATION_TO');
                    $clientEmail = $sale->client->email ?? null;

                    Log::info('Preparando envío de emails', [
                        'sale_id' => $sale->id,
                        'client_email' => $clientEmail,
                        'notify_email' => $notifyEmail
                    ]);

                    if (!$clientEmail) {
                        Log::warning('Cliente sin email, no se puede enviar OrderSummaryMail', [
                            'sale_id' => $sale->id,
                            'client_id' => $sale->client_id
                        ]);
                    } else {
                        Mail::to($clientEmail)->send(new OrderSummaryMail($sale));
                        Log::info('Email OrderSummaryMail enviado al cliente', [
                            'sale_id' => $sale->id,
                            'email' => $clientEmail
                        ]);
                    }

                    if (!$notifyEmail) {
                        Log::warning('MAIL_NOTIFICATION_TO no configurado en .env', ['sale_id' => $sale->id]);
                    } else {
                        Mail::to($notifyEmail)->send(new OrderSummaryMailTo($sale));
                        Log::info('Email OrderSummaryMailTo enviado a administrador', [
                            'sale_id' => $sale->id,
                            'email' => $notifyEmail
                        ]);
                    }

                    Log::info('Proceso de envío de emails completado', ['sale_id' => $sale->id]);
                } catch (\Exception $e) {
                    Log::error('Error enviando emails', [
                        'sale_id' => $sale->id,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString()
                    ]);
                }

                // Descontar stock
                try {
                    StockService::discountStock($sale);
                    Log::info('Stock descontado', ['sale_id' => $sale->id]);
                } catch (\Exception $e) {
                    Log::error('Error descontando stock', [
                        'sale_id' => $sale->id,
                        'error' => $e->getMessage()
                    ]);
                }

                // Generar PDFs después de responder al webhook
                // Usamos register_shutdown_function que se ejecuta después de enviar la respuesta
                register_shutdown_function(function() use ($sale) {
                    try {
                        Log::info('Shutdown function: iniciando generación de PDFs', ['sale_id' => $sale->id]);

                        // Si fastcgi_finish_request existe, enviar respuesta inmediatamente
                        if (function_exists('fastcgi_finish_request')) {
                            fastcgi_finish_request();
                            Log::info('Respuesta enviada con fastcgi_finish_request', ['sale_id' => $sale->id]);
                        }

                        // Generar los PDFs
                        $this->generateSalePdfs($sale);
                    } catch (\Exception $e) {
                        Log::error('Error en shutdown function', [
                            'sale_id' => $sale->id,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString()
                        ]);
                    }
                });

                $this->logAudit(null, 'Webhook MercadoPago - Payment Approved', $request->all(), $sale);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Sale updated to approved',
                    'sale_id' => $sale->id
                ], 200);

            } elseif ($paymentStatus === 'rejected') {
                Log::info('Pago rechazado', ['sale_id' => $sale->id]);

                // Cambiar estado a "Pago rechazado" (9) si existe ese estado
                // Si no, mantener en pendiente de pago
                $sale->sale_status_id = 9; // Asumiendo que existe estado 9 para "Pago rechazado"
                $sale->save();

                SaleStatusHistory::create([
                    'sale_id' => $sale->id,
                    'sale_status_id' => 9,
                    'date' => Carbon::now(),
                ]);

                $this->logAudit(null, 'Webhook MercadoPago - Payment Rejected', $request->all(), $sale);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Sale updated to rejected',
                    'sale_id' => $sale->id
                ], 200);

            } else {
                Log::info('Estado de pago no procesado', [
                    'sale_id' => $sale->id,
                    'status' => $paymentStatus
                ]);

                return response()->json([
                    'status' => 'ignored',
                    'message' => 'Payment status not handled',
                    'payment_status' => $paymentStatus
                ], 200);
            }

        } catch (\Exception $e) {
            Log::error('Error procesando webhook de MercadoPago', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            return response()->json([
                'error' => 'Internal server error',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Genera los PDFs de una venta de forma síncrona
     * Este método se ejecuta después de que el webhook responda a MercadoPago
     */
    private function generateSalePdfs(Sale $sale)
    {
        try {
            Log::info('Iniciando generación de PDFs', ['sale_id' => $sale->id]);

            $sale->load(['products.product', 'products.variant']);

            // Usar la fecha de aprobación (ahora) en lugar de la fecha de creación de la venta
            $fechaAprobacion = Carbon::now();

            // Limpiar PDFs previos
            EtiquetaService::limpiarPdfsDelPedido($sale->id, $fechaAprobacion);
            CintaCoserService::limpiarEtiquetasDeVenta($sale->id, $fechaAprobacion);
            CintaPlancharService::limpiarEtiquetasDeVenta($sale->id, $fechaAprobacion);
            BandaService::limpiarBandasDeVenta($sale->id, $fechaAprobacion);
            SelloService::limpiarSellosDeVenta($sale->id, $fechaAprobacion);

            foreach ($sale->products as $productOrder) {
                $customData = json_decode($productOrder->customization_data, true);

                $form = $customData['form'] ?? [];
                $nombreCompleto = trim(($form['name'] ?? '') . ' ' . ($form['lastName'] ?? ''));

                $customColor = $customData['color']['color_code'] ?? null;
                $customIcon = $customData['icon']['icon'] ?? null;

                if ($customIcon && $customData['icon']['name'] == 'Sin dibujo') {
                    // '' (no null): personalización explícita de "ningún
                    // ícono" — ver nota en EtiquetaService::resolverElementoDesign.
                    $customIcon = '';
                }

                // === CINTAS PARA COSER (Producto 1291) ===
                if (CintaCoserService::esProductoCoser($productOrder->product_id)) {
                    try {
                        CintaCoserService::agregarEtiquetaAlPdf(
                            $sale->id,
                            $productOrder,
                            $nombreCompleto,
                            $customColor,
                            $customIcon,
                            $fechaAprobacion
                        );
                        Log::info("Etiqueta de cinta para coser agregada para {$nombreCompleto}");
                    } catch (\Throwable $e) {
                        Log::error("Error agregando etiqueta de cinta para coser", [
                            'error' => $e->getMessage(),
                            'product_order_id' => $productOrder->id,
                        ]);
                    }
                }

                // === CINTAS PARA PLANCHAR (Producto 1247) ===
                if (CintaPlancharService::esProductoPlanchar($productOrder->product_id)) {
                    try {
                        CintaPlancharService::agregarEtiquetaAlPdf(
                            $sale->id,
                            $productOrder,
                            $nombreCompleto,
                            $customColor,
                            $customIcon,
                            $fechaAprobacion
                        );
                        Log::info("Etiqueta de cinta para planchar agregada para {$nombreCompleto}");
                    } catch (\Throwable $e) {
                        Log::error("Error agregando etiqueta de cinta para planchar", [
                            'error' => $e->getMessage(),
                            'product_order_id' => $productOrder->id,
                        ]);
                    }
                }

                // === BANDAS DE SILICONA (Productos 52944 y 52796) ===
                if (BandaService::esProductoBanda($productOrder->product_id)) {
                    try {
                        BandaService::agregarBandaAlPdf(
                            $sale->id,
                            $productOrder,
                            $nombreCompleto,
                            $customColor,
                            $customIcon,
                            $fechaAprobacion
                        );
                        Log::info("Banda agregada al PDF para venta {$sale->id}");
                    } catch (\Throwable $e) {
                        Log::error("Error agregando banda al PDF", [
                            'error' => $e->getMessage(),
                            'product_order_id' => $productOrder->id,
                        ]);
                    }
                }

                // === SELLOS PERSONALIZADOS (Producto 481) ===
                if (SelloService::esProductoSello($productOrder->product_id)) {
                    try {
                        SelloService::agregarSelloAlPdf(
                            $sale->id,
                            $productOrder,
                            $nombreCompleto,
                            $customColor,
                            $customIcon,
                            $fechaAprobacion
                        );
                        Log::info("Sello agregado al PDF para {$nombreCompleto}");
                    } catch (\Throwable $e) {
                        Log::error("Error agregando sello al PDF", [
                            'error' => $e->getMessage(),
                            'product_order_id' => $productOrder->id,
                        ]);
                    }
                }

                ProductPdfResolverService::resolveAndGenerate(
                    $sale->id,
                    $productOrder,
                    $nombreCompleto,
                    $form,
                    $customColor,
                    $customIcon,
                    $fechaAprobacion
                );
            }

            Log::info('PDFs generados exitosamente', ['sale_id' => $sale->id]);
        } catch (\Exception $e) {
            Log::error('Error generando PDFs', [
                'sale_id' => $sale->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    private function sendMetaCapiPurchaseEvent(Sale $sale): void
    {
        $pixelId = config('services.meta.pixel_id');
        $capiToken = config('services.meta.capi_token');
        $capiLog = Log::channel('meta_capi');

        if (empty($pixelId) || empty($capiToken) || !app()->isProduction()) {
            $capiLog->info('Evento omitido: no configurado o entorno no productivo', ['sale_id' => $sale->id, 'env' => app()->environment()]);
            return;
        }

        try {
            $sale->loadMissing('client');

            $total = (float) ($sale->total ?? 0);

            $emailRaw = strtolower(trim($sale->client->email ?? ''));

            $fbData = $sale->fb_data ?? [];

            $userData = array_filter([
                'em'                => !empty($emailRaw) ? [hash('sha256', $emailRaw)] : [],
                'external_id'       => hash('sha256', (string) $sale->id),
                'fbc'               => $fbData['fbc'] ?? null,
                'fbp'               => $fbData['fbp'] ?? null,
                'client_user_agent' => $fbData['client_user_agent'] ?? null,
                'client_ip_address' => $fbData['client_ip_address'] ?? null,
            ], fn($v) => $v !== null && $v !== []);

            $eventData = [
                'data' => [
                    [
                        'event_name' => 'Purchase',
                        'event_time' => now()->timestamp,
                        'event_id' => 'sale_' . $sale->id,
                        'action_source' => 'website',
                        'user_data' => $userData,
                        'custom_data' => [
                            'currency' => 'ARS',
                            'value' => round((float) $total, 2),
                            'order_id' => (string) $sale->id,
                        ],
                    ],
                ],
            ];

            $capiLog->info('Enviando evento Purchase a Meta CAPI', [
                'sale_id'   => $sale->id,
                'pixel_id'  => $pixelId,
                'email_raw' => $emailRaw,
                'total'     => round((float) $total, 2),
                'has_fbc'   => isset($fbData['fbc']),
                'has_fbp'   => isset($fbData['fbp']),
                'has_ua'    => isset($fbData['client_user_agent']),
                'payload'   => $eventData,
            ]);

            $response = Http::withToken($capiToken)
                ->post("https://graph.facebook.com/v19.0/{$pixelId}/events", $eventData);

            if ($response->successful()) {
                $capiLog->info('Evento Purchase enviado correctamente', [
                    'sale_id'     => $sale->id,
                    'http_status' => $response->status(),
                    'response'    => $response->json(),
                ]);
            } else {
                $capiLog->warning('Respuesta no exitosa de Meta CAPI', [
                    'sale_id'     => $sale->id,
                    'http_status' => $response->status(),
                    'body'        => $response->body(),
                ]);
            }
        } catch (\Exception $e) {
            $capiLog->error('Error enviando evento Purchase', [
                'sale_id' => $sale->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }
}
