<?php

namespace App\Services;

use App\Models\AttributeValue;
use App\Models\LabelShape;
use App\Models\PdfTheme;
use App\Models\PersonalizationColor;
use App\Models\PersonalizationIcon;
use App\Models\ProductPdfDesign;
use App\Models\ProductVariant;
use App\Models\Typography;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use setasign\Fpdi\Fpdi;

class EtiquetaService
{
    private const CM_TO_PT = 72 / 2.54;
    // font_size_px del editor está en px CSS (96 dpi, igual que config/dompdf.php).
    private const PX_TO_CM = 2.54 / 96;
    private const PX_TO_PT = 72 / 96;
    private const PT_TO_CM = 2.54 / 72;

    // Fuente de respaldo de todos los textos del editor (y la que se usa con
    // font_id vacío): métricas compatibles con Arial, que es lo que dibuja el
    // editor. Sin esto dompdf caía en Helvetica (sin fuente) o Times (fuente
    // subida que no carga). Se declara en RENDER.blade.php.
    public const FALLBACK_FONT_FAMILY = 'Liberation Sans';
    public const FALLBACK_FONT_FILE = 'fonts/LiberationSans-Regular.ttf';

    // TEMPORAL — buffer de debug para exponer en la respuesta de la API
    // (además del log) mientras se investiga el fix de íconos por atributo.
    // Sacar junto con los Log::info('[DEBUG-ICON-FIX]...') cuando se confirme.
    public static array $debugIconLog = [];

    /**
     * Último error de render atrapado en generarEtiquetasDesdePaginas() —
     * esa función NO relanza la excepción (sigue con los demás nombres del
     * lote aunque uno falle, para no tirar abajo la generación real de una
     * venta completa por un solo nombre), así que no queda nada que el
     * caller pueda capturar con un try/catch. Guardando acá el mensaje, el
     * endpoint de preview (que genera UN solo nombre por request, no un
     * lote) puede devolver el motivo real en vez de un genérico "no se pudo
     * generar la vista previa". Se resetea a null al EMPEZAR cada corrida
     * para no arrastrar el error de un request anterior.
     */
    public static ?string $lastRenderError = null;

    /**
     * 🗑️ Elimina todos los PDFs existentes de un pedido específico
     */
    public static function limpiarPdfsDelPedido(int $ventaId, $fechaCompra = null): void
    {
        $fechaCarpeta = $fechaCompra
            ? Carbon::parse($fechaCompra)->setTimezone('America/Argentina/Buenos_Aires')->format('d-m-Y')
            : Carbon::now('America/Argentina/Buenos_Aires')->format('d-m-Y');
        $dirPath = storage_path("app/pdf/planchas/{$fechaCarpeta}");

        if (!is_dir($dirPath)) {
            return; // No hay carpeta, no hay nada que eliminar
        }

        $existingFiles = glob("{$dirPath}/{$ventaId}-*.pdf");
        if (!empty($existingFiles)) {
            foreach ($existingFiles as $file) {
                if (file_exists($file)) {
                    unlink($file);
                    Log::info("🗑️ PDF anterior eliminado", ['path' => $file]);
                }
            }
            Log::info("🔄 Eliminados " . count($existingFiles) . " PDFs anteriores del pedido {$ventaId}");
        }
    }

    public static function generarEtiquetas(int $ventaId, $tematicaId, array $nombres, $productOrder, $tematicaCoincidente, $customColor, $customIcon, $fechaCompra = null, array $firstNames = []): array
    {
        $logo = "https://api.etiquecosaslab.com.ar/icons/mail/etiquecosas_logo-rosa.png";
        $outputFiles = [];
        $fechaCarpeta = $fechaCompra
            ? Carbon::parse($fechaCompra)->setTimezone('America/Argentina/Buenos_Aires')->format('d-m-Y')
            : Carbon::now('America/Argentina/Buenos_Aires')->format('d-m-Y');
        $dirPath = storage_path("app/pdf/planchas/{$fechaCarpeta}");
        if (!is_dir($dirPath)) mkdir($dirPath, 0755, true);

        $pdf = $tematicaCoincidente['pdf'] ?? null;
        $tematicaName = $tematicaCoincidente['name'] ?? null;
        $colorRange = $tematicaCoincidente['color-range'] ?? null;
        $imagesPdf = $tematicaCoincidente['images'] ?? null;
        $urlPdf = $tematicaCoincidente['pdf-url'] ?? null;
        $typography = $tematicaCoincidente['typography'] ?? null;
        $numberLabels = $tematicaCoincidente['number-labels'] ?? null;
        $numberColumn = $tematicaCoincidente['number-columns'] ?? null;


        Log::info("columnaaaaaa");
        Log::info($numberColumn);

        Log::info("nombreeee");
        Log::info($nombres);

        /**
         * 🔧 Helper para obtener vistas según tipo o URL personalizada
         */
        $getViews = function ($pdf, string $prefix, $urlPdf = null) use ($customIcon) {
            // 🟣 Si llegan URLs personalizadas desde la web
            if ($urlPdf) {
                // Acepta una o varias rutas
                $urls = is_array($urlPdf) ? $urlPdf : [$urlPdf];
                // Asegura el prefijo "tematica/" si no lo tiene
                return array_map(function ($u) use ($customIcon) {
                    $path = str_starts_with($u, 'tematica/') ? $u : "tematica/{$u}";

                    // 🔄 Si no hay icono y la ruta contiene "PERSONALIZABLE", cambiar a "PERSONALIZABLE SIN ICONO"
                    if (!$customIcon && str_contains($path, '/PERSONALIZABLE')) {
                        $path = str_replace('/PERSONALIZABLE', '/PERSONALIZABLE SIN ICONO', $path);
                    }

                    return $path;
                }, $urls);
            }

            // 🟢 Map clásico de PDFs
            /* $map = [
                'Etiquetas maxi, verticales, super-maxi, super-mini' => "tematica/principal/$prefix",
                'Etiquetas vinilo' => "tematica/vinilo/$prefix",
                'Etiquetas super-mini' => "tematica/super-mini/$prefix",
                'Etiquetas super-maxi' => "tematica/super-maxi/$prefix",
                'Etiquetas maxi' => "tematica/maxi/$prefix",
                'Etiquetas spot and maxi' => "tematica/spot-and-maxi/$prefix",
                'Etiquetas maxi and super maxi and super mini' => "tematica/maxi-and-super-maxi-and-super-mini/$prefix",
                'Etiquetas planchables' => "tematica/planchable/$prefix",
                'Etiquetas transfer' => "tematica/transfer/$prefix",
            ];

            if ($pdf) {
                return array_values(array_intersect_key($map, array_flip($pdf)));
            } */

            // 🟠 Vistas por defecto si no hay coincidencias
            $prefixLimpia = self::limpiarNombreArchivo($prefix);
            $prefixLimpia = strtoupper($prefixLimpia);
            return [
                "tematica/principal/$prefixLimpia",
                "tematica/vinilo/$prefixLimpia",
                "tematica/super-mini/$prefixLimpia",
            ];
        };

        /**
         * 🧩 Helper para generar y guardar un PDF
         */
        $renderPdf = function ($view, $plantilla, $product_order, $filePath) use (&$outputFiles) {
            try {
                $pdf = Pdf::loadView($view, compact('plantilla', 'product_order'))->setPaper('a4', 'portrait');
                $dompdf = $pdf->getDomPDF();
                $dompdf->getOptions()->setFontDir(public_path('fonts'));
                $dompdf->getOptions()->setFontCache(storage_path('fonts_cache'));
                // Estas vistas (tematica/*) ya declaran Oswald/Lora con @font-face
                // apuntando a un archivo LOCAL (file://) — el <link> a
                // fonts.googleapis.com que además traen es redundante, y con
                // `enable_remote` global en true dompdf lo va a buscar igual. El
                // problema: si dompdf termina registrando ESA versión (la de
                // Google) en vez de la local para la family "oswald", pisa el
                // caché COMPARTIDO `installed-fonts.json` para toda la app, y esa
                // versión remota puede quedar con una codificación de glifos
                // (CID/2 bytes) distinta a la local — el texto generado con ese
                // registro corrompido sale con bytes nulos intercalados entre
                // letra y letra. Como la fuente local ya alcanza, se desactiva la
                // carga remota PARA ESTE RENDER puntual (no toca el config
                // global `enable_remote`, por si algo más depende de él).
                $dompdf->getOptions()->setIsRemoteEnabled(false);
                $pdf->save($filePath);
                $outputFiles[] = $filePath;
                Log::info("✅ PDF generado", ['path' => $filePath]);
            } catch (\Throwable $e) {
                Log::error("❌ Error generando PDF", [
                    'view' => $view,
                    'error' => $e->getMessage(),
                ]);
            }
        };

        /**
         * 🟣 CASO 1: PDF PERSONALIZABLE (CON ICONO)
         */
        if ($customIcon && $customColor && !$colorRange) {
            Log::info("🟣 Generando PDF PERSONALIZABLE con icono");
            $views = $getViews($pdf, "PERSONALIZABLE", $urlPdf);
            $customIconPath = public_path($customIcon);

            foreach ($nombres as $idx => $nombre) {
                $nombreLength = mb_strlen($nombre, 'UTF-8');
                $fontClass = $nombreLength > 20 ? 'extra-small-text-size' : ($nombreLength > 16 ? 'small-text-size' : 'normal-text-size');
                $plantilla = [
                    'colores' => $customColor[0],
                    'imagen' => $customIconPath,
                    'fontClass' => $fontClass,
                    'columna' => $numberColumn ?? 2,
                    'filas' => 19,
                    'label' => $numberLabels ?? 24
                ];
                $product_order = (object)['name' => $nombre, 'firstName' => $firstNames[$idx] ?? null, 'order' => (object)['id_external' => $ventaId]];

                foreach ($views as $i => $view) {
                    $filePath = "{$dirPath}/{$ventaId}-{$productOrder->id}-{$productOrder->product->name}-PERSONALIZABLE-" . ($i + 1) . ".pdf";
                    $renderPdf($view, $plantilla, $product_order, $filePath);
                }
            }
            return $outputFiles;
        }

        /**
         * 🟣 CASO 1B: PDF PERSONALIZABLE SIN ICONO (LISA)
         */
        if (!$customIcon && $customColor && !$colorRange) {
            Log::info("🟣 Generando PDF PERSONALIZABLE sin icono (lisa)");
            $views = $getViews($pdf, "PERSONALIZABLE SIN ICONO", $urlPdf);

            foreach ($nombres as $idx => $nombre) {
                $nombreLength = mb_strlen($nombre, 'UTF-8');
                $fontClass = $nombreLength > 20 ? 'extra-small-text-size' : ($nombreLength > 16 ? 'small-text-size' : 'normal-text-size');

                $plantilla = [
                    'colores' => $customColor[0],
                    'fontClass' => $fontClass,
                    'columna' => $numberColumn ?? 2,
                    'filas' => 19,
                    'label' => $numberLabels ?? 24
                ];
                $product_order = (object)['name' => $nombre, 'firstName' => $firstNames[$idx] ?? null, 'order' => (object)['id_external' => $ventaId]];

                foreach ($views as $i => $view) {
                    $filePath = "{$dirPath}/{$ventaId}-{$productOrder->id}-{$productOrder->product->name}-PERSONALIZABLE_SIN_ICONO-" . ($i + 1) . ".pdf";
                    $renderPdf($view, $plantilla, $product_order, $filePath);
                }
            }
            return $outputFiles;
        }

        /**
         * 🟢 CASO 2: PDF GAMA DE COLORES
         */
        if ($colorRange) {
            Log::info("🟢 Generando PDF GAMA DE COLORES");
            $views = $getViews($pdf, "COLOR RANGE", $urlPdf);

            foreach ($nombres as $idx => $nombre) {
                $isWhiteAndBlack = $tematicaName === 'Blanco y Negro';
                $isWhite = $tematicaName === 'Blanco' || $tematicaName === 'Blanco y Negro' ? true : null;
                $nombreLength = mb_strlen($nombre, 'UTF-8');
                $fontClass = $nombreLength > 20 ? 'extra-small-text-size' : ($nombreLength > 16 ? 'small-text-size' : 'normal-text-size');

                $plantilla = [
                    'colores' => $isWhiteAndBlack ? ["#FFF", "#FFF", "#FFF", "#FFF", "#FFF", "#FFF"] : $colorRange,
                    'color' => $colorRange,
                    'images' => $imagesPdf ? array_map(fn($img) => storage_path("app/pdf/Iconos/Tematicas/$img"), $imagesPdf) : [],
                    'colorText' => $isWhiteAndBlack ? '#000' : '#fff',
                    'fontClass' => $fontClass,
                    'fontSize' => $typography ? self::getFontSize($nombre, $typography) : null,
                    'logo' => $logo,
                    'filas' => 19,
                    'label' => $numberLabels ?? 24,
                    'isWhite' => $isWhite ?? null
                ];

                $product_order = (object)['name' => $nombre, 'firstName' => $firstNames[$idx] ?? null, 'order' => (object)['id_external' => $ventaId]];

                foreach ($views as $i => $view) {
                    $filePath = "{$dirPath}/{$ventaId}-{$productOrder->id}-{$productOrder->product->name}-COLOR_RANGE-" . ($i + 1) . ".pdf";
                    $renderPdf($view, $plantilla, $product_order, $filePath);
                }
            }
            return $outputFiles;
        }

        /**
         * 🟢 CASO 3: PDF NORMAL CON TEMÁTICA
         */
        $attributeValue = DB::table('attribute_values')->find($tematicaId);
        if (!$attributeValue) throw new \Exception("Temática no encontrada: {$tematicaId}");
        $tematica = strtoupper($attributeValue->value);
        Log::info("🔹 Temática encontrada: {$tematica}");

        $tematicaDb = DB::table('tematicas')->where('name', $attributeValue->value)->first();
        $colores = !empty($tematicaDb->colors) ? json_decode($tematicaDb->colors, true) ?: [] : [];

        // columnas
        $columna = $numberColumn ?? 2;
        foreach (['columna', 'columns', 'cols'] as $f) {
            if (isset($tematicaDb->$f) && is_numeric($tematicaDb->$f)) {
                $columna = (int) $tematicaDb->$f;
                break;
            }
        }

        // 🧹 Limpiar temática: remover acentos y caracteres especiales para la ruta
        $tematicaLimpia = self::limpiarNombreArchivo($tematica);
        $tematicaLimpia = strtoupper($tematicaLimpia);

        // imágenes
        $iconosPath = storage_path("app/pdf/Iconos/Tematicas/{$tematicaLimpia}");
        $imagenes = [];
        if (is_dir($iconosPath)) {
            foreach (scandir($iconosPath) as $f) {
                if (preg_match('/\.(png|jpg|jpeg|svg)$/i', $f)) {
                    $imagenes[] = $iconosPath . DIRECTORY_SEPARATOR . $f;
                }
            }
        }

        $views = $getViews($pdf, $tematica, $urlPdf);

        foreach ($nombres as $idx => $nombre) {
            $nombreLength = mb_strlen($nombre, 'UTF-8');
            $fontClass = $nombreLength > 20 ? 'extra-small-text-size' : ($nombreLength > 16 ? 'small-text-size' : 'normal-text-size');
            Log::info($colores);
            Log::info($imagenes);
            $plantilla = [
                'colores' => $colores,
                'imagen' => $imagenes,
                'fontClass' => $fontClass,
                'columna' => $columna,
                'filas' => 19,
            ];

            $product_order = (object)['name' => $nombre, 'firstName' => $firstNames[$idx] ?? null, 'order' => (object)['id_external' => $ventaId]];

            foreach ($views as $i => $view) {
                $filePath = "{$dirPath}/{$ventaId}-{$productOrder->id}-{$productOrder->product->name}-{$tematica}-" . ($i + 1) . ".pdf";
                $renderPdf($view, $plantilla, $product_order, $filePath);
            }
        }

        return $outputFiles;
    }

