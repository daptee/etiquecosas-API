<?php

namespace App\Services;

use App\Models\ProductPdfDesign;
use App\Models\SaleProduct;
use App\Services\ProductPdfResolverService;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;

class PdfDirectoryService
{
    /**
     * Obtiene todas las carpetas de PDFs organizadas por fecha
     * Filtra por usuario diseñador si es necesario
     */
    public static function getCarpetasPdf($userId = null, $profileId = null, $startDate = null, $endDate = null, $page = 1, $perPage = 15, $search = null)
    {
        $search = is_string($search) ? trim($search) : null;

        $basePath = storage_path('app/pdf/planchas');

        if (!is_dir($basePath)) {
            return [
                'data' => [],
                'total' => 0,
                'current_page' => $page,
                'per_page' => $perPage,
                'last_page' => 1
            ];
        }

        // Obtener todas las carpetas de fechas
        $carpetas = File::directories($basePath);

        $carpetasConInfo = [];

        foreach ($carpetas as $carpeta) {
            $nombreCarpeta = basename($carpeta);

            // Validar formato de fecha d-m-Y
            if (!preg_match('/^\d{2}-\d{2}-\d{4}$/', $nombreCarpeta)) {
                continue;
            }

            try {
                $fecha = Carbon::createFromFormat('d-m-Y', $nombreCarpeta);
            } catch (\Exception $e) {
                continue;
            }

            // Filtrar por rango de fechas si se especifica
            if ($startDate && $fecha->lt(Carbon::parse($startDate))) {
                continue;
            }
            if ($endDate && $fecha->gt(Carbon::parse($endDate))) {
                continue;
            }

            // Obtener PDFs de la carpeta
            $pdfs = File::files($carpeta);
            $pdfFiles = array_filter($pdfs, function($file) {
                return $file->getExtension() === 'pdf';
            });

            // Si es diseñador, filtrar solo PDFs de pedidos asignados
            if ($profileId == 2) { // Asumiendo que profile_id 2 es diseñador
                $pdfFiles = self::filtrarPdfsPorUsuario($pdfFiles, $userId);
            }

            // PDFs de la subcarpeta "prueba" (previews de la pantalla de
            // diseños, ver getPdfsDeUnaFecha()). File::files() no es
            // recursivo: sin esto, un día con SOLO pruebas (ninguna venta
            // real, lo normal en dev) no aparecía en el listado.
            $pdfPruebaFiles = [];
            if (is_dir("{$carpeta}/prueba")) {
                $pdfPruebaFiles = array_filter(File::files("{$carpeta}/prueba"), function ($file) {
                    return $file->getExtension() === 'pdf';
                });
            }

            // Filtro por nombre de PDF: solo carpetas con al menos una coincidencia
            if ($search !== null && $search !== '') {
                $filtroNombre = function ($file) use ($search) {
                    return self::nombreCoincide($file->getFilename(), $search);
                };
                $pdfFiles = array_filter($pdfFiles, $filtroNombre);
                $pdfPruebaFiles = array_filter($pdfPruebaFiles, $filtroNombre);
            }

            // Si después del filtro no hay PDFs, no incluir la carpeta
            if (empty($pdfFiles) && empty($pdfPruebaFiles)) {
                continue;
            }

            $carpetasConInfo[] = [
                'fecha' => $nombreCarpeta,
                'fecha_ordenable' => $fecha->format('Y-m-d'),
                'total_pdfs' => count($pdfFiles),
                'total_pdfs_prueba' => count($pdfPruebaFiles),
                'ruta' => $carpeta
            ];
        }

        // Ordenar por fecha más reciente primero
        usort($carpetasConInfo, function($a, $b) {
            return strcmp($b['fecha_ordenable'], $a['fecha_ordenable']);
        });

        // Implementar paginación manual
        $total = count($carpetasConInfo);
        $lastPage = ceil($total / $perPage);
        $offset = ($page - 1) * $perPage;
        $carpetasPaginadas = array_slice($carpetasConInfo, $offset, $perPage);

        return [
            'data' => $carpetasPaginadas,
            'total' => $total,
            'current_page' => $page,
            'per_page' => $perPage,
            'last_page' => $lastPage
        ];
    }

