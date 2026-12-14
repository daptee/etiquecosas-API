<?php

namespace App\Services;

use App\Models\ProductPdf;
use App\Models\ProductPdfDesignProduct;
use Illuminate\Support\Facades\Log;

class ProductPdfResolverService
{
    /**
     * Punto único de resolución de PDF de etiqueta para un producto de una venta.
     * Antes duplicado en SaleController (approveSale/changeStatusAdmin/generarPdfSale/generateBulkPdfs),
     * MercadoPagoController::generateSalePdfs y GenerateSalePdfsJob.
     *
     * Primero busca un diseño armado desde el editor (product_pdf_designs); si no hay,
     * cae en el flujo legacy con product_pdf sin ninguna modificación de comportamiento.
     */
    public static function resolveAndGenerate(
        int $ventaId,
        $productOrder,
        string $nombreCompleto,
        array $form,
        $customColor,
        $customIcon,
        $fecha
    ): array {
        return self::resolveAndGenerateConReporte(
            $ventaId, $productOrder, $nombreCompleto, $form, $customColor, $customIcon, $fecha
        )['paths'];
    }

    /**
     * Igual que resolveAndGenerate() (mismo comportamiento, mismos logs),
     * pero además de los paths devuelve lo que antes solo quedaba en el log,
     * para que el endpoint de "generar PDF" pueda responder con error en vez
     * de un 200 vacío:
     *  - paths:             PDFs propios del pedido (lo que devuelve resolveAndGenerate()).
     *  - acumulables_paths: PDFs del día de diseños acumulables a los que se sumó el pedido.
     *  - errores:           excepciones atrapadas (no se generó lo que correspondía).
     *  - avisos:            el producto no tiene nada configurado para generar.
     *
     * @return array{paths: array, acumulables_paths: string[], errores: string[], avisos: string[]}
     */
    public static function resolveAndGenerateConReporte(
        int $ventaId,
        $productOrder,
        string $nombreCompleto,
        array $form,
        $customColor,
        $customIcon,
        $fecha
    ): array {
        $reporte = ['paths' => [], 'acumulables_paths' => [], 'errores' => [], 'avisos' => []];
        $variant = $productOrder->variant?->variant;
        // $tematicaId (attribute_values.id) es solo para el flujo LEGACY de abajo,
        // no se toca. El diseño nuevo vincula por product_variants.id
        // (product_pdf_design_products.theme_key = variant_id), que es lo que
        // manda el front al vincular temáticas — no el primer atributo de la
        // variante.
        $tematicaId = $productOrder->resolved_attributes_values->first()['id'] ?? null;
        $variantId = $productOrder->variant_id;

        // Puede haber VARIOS vínculos para el mismo producto+variante (uno por
        // cada página que compone el PDF final, pudiendo venir de diseños
        // distintos) — ver product_pdf_design_products.page_id/sort_order.
        $links = ProductPdfDesignProduct::with('design')
            ->where('product_id', $productOrder->product_id)
            ->when($variantId, fn($q) => $q->where('theme_key', $variantId))
            ->when(!$variantId, fn($q) => $q->whereNull('theme_key'))
            ->whereHas('design', fn($q) => $q->where('is_published', true)->where('status_id', 1))
            ->orderBy('sort_order')
            ->get();

        // Diseños "acumulables" (ver AccumulatingPdfDesignService, generaliza
        // BandaService): no generan un PDF propio por pedido, se van sumando
        // al consolidado del día de ESE diseño — en paralelo a lo que haga el
        // resto de los vínculos de este producto+variante, igual que bandas
        // hoy genera su etiqueta normal Y se suma al PDF del día.
        $accumulatingLinks = $links->filter(fn($link) => $link->design->esAcumulable());
        $links = $links->reject(fn($link) => $link->design->esAcumulable())->values();

        foreach ($accumulatingLinks as $link) {
            try {
                $acumPath = AccumulatingPdfDesignService::agregarItemAlPdf(
                    $link->design,
                    $ventaId,
                    $productOrder,
                    $nombreCompleto,
                    $customIcon,
                    $fecha,
                    $customColor,
                    $link->label_element_id,
                    $form['name'] ?? null,
                    $form['lastName'] ?? null
                );
                if ($acumPath) {
                    $reporte['acumulables_paths'][] = $acumPath;
                }
            } catch (\Throwable $e) {
                Log::error('Error agregando pedido al diseño acumulable', [
                    'design_id' => $link->design->id,
                    'product_order_id' => $productOrder->id,
                    'error' => $e->getMessage(),
                ]);
                $reporte['errores'][] = "Diseño acumulable #{$link->design->id} ({$link->design->name}): {$e->getMessage()}";
            }
        }

        if ($links->isNotEmpty()) {
            try {
                // Caso más común (un solo vínculo a un diseño entero): se
                // mantiene byte-a-byte el llamado de siempre, sin pasar por el
                // camino de "combinar páginas" para no arriesgar ese camino ya
                // probado.
                if ($links->count() === 1 && !$links->first()->page_id) {
                    $design = $links->first()->design;
                    $paths = EtiquetaService::generarEtiquetasDesdeDesign(
                        $ventaId,
                        $design,
                        $productOrder,
                        [$nombreCompleto],
                        $customColor,
                        $customIcon,
                        $fecha,
                        [$form['name'] ?? ''],
                        [$form['lastName'] ?? '']
                    );
                    Log::info("PDF generado desde diseño del editor para {$nombreCompleto}, design ID: {$design->id}");
                    $reporte['paths'] = $paths;
                    if (empty($paths)) {
                        $reporte['errores'][] = "El diseño #{$design->id} ({$design->name}) no generó ningún PDF";
                    }
                    return $reporte;
                }

                $pageRefs = $links->map(fn($link) => ['design' => $link->design, 'page_id' => $link->page_id])->all();
                $paths = EtiquetaService::generarEtiquetasDesdeDesignsMultiples(
                    $ventaId,
                    $pageRefs,
                    $productOrder,
                    [$nombreCompleto],
                    $customColor,
                    $customIcon,
                    $fecha,
                    [$form['name'] ?? ''],
                    [$form['lastName'] ?? '']
                );
                Log::info("PDF generado combinando " . count($pageRefs) . " página(s) de diseños del editor para {$nombreCompleto}");
                $reporte['paths'] = $paths;
                if (empty($paths)) {
                    $reporte['errores'][] = 'Los diseños vinculados (' . $links->pluck('product_pdf_design_id')->implode(', ') . ') no generaron ningún PDF';
                }
                return $reporte;
            } catch (\Throwable $e) {
                Log::error("Error generando PDF desde diseño(s) del editor para {$nombreCompleto}", [
                    'error' => $e->getMessage(),
                    'product_order_id' => $productOrder->id,
                ]);
                $reporte['errores'][] = 'Error generando PDF desde diseño(s) ' . $links->pluck('product_pdf_design_id')->implode(', ') . ": {$e->getMessage()}";
                return $reporte;
            }
        }

        $legacyErrores = [];
        $reporte['paths'] = self::resolveLegacy($ventaId, $productOrder, $variant, $tematicaId, $nombreCompleto, $form, $customColor, $customIcon, $fecha, $legacyErrores);
        $reporte['errores'] = array_merge($reporte['errores'], $legacyErrores);

        // Ni diseño del editor (normal ni acumulable) ni product_pdf legacy
        // que haya generado algo: el producto no tiene nada configurado para
        // ESTA variante.
        if (empty($reporte['paths']) && $accumulatingLinks->isEmpty() && empty($legacyErrores)) {
            $reporte['avisos'][] = 'No hay diseño publicado vinculado a este producto'
                . ($variantId ? " / variante #{$variantId}" : ' (sin variante)')
                . ' ni temática legacy que coincida';
        }

        return $reporte;
    }