    /**
     * Genera el/los PDF de etiqueta a partir de un diseño armado desde el editor
     * del front (product_pdf_designs), en vez de las vistas fijas por temática.
     * No modifica generarEtiquetas(): es el equivalente para diseños nuevos.
     */
    public static function generarEtiquetasDesdeDesign(int $ventaId, ProductPdfDesign $design, $productOrder, array $nombres, $customColor, $customIcon, $fechaCompra = null, array $firstNames = [], array $lastNames = [], bool $cutLines = false, bool $esPrueba = false): array
    {
        $pages = self::normalizarPaginasDesign($design->data ?? []);
        $sufijo = self::limpiarNombreArchivo(strtoupper($design->name ?: 'DESIGN'));

        // Un diseño con 2+ páginas (data.pages[]) sale en un PDF SEPARADO por
        // página por defecto, con "-N" al final del nombre de archivo — como
        // antes de agrupar/fusionar con FPDI (ver generarEtiquetasDesdePaginas)
        // — configurable con $design->pages_output_mode ("separate"/"combined").
        // No afecta a "páginas combinadas" (generarEtiquetasDesdeDesignsMultiples),
        // que sigue armando un único PDF siempre — ver PDF_PAGINAS_COMBINADAS.md.
        return self::generarEtiquetasDesdePaginas(
            $ventaId, $pages, $sufijo, "design:{$design->id}", $productOrder,
            $nombres, $customColor, $customIcon, $fechaCompra, $firstNames, $lastNames, $cutLines, $design->paginasPorSeparado(), $esPrueba
        );
    }

    /**
     * Igual que generarEtiquetasDesdeDesign(), pero para un producto+variante
     * que arma su PDF combinando páginas puntuales de VARIOS diseños (no un
     * diseño entero) — ver product_pdf_design_products.page_id/sort_order.
     * $pageRefs: array ordenado de ['design' => ProductPdfDesign, 'page_id' => ?string].
     * page_id null = todas las páginas de ESE diseño puntual (no de los demás).
     */
    public static function generarEtiquetasDesdeDesignsMultiples(int $ventaId, array $pageRefs, $productOrder, array $nombres, $customColor, $customIcon, $fechaCompra = null, array $firstNames = [], array $lastNames = []): array
    {
        $pages = [];
        $nombresDesigns = [];

        foreach ($pageRefs as $ref) {
            /** @var ProductPdfDesign $design */
            $design = $ref['design'];
            $pageId = $ref['page_id'] ?? null;

            $paginasDelDesign = self::normalizarPaginasDesign($design->data ?? []);
            if ($pageId) {
                $paginasDelDesign = array_values(array_filter(
                    $paginasDelDesign,
                    fn($p) => ($p['id'] ?? null) === $pageId
                ));
            }

            $pages = array_merge($pages, $paginasDelDesign);
            $nombresDesigns[] = $design->name;
        }

        $sufijo = self::limpiarNombreArchivo(strtoupper(implode(' - ', array_unique($nombresDesigns)) ?: 'COMBO'));
        $logId = 'designs:' . implode(',', array_map(fn($ref) => $ref['design']->id . ($ref['page_id'] ? ":{$ref['page_id']}" : ''), $pageRefs));

        return self::generarEtiquetasDesdePaginas(
            $ventaId, $pages, $sufijo, $logId, $productOrder,
            $nombres, $customColor, $customIcon, $fechaCompra, $firstNames, $lastNames
        );
    }

    /**
     * Núcleo compartido de renderizado: recibe las páginas YA armadas (de un
     * solo diseño, o combinadas de varios) y hace el resto — resolver cada
     * elemento, agrupar por tamaño de hoja, renderizar y fusionar con FPDI.
     * $logId es solo para identificar el origen en logs/debug (no afecta el
     * render), ya que acá puede no haber un único ProductPdfDesign detrás.
     * $cutLines: en vez del arte, un PDF SOLO con las líneas de corte de
     * las etiquetas (ver generarPdfLineasDeCorte). No pasa por dompdf.
     */
    private static function generarEtiquetasDesdePaginas(int $ventaId, array $pages, string $sufijo, string $logId, $productOrder, array $nombres, $customColor, $customIcon, $fechaCompra = null, array $firstNames = [], array $lastNames = [], bool $cutLines = false, bool $separarPorPagina = false, bool $esPrueba = false): array
    {
        self::$lastRenderError = null;
        $outputFiles = [];
        // $esPrueba: PDF bajado desde la pantalla de diseños (GET .../preview),
        // no de una venta real — va en una subcarpeta "prueba" del mismo día
        // para no mezclarse con los PDFs de pedidos reales que lee
        // PdfDirectoryService (listado de "pedidos del día").
        // En una prueba la carpeta es SIEMPRE la de hoy: ahí $fechaCompra es
        // la fecha simulada del preview (?fecha=, para el campo dinámico
        // "fecha") y si decidiera la carpeta, la prueba quedaba guardada en
        // otro día y no aparecía donde se la buscaba.
        $fechaCarpeta = ($fechaCompra && !$esPrueba)
            ? Carbon::parse($fechaCompra)->setTimezone('America/Argentina/Buenos_Aires')->format('d-m-Y')
            : Carbon::now('America/Argentina/Buenos_Aires')->format('d-m-Y');
        $dirPath = storage_path("app/pdf/planchas/{$fechaCarpeta}" . ($esPrueba ? '/prueba' : ''));
        if (!is_dir($dirPath)) mkdir($dirPath, 0755, true);

        $contexto = self::prepararContextoDesign($ventaId, $productOrder, $fechaCompra, $pages, $logId, $customIcon);

        foreach ($nombres as $idx => $nombre) {
            $resolvedPages = self::resolverPaginasDesign(
                $pages, $contexto, $nombre, $firstNames[$idx] ?? null, $lastNames[$idx] ?? null,
                $customColor, $customIcon, $logId
            );

            if ($cutLines) {
                $filePath = "{$dirPath}/{$ventaId}-{$productOrder->id}-{$productOrder->product->name}-{$sufijo}-CORTE-" . ($idx + 1) . ".pdf";
                try {
                    self::generarPdfLineasDeCorte($resolvedPages, $filePath);
                    $outputFiles[] = $filePath;
                    Log::info("✅ PDF de líneas de corte generado", ['path' => $filePath]);
                } catch (\Throwable $e) {
                    Log::error("❌ Error generando PDF de líneas de corte", ['log_id' => $logId, 'error' => $e->getMessage()]);
                    self::$lastRenderError = $e->getMessage();
                }
                continue;
            }

            $product_order = (object)[
                'name' => $nombre,
                'firstName' => $firstNames[$idx] ?? null,
                'order' => (object)['id_external' => $ventaId],
            ];

            // Un diseño de un solo producto con 2+ páginas: cada página su
            // propio PDF (como antes del editor, cuando cada "vista" salía en
            // un archivo aparte terminado en "-N") — en vez de combinarlas en
            // un único documento.
            if ($separarPorPagina && count($resolvedPages) > 1) {
                foreach ($resolvedPages as $pageIdx => $page) {
                    $sufijoArchivo = count($nombres) > 1 ? ($idx + 1) . '-' . ($pageIdx + 1) : (string) ($pageIdx + 1);
                    $filePath = "{$dirPath}/{$ventaId}-{$productOrder->id}-{$productOrder->product->name}-{$sufijo}-{$sufijoArchivo}.pdf";

                    $plantilla = ['design' => ['pages' => [$page]]];
                    $widthPt = (float) ($page['sheet']['width_cm'] ?? 18.5) * self::CM_TO_PT;
                    $heightPt = (float) ($page['sheet']['height_cm'] ?? 29) * self::CM_TO_PT;

                    try {
                        $pdf = Pdf::loadView('tematica.editor.RENDER', compact('plantilla', 'product_order'))
                            ->setPaper([0, 0, $widthPt, $heightPt]);
                        $dompdf = $pdf->getDomPDF();
                        // Contorno de letra (text_stroke): ver PdfTextStroke.
                        PdfTextStroke::registrar($pdf);
                        $dompdf->getOptions()->setFontDir(public_path('fonts'));
                        $pdf->save($filePath);

                        $outputFiles[] = $filePath;
                        Log::info("✅ PDF (editor, página " . ($pageIdx + 1) . ") generado", ['path' => $filePath]);
                    } catch (\Throwable $e) {
                        Log::error("❌ Error generando PDF desde diseño del editor (página " . ($pageIdx + 1) . ")", [
                            'log_id' => $logId,
                            'error' => $e->getMessage(),
                        ]);
                        self::$lastRenderError = $e->getMessage();
                    }
                }
                continue;
            }

            // dompdf fija el tamaño físico del PDF una sola vez para todo el
            // documento: hojas con sheet.width_cm/height_cm distintos no pueden
            // convivir en el mismo archivo sin que unas se corten o queden con
            // márgenes de sobra. Se agrupan por tamaño, se renderiza un PDF
            // temporal por grupo (cada uno con el tamaño de página exacto de
            // esa hoja) y se fusionan con FPDI en el único archivo final,
            // igual que ya hace app/Console/Commands/GenerarEtiquetas.php.
            $grupos = self::agruparPaginasPorTamano($resolvedPages);

            $filePath = "{$dirPath}/{$ventaId}-{$productOrder->id}-{$productOrder->product->name}-{$sufijo}-" . ($idx + 1) . ".pdf";
            $tmpFiles = [];

            try {
                foreach ($grupos as $grupoIdx => $grupo) {
                    $plantilla = [
                        'design' => [
                            'pages' => $grupo['pages'],
                        ],
                    ];

                    $widthPt = $grupo['width_cm'] * self::CM_TO_PT;
                    $heightPt = $grupo['height_cm'] * self::CM_TO_PT;

                    // El caché de métricas de fuentes usa la ruta de
                    // config/dompdf.php (font_cache) — no se pisa acá.
                    $pdf = Pdf::loadView('tematica.editor.RENDER', compact('plantilla', 'product_order'))
                        ->setPaper([0, 0, $widthPt, $heightPt]);
                    $dompdf = $pdf->getDomPDF();
                    // Contorno de letra (text_stroke): ver PdfTextStroke.
                    PdfTextStroke::registrar($pdf);
                    $dompdf->getOptions()->setFontDir(public_path('fonts'));

                    $tmpPath = "{$filePath}.tmp{$grupoIdx}.pdf";
                    $pdf->save($tmpPath);
                    $tmpFiles[] = $tmpPath;
                }

                if (count($tmpFiles) === 1) {
                    rename($tmpFiles[0], $filePath);
                } else {
                    $fpdi = new Fpdi();
                    foreach ($tmpFiles as $tmpFile) {
                        $pageCount = $fpdi->setSourceFile($tmpFile);
                        for ($page = 1; $page <= $pageCount; $page++) {
                            $tplId = $fpdi->importPage($page);
                            $size = $fpdi->getTemplateSize($tplId);
                            $fpdi->AddPage($size['orientation'], [$size['width'], $size['height']]);
                            $fpdi->useTemplate($tplId);
                        }
                    }
                    $fpdi->Output($filePath, 'F');
                    foreach ($tmpFiles as $tmpFile) {
                        @unlink($tmpFile);
                    }
                }

                $outputFiles[] = $filePath;
                Log::info("✅ PDF (editor) generado", ['path' => $filePath]);
            } catch (\Throwable $e) {
                foreach ($tmpFiles as $tmpFile) {
                    @unlink($tmpFile);
                }
                Log::error("❌ Error generando PDF desde diseño del editor", [
                    'log_id' => $logId,
                    'error' => $e->getMessage(),
                ]);
                self::$lastRenderError = $e->getMessage();
            }
        }

        return $outputFiles;
    }

    /**
     * PDF solo con las líneas de corte: una página por hoja del diseño, en
     * su orden y con su tamaño, sin arte. Una hoja sin cut_lines.enabled
     * queda en blanco (así las páginas siguen coincidiendo con el diseño).
     */
    private static function generarPdfLineasDeCorte(array $resolvedPages, string $filePath): void
    {
        $pdf = new CutLinesPdf();

        foreach ($resolvedPages as $page) {
            $config = CutLineGeometry::configPagina($page);
            $pdf->addPaginaCorte(
                (float) ($page['sheet']['width_cm'] ?? 18.5),
                (float) ($page['sheet']['height_cm'] ?? 29),
                $config,
                $config ? CutLineGeometry::trazadosPagina($page) : []
            );
        }

        $pdf->Output($filePath, 'F');
    }