    /**
     * Filtra PDFs según los pedidos asignados a un usuario diseñador
     */
    private static function filtrarPdfsPorUsuario($pdfFiles, $userId)
    {
        // Obtener todos los pedidos asignados al usuario
        $pedidosAsignados = DB::table('sales')
            ->where('user_id', $userId)
            ->pluck('id')
            ->toArray();

        if (empty($pedidosAsignados)) {
            return [];
        }

        // Filtrar PDFs que contengan el ID de venta asignado
        $pdfsFiltrados = array_filter($pdfFiles, function($file) use ($pedidosAsignados) {
            $nombre = $file->getFilename();

            // El nombre del archivo empieza con el ID de venta: {ventaId}-...
            foreach ($pedidosAsignados as $ventaId) {
                if (str_starts_with($nombre, $ventaId . '-')) {
                    return true;
                }
            }
            return false;
        });

        return array_values($pdfsFiltrados);
    }

    /**
     * Coincidencia parcial y case-insensitive de un nombre de PDF con el texto buscado
     */
    private static function nombreCoincide(string $nombre, string $search): bool
    {
        return mb_stripos($nombre, $search) !== false;
    }

    /**
     * Obtiene todos los PDFs de una fecha específica
     * Incluye PDFs de pedidos y de cintas (coser/planchar x24/x48)
     */
    public static function getPdfsDeUnaFecha($fecha, $userId = null, $profileId = null, $search = null)
    {
        $search = is_string($search) ? trim($search) : null;

        $carpetaPlanchas = storage_path("app/pdf/planchas/{$fecha}");
        $carpetaCintasCoser = storage_path("app/pdf/Cintas - Coser");
        $carpetaCintasPlanchar = storage_path("app/pdf/Cintas - Planchar");
        $carpetaBandas = storage_path("app/pdf/Bandas");
        $carpetaSellos = storage_path("app/pdf/Sellos");

        $resultado = [
            'fecha' => $fecha,
            'pdfs_pedidos' => [],
            'pdfs_prueba' => [],
            'extras' => []
        ];

        // Obtener PDFs de pedidos
        if (is_dir($carpetaPlanchas)) {
            $pdfs = File::files($carpetaPlanchas);
            $pdfFiles = array_filter($pdfs, function($file) {
                return $file->getExtension() === 'pdf';
            });

            // Filtrar por usuario si es diseñador
            if ($profileId == 2) {
                $pdfFiles = self::filtrarPdfsPorUsuario($pdfFiles, $userId);
            }

            foreach ($pdfFiles as $pdf) {
                $resultado['pdfs_pedidos'][] = [
                    'nombre' => $pdf->getFilename(),
                    'ruta' => $pdf->getPathname(),
                    'tamanio' => $pdf->getSize(),
                    'fecha_modificacion' => date('Y-m-d H:i:s', $pdf->getMTime()),
                    'design_id' => self::resolveDesignIdFromFilename($pdf->getFilename()),
                ];
            }
        }

        // PDFs "prueba": descargas de prueba hechas desde la pantalla de
        // diseños (ver EtiquetaService::generarEtiquetasDesdePaginas(),
        // parámetro $esPrueba), no pedidos reales — no llevan un ventaId de
        // una venta real, así que no se filtran por usuario/diseñador.
        $carpetaPrueba = "{$carpetaPlanchas}/prueba";
        if (is_dir($carpetaPrueba)) {
            $pdfsPrueba = File::files($carpetaPrueba);
            $pdfPruebaFiles = array_filter($pdfsPrueba, function($file) {
                return $file->getExtension() === 'pdf';
            });

            foreach ($pdfPruebaFiles as $pdf) {
                $resultado['pdfs_prueba'][] = [
                    'nombre' => $pdf->getFilename(),
                    'ruta' => $pdf->getPathname(),
                    'tamanio' => $pdf->getSize(),
                    'fecha_modificacion' => date('Y-m-d H:i:s', $pdf->getMTime()),
                    'design_id' => self::resolveDesignIdFromFilename($pdf->getFilename()),
                ];
            }
        }

        // Obtener PDFs de cintas coser
        if (is_dir($carpetaCintasCoser)) {
            $cintaCoserX24 = "{$carpetaCintasCoser}/{$fecha}-coser-x24.pdf";
            $cintaCoserX48 = "{$carpetaCintasCoser}/{$fecha}-coser-x48.pdf";

            if (file_exists($cintaCoserX24)) {
                $resultado['extras'][] = [
                    'nombre' => basename($cintaCoserX24),
                    'ruta' => $cintaCoserX24,
                    'tamanio' => filesize($cintaCoserX24),
                    'fecha_modificacion' => date('Y-m-d H:i:s', filemtime($cintaCoserX24))
                ];
            }

            if (file_exists($cintaCoserX48)) {
                $resultado['extras'][] = [
                    'nombre' => basename($cintaCoserX48),
                    'ruta' => $cintaCoserX48,
                    'tamanio' => filesize($cintaCoserX48),
                    'fecha_modificacion' => date('Y-m-d H:i:s', filemtime($cintaCoserX48))
                ];
            }
        }

        // Obtener PDFs de cintas planchar
        if (is_dir($carpetaCintasPlanchar)) {
            $cintaPlancharX24 = "{$carpetaCintasPlanchar}/{$fecha}-planchar-x24.pdf";
            $cintaPlancharX48 = "{$carpetaCintasPlanchar}/{$fecha}-planchar-x48.pdf";

            if (file_exists($cintaPlancharX24)) {
                $resultado['extras'][] = [
                    'nombre' => basename($cintaPlancharX24),
                    'ruta' => $cintaPlancharX24,
                    'tamanio' => filesize($cintaPlancharX24),
                    'fecha_modificacion' => date('Y-m-d H:i:s', filemtime($cintaPlancharX24))
                ];
            }

            if (file_exists($cintaPlancharX48)) {
                $resultado['extras'][] = [
                    'nombre' => basename($cintaPlancharX48),
                    'ruta' => $cintaPlancharX48,
                    'tamanio' => filesize($cintaPlancharX48),
                    'fecha_modificacion' => date('Y-m-d H:i:s', filemtime($cintaPlancharX48))
                ];
            }
        }

        // Obtener PDF de bandas
        if (is_dir($carpetaBandas)) {
            $bandasPdf = "{$carpetaBandas}/{$fecha}-bandas.pdf";

            if (file_exists($bandasPdf)) {
                $resultado['extras'][] = [
                    'nombre' => basename($bandasPdf),
                    'ruta' => $bandasPdf,
                    'tamanio' => filesize($bandasPdf),
                    'fecha_modificacion' => date('Y-m-d H:i:s', filemtime($bandasPdf))
                ];
            }
        }

        // Obtener PDF de sellos
        if (is_dir($carpetaSellos)) {
            $sellosPdf = "{$carpetaSellos}/{$fecha}-sellos.pdf";

            if (file_exists($sellosPdf)) {
                $resultado['extras'][] = [
                    'nombre' => basename($sellosPdf),
                    'ruta' => $sellosPdf,
                    'tamanio' => filesize($sellosPdf),
                    'fecha_modificacion' => date('Y-m-d H:i:s', filemtime($sellosPdf))
                ];
            }
        }

        // PDFs de diseños "acumulables" (ver AccumulatingPdfDesignService):
        // a diferencia de cintas/bandas/sellos (una carpeta fija por tipo),
        // acá puede haber uno por cada diseño marcado fill_mode=accumulating
        // — se recorren todos, uno por carpeta storage/app/pdf/disenos-
        // acumulables/{design_id}/. `nombre` es virtual ("{design_id}-
        // {fecha}.pdf", no el nombre real en disco) para que getRutaPdf()
        // sepa de qué diseño/carpeta es sin tener que volver a escanear todos.
        $carpetaAcumulables = storage_path('app/pdf/disenos-acumulables');
        if (is_dir($carpetaAcumulables)) {
            // try/catch defensivo: si todavía no se aplicó
            // alter_product_pdf_designs_add_accumulation.sql en este entorno,
            // la columna no existe — que no tumbe el resto del listado.
            try {
                $designsAcumulables = ProductPdfDesign::where('fill_mode', 'accumulating')->get(['id', 'name']);
            } catch (\Throwable $e) {
                $designsAcumulables = [];
            }

            foreach ($designsAcumulables as $design) {
                $pdfPath = "{$carpetaAcumulables}/{$design->id}/{$fecha}.pdf";

                if (file_exists($pdfPath)) {
                    $resultado['extras'][] = [
                        'nombre' => "{$design->id}-{$fecha}.pdf",
                        'ruta' => $pdfPath,
                        'tamanio' => filesize($pdfPath),
                        'fecha_modificacion' => date('Y-m-d H:i:s', filemtime($pdfPath)),
                        'design_id' => $design->id,
                        'design_name' => $design->name,
                    ];
                }
            }
        }

        // Filtro por nombre de PDF (pedidos y extras; en acumulables también
        // matchea por nombre del diseño)
        if ($search !== null && $search !== '') {
            $filtro = function ($pdf) use ($search) {
                return self::nombreCoincide($pdf['nombre'], $search)
                    || (isset($pdf['design_name']) && self::nombreCoincide((string) $pdf['design_name'], $search));
            };

            $resultado['pdfs_pedidos'] = array_values(array_filter($resultado['pdfs_pedidos'], $filtro));
            $resultado['pdfs_prueba'] = array_values(array_filter($resultado['pdfs_prueba'], $filtro));
            $resultado['extras'] = array_values(array_filter($resultado['extras'], $filtro));
        }

        return $resultado;
    }