    /**
     * Mismo criterio de "¿qué diseño del editor corresponde a este
     * producto+variante?" que usa resolveAndGenerate() (arriba), pero sin
     * generar nada — solo para saber el id. Usado por el módulo de
     * directorios para completar `design_id` en cada PDF ya generado (ver
     * PdfDirectoryService::getPdfsDeUnaFecha()). Es "mejor esfuerzo": devuelve
     * el diseño VINCULADO ACTUALMENTE a ese producto+variante, no
     * necesariamente el que estaba vinculado cuando ese PDF puntual se
     * generó (eso no se guarda en ningún lado) — null si no hay ninguno
     * (PDF generado por el sistema legacy, sin product_pdf_designs).
     */
    public static function findLinkedDesignId(int $productId, ?int $variantId): ?int
    {
        $link = ProductPdfDesignProduct::where('product_id', $productId)
            ->when($variantId, fn($q) => $q->where('theme_key', $variantId))
            ->when(!$variantId, fn($q) => $q->whereNull('theme_key'))
            ->whereHas('design', fn($q) => $q->where('is_published', true)->where('status_id', 1))
            ->orderBy('sort_order')
            ->first();

        return $link->product_pdf_design_id ?? null;
    }

    /**
     * Páginas resueltas de lo que resolveAndGenerate() genera para esta
     * línea de venta, en el mismo orden que las hojas de sus PDFs (ver
     * EtiquetaService::paginasResueltasEnOrdenDeHojas). Mismo criterio de
     * vínculos (sin los acumulables, que van a otro PDF). null si la línea
     * no sale de diseños del editor (legacy): no hay geometría de etiquetas.
     * Usado por el módulo de pliegos para las líneas de corte.
     *
     * Igual que findLinkedDesignId(): usa el diseño vinculado ACTUALMENTE.
     */
    public static function resolvedPagesInSheetOrder(int $ventaId, $productOrder, $fecha): ?array
    {
        $variantId = $productOrder->variant_id;
        $links = ProductPdfDesignProduct::with('design')
            ->where('product_id', $productOrder->product_id)
            ->when($variantId, fn($q) => $q->where('theme_key', $variantId))
            ->when(!$variantId, fn($q) => $q->whereNull('theme_key'))
            ->whereHas('design', fn($q) => $q->where('is_published', true)->where('status_id', 1))
            ->orderBy('sort_order')
            ->get()
            ->reject(fn($link) => $link->design->esAcumulable())
            ->values();

        if ($links->isEmpty()) {
            return null;
        }

        // Mismos datos que arma SaleController::generarPdfSale().
        $customData = $productOrder->customization_data;
        if (is_string($customData)) {
            $customData = json_decode($customData, true);
        }
        $customData = is_array($customData) ? $customData : [];
        $form = $customData['form'] ?? [];
        $nombreCompleto = trim(($form['name'] ?? '') . ' ' . ($form['lastName'] ?? ''));
        $customColor = $customData['color']['color_code'] ?? null;
        $customIcon = $customData['icon']['icon'] ?? null;
        if ($customIcon && ($customData['icon']['name'] ?? null) == 'Sin dibujo') {
            $customIcon = '';
        }

        if ($links->count() === 1 && !$links->first()->page_id) {
            $design = $links->first()->design;
            $pages = EtiquetaService::paginasDeDesign($design);
            $logId = "design:{$design->id}";
            $separar = $design->paginasPorSeparado();
        } else {
            $pages = [];
            foreach ($links as $link) {
                $pages = array_merge($pages, EtiquetaService::paginasDeDesign($link->design, $link->page_id));
            }
            $logId = 'pliego-cut:' . $links->pluck('product_pdf_design_id')->implode(',');
            $separar = false;
        }

        return EtiquetaService::paginasResueltasEnOrdenDeHojas(
            $ventaId, $pages, $logId, $productOrder, $nombreCompleto,
            $form['name'] ?? '', $form['lastName'] ?? '',
            $customColor, $customIcon, $fecha, $separar
        );
    }