    /**
     * Páginas resueltas (posiciones finales de cada etiqueta, igual que al
     * renderizar) en el MISMO orden en que quedan como hojas en los PDFs
     * generados: archivo por archivo (natural, "-1", "-2"...) y página por
     * página. Lo usa el módulo de pliegos para dibujar las líneas de corte
     * de cada hoja (ver PliegoService). $separarPorPagina: true = un archivo
     * por página (orden del diseño); false = un solo archivo, cuyas páginas
     * quedan agrupadas por tamaño de hoja (ver agruparPaginasPorTamano).
     */
    public static function paginasResueltasEnOrdenDeHojas(int $ventaId, array $pages, string $logId, $productOrder, string $nombre, ?string $firstName, ?string $lastName, $customColor, $customIcon, $fechaCompra, bool $separarPorPagina): array
    {
        $contexto = self::prepararContextoDesign($ventaId, $productOrder, $fechaCompra, $pages, $logId, $customIcon);
        $resolvedPages = self::resolverPaginasDesign($pages, $contexto, $nombre, $firstName, $lastName, $customColor, $customIcon, $logId);

        if ($separarPorPagina && count($resolvedPages) > 1) {
            return array_values($resolvedPages);
        }

        $ordenadas = [];
        foreach (self::agruparPaginasPorTamano($resolvedPages) as $grupo) {
            foreach ($grupo['pages'] as $page) {
                $ordenadas[] = $page;
            }
        }
        return $ordenadas;
    }

    /** Páginas normalizadas de un diseño (con las páginas prestadas ya completas). */
    public static function paginasDeDesign(ProductPdfDesign $design, ?string $pageId = null): array
    {
        $pages = self::normalizarPaginasDesign($design->data ?? []);
        if ($pageId) {
            $pages = array_values(array_filter($pages, fn($p) => ($p['id'] ?? null) === $pageId));
        }
        return $pages;
    }

    /**
     * Mismo cálculo que generarEtiquetasDesdeDesign() (resolver elementos +
     * layout_groups), pero sin renderizar: devuelve las posiciones finales
     * de cada grupo, para el GET .../preview?format=layout del editor.
     */
    public static function calcularLayoutDesdeDesign(int $ventaId, ProductPdfDesign $design, $productOrder, string $nombre, $customColor, $customIcon, $fechaCompra = null, ?string $firstName = null, ?string $lastName = null): array
    {
        $logId = "design:{$design->id}";
        $pages = self::normalizarPaginasDesign($design->data ?? []);
        $contexto = self::prepararContextoDesign($ventaId, $productOrder, $fechaCompra, $pages, $logId, $customIcon);
        $resolvedPages = self::resolverPaginasDesign($pages, $contexto, $nombre, $firstName, $lastName, $customColor, $customIcon, $logId);

        return [
            'pages' => array_map(fn($page, $index) => [
                'index' => $index,
                'id' => $page['id'],
                'groups' => $page['layout'],
            ], $resolvedPages, array_keys($resolvedPages)),
        ];
    }

    /**
     * Resuelve todas las páginas para UN nombre: cada elemento con sus datos
     * reales (resolverElementoDesign) y después los layout_groups de la
     * página, que necesitan el texto ya resuelto para medir.
     */
    private static function resolverPaginasDesign(array $pages, array $contexto, string $nombre, ?string $firstName, ?string $lastName, $customColor, $customIcon, string $logId): array
    {
        $resolvedPages = [];

        foreach ($pages as $pageIdx => $page) {
            $resolved = [
                'id' => $page['id'] ?? null,
                'sheet' => $page['sheet'] ?? ['width_cm' => 18.5, 'height_cm' => 29],
                'cut_lines' => $page['cut_lines'] ?? null,
                'elements' => array_map(
                    fn($el) => self::resolverElementoDesign(
                        $el, $nombre, $firstName, $lastName, $customColor, $customIcon,
                        $contexto['attributeIcons'], $contexto['attributeFonts'],
                        $contexto['fechaTexto'], $contexto['numeroPedido'], $contexto['idProducto'],
                        $contexto['attributeColors']
                    ),
                    $page['elements'] ?? []
                ),
            ];

            self::ajustarPorIconoAusente($resolved['elements']);
            self::ajustarTamanoIconoPorTexto($resolved['elements']);

            $resolvedPages[] = self::aplicarLayoutGroups($resolved, $page['layout_groups'] ?? [], $logId, $pageIdx);
        }

        return $resolvedPages;
    }

    /**
     * Dos ajustes puntuales de `ProductPdfDesignController::
     * applyMaxiLabelShape()` para las etiquetas "maxi" — en ninguno de los
     * dos se usa `layout_groups` (esa herramienta centra ícono+texto como UN
     * bloque único en la etiqueta entera, y el ícono tiene que quedarse fijo
     * en su propia zona, no recentrarse junto con el texto):
     *
     * 1. Un fondo "decorativo" puntual de un ícono, o el propio ícono (ver
     *    `PDF_ESCALA_ICONO_Y_COLOR_DE_LA_COMPRA.md`: desde que existe
     *    `icon_scale_pct`, la zona blanca del ícono YA NO es un elemento
     *    `background` aparte — es el propio `fill` blanco del elemento
     *    `icon`, apuntándose `hidden_with_icon_id` a sí mismo), puede traer
     *    `hidden_with_icon_id` apuntando al ícono real que acompaña — si ESE
     *    ícono queda sin imagen resuelta (el cliente no personalizó ninguno,
     *    o eligió explícitamente "Sin dibujo", ver `resolverElementoDesign()`),
     *    el elemento tiene que desaparecer junto con él (si no, el nombre
     *    recentrado por el punto 2 termina superpuesto a un rectángulo que
     *    ya no tiene ningún ícono adentro — y si encima es blanco, el propio
     *    texto blanco se vuelve invisible ahí). Se usa `layout_hidden`, el
     *    mismo campo que ya usa `aplicarLayoutGroups()` para ocultar un
     *    miembro ausente de un grupo — `RENDER.blade.php` lo respeta para
     *    CUALQUIER elemento, no solo los de un `layout_groups`.
     *
     * 2. Un texto con `reflow_with_icon_id`/`reflow_container_id`/
     *    `reflow_icon_zone_width_cm` se recentra (horizontal Y vertical) en
     *    la zona libre del contenedor (`reflow_container_id`, la etiqueta ya
     *    fusionada) — descontando el ancho de la zona del ícono
     *    (`reflow_icon_zone_width_cm`) SOLO si ese ícono (`reflow_with_icon_id`)
     *    está presente; si no, se recentra en el contenedor ENTERO (la zona
     *    del ícono, además, ya quedó oculta por el punto 1).
     */
    private static function ajustarPorIconoAusente(array &$elements): void
    {
        $iconoPresente = [];
        $elementsById = [];
        foreach ($elements as $index => $el) {
            if (isset($el['id'])) {
                $elementsById[$el['id']] = $index;
            }
            if (($el['type'] ?? null) === 'icon' && isset($el['id'])) {
                $iconoPresente[$el['id']] = !empty($el['resolved_icon_path']);
            }
        }

        foreach ($elements as &$el) {
            $iconoAcompanianteId = $el['hidden_with_icon_id'] ?? null;
            $esCandidato = in_array($el['type'] ?? null, ['background', 'icon'], true);
            if ($esCandidato && $iconoAcompanianteId && ($iconoPresente[$iconoAcompanianteId] ?? true) === false) {
                $el['layout_hidden'] = true;
            }
        }
        unset($el);

        foreach ($elements as &$el) {
            $iconoId = $el['reflow_with_icon_id'] ?? null;
            $containerId = $el['reflow_container_id'] ?? null;
            if (($el['type'] ?? null) !== 'text' || !$iconoId || !$containerId || !isset($elementsById[$containerId])) {
                continue;
            }
            $container = $elements[$elementsById[$containerId]];
            $iconoPresenteAca = $iconoPresente[$iconoId] ?? false;
            $iconZoneWidth = $iconoPresenteAca ? (float) ($el['reflow_icon_zone_width_cm'] ?? 0) : 0.0;

            $zoneLeft = (float) ($container['x_cm'] ?? 0) + $iconZoneWidth;
            $zoneWidth = (float) ($container['width_cm'] ?? 0) - $iconZoneWidth;

            $el['x_cm'] = round($zoneLeft + ($zoneWidth - (float) ($el['width_cm'] ?? 0)) / 2, 2);
            $el['y_cm'] = round((float) ($container['y_cm'] ?? 0) + ((float) ($container['height_cm'] ?? 0) - (float) ($el['height_cm'] ?? 0)) / 2, 2);
        }
        unset($el);
    }

    /**
     * Datos de la venta que comparten todos los nombres/páginas: fecha,
     * número de pedido, id de producto e íconos/tipografías por atributo de
     * la variante.
     */
    private static function prepararContextoDesign(int $ventaId, $productOrder, $fechaCompra, array $pages, string $logId, $customIcon = null): array
    {
        // Para elementos de texto con dynamic_field "fecha"/"numero_pedido"
        // (o {{fecha}}/{{numero_pedido}} en content) — mismo mecanismo que
        // nombre/apellido, pero con datos de la venta en vez de datos del cliente.
        $fechaTexto = Carbon::parse($fechaCompra ?? now())->setTimezone('America/Argentina/Buenos_Aires')->format('d/m/Y');
        $numeroPedido = (string) $ventaId;
        // {{id_producto}}: products.id del producto comprado. El preview arma
        // un $productOrder de prueba (stdClass) con su propio product_id.
        $idProducto = (string) ($productOrder->product_id ?? '');

        // Íconos "por atributo": productos con atributos tipo ícono (ej. "Iconos",
        // "Color banda 2") ya traen su propio ícono en el valor elegido de la
        // variante. OJO: ese ícono NO está en la columna JSON cruda
        // (variant->variant['attributesvalues'] solo tiene id/value) — se
        // resuelve recién en ProductVariant::toArray() (metadata -> icon_id ->
        // PersonalizationIcon), así que hay que pasar por ahí, no leer la
        // columna cruda directo. El elemento del diseño pide ese ícono con
        // dynamic_attribute_id, matcheando el id del ATRIBUTO (no del valor) —
        // distinto del ícono "libre" que elige el cliente en
        // customization_data.icon.
        // ?-> por sí solo no alcanza: el preview() del editor arma un
        // $productOrder de prueba (stdClass) SIN la propiedad "variant" en
        // absoluto, y leer una propiedad inexistente ya tira el warning antes
        // de llegar al "?->" (Laravel lo escala a ErrorException = 500). El
        // "??" sí lo suprime, por eso la variante se lee así primero.
        $variantAttributesValues = self::valoresDeAtributosDelPedido($productOrder);
        $variantModel = $productOrder->variant ?? null;
        $attributeIcons = self::iconosPorAtributo($productOrder, $variantAttributesValues);

        // Mismo mecanismo que $attributeIcons pero para tipografía: atributos
        // tipo "typography" (ej. "Tipografía") ya traen su propio archivo de
        // fuente en el valor elegido de la variante (ProductVariant::toArray()
        // resuelve "font" igual que resuelve "icon"). Un elemento de texto con
        // dynamic_attribute_id usa ESE archivo en vez de font_id.
        $attributeFonts = self::fuentesPorAtributo($productOrder, $variantAttributesValues);
        // Color "De la compra" (PDF_COLOR_ICONO_DE_LA_COMPRA.md): color/
        // border.color/fill.color/text_stroke.color con dynamic_attribute_id.
        $attributeColors = self::coloresPorAtributo($productOrder, $variantAttributesValues);

        // TEMPORAL — sacar cuando se confirme el fix de íconos por atributo.
        $debugAttributeIcons = [
            'log_id' => $logId,
            'product_order_id' => $productOrder->id ?? null,
            'variant_id' => $variantModel->id ?? null,
            'attributeIcons' => $attributeIcons->toArray(),
            'customIcon_param' => $customIcon,
            'elementos_icon' => collect($pages)->flatMap(fn($p) => $p['elements'] ?? [])
                ->filter(fn($el) => ($el['type'] ?? null) === 'icon')
                ->map(fn($el) => ['id' => $el['id'] ?? null, 'dynamic_attribute_id' => $el['dynamic_attribute_id'] ?? null])
                ->values()->toArray(),
        ];
        Log::info('[DEBUG-ICON-FIX] attributeIcons resuelto', $debugAttributeIcons);
        self::$debugIconLog[] = ['tipo' => 'attributeIcons'] + $debugAttributeIcons;

        return [
            'fechaTexto' => $fechaTexto,
            'numeroPedido' => $numeroPedido,
            'idProducto' => $idProducto,
            'attributeIcons' => $attributeIcons,
            'attributeFonts' => $attributeFonts,
            'attributeColors' => $attributeColors,
        ];
    }

    /**
     * Valores de atributo de la línea de venta, con "font"/"icon" resueltos:
     * los fijos de la variante + los elegidos en atributos "Todos".
     */
    private static function valoresDeAtributosDelPedido($productOrder)
    {
        $variantModel = $productOrder->variant ?? null;

        return collect($variantModel?->toArray()['variant']['attributesvalues'] ?? [])
            ->concat(self::valoresElegidosEnAtributosTodos($productOrder));
    }

    /** Ícono por id de ATRIBUTO tipo "icon" del pedido: [attribute_id => 'icons/...']. */
    public static function iconosPorAtributo($productOrder, $valores = null)
    {
        return ($valores ?? self::valoresDeAtributosDelPedido($productOrder))
            ->filter(fn($av) => !empty($av['icon']) && !empty($av['attribute']['id']))
            ->keyBy(fn($av) => $av['attribute']['id'])
            ->map(fn($av) => $av['icon']);
    }

    /**
     * Archivo de fuente por id de ATRIBUTO tipo "typography" (ej. "Tipografía")
     * del pedido: [attribute_id => 'fonts/typographies/..']. Lo usan los
     * elementos de texto con dynamic_attribute_id, tanto en diseños normales
     * como en los acumulables (AccumulatingPdfDesignService lo guarda en cada
     * ítem del día, porque ahí no hay $productOrder al regenerar el PDF).
     */
    public static function fuentesPorAtributo($productOrder, $valores = null)
    {
        return ($valores ?? self::valoresDeAtributosDelPedido($productOrder))
            ->filter(fn($av) => !empty($av['font']) && !empty($av['attribute']['id']))
            ->keyBy(fn($av) => $av['attribute']['id'])
            ->map(fn($av) => $av['font']);
    }