    /**
     * Obtiene la ruta completa de un PDF específico
     */
    public static function getRutaPdf($fecha, $nombrePdf)
    {
        // Buscar en carpeta de planchas
        $rutaPlanchas = storage_path("app/pdf/planchas/{$fecha}/{$nombrePdf}");
        if (file_exists($rutaPlanchas)) {
            return $rutaPlanchas;
        }

        // Buscar en la subcarpeta "prueba" (descargas de prueba desde la
        // pantalla de diseños, ver getPdfsDeUnaFecha())
        $rutaPrueba = storage_path("app/pdf/planchas/{$fecha}/prueba/{$nombrePdf}");
        if (file_exists($rutaPrueba)) {
            return $rutaPrueba;
        }

        // Buscar en cintas coser
        $rutaCintasCoser = storage_path("app/pdf/Cintas - Coser/{$nombrePdf}");
        if (file_exists($rutaCintasCoser)) {
            return $rutaCintasCoser;
        }

        // Buscar en cintas planchar
        $rutaCintasPlanchar = storage_path("app/pdf/Cintas - Planchar/{$nombrePdf}");
        if (file_exists($rutaCintasPlanchar)) {
            return $rutaCintasPlanchar;
        }

        // Buscar en bandas
        $rutaBandas = storage_path("app/pdf/Bandas/{$nombrePdf}");
        if (file_exists($rutaBandas)) {
            return $rutaBandas;
        }

        // Buscar en sellos
        $rutaSellos = storage_path("app/pdf/Sellos/{$nombrePdf}");
        if (file_exists($rutaSellos)) {
            return $rutaSellos;
        }

        // Buscar en diseños acumulables: $nombrePdf acá es el virtual
        // "{design_id}-{fecha}.pdf" que arma getPdfsDeUnaFecha() (el archivo
        // real en disco es solo "{fecha}.pdf", dentro de la carpeta de ESE
        // diseño — no hay forma de ubicarlo sin el id).
        if (preg_match('/^(\d+)-(\d{2}-\d{2}-\d{4}\.pdf)$/', $nombrePdf, $m)) {
            $rutaAcumulable = storage_path("app/pdf/disenos-acumulables/{$m[1]}/{$m[2]}");
            if (file_exists($rutaAcumulable)) {
                return $rutaAcumulable;
            }
        }

        return null;
    }