    /**
     * Flujo legacy sin modificar: extraído tal cual estaba duplicado en cada call site.
     */
    private static function resolveLegacy(
        int $ventaId,
        $productOrder,
        $variant,
        $tematicaId,
        string $nombreCompleto,
        array $form,
        $customColor,
        $customIcon,
        $fecha,
        array &$errores = []
    ): array {
        $pdfPaths = [];

        $productPdf = ProductPdf::where('product_id', $productOrder->product_id)->first();

        if ($productPdf) {
            Log::info($productPdf);

            $tematicasGuardadas = $productPdf['data']['tematicas'] ?? [];
            Log::info("Temáticas guardadas en ProductPdf: " . count($tematicasGuardadas));

            if ($variant && $tematicaId) {
                $tematicaCoincidente = collect($tematicasGuardadas)->firstWhere('id', $tematicaId);

                if ($tematicaCoincidente) {
                    try {
                        $pdfPaths[] = EtiquetaService::generarEtiquetas(
                            $ventaId,
                            $tematicaId,
                            [$nombreCompleto],
                            $productOrder,
                            $tematicaCoincidente,
                            $customColor,
                            $customIcon,
                            $fecha,
                            [$form['name'] ?? '']
                        );

                        Log::info("PDF generado para {$nombreCompleto}, temática ID: {$tematicaId}");
                        return $pdfPaths;
                    } catch (\Throwable $e) {
                        Log::error("Error generando PDF para {$nombreCompleto}, temática ID: {$tematicaId}", [
                            'error' => $e->getMessage(),
                            'product_order_id' => $productOrder->id,
                        ]);
                        $errores[] = "Error generando PDF legacy, temática #{$tematicaId}: {$e->getMessage()}";
                        return $pdfPaths;
                    }
                }
            } else {
                foreach ($tematicasGuardadas as $tematica) {
                    $tematicaId = $tematica['id'] ?? null;

                    try {
                        $pdfPaths[] = EtiquetaService::generarEtiquetas(
                            $ventaId,
                            $tematicaId,
                            [$nombreCompleto],
                            $productOrder,
                            $tematica,
                            $customColor,
                            $customIcon,
                            $fecha,
                            [$form['name'] ?? '']
                        );

                        Log::info("PDF generado sin variante para {$nombreCompleto}, temática ID: {$tematicaId}");
                    } catch (\Throwable $e) {
                        Log::error("Error generando PDF para {$nombreCompleto}, temática ID: {$tematicaId}", [
                            'error' => $e->getMessage(),
                            'product_order_id' => $productOrder->id,
                        ]);
                        $errores[] = "Error generando PDF legacy, temática #{$tematicaId}: {$e->getMessage()}";
                    }
                }
            }
        }

        Log::info(message: "Sin informacion del pdf en el producto con id: $productOrder->product_id");

        return $pdfPaths;
    }
}