    /**
     * Hex por id de ATRIBUTO tipo "color" del pedido (ej. "Color",
     * "Combinación de color"): [attribute_id => '#RRGGBB']. El valor de
     * atributo guarda en metadata el/los id de PersonalizationColor; si trae
     * varios (ej. "Rosa + Celeste") se usa el primero, igual que la vista
     * previa del editor. Como fuentesPorAtributo(), lo guardan también los
     * ítems de los diseños acumulables.
     */
    public static function coloresPorAtributo($productOrder, $valores = null)
    {
        $porValor = ($valores ?? self::valoresDeAtributosDelPedido($productOrder))
            ->filter(fn($av) => ($av['attribute']['type'] ?? null) === 'color' && !empty($av['id']) && !empty($av['attribute']['id']))
            ->keyBy(fn($av) => $av['id'])
            ->map(fn($av) => $av['attribute']['id']);

        if ($porValor->isEmpty()) {
            return collect();
        }

        $colorIdPorValor = AttributeValue::whereIn('id', $porValor->keys())->get()
            ->mapWithKeys(fn($av) => [$av->id => self::primerIdDeMetadata($av->metadata)])
            ->filter();
        $hexPorColor = PersonalizationColor::withTrashed()->whereIn('id', $colorIdPorValor->values())->get()
            ->mapWithKeys(fn($c) => [$c->id => $c->color_code[0] ?? null])
            ->filter(fn($hex) => is_string($hex) && $hex !== '');

        return $porValor
            ->mapWithKeys(fn($attributeId, $valueId) => [$attributeId => $hexPorColor->get($colorIdPorValor->get($valueId))])
            ->filter();
    }

    /**
     * Primer id de un metadata de valor de atributo, que puede venir como
     * número, array, string JSON o {"value": ...} (doblemente codificado
     * incluido) — las mismas formas que acepta el front.
     */
    private static function primerIdDeMetadata($metadata): ?int
    {
        for ($i = 0; $i < 3 && is_string($metadata); $i++) {
            $decoded = json_decode($metadata, true);
            if ($decoded === null) {
                break;
            }
            $metadata = $decoded;
        }
        if (is_array($metadata) && array_key_exists('value', $metadata)) {
            return self::primerIdDeMetadata($metadata['value']);
        }
        if (is_array($metadata)) {
            $metadata = reset($metadata);
            return $metadata === false ? null : self::primerIdDeMetadata($metadata);
        }

        return is_numeric($metadata) ? (int) $metadata : null;
    }

    /**
     * Color "De la compra" de UN objeto color (color, border.color,
     * fill.color, text_stroke.color). El editor lo marca en el propio color:
     * value_mode "dynamic" + editable_by_customer true (el sanitizer
     * descartaba value_mode, así que en diseños viejos solo queda
     * editable_by_customer; en "Fijo" el front manda los dos en false/null).
     *
     * - Atado a un atributo (dynamic_attribute_id) que trae el pedido: el
     *   hex de ese atributo.
     * - Si no (sin atributo — el producto no tiene atributos de color, ej.
     *   "Etiquetas combinadas" — o el pedido no lo trae): el color que eligió
     *   el cliente en la personalización (customization_data.color), igual
     *   que el formato viejo `editable_field: "color"` del elemento.
     * - Sin ninguno de los dos: el respaldo mode/value tal cual.
     */
    private static function aplicarColorDeLaCompra($color, $attributeColors, ?string $customColorValue)
    {
        if (!is_array($color)) {
            return $color;
        }

        $attributeId = $color['dynamic_attribute_id'] ?? null;
        $dinamico = ($color['value_mode'] ?? null) === 'dynamic'
            || ($color['editable_by_customer'] ?? false) === true
            || (!isset($color['value_mode']) && $attributeId);
        if (!$dinamico) {
            return $color;
        }

        $hex = ($attributeId && $attributeColors ? $attributeColors->get((int) $attributeId) : null)
            ?: $customColorValue;
        if (!$hex) {
            return $color;
        }

        // Sin la referencia a la temática, si no resolverColorDeTematica()
        // volvería a pisarlo con el color de la temática.
        unset($color['theme_id'], $color['theme_color_index']);
        $color['mode'] = 'hex';
        $color['value'] = $hex;

        return $color;
    }

    /**
     * Valores que el cliente eligió en los atributos "Todos" (comodín) de la
     * variante (sales_products.selected_attributes), con el mismo formato que
     * ProductVariant::toArray()['variant']['attributesvalues'] (incluye
     * "font"/"icon" resueltos). Sin esto, una variante con "Tipografía: Todos"
     * generaba el PDF con la fuente por defecto en vez de la que eligió el
     * cliente: solo se miraban los valores fijos de la variante.
     */
    private static function valoresElegidosEnAtributosTodos($productOrder): array
    {
        $variantData = ($productOrder->variant ?? null)?->variant ?? [];
        $wildcardAttributeIds = collect($variantData['available_attributes'] ?? [])
            ->pluck('attribute_id')
            ->filter()
            ->map(fn($id) => (int) $id);
        $selections = collect($productOrder->selected_attributes ?? []);

        if ($wildcardAttributeIds->isEmpty() || $selections->isEmpty()) {
            return [];
        }

        $valueIds = $selections
            ->filter(fn($s) => $wildcardAttributeIds->contains((int) ($s['attribute_id'] ?? 0)))
            ->pluck('attribute_value_id')
            ->filter();

        if ($valueIds->isEmpty()) {
            return [];
        }

        return ProductVariant::formatAttributeValues(
            AttributeValue::whereIn('id', $valueIds)->with('attribute')->get()
        );
    }

    /**
     * Agrupa páginas ya resueltas por tamaño físico de hoja (width_cm/height_cm),
     * conservando el orden de aparición tanto de los grupos como de las páginas
     * dentro de cada uno.
     */
    private static function agruparPaginasPorTamano(array $resolvedPages): array
    {
        $grupos = [];

        foreach ($resolvedPages as $page) {
            $widthCm = (float) ($page['sheet']['width_cm'] ?? 18.5);
            $heightCm = (float) ($page['sheet']['height_cm'] ?? 29);
            $key = round($widthCm, 2) . 'x' . round($heightCm, 2);

            if (!isset($grupos[$key])) {
                $grupos[$key] = ['width_cm' => $widthCm, 'height_cm' => $heightCm, 'pages' => []];
            }

            $grupos[$key]['pages'][] = $page;
        }

        return array_values($grupos);
    }

    /**
     * Un diseño puede tener varias páginas (data.pages[]), cada una con su
     * propia hoja y elementos — se renderizan como páginas del mismo PDF.
     * Si un diseño viejo todavía tiene el formato de una sola página
     * (data.sheet/data.elements sueltos), se normaliza a pages[] igual.
     * Las páginas prestadas (source = {designId, pageId}) se guardan sin
     * contenido: se completan con la página origen.
     */
    private static function normalizarPaginasDesign(array $data): array
    {
        return self::resolverPaginasPrestadas(self::paginasCrudasDesign($data));
    }

    /**
     * Páginas con source: toman sheet, elements, layout_groups y cut_lines
     * de la página origen (un solo nivel; una consulta para todos los
     * diseños origen). Conservan su propio id. Si la origen ya no existe,
     * la página queda vacía.
     */
    public static function resolverPaginasPrestadas(array $pages): array
    {
        $sourceIds = collect($pages)
            ->map(fn($p) => $p['source']['designId'] ?? null)
            ->filter()->map(fn($id) => (int) $id)->unique()->values();
        if ($sourceIds->isEmpty()) {
            return $pages;
        }

        $paginasOrigen = ProductPdfDesign::whereIn('id', $sourceIds)->get(['id', 'data'])
            ->mapWithKeys(fn($d) => [$d->id => collect(self::paginasCrudasDesign($d->data ?? []))->keyBy('id')]);

        return array_map(function ($page) use ($paginasOrigen) {
            $designId = $page['source']['designId'] ?? null;
            if (!$designId) {
                return $page;
            }

            $origen = $paginasOrigen->get((int) $designId)?->get($page['source']['pageId'] ?? '');
            unset($page['cut_lines'], $page['layout_groups']);
            $page['elements'] = [];
            if ($origen) {
                foreach (['sheet', 'elements', 'layout_groups', 'cut_lines'] as $key) {
                    if (array_key_exists($key, $origen)) {
                        $page[$key] = $origen[$key];
                    }
                }
            }
            return $page;
        }, $pages);
    }

    private static function paginasCrudasDesign(array $data): array
    {
        if (!empty($data['pages']) && is_array($data['pages'])) {
            return $data['pages'];
        }

        if (!empty($data['elements'])) {
            return [[
                'sheet' => $data['sheet'] ?? ['width_cm' => 18.5, 'height_cm' => 29],
                'elements' => $data['elements'],
            ]];
        }

        return [];
    }

    /**
     * Aplica los layout_groups (relaciones entre elementos) de una página ya
     * resuelta — ver PDF_LAYOUT_GROUPS.md. Cada grupo encadena sus miembros
     * (text/icon): el primero presente va en (0,0) y cada siguiente se ubica
     * respecto del anterior presente según su link, por eje (distancia fija o
     * alineación). Después el rectángulo que envuelve al conjunto se centra
     * en el punto de centrado: el centro de container_element_id (su caja de
     * DISEÑO, aunque esté en otro grupo) o, si no, anchor.
     *
     * - Grupos sin links (modelo 1: direction/gap_cm/align) se convierten a
     *   links equivalentes.
     * - Miembro ausente (ícono sin imagen resuelta, texto vacío): no ocupa
     *   lugar, no cuenta para la distancia y no se dibuja.
     * - Texto: ancho = el de su renglón más ancho medido con su fuente (tope
     *   en el width_cm de su caja); alto = renglones × font_size ×
     *   line_height, sin min_lines. Se dibuja sin vertical_align.
     * - Nunca se escala. Si el conjunto se sale de su etiqueta (o de la hoja),
     *   queda un warning en el log.
     * - Grupos inválidos (datos viejos) se descartan con un warning; si un
     *   elemento está en dos grupos, se queda en el primero.
     *
     * Reescribe x_cm/y_cm (y width_cm/height_cm en los textos) de los
     * miembros; no toca z_index ni el orden de los elementos. Devuelve la
     * página con 'layout' = posiciones finales por grupo (lo que expone
     * GET .../preview?format=layout).
     */
    private static function aplicarLayoutGroups(array $page, $groups, string $logId, int $pageIdx): array
    {
        $page['layout'] = [];
        if (empty($groups) || !is_array($groups)) {
            return $page;
        }

        $logContext = ['log_id' => $logId, 'page_index' => $pageIdx, 'page_id' => $page['id'] ?? null];
        $groups = PdfDesignSanitizer::sanitizeLayoutGroups($groups);
        $errors = PdfDesignSanitizer::validateLayoutGroups($groups, $page['elements'], false);

        // Cajas de DISEÑO: el centro de un contenedor se toma de acá, aunque
        // ese elemento sea miembro de otro grupo y ya se haya movido.
        $disenio = $page['elements'];
        $indexById = [];
        foreach ($page['elements'] as $i => $el) {
            if (isset($el['id']) && is_scalar($el['id']) && (string) $el['id'] !== '' && !isset($indexById[(string) $el['id']])) {
                $indexById[(string) $el['id']] = $i;
            }
        }

        foreach ($groups as $groupIdx => $group) {
            if (isset($errors[$groupIdx])) {
                Log::warning('[layout_groups] Grupo descartado', $logContext + ['group_index' => $groupIdx, 'motivo' => $errors[$groupIdx]]);
                continue;
            }

            $links = self::linksDelGrupo($group);
            [$center, $container] = self::centroDelGrupo($group, $disenio, $indexById);

            // Tamaño de cada miembro.
            $members = [];
            foreach ($group['members'] as $memberId) {
                $i = $indexById[$memberId];
                $el = $page['elements'][$i];
                $present = self::esMiembroLayoutPresente($el);
                [$width, $height] = $present && $el['type'] === 'text'
                    ? self::medidasTextoLayout($el)
                    : [(float) ($el['width_cm'] ?? 1), (float) ($el['height_cm'] ?? 1)];

                $members[] = ['index' => $i, 'present' => $present, 'width' => $width, 'height' => $height];
            }

            // Cadena: cada presente respecto del anterior presente.
            $prev = null;
            foreach ($members as $k => &$member) {
                if (!$member['present']) {
                    continue;
                }
                if ($prev === null) {
                    $member['x'] = 0.0;
                    $member['y'] = 0.0;
                } else {
                    $link = $links[$k - 1];
                    $member['x'] = self::posicionEnEje($link['x'], $prev['x'], $prev['width'], $member['width']);
                    $member['y'] = self::posicionEnEje($link['y'], $prev['y'], $prev['height'], $member['height']);
                }
                $prev = $member;
            }
            unset($member);

            // Centrado del rectángulo que envuelve a los presentes.
            $presentes = array_values(array_filter($members, fn($m) => $m['present']));
            $bbox = null;
            if ($presentes) {
                $minX = min(array_map(fn($m) => $m['x'], $presentes));
                $minY = min(array_map(fn($m) => $m['y'], $presentes));
                $maxX = max(array_map(fn($m) => $m['x'] + $m['width'], $presentes));
                $maxY = max(array_map(fn($m) => $m['y'] + $m['height'], $presentes));
                $shiftX = $center['x_cm'] - ($minX + $maxX) / 2;
                $shiftY = $center['y_cm'] - ($minY + $maxY) / 2;
                $bbox = [$minX + $shiftX, $minY + $shiftY, $maxX + $shiftX, $maxY + $shiftY];
            }

            $debugMembers = [];
            foreach ($members as $member) {
                $el = &$page['elements'][$member['index']];

                if (!$member['present']) {
                    $el['layout_hidden'] = true;
                    $debugMembers[] = ['id' => $el['id'], 'type' => $el['type'], 'present' => false];
                    unset($el);
                    continue;
                }

                $el['x_cm'] = $member['x'] + $shiftX;
                $el['y_cm'] = $member['y'] + $shiftY;
                $el['rotation_deg'] = 0;
                $el['layout_group_id'] = $group['id'];

                if ($el['type'] === 'text') {
                    $el['width_cm'] = $member['width'];
                    $el['height_cm'] = $member['height'];
                    $el['layout_text'] = true;
                    $el['resolved_text_html'] = self::renglonesAHtml($el['resolved_lines'] ?? []);
                }

                $debugMember = [
                    'id' => $el['id'],
                    'type' => $el['type'],
                    'present' => true,
                    'x_cm' => round($el['x_cm'], 2),
                    'y_cm' => round($el['y_cm'], 2),
                    'width_cm' => round($member['width'], 2),
                    'height_cm' => round($member['height'], 2),
                ];
                if ($el['type'] === 'text') {
                    $debugMember['lines'] = $el['resolved_lines'] ?? [];
                }
                $debugMembers[] = $debugMember;
                unset($el);
            }

            $overflow = $bbox ? self::desbordeDelGrupo($bbox, $container, $page['sheet']) : 0.0;
            if ($overflow > 0) {
                Log::warning('[layout_groups] El grupo se sale de ' . ($container && ($container['type'] ?? null) === 'background' ? 'su etiqueta' : 'la hoja') . ' (no se escala)', $logContext + [
                    'group_id' => $group['id'],
                    'overflow_cm' => round($overflow, 2),
                ]);
            }

            $page['layout'][] = [
                'id' => $group['id'],
                'center' => ['x_cm' => round($center['x_cm'], 2), 'y_cm' => round($center['y_cm'], 2)],
                'container' => $container ? [
                    'id' => $container['id'],
                    'x_cm' => round((float) ($container['x_cm'] ?? 0), 2),
                    'y_cm' => round((float) ($container['y_cm'] ?? 0), 2),
                    'width_cm' => round((float) ($container['width_cm'] ?? 1), 2),
                    'height_cm' => round((float) ($container['height_cm'] ?? 1), 2),
                ] : null,
                'overflow_cm' => round($overflow, 2),
                'members' => $debugMembers,
            ];
        }

        return $page;
    }