    /**
     * `product_pdf_designs.id` del diseño del editor vinculado al producto+
     * variante que generó este PDF — null si fue generado por el sistema
     * legacy (sin diseño) o si no se pudo determinar. El nombre del archivo
     * siempre arranca "{ventaId}-{salesProductId}-..." (ver
     * EtiquetaService::generarEtiquetas()/generarEtiquetasDesdeDesign()) —
     * de ahí se saca la línea de venta (`sales_products`) y, con su
     * producto+variante, se repite la MISMA búsqueda que usa
     * ProductPdfResolverService::resolveAndGenerate() al generar un PDF real.
     * Es "mejor esfuerzo": el diseño vinculado puede haber cambiado desde
     * que este PDF puntual se generó (no se guarda esa foto histórica en
     * ningún lado) — alcanza para el botón "editar" del módulo de
     * directorios, que lleva al diseño que HOY correspondería a ese pedido.
     */
    private static function resolveDesignIdFromFilename(string $nombre): ?int
    {
        if (!preg_match('/^\d+-(\d+)-/', $nombre, $m)) {
            return null;
        }

        $salesProductId = (int) $m[1];
        $productOrder = SaleProduct::find($salesProductId);
        if (!$productOrder) {
            return null;
        }

        return ProductPdfResolverService::findLinkedDesignId($productOrder->product_id, $productOrder->variant_id);
    }
}