    /**
     * links[i] ubica a members[i+1] respecto de members[i]. Un grupo del
     * modelo 1 (sin links) se convierte: vertical = x alineado según align +
     * y a gap_cm abajo; horizontal = x a gap_cm a la derecha + y alineado.
     */
    private static function linksDelGrupo(array $group): array
    {
        if (isset($group['links'])) {
            return array_values($group['links']);
        }

        $gap = ['mode' => 'gap', 'side' => 'after', 'cm' => (float) $group['gap_cm']];
        $align = ['mode' => 'align', 'value' => $group['align'] ?? 'center'];
        $link = $group['direction'] === 'horizontal' ? ['x' => $gap, 'y' => $align] : ['x' => $align, 'y' => $gap];

        return array_fill(0, max(0, count($group['members']) - 1), $link);
    }

    /**
     * Punto de centrado del grupo: el centro de la caja de diseño de
     * container_element_id si existe y no es miembro; si no, anchor (ya
     * validado: uno de los dos existe). Devuelve [centro, contenedor|null].
     */
    private static function centroDelGrupo(array $group, array $disenio, array $indexById): array
    {
        $containerId = $group['container_element_id'] ?? null;
        if ($containerId !== null && isset($indexById[$containerId]) && !in_array($containerId, $group['members'], true)) {
            $container = $disenio[$indexById[$containerId]];
            return [[
                'x_cm' => (float) ($container['x_cm'] ?? 0) + (float) ($container['width_cm'] ?? 1) / 2,
                'y_cm' => (float) ($container['y_cm'] ?? 0) + (float) ($container['height_cm'] ?? 1) / 2,
            ], $container];
        }

        return [['x_cm' => (float) $group['anchor']['x_cm'], 'y_cm' => (float) $group['anchor']['y_cm']], null];
    }

    /**
     * Posición de un miembro en un eje respecto del anterior presente
     * (pos/size = x/ancho en X, y/alto en Y). cm negativo = se superponen.
     */
    private static function posicionEnEje(array $rule, float $prevPos, float $prevSize, float $size): float
    {
        if ($rule['mode'] === 'gap') {
            $cm = (float) $rule['cm'];
            return $rule['side'] === 'before' ? $prevPos - $cm - $size : $prevPos + $prevSize + $cm;
        }

        return match ($rule['value']) {
            'start' => $prevPos,
            'end' => $prevPos + $prevSize - $size,
            default => $prevPos + ($prevSize - $size) / 2,
        };
    }

    /**
     * Cuánto se sale el conjunto (el máximo por cualquier lado) de su
     * etiqueta si el contenedor es un background, o de la hoja si no.
     */
    private static function desbordeDelGrupo(array $bbox, ?array $container, array $sheet): float
    {
        if ($container && ($container['type'] ?? null) === 'background') {
            $refX = (float) ($container['x_cm'] ?? 0);
            $refY = (float) ($container['y_cm'] ?? 0);
            $refW = (float) ($container['width_cm'] ?? 1);
            $refH = (float) ($container['height_cm'] ?? 1);
        } else {
            [$refX, $refY] = [0.0, 0.0];
            $refW = (float) ($sheet['width_cm'] ?? 18.5);
            $refH = (float) ($sheet['height_cm'] ?? 29);
        }

        [$minX, $minY, $maxX, $maxY] = $bbox;

        return max(0.0, $refX - $minX, $refY - $minY, $maxX - ($refX + $refW), $maxY - ($refY + $refH));
    }

    /**
     * [ancho, alto] en cm de un texto dentro de un grupo. Alto = renglones ×
     * font_size × line_height (sin min_lines). Ancho = el renglón más ancho,
     * medido con la misma función que usa dompdf para dibujarlo
     * (FontMetrics::getTextWidth, con su fuente, tamaño y letter-spacing ya
     * resueltos), con tope en el width_cm de su caja.
     */
    /**
     * Ancho en cm de UN renglón de texto suelto (sin caja/layout_group
     * detrás) con la misma fuente/métrica que usa dompdf para dibujarlo —
     * para armar un fondo "a medida" del texto (ver AccumulatingPdfDesignService,
     * cartelito de grupo con fondo de color), en vez de ocupar todo el ancho
     * disponible.
     */
    public static function anchoTextoCm(string $text, float $fontSizePx, int $fontWeight = 400): float
    {
        $fontMetrics = self::metricasFuentes();
        $font = self::fuenteParaMedir($fontMetrics, ['font_weight' => $fontWeight]);
        $anchoPt = $fontMetrics->getTextWidth($text, $font, $fontSizePx * self::PX_TO_PT);

        return $anchoPt * self::PT_TO_CM;
    }

    private static function medidasTextoLayout(array $el): array
    {
        $lines = $el['resolved_lines'] ?? [''];
        $fontSizePx = (float) ($el['resolved_font_size_px'] ?? $el['font_size_px'] ?? 32);
        $lineHeight = (float) ($el['resolved_line_height_design'] ?? $el['line_height'] ?? 1.15);
        $letterSpacingPx = (float) ($el['resolved_letter_spacing_px'] ?? $el['letter_spacing_px'] ?? 0);
        $boxWidth = (float) ($el['width_cm'] ?? 1);

        $fontMetrics = self::metricasFuentes();
        $font = self::fuenteParaMedir($fontMetrics, $el);
        $widestPt = 0.0;
        foreach ($lines as $line) {
            $widestPt = max($widestPt, $fontMetrics->getTextWidth($line, $font, $fontSizePx * self::PX_TO_PT, 0.0, $letterSpacingPx * self::PX_TO_PT));
        }

        return [
            min($widestPt * self::PT_TO_CM, $boxWidth),
            count($lines) * $fontSizePx * $lineHeight * self::PX_TO_CM,
        ];
    }

    private static ?\Dompdf\FontMetrics $fontMetricsMedicion = null;
    private static array $fuentesRegistradasMedicion = [];

    /**
     * FontMetrics de un Dompdf con la misma configuración que el render, solo
     * para medir (no renderiza nada). Uno por proceso.
     */
    private static function metricasFuentes(): \Dompdf\FontMetrics
    {
        if (!self::$fontMetricsMedicion) {
            $dompdf = Pdf::loadHTML('')->getDomPDF();
            $dompdf->getOptions()->setFontDir(public_path('fonts'));
            self::$fontMetricsMedicion = $dompdf->getFontMetrics();
        }

        return self::$fontMetricsMedicion;
    }

    /**
     * La misma fuente que va a elegir dompdf al dibujar (RENDER.blade.php):
     * la del elemento si carga, si no Liberation Sans, si no la por defecto.
     */
    private static function fuenteParaMedir(\Dompdf\FontMetrics $fontMetrics, array $el): string
    {
        $weight = (int) ($el['font_weight'] ?? 400);
        $subtype = $fontMetrics->getType("{$weight} normal");

        $candidates = [];
        if (!empty($el['resolved_font_family']) && !empty($el['resolved_font_files'][0])) {
            self::registrarFuenteMedicion($fontMetrics, $el['resolved_font_family'], $el['resolved_font_files'][0], $weight);
            $candidates[] = $el['resolved_font_family'];
        }
        self::registrarFuenteMedicion($fontMetrics, self::FALLBACK_FONT_FAMILY, public_path(self::FALLBACK_FONT_FILE), $weight);
        $candidates[] = self::FALLBACK_FONT_FAMILY;

        foreach ($candidates as $family) {
            $font = $fontMetrics->getFont($family, $subtype);
            if ($font) {
                return $font;
            }
        }

        return $fontMetrics->getFont(null, $subtype);
    }

    private static function registrarFuenteMedicion(\Dompdf\FontMetrics $fontMetrics, string $family, string $path, int $weight): void
    {
        $key = mb_strtolower($family) . "|{$weight}|{$path}";
        if (isset(self::$fuentesRegistradasMedicion[$key])) {
            return;
        }
        self::$fuentesRegistradasMedicion[$key] = true;

        try {
            $fontMetrics->registerFont(
                ['family' => $family, 'weight' => (string) $weight, 'style' => 'normal'],
                'file://' . str_replace('\\', '/', $path)
            );
        } catch (\Throwable $e) {
            Log::warning('[layout_groups] No se pudo cargar la fuente para medir', ['family' => $family, 'path' => $path, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Ausente = ícono sin imagen resuelta, o texto que quedó vacío después de
     * sustituir y normalizar (ej. "apellido" sin dato).
     */
    private static function esMiembroLayoutPresente(array $el): bool
    {
        return match ($el['type'] ?? null) {
            'icon' => !empty($el['resolved_icon_path']),
            'text' => ($el['resolved_text'] ?? '') !== '',
            default => false,
        };
    }

    /**
     * Resuelve un elemento del JSON del diseño: icono/tipografía reales desde los
     * catálogos existentes, texto con el nombre del cliente, y overrides del cliente
     * (color/ícono) SOLO si el elemento fue marcado como editable por el admin.
     */
    private static function resolverElementoDesign(array $el, string $nombre, ?string $firstName, ?string $lastName, $customColor, $customIcon, $attributeIcons = null, $attributeFonts = null, ?string $fechaTexto = null, ?string $numeroPedido = null, ?string $idProducto = null, $attributeColors = null): array
    {
        $type = $el['type'] ?? null;

        // Colores "De la compra" (atributo de la variante o color de la
        // personalización), antes que la temática.
        $customColorHex = is_array($customColor) ? ($customColor[0] ?? null) : $customColor;
        $customColorHex = is_string($customColorHex) && $customColorHex !== '' ? $customColorHex : null;
        foreach (['color', 'border.color', 'fill.color', 'text_stroke.color'] as $ruta) {
            [$a, $b] = array_pad(explode('.', $ruta), 2, null);
            if ($b === null) {
                if (isset($el[$a])) {
                    $el[$a] = self::aplicarColorDeLaCompra($el[$a], $attributeColors, $customColorHex);
                }
            } elseif (isset($el[$a][$b])) {
                $el[$a][$b] = self::aplicarColorDeLaCompra($el[$a][$b], $attributeColors, $customColorHex);
            }
        }
        $editable = ($el['editable_by_customer'] ?? false) === true;
        $field = $el['editable_field'] ?? null;

        // Color elegido como "el color N de la temática X" en vez de un hex
        // fijo (ver PDF_TEMATICAS_EN_VIVO.md) — se resuelve ACÁ, antes que
        // nada más toque `color`, para que tanto el color de letra de un
        // texto como el fallback de fondo de resolverFill() (cuando no hay
        // `fill` explícito) ya usen el hex vivo. Si más abajo el cliente
        // personalizó este color, ese override reemplaza `el['color']`
        // entero igual que siempre (gana sobre la temática, como ya ganaba
        // sobre cualquier otro valor baked).
        if (isset($el['color']) && is_array($el['color'])) {
            $el['color'] = self::resolverColorDeTematica($el['color']);
        }

        if ($type === 'icon') {
            // Ícono elegido como "posición N de la temática X" en vez de un
            // icon_id puntual (ver PDF_TEMATICAS_EN_VIVO.md) — se resuelve acá
            // mismo, ANTES que el resto de la cadena de abajo, pisando
            // `icon_id` con el que tenga esa temática HOY en esa posición: así
            // el resto de la precedencia (ícono por atributo de variante >
            // ícono libre del cliente > imagen propia subida > icon_id) sigue
            // exactamente igual, solo que el "icon_id de catálogo fijo" que
            // compite ahí abajo ya viene actualizado. Si la temática se borró
            // o la posición ya no existe (se achicó la lista de íconos), se
            // deja el icon_id baked tal cual quedó guardado la última vez.
            $temaIconId = $el['theme_id'] ?? null;
            $temaIconIndex = $el['theme_icon_index'] ?? null;
            if ($temaIconId && $temaIconIndex !== null) {
                $tema = PdfTheme::with('icons')->find($temaIconId);
                $iconDeLaTematica = $tema?->icons[$temaIconIndex] ?? null;
                if ($iconDeLaTematica) {
                    $el['icon_id'] = $iconDeLaTematica->id;
                }
            }

            $iconPath = null;
            $dynamicAttributeId = $el['dynamic_attribute_id'] ?? null;
            $attributeIcon = $dynamicAttributeId && $attributeIcons ? $attributeIcons->get($dynamicAttributeId) : null;

            if ($attributeIcon) {
                // Ícono propio del valor de atributo que trae la variante
                // (ej. "Iconos"/"Color banda 2") — tiene prioridad sobre el
                // ícono "libre" de customization_data cuando el elemento pide
                // uno puntual con dynamic_attribute_id.
                $iconPath = public_path($attributeIcon);
            } elseif ($editable && $field === 'icon' && $customIcon !== null) {
                // El cliente SÍ personalizó este campo — se respeta su
                // elección aunque sea "ningún ícono" (ver
                // PDF_ICONO_PERSONALIZADO.md, `icon.name === "Sin dibujo"`):
                // los controladores de venta mandan '' (no null) en ese
                // caso puntual, así se distingue de "no personalizó nada"
                // (null, cae al icon_id de respaldo más abajo) y el ícono
                // queda realmente vacío en vez de volver al de catálogo.
                $iconPath = $customIcon !== '' ? public_path($customIcon) : null;
            } elseif (!empty($el['custom_icon_path'])) {
                // Imagen subida puntual para ESTE elemento (no viene del
                // catálogo personalization_icons) — mismo nivel que icon_id,
                // una alternativa a elegir un ícono del catálogo.
                $iconPath = public_path($el['custom_icon_path']);
            } elseif (!empty($el['icon_id'])) {
                $icon = PersonalizationIcon::find($el['icon_id']);
                $iconPath = $icon && $icon->icon ? public_path($icon->icon) : null;
            }

            $el['resolved_icon_path'] = $iconPath;

            // TEMPORAL — sacar cuando se confirme el fix de íconos por atributo.
            $debugElementoIcon = [
                'el_id' => $el['id'] ?? null,
                'dynamic_attribute_id' => $dynamicAttributeId,
                'attributeIcon_encontrado' => $attributeIcon,
                'customIcon_param' => $customIcon,
                'resolved_icon_path' => $iconPath,
            ];
            Log::info('[DEBUG-ICON-FIX] resolverElementoDesign icon', $debugElementoIcon);
            self::$debugIconLog[] = ['tipo' => 'resolverElementoDesign'] + $debugElementoIcon;
        }

        if ($type === 'background' && !empty($el['label_shape_id'])) {
            $shape = LabelShape::find($el['label_shape_id']);
            if ($shape) {
                $el['resolved_shape_type'] = $shape->shape_type;
                $el['resolved_shape_corner_radius_cm'] = $shape->data['corner_radius_cm'] ?? 0;
                // Formas "custom" (data.outline_svg): el path viene dibujado en
                // el propio sistema de coordenadas del label_shape (su
                // width_cm/height_cm de catálogo), no en el del elemento —
                // hace falta ese tamaño original para el viewBox del SVG.
                $el['resolved_shape_outline_svg'] = $shape->data['outline_svg'] ?? null;
                $el['resolved_shape_width_cm'] = (float) $shape->width_cm;
                $el['resolved_shape_height_cm'] = (float) $shape->height_cm;
            }
        }

        if ($type === 'text') {
            // Esquema del editor del front: value_mode "fixed" = texto literal;
            // cualquier otro valor + dynamic_field = tomar el dato real del cliente.
            $dynamicField = $el['dynamic_field'] ?? null;
            $isDynamic = ($el['value_mode'] ?? 'fixed') !== 'fixed' && $dynamicField;

            if ($isDynamic) {
                $resolvedText = match ($dynamicField) {
                    'nombre_apellido' => $nombre,
                    'apellido' => $lastName ?? '',
                    'nombre' => $firstName ?? '',
                    'fecha' => $fechaTexto ?? '',
                    'numero_pedido' => $numeroPedido ?? '',
                    default => $el['content'] ?? '',
                };
                $isCustomerName = $dynamicField === 'nombre_apellido';
            } else {
                // Esquema anterior por placeholders {{...}} dentro de content (se mantiene por compatibilidad).
                $content = $el['content'] ?? '{{customer_name}}';
                $isCustomerName = str_contains($content, '{{customer_name}}');
                $resolvedText = str_replace(
                    ['{{customer_name}}', '{{customer_first_name}}', '{{customer_last_name}}', '{{fecha}}', '{{numero_pedido}}', '{{id_producto}}'],
                    [$nombre, $firstName ?? '', $lastName ?? '', $fechaTexto ?? '', $numeroPedido ?? '', $idProducto ?? ''],
                    $content
                );
            }

            $el['is_customer_name'] = $isCustomerName;
            // `text_transform` (ver IProductPdfDesign.ts del editor,
            // PdfDesignHelper.applyTextTransform) es una propiedad del
            // elemento, no del dato dinámico — se aplica DESPUÉS de resolver
            // nombre/apellido/placeholders, igual que hace el front en su
            // propio preview, para que ambos lados cuenten/corten renglones
            // sobre el mismo texto final.
            $resolvedText = self::aplicarTextTransform($resolvedText, $el['text_transform'] ?? null);
            // Normalizado ANTES de cortar renglones y de contar caracteres para
            // las reglas por longitud, así el editor y el backend cuentan igual.
            $el['resolved_text'] = self::normalizarEspacios($resolvedText);

            $el['resolved_font_family'] = null;
            $el['resolved_font_files'] = [];

            $dynamicFontAttributeId = $el['dynamic_attribute_id'] ?? null;
            $attributeFont = $dynamicFontAttributeId && $attributeFonts ? $attributeFonts->get($dynamicFontAttributeId) : null;

            if ($attributeFont) {
                // Tipografía propia del valor de atributo que trae la variante
                // (ej. "Tipografía") — tiene prioridad sobre el font_id fijo
                // cuando el elemento pide una puntual con dynamic_attribute_id.
                // No hay un nombre de tipografía real acá (el atributo solo
                // trae la ruta del archivo) — se genera un nombre sintético,
                // solo se usa internamente para asociar el @font-face con el
                // texto, no tiene que matchear ningún catálogo.
                // El hash del archivo va en el nombre: en un PDF acumulable
                // conviven pedidos con DISTINTA fuente para el mismo atributo
                // (ej. Oswald y Sugar), y con un solo nombre "attr-font-17"
                // dompdf usaba la misma @font-face para todos.
                $el['resolved_font_family'] = 'attr-font-' . $dynamicFontAttributeId . '-' . substr(md5($attributeFont), 0, 8);
                $el['resolved_font_files'] = [public_path($attributeFont)];
            } elseif (!empty($el['font_id'])) {
                // Re-subir el archivo de una tipografía (TypographyController::
                // storeFiles()) AGREGA una fila nueva en typography_files, no
                // reemplaza la vieja — con 2+ archivos para la misma tipografía,
                // el `hasMany` sin orderBy() devuelve el MÁS VIEJO primero, y
                // como acá y en RENDER.blade.php solo se usa `[0]` (un solo
                // archivo por tipografía, no distingue variantes por peso),
                // quedaba pegado para siempre con el primer archivo subido
                // aunque el admin reemplazara la fuente por una nueva (reporte:
                // "no se me regenera correctamente la tipografia"). Se pide
                // ordenado por id descendente para que `[0]` sea siempre el
                // último archivo subido.
                $typography = Typography::with(['files' => fn($q) => $q->orderByDesc('id')])->find($el['font_id']);
                if ($typography) {
                    $el['resolved_font_family'] = $typography->name;
                    // Solo sirven archivos que existan en disco y que dompdf
                    // pueda cargar (RENDER.blade.php los declara como
                    // format('truetype'): woff/woff2/eot se descartan y el
                    // texto cae a Liberation Sans). Si el más nuevo es uno
                    // de esos (o su archivo no está en el servidor), se usa
                    // el siguiente válido en vez de perder la tipografía.
                    $el['resolved_font_files'] = $typography->files
                        ->filter(fn($file) => in_array(strtolower(pathinfo($file->file_path, PATHINFO_EXTENSION)), ['ttf', 'otf'], true))
                        ->map(fn($file) => public_path($file->file_path))
                        ->filter(fn($path) => is_file($path))
                        ->values()
                        ->all();

                    if (empty($el['resolved_font_files'])) {
                        Log::warning('[fonts] Tipografía sin archivo .ttf/.otf válido en disco', [
                            'font_id' => $el['font_id'],
                            'typography' => $typography->name,
                            'files' => $typography->files->pluck('file_path')->all(),
                        ]);
                    }
                }
            }

            // Fuentes con ascent/descent en 0 en `hhea` (ej. Gotham Medium):
            // ver corregirMetricasFuente(). Se reemplaza la ruta ANTES de que
            // la usen el @font-face del RENDER, la medición y el ratio de
            // interlineado, así los tres ven la misma fuente corregida.
            $el['resolved_font_files'] = array_map(
                fn($path) => self::corregirMetricasFuente($path),
                $el['resolved_font_files']
            );

            // Renglones sin escapar (los usa aplicarLayoutGroups para medir y
            // para rearmar el HTML sin min_lines) + el HTML final ya escapado.
            // $firstName se pasa por SEPARADO de $resolvedText (dividirEnRenglones
            // lo usa tal cual para armar el renglón 1, no lo recorta de
            // $resolvedText) — sin transformarlo acá iguales a como se
            // transformó $resolvedText, un texto en mayúsculas forzadas salía
            // con el renglón 1 en el case original del cliente y el resto ya
            // en mayúsculas (desprolijo, ver reporte: "esteban<br>CARRIZO").
            $firstNameTransformado = $isCustomerName
                ? self::aplicarTextTransform($firstName ?? '', $el['text_transform'] ?? null)
                : null;
            $el['resolved_lines'] = self::dividirEnRenglones(
                $el['resolved_text'],
                (int) ($el['max_lines'] ?? 3),
                (int) ($el['max_chars_per_line'] ?? 10),
                $firstNameTransformado,
                ($el['surname_new_line'] ?? true) !== false
            );
            $el['resolved_text_html'] = self::renglonesAHtml($el['resolved_lines'], (int) ($el['min_lines'] ?? 1));
            $el['resolved_font_size_px'] = self::resolverTamanoFuente($el);

            // dompdf calcula el line-height sin unidad en base a las métricas
            // VERTICALES de cada fuente (hhea: ascent+descent+lineGap / unitsPerEm),
            // no en base al font-size puro — confirmado con coordenadas reales:
            // el mismo "line_height: 2" da ~65% más de distancia entre renglones con
            // Oswald que con una fuente genérica, porque el hhea de Oswald vale 1.48x
            // su unitsPerEm (vs ~1.0x de una fuente "normal"). Sin esto, el mismo
            // número de line_height se ve distinto según qué tipografía se eligió.
            // Se corrige dividiendo por esa métrica, para que el número que carga el
            // admin se vea igual sin importar la fuente.
            // Sin tipografía propia el texto sale con la de respaldo (Liberation
            // Sans), así que la corrección se calcula con ESE archivo.
            $fontRatio = self::obtenerRatioMetricasFuente($el['resolved_font_files'][0] ?? public_path(self::FALLBACK_FONT_FILE));
            // line_height tal cual lo cargó el admin (ya con sus reglas): es el
            // que usa el layout para el alto del bloque (líneas × fs × lh).
            $el['resolved_line_height_design'] = self::resolverInterlineado($el);
            $el['resolved_line_height'] = $el['resolved_line_height_design'] / $fontRatio;
            $el['resolved_letter_spacing_px'] = self::resolverEspaciadoLetras($el);
            // Contorno de letra (PDF_CONTORNO_LETRA.md): solo cómo se pinta,
            // no toca tamaño de caja, renglones ni espaciado.
            $el['resolved_text_stroke'] = PdfTextStroke::resolver($el);
        }

        $customColorValue = null;
        if (in_array($type, ['background', 'text'], true) && $editable && $field === 'color' && $customColor) {
            $customColorValue = is_array($customColor) ? ($customColor[0] ?? null) : $customColor;
            if ($customColorValue) {
                $el['color'] = ['mode' => 'hex', 'value' => $customColorValue];
            }
        }

        // En la etiqueta, el color elegido por el cliente es su fondo; en el
        // texto es el de la letra, no toca el fondo.
        $el['resolved_fill'] = self::resolverFill($el, $type === 'background' ? $customColorValue : null);

        return $el;
    }

    /**
     * Mismo resolverElementoDesign() de siempre, pero para UN elemento de una
     * celda de diseño "acumulable" (ver AccumulatingPdfDesignService) — un
     * ítem ya guardado en el JSON del día, sin $productOrder en vivo detrás.
     * $firstName/$lastName son opcionales (no todos los ítems guardados los
     * tienen) — sin ellos, un elemento con dynamic_field "nombre" o "apellido"
     * (en vez de "nombre_apellido") queda vacío.
     */
    public static function resolverElementoParaItemAcumulado(array $el, string $nombre, ?string $customIcon = null, $customColor = null, ?string $firstName = null, ?string $lastName = null): array
    {
        return self::resolverElementoDesign($el, $nombre, $firstName, $lastName, $customColor, $customIcon);
    }

    /**
     * Resuelve TODOS los elementos de la celda de un diseño "acumulable" para
     * un ítem del día (nombre + ícono + color de ese pedido), aplicando
     * además `layout_groups` (anclaje ícono+texto) — a diferencia de resolver
     * cada elemento suelto con resolverElementoParaItemAcumulado(), que deja
     * las posiciones crudas tal cual se guardaron en el editor. Devuelve los
     * elementos ya reposicionados, listos para que
     * AccumulatingPdfDesignService::armarPagina() les sume el offset de
     * columna/fila y renombre los ids.
     */
    public static function resolverCeldaAcumulada(array $cellPage, string $nombre, ?string $customIcon = null, $customColor = null, ?string $firstName = null, ?string $lastName = null, array $attributeFonts = [], array $attributeColors = [], array $attributeIcons = []): array
    {
        $attributeFonts = collect($attributeFonts);
        $attributeColors = collect($attributeColors);
        $attributeIcons = collect($attributeIcons);
        $elements = array_map(
            fn($el) => self::resolverElementoDesign($el, $nombre, $firstName, $lastName, $customColor, $customIcon, $attributeIcons, $attributeFonts, null, null, null, $attributeColors),
            $cellPage['elements'] ?? []
        );

        self::ajustarPorIconoAusente($elements);
        self::ajustarTamanoIconoPorTexto($elements);

        $resolved = [
            'id' => $cellPage['id'] ?? null,
            'sheet' => $cellPage['sheet'] ?? ['width_cm' => 18.5, 'height_cm' => 29],
            'elements' => $elements,
        ];

        return self::aplicarLayoutGroups($resolved, $cellPage['layout_groups'] ?? [], 'accumulating', 0)['elements'];
    }

    /**
     * Si `color` trae `theme_id`+`theme_color_index` (PDF_TEMATICAS_EN_VIVO.md:
     * el admin eligió "el color N de la temática X" en vez de tipear un hex
     * fijo), pisa `value` con el hex que tenga ESA temática HOY en esa
     * posición — así editar la temática actualiza automáticamente cualquier
     * diseño que la use, sin tener que salir a buscarlos y reescribirlos
     * (mismo criterio que ya usa `dynamic_attribute_id` para ícono/tipografía
     * por atributo: una referencia que se resuelve en cada generación, nunca
     * un valor baked). Si la temática se borró o la posición ya no existe (se
     * achicó la paleta), se deja el `value` baked tal cual quedó guardado la
     * última vez — nunca un error, solo "se queda con lo de antes".
     */
    private static function resolverColorDeTematica(array $color): array
    {
        $temaId = $color['theme_id'] ?? null;
        $temaIndex = $color['theme_color_index'] ?? null;
        if (!$temaId || $temaIndex === null) {
            return $color;
        }

        $tema = PdfTheme::find($temaId);
        $hex = $tema->colors[$temaIndex] ?? null;
        if (!is_string($hex) || $hex === '') {
            return $color;
        }

        $color['mode'] = 'hex';
        $color['value'] = $hex;
        return $color;
    }

    /**
     * Fondo a dibujar (ver PDF_FONDO_ELEMENTOS.md): `fill`, o el formato viejo
     * de la etiqueta si no viene. Con imagen agrega resolved_image_path
     * (absoluto) y, en etiquetas con forma custom, resolved_clipped_image_path
     * (PNG ya recortado con el contorno, si se pudo armar).
     */
    private static function resolverFill(array $el, ?string $customColorValue): array
    {
        $fill = PdfDesignSanitizer::fillDelElemento($el);

        // `fill.color` es un objeto de color INDEPENDIENTE de `el['color']`
        // (front lo mirrorea, pero cada uno trae sus propios theme_id/
        // theme_color_index) — cuando hay `fill` explícito (el caso normal
        // hoy, ver PDF_FONDO_ELEMENTOS.md), fillDelElemento() usa ESTE color,
        // no el de `el['color']` ya resuelto más arriba, así que hace falta
        // resolverlo acá también.
        if (($fill['type'] ?? null) === 'color' && is_array($fill['color'] ?? null)) {
            $fill['color'] = self::resolverColorDeTematica($fill['color']);
        }

        // Igual que antes con `color`: el color del cliente pisa el fondo,
        // salvo que sea una imagen (la imagen tapaba el color).
        if ($customColorValue && $fill['type'] !== 'image') {
            $fill = ['type' => 'color', 'color' => ['mode' => 'hex', 'value' => $customColorValue]];
        }

        if ($fill['type'] !== 'image') {
            return $fill;
        }

        $imagePath = public_path($fill['image']);
        if (!is_file($imagePath)) {
            Log::warning('[PDF-FILL] imagen de fondo inexistente, el elemento queda sin fondo', ['el_id' => $el['id'] ?? null, 'image' => $fill['image']]);
            return ['type' => 'none'];
        }
        $fill['resolved_image_path'] = str_replace('\\', '/', $imagePath);

        if (($el['resolved_shape_type'] ?? null) === 'custom' && !empty($el['resolved_shape_outline_svg'])) {
            $clipped = PdfFillImage::recortarConContorno($imagePath, $el);
            $fill['resolved_clipped_image_path'] = $clipped ? str_replace('\\', '/', $clipped) : null;
        }

        return $fill;
    }

    /**
     * HTML final de un texto del editor: los renglones escapados (un nombre
     * con "<" o "&" no puede romper el PDF) unidos con <br>. Si min_lines
     * pide más renglones de los que salieron, rellena con renglones vacíos
     * (dentro de un layout_group se llama con 1: no se reserva espacio).
     */
    private static function renglonesAHtml(array $lineas, int $minLines = 1): string
    {
        $html = array_map(fn($linea) => htmlspecialchars($linea, ENT_QUOTES, 'UTF-8'), $lineas);
        while (count($html) < $minLines) {
            $html[] = '&nbsp;';
        }

        return implode('<br>', $html);
    }

    /**
     * Mismo comportamiento que PdfDesignHelper.applyTextTransform() del
     * editor (utils/PdfDesignHelper.ts): "none"/null deja el texto tal cual;
     * cualquier placeholder "{{...}}" que haya quedado sin resolver se
     * preserva literal (no se lo toca, para que se lo siga reconociendo);
     * "capitalize" pone en mayúscula la primera letra de cada palabra
     * (después de inicio de texto, espacio o guion) sobre el resto en
     * minúsculas.
     */
    private static function aplicarTextTransform(string $texto, ?string $transform): string
    {
        if (!$transform || $transform === 'none') {
            return $texto;
        }

        $partes = preg_split('/(\{\{[^}]*\}\})/u', $texto, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$texto];

        return implode('', array_map(function ($parte) use ($transform) {
            if (str_starts_with($parte, '{{')) {
                return $parte;
            }
            if ($transform === 'uppercase') {
                return mb_strtoupper($parte, 'UTF-8');
            }
            $minuscula = mb_strtolower($parte, 'UTF-8');
            if ($transform === 'lowercase') {
                return $minuscula;
            }
            return preg_replace_callback(
                '/(^|[\s\-])(\p{L})/u',
                fn($m) => $m[1] . mb_strtoupper($m[2], 'UTF-8'),
                $minuscula
            );
        }, $partes));
    }

    /**
     * Cualquier secuencia de espacios en blanco (incluidos \n y \t) pasa a un
     * solo espacio, y se recortan los extremos.
     */
    private static function normalizarEspacios(string $texto): string
    {
        return trim(preg_replace('/\s+/u', ' ', $texto) ?? $texto);
    }

    /**
     * Misma lógica de corte de renglones que formatName() (nombre/apellido
     * separado en 2 líneas si se pasa $firstName, o word-wrap agrupando
     * partículas de apellidos compuestos) pero sin forzar mayúsculas — el
     * editor nuevo permite mezclar estilos ("CIRO" + "Robertito").
     * Devuelve los renglones SIN escapar; nunca más de $maxLines — lo que no
     * entra en esa última línea se DESCARTA (no se muestra), no se lo pega
     * atrás sin límite de ancho.
     */
    private static function dividirEnRenglones(string $texto, int $maxLines, int $maxCharsPerLine, ?string $firstName, bool $surnameNewLine = true): array
    {
        $maxLines = max(1, $maxLines);
        $texto = self::normalizarEspacios($texto);

        // surname_new_line (ver PDF_APELLIDO_NUEVA_LINEA.md): desactivado,
        // el nombre completo se corta como cualquier otro texto ("Modo B",
        // el mismo cortarPorPalabras() de más abajo) — no se separa nombre
        // de apellido en renglones distintos.
        if ($surnameNewLine && $firstName !== null && $firstName !== '') {
            $firstNameTrim = self::normalizarEspacios($firstName);

            if (mb_strlen($texto, 'UTF-8') <= $maxCharsPerLine) {
                return [$texto];
            }

            $lastNamePart = trim(mb_substr($texto, mb_strlen($firstNameTrim, 'UTF-8'), null, 'UTF-8'));

            if ($lastNamePart !== '') {
                if ($maxLines === 1) {
                    return [$firstNameTrim . '…'];
                }

                // Ver PDF_NOMBRE_APELLIDO_RESPETA_RENGLONES.md: el apellido
                // arranca siempre en un renglón nuevo, pero no es intocable —
                // se corta con la misma regla ("Modo B") que cualquier otro
                // texto si no entra en un renglón, respetando max_chars_per_line
                // y max_lines en vez de salirse del ancho del elemento. El
                // nombre usa como mucho maxLines - 1 renglones para que
                // siempre quede al menos uno para el apellido.
                $renglonesNombre = self::cortarPorPalabras($firstNameTrim, $maxLines - 1, $maxCharsPerLine);
                $renglonesApellido = self::cortarPorPalabras($lastNamePart, $maxLines - count($renglonesNombre), $maxCharsPerLine);
                return array_merge($renglonesNombre, $renglonesApellido);
            }
        }

        return self::cortarPorPalabras($texto, $maxLines, $maxCharsPerLine);
    }

    /**
     * "Modo B": corta `$texto` palabra por palabra (nunca parte una palabra),
     * agrupando particulas de apellidos compuestos, sin pasar de $maxLines
     * renglones de hasta $maxCharsPerLine caracteres. En el último renglón
     * permitido se siguen agregando palabras mientras entren; lo que no
     * entra se descarta (no se muestra), en vez de amontonarse sin límite de
     * ancho.
     */
    private static function cortarPorPalabras(string $texto, int $maxLines, int $maxCharsPerLine): array
    {
        $words = explode(' ', $texto);
        $tokens = self::agruparParticulasApellido($words);

        $lines = [];
        $currentLine = '';

        foreach ($tokens as $token) {
            // Con el renglón todavía vacío se mide solo el token (antes se
            // medía " " + token: una primera palabra de maxCharsPerLine
            // caracteres o más dejaba un renglón vacío arriba).
            $candidate = $currentLine === '' ? $token : $currentLine . ' ' . $token;
            $excedeAncho = $currentLine !== '' && mb_strlen($candidate, 'UTF-8') > $maxCharsPerLine;

            if ($excedeAncho && count($lines) < $maxLines - 1) {
                // Todavía hay lugar para otro renglón: se corta acá.
                $lines[] = trim($currentLine);
                $currentLine = $token;
            } elseif ($excedeAncho) {
                // Ya estamos en el ÚLTIMO renglón permitido y no entra más —
                // se corta acá; este token y los que siguen se descartan (no
                // se muestran), en vez de amontonarse sin límite de ancho.
                break;
            } else {
                $currentLine = $candidate;
            }
        }
        if ($currentLine !== '') {
            $lines[] = trim($currentLine);
        }

        return $lines;
    }

    /**
     * Igual que groupCompoundSurnameParts() (Helpers.php) pero comparando las
     * partículas sin distinguir mayúsculas/minúsculas, preservando el texto
     * original tal cual fue tipeado.
     */
    private static function agruparParticulasApellido(array $words): array
    {
        $particles = ['DE', 'DEL', 'DE LA', 'DE LOS', 'DE LAS', 'DI', 'LA', 'LAS', 'LOS', 'EL', 'Y', 'VAN', 'VON', 'BIN', 'BTE'];
        $grouped = [];
        $i = 0;
        $total = count($words);

        while ($i < $total) {
            $matched = false;
            if ($i + 1 < $total) {
                $twoToken = mb_strtoupper($words[$i] . ' ' . $words[$i + 1], 'UTF-8');
                if (in_array($twoToken, $particles, true) && $i + 2 < $total) {
                    $grouped[] = $words[$i] . ' ' . $words[$i + 1] . ' ' . $words[$i + 2];
                    $i += 3;
                    $matched = true;
                }
            }

            if (!$matched) {
                if (in_array(mb_strtoupper($words[$i], 'UTF-8'), $particles, true) && $i + 1 < $total) {
                    $grouped[] = $words[$i] . ' ' . $words[$i + 1];
                    $i += 2;
                } else {
                    $grouped[] = $words[$i];
                    $i++;
                }
            }
        }

        return $grouped;
    }

    /**
     * Tamaño de fuente configurable según cantidad de caracteres: font_size_rules
     * es una lista de { max_chars, font_size_px } ya resuelta por el editor
     * (incluye la regla "para el resto" con max_chars null) — se usa la
     * primera regla cuyo max_chars sea mayor o igual a la longitud del texto.
     * `length_rules`/`length_rules_enabled` son solo el estado editable del
     * editor (sin el catch-all) y NO se usan acá: cuando el toggle está
     * prendido, el editor ya manda el resultado en font_size_rules; cuando
     * está apagado, no manda font_size_rules en absoluto. Si no hay
     * font_size_rules o ninguna matchea, se usa el font_size_px fijo.
     */
    private static function resolverTamanoFuente(array $el): ?int
    {
        $largo = mb_strlen($el['resolved_text'] ?? '', 'UTF-8');
        $reglas = $el['font_size_rules'] ?? null;

        if (!empty($reglas) && is_array($reglas)) {
            $reglasOrdenadas = $reglas;
            usort($reglasOrdenadas, function ($a, $b) {
                $maxA = $a['max_chars'] ?? PHP_INT_MAX;
                $maxB = $b['max_chars'] ?? PHP_INT_MAX;
                return $maxA <=> $maxB;
            });

            foreach ($reglasOrdenadas as $regla) {
                $maxChars = $regla['max_chars'] ?? null;
                if (($maxChars === null || $largo <= $maxChars) && isset($regla['font_size_px'])) {
                    return (int) $regla['font_size_px'];
                }
            }
        }

        return isset($el['font_size_px']) ? (int) $el['font_size_px'] : null;
    }

    /**
     * Reproduce EXACTO el cálculo que hace dompdf para la altura "natural" de
     * una fuente (vendor/dompdf/dompdf/lib/Cpdf.php::getFontHeight(), vía
     * Adapter/CPDF.php::get_font_height()):
     *
     *   (hhea.ascent - hhea.descent + hhea.lineGap) / unitsPerEm  ×  config('dompdf.options.font_height_ratio')
     *
     * El lineGap entra porque php-font-lib lo guarda como FontHeightOffset en
     * el .ufm y Cpdf::getFontHeight() lo suma (medido con Liberation Sans:
     * sin él, cada renglón salía ~3% más alto que en el navegador).
     *
     * dompdf aplica esto como factor sobre CUALQUIER line-height sin unidad
     * que se declare, así que el mismo número de line_height termina viéndose
     * distinto según la fuente — confirmado leyendo el .ufm.json cacheado de
     * Oswald (Ascender=1193, Descender=-289, igual al hhea real del archivo) y
     * reproduciendo la cuenta exacta contra coordenadas reales del PDF. Para
     * una fuente "normal" este factor ronda ~1 (ej. sans-serif genérica dio
     * ~0.99); para Oswald da ~1.63 (65% más interlineado con el mismo número).
     * Se cachea por archivo. Si no se puede leer, no corrige (1.0).
     */
    private static array $fontLineHeightRatioCache = [];

    /**
     * dompdf calcula la altura de cada renglón con Ascender − Descender del
     * .ufm, que php-font-lib saca de la tabla `hhea`. Algunas fuentes
     * (reporte: Gotham Medium, "el texto sale pegado uno arriba del otro")
     * traen hhea.ascent = hhea.descent = 0 → altura de renglón 0 → todos
     * los renglones se dibujan en el mismo lugar. El navegador del editor
     * usa las métricas de `OS/2` (win/typo), por eso ahí se ve bien.
     *
     * Si la fuente viene así, se genera UNA vez una copia con hhea.ascent /
     * hhea.descent tomados de OS/2 (winAscent/winDescent, como Chrome/Windows;
     * si no, typoAscender/typoDescender) y se devuelve esa ruta. Si la fuente
     * está bien (o no se puede leer), se devuelve la ruta original.
     */
    private static array $fuentesCorregidasCache = [];

    private static function corregirMetricasFuente(string $path): string
    {
        if (isset(self::$fuentesCorregidasCache[$path])) {
            return self::$fuentesCorregidasCache[$path];
        }
        self::$fuentesCorregidasCache[$path] = $path;

        try {
            if (!is_file($path)) {
                return $path;
            }

            $bin = file_get_contents($path);
            $sfnt = substr($bin, 0, 4);
            // TrueType (0x00010000 / "true") u OpenType-CFF ("OTTO"); woff,
            // colecciones (ttcf), etc. quedan como están.
            if (!in_array($sfnt, ["\x00\x01\x00\x00", 'true', 'OTTO'], true)) {
                return $path;
            }

            $numTables = unpack('n', substr($bin, 4, 2))[1];
            $tables = [];
            for ($i = 0; $i < $numTables; $i++) {
                $rec = substr($bin, 12 + $i * 16, 16);
                if (strlen($rec) < 16) {
                    return $path;
                }
                $r = unpack('a4tag/Nchecksum/Noffset/Nlength', $rec);
                $tables[$r['tag']] = $r['offset'];
            }
            if (!isset($tables['hhea'], $tables['OS/2'])) {
                return $path;
            }

            $int16 = fn(int $off) => unpack('n', substr($bin, $off, 2))[1] << 48 >> 48;
            $hheaAscent = $int16($tables['hhea'] + 4);
            $hheaDescent = $int16($tables['hhea'] + 6);
            if ($hheaAscent - $hheaDescent > 0) {
                return $path; // métricas sanas: no se toca
            }

            $os2 = $tables['OS/2'];
            $winAscent = unpack('n', substr($bin, $os2 + 74, 2))[1];
            $winDescent = unpack('n', substr($bin, $os2 + 76, 2))[1];
            $ascent = $winAscent;
            $descent = -$winDescent;
            if ($ascent - $descent <= 0) {
                $ascent = $int16($os2 + 68);  // typoAscender
                $descent = $int16($os2 + 70); // typoDescender
            }
            if ($ascent - $descent <= 0) {
                return $path;
            }

            $dir = storage_path('fonts_fixed');
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $fixedPath = $dir . DIRECTORY_SEPARATOR
                . md5($path . '|' . filemtime($path) . '|' . filesize($path))
                . '.' . strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: 'ttf');

            if (!is_file($fixedPath)) {
                $bin = substr_replace($bin, pack('n', $ascent & 0xFFFF), $tables['hhea'] + 4, 2);
                $bin = substr_replace($bin, pack('n', $descent & 0xFFFF), $tables['hhea'] + 6, 2);
                file_put_contents($fixedPath, $bin);
                Log::info('[fonts] Fuente con hhea ascent/descent en 0: se usa copia corregida', [
                    'original' => $path,
                    'fixed' => $fixedPath,
                    'ascent' => $ascent,
                    'descent' => $descent,
                ]);
            }

            return self::$fuentesCorregidasCache[$path] = $fixedPath;
        } catch (\Throwable $e) {
            Log::warning('[fonts] No se pudo revisar/corregir métricas de la fuente', ['path' => $path, 'error' => $e->getMessage()]);
            return $path;
        }
    }

    public static function obtenerRatioMetricasFuente(?string $fontFilePath): float
    {
        if (!$fontFilePath || !file_exists($fontFilePath)) {
            return 1.0;
        }
        if (isset(self::$fontLineHeightRatioCache[$fontFilePath])) {
            return self::$fontLineHeightRatioCache[$fontFilePath];
        }

        $ratio = 1.0;
        try {
            $font = \FontLib\Font::load($fontFilePath);
            $font->parse();
            $unitsPerEm = (float) $font->getData('head', 'unitsPerEm');
            $ascent = (float) $font->getData('hhea', 'ascent');
            $descent = (float) $font->getData('hhea', 'descent');
            $lineGap = (float) ($font->getData('hhea', 'lineGap') ?? 0);
            $fontHeightRatioConfig = (float) config('dompdf.options.font_height_ratio', 1.1);

            if ($unitsPerEm > 0) {
                $ratio = (($ascent - $descent + $lineGap) / $unitsPerEm) * $fontHeightRatioConfig;
            }
        } catch (\Throwable $e) {
            $ratio = 1.0;
        }

        // Protección: si el archivo trae métricas rotas/fuera de rango
        // razonable, no corrige de más (ni divide por algo irrisorio).
        if ($ratio <= 0.1 || $ratio > 3) {
            $ratio = 1.0;
        }

        return self::$fontLineHeightRatioCache[$fontFilePath] = $ratio;
    }

    /**
     * Interlineado según la cantidad de caracteres del texto resuelto — mismo
     * esquema que resolverTamanoFuente() pero para line_height. Si no hay
     * reglas configuradas (o ninguna matchea), usa el line_height fijo del
     * elemento (o 1.15 si tampoco hay).
     */
    private static function resolverInterlineado(array $el): float
    {
        $largo = mb_strlen($el['resolved_text'] ?? '', 'UTF-8');
        $reglas = $el['line_height_rules'] ?? null;

        if (!empty($reglas) && is_array($reglas)) {
            $reglasOrdenadas = $reglas;
            usort($reglasOrdenadas, function ($a, $b) {
                $maxA = $a['max_chars'] ?? PHP_INT_MAX;
                $maxB = $b['max_chars'] ?? PHP_INT_MAX;
                return $maxA <=> $maxB;
            });

            foreach ($reglasOrdenadas as $regla) {
                $maxChars = $regla['max_chars'] ?? null;
                if (($maxChars === null || $largo <= $maxChars) && isset($regla['line_height'])) {
                    return (float) $regla['line_height'];
                }
            }
        }

        return isset($el['line_height']) ? (float) $el['line_height'] : 1.15;
    }

    /**
     * Espaciado entre letras según la cantidad de caracteres del texto
     * resuelto — mismo esquema que resolverInterlineado()/resolverTamanoFuente().
     * Si no hay reglas configuradas (o ninguna matchea), usa el
     * letter_spacing_px fijo del elemento (o 0 si tampoco hay).
     */
    private static function resolverEspaciadoLetras(array $el): float
    {
        $largo = mb_strlen($el['resolved_text'] ?? '', 'UTF-8');
        $reglas = $el['letter_spacing_rules'] ?? null;

        if (!empty($reglas) && is_array($reglas)) {
            $reglasOrdenadas = $reglas;
            usort($reglasOrdenadas, function ($a, $b) {
                $maxA = $a['max_chars'] ?? PHP_INT_MAX;
                $maxB = $b['max_chars'] ?? PHP_INT_MAX;
                return $maxA <=> $maxB;
            });

            foreach ($reglasOrdenadas as $regla) {
                $maxChars = $regla['max_chars'] ?? null;
                if (($maxChars === null || $largo <= $maxChars) && isset($regla['letter_spacing_px'])) {
                    return (float) $regla['letter_spacing_px'];
                }
            }
        }

        return isset($el['letter_spacing_px']) ? (float) $el['letter_spacing_px'] : 0.0;
    }

    /**
     * Escala de dibujo del ícono (`icon_scale_pct`, ver
     * PDF_ESCALA_ICONO_Y_COLOR_DE_LA_COMPRA.md) según la cantidad de
     * caracteres del TEXTO agrupado con él — mismo esquema que
     * resolverTamanoFuente()/resolverInterlineado(), pero el largo no sale
     * del propio elemento (un ícono no tiene texto) sino que lo pasa
     * ajustarTamanoIconoPorTexto() ya calculado del texto del grupo.
     * null = sin `icon_size_rules` configuradas o ninguna matchea (el ícono
     * se queda con su `icon_scale_pct` fijo de siempre).
     */
    private static function resolverEscalaIcono(array $el, int $largoTextoAgrupado): ?float
    {
        $reglas = $el['icon_size_rules'] ?? null;
        if (empty($reglas) || !is_array($reglas)) {
            return null;
        }

        $reglasOrdenadas = $reglas;
        usort($reglasOrdenadas, function ($a, $b) {
            $maxA = $a['max_chars'] ?? PHP_INT_MAX;
            $maxB = $b['max_chars'] ?? PHP_INT_MAX;
            return $maxA <=> $maxB;
        });

        foreach ($reglasOrdenadas as $regla) {
            $maxChars = $regla['max_chars'] ?? null;
            if (($maxChars === null || $largoTextoAgrupado <= $maxChars) && isset($regla['icon_scale_pct'])) {
                return (float) $regla['icon_scale_pct'];
            }
        }

        return null;
    }

    /**
     * Un ícono agrupado (mismo `group_id`) con un texto puede traer
     * `icon_size_rules`: si las trae, su `icon_scale_pct` de dibujo pasa a
     * depender de la cantidad de caracteres del texto del grupo — igual que
     * el tamaño de fuente del propio texto ya depende de su longitud
     * (`font_size_rules`). Pedido del admin: en la etiqueta de "banda 1
     * unidad" (nombre + ícono en la misma etiqueta), si el nombre es largo
     * el ícono tiene que achicarse para no pisarlo.
     *
     * Un ícono SIN `group_id`, o agrupado solo con otro ícono/fondo (sin
     * ningún texto en ese mismo grupo), no se toca: sigue con su
     * `icon_scale_pct` fijo de siempre. Si hay más de un texto en el mismo
     * grupo (no debería pasar en un uso normal), se usa el primero que
     * aparece en la lista de elementos.
     */
    private static function ajustarTamanoIconoPorTexto(array &$elements): void
    {
        $largoTextoPorGrupo = [];
        foreach ($elements as $el) {
            $groupId = $el['group_id'] ?? null;
            if ($groupId === null || ($el['type'] ?? null) !== 'text' || isset($largoTextoPorGrupo[$groupId])) {
                continue;
            }
            $largoTextoPorGrupo[$groupId] = mb_strlen($el['resolved_text'] ?? '', 'UTF-8');
        }

        if (empty($largoTextoPorGrupo)) {
            return;
        }

        foreach ($elements as &$el) {
            $groupId = $el['group_id'] ?? null;
            if (($el['type'] ?? null) !== 'icon' || $groupId === null || !isset($largoTextoPorGrupo[$groupId])) {
                continue;
            }
            $escala = self::resolverEscalaIcono($el, $largoTextoPorGrupo[$groupId]);
            if ($escala !== null) {
                $el['resolved_icon_scale_pct'] = $escala;
            }
        }
        unset($el);
    }

    /**
     * 🔠 Devuelve el tamaño de fuente según la cantidad de caracteres y la variación.
     */
    private static function getFontSize(string $name, string $typography = ''): string
    {
        $cantCharsName = mb_strlen($name, 'UTF-8');

        if (strtoupper($typography) === 'BOLD') {
            $fontSize = '78px';
            if ($cantCharsName > 5) $fontSize = '70px';
            if ($cantCharsName > 6) $fontSize = '46px';
            if ($cantCharsName > 9) $fontSize = '36px';
            if ($cantCharsName > 11) $fontSize = '32px';
        } else {
            $fontSize = '90px';
            if ($cantCharsName > 5) $fontSize = '82px';
            if ($cantCharsName > 6) $fontSize = '68px';
            if ($cantCharsName > 9) $fontSize = '52px';
            if ($cantCharsName > 11) $fontSize = '46px';
        }

        return $fontSize;
    }

    /**
     * 🧹 Limpia un nombre para uso en rutas de archivos.
     * Remueve acentos, caracteres especiales y espacios múltiples.
     */
    public static function limpiarNombreArchivo(string $nombre): string
    {
        // Tabla de reemplazo de caracteres acentuados
        $acentos = [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
            'Ä' => 'A', 'Ë' => 'E', 'Ï' => 'I', 'Ö' => 'O', 'Ü' => 'U',
            'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
            'Â' => 'A', 'Ê' => 'E', 'Î' => 'I', 'Ô' => 'O', 'Û' => 'U',
            'â' => 'a', 'ê' => 'e', 'î' => 'i', 'ô' => 'o', 'û' => 'u',
            'Ñ' => 'N', 'ñ' => 'n', 'Ç' => 'C', 'ç' => 'c'
        ];

        // Reemplazar acentos
        $limpio = strtr($nombre, $acentos);

        // Remover caracteres especiales excepto letras, números, espacios y guiones
        $limpio = preg_replace('/[^A-Za-z0-9\s\-]/', '', $limpio);

        // Reemplazar espacios múltiples por uno solo
        $limpio = preg_replace('/\s+/', ' ', $limpio);

        // Trim espacios al inicio y final
        $limpio = trim($limpio);

        return $limpio;
    }
}
