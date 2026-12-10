<?php

namespace App\Console\Commands;

use App\Models\ProductPdfDesign;
use App\Services\PdfDesignImportService;
use Illuminate\Console\Command;

/**
 * Reconstruye `data.pages[].grids[]` de un diseño a partir de las posiciones
 * REALES de `page.elements` (ground truth: eso es lo único que lee
 * EtiquetaService al generar el PDF, `grids` es pura metadata del editor —
 * ver PdfDesignSanitizer, nunca se usa al renderizar). Para el caso
 * reportado (diseño 144, "100 etiquetas SUPER MINI para lápices y
 * marcadores - Maíz, celeste, azul marino"): quedó con 5 definiciones de
 * grilla superpuestas/duplicadas (seguramente de ediciones manuales previas
 * con "Generar grilla" en el editor), dos de ellas con los 18 `members`
 * apuntando a ids que ya no existen (`null` en vez de {id, sig}) — el editor
 * no puede reconocer la grilla al seleccionar toda la hoja, aunque el PDF
 * generado esté perfecto.
 *
 * Agrupa los elementos `type: background` por tamaño (ancho×alto
 * redondeado), toma el grupo más grande (la celda repetida real, no un
 * elemento suelto), le empareja a cada fondo los demás elementos de ESA
 * celda (cualquier elemento cuyo centro caiga dentro de la caja del fondo,
 * con un margen chico) y arma los mismos `cellRecords` que arma
 * PdfDesignImportService::import() al parsear un PDF — así reutiliza
 * EXACTAMENTE el mismo detectGrids() ya probado, en vez de reinventar el
 * agrupamiento en cols/rows/gap.
 *
 * Por defecto solo muestra lo que haría. Con --apply lo escribe.
 */
class RebuildPdfDesignGrid extends Command
{
    protected $signature = 'pdf-designs:reconstruir-grilla {design : ID del product_pdf_designs a reconstruir} {--apply : Escribir los cambios (sin esto solo muestra qué haría)}';
    protected $description = 'Reconstruye data.pages[].grids[] de un diseño a partir de las posiciones reales de sus elementos (para diseños con grids roto/fragmentado, ej. el 144)';

    private const TOLERANCIA_CM = 0.05;

    public function handle(): int
    {
        $design = ProductPdfDesign::find((int) $this->argument('design'));
        if (!$design) {
            $this->error('Diseño no encontrado.');
            return self::FAILURE;
        }

        $data = $design->data;
        if (empty($data['pages']) || !is_array($data['pages'])) {
            $this->error('El diseño no tiene páginas.');
            return self::FAILURE;
        }

        $huboCambios = false;

        foreach ($data['pages'] as $pageIdx => $page) {
            $elements = $page['elements'] ?? [];
            if (!is_array($elements) || !$elements) {
                continue;
            }

            $backgrounds = array_values(array_filter(
                $elements,
                fn($el) => is_array($el) && ($el['type'] ?? null) === 'background'
            ));

            $cellRecords = count($backgrounds) >= 2
                ? $this->cellRecordsDesdeFondos($elements, $backgrounds)
                : $this->cellRecordsSinFondo($elements);

            if (!$cellRecords) {
                continue;
            }

            $gridsNuevo = PdfDesignImportService::detectGrids($cellRecords);
            $gridsViejo = $page['grids'] ?? [];

            $this->line("Página {$pageIdx}: " . count($gridsViejo) . ' grilla(s) actual(es) -> ' . count($gridsNuevo) . ' nueva(s)');
            foreach ($gridsViejo as $g) {
                $this->line("  - antes: cols={$g['cols']} rows={$g['rows']} gap_x={$g['gap_x_cm']} gap_y={$g['gap_y_cm']}");
            }
            foreach ($gridsNuevo as $g) {
                $this->line("  - despues: cols={$g['cols']} rows={$g['rows']} gap_x={$g['gap_x_cm']} gap_y={$g['gap_y_cm']}");
            }

            if (!$gridsNuevo) {
                $this->warn('  No se detectó ninguna grilla nueva — no se toca esta página.');
                continue;
            }

            $data['pages'][$pageIdx]['grids'] = $gridsNuevo;
            $huboCambios = true;
        }

        if (!$huboCambios) {
            $this->info('Nada para reconstruir.');
            return self::SUCCESS;
        }

        if (!$this->option('apply')) {
            $this->warn('Simulación: no se escribió nada. Correr con --apply para guardar.');
            return self::SUCCESS;
        }

        $design->update(['data' => $data]);
        $this->info("Diseño {$design->id} actualizado.");

        return self::SUCCESS;
    }

    /**
     * Caso normal: hay un fondo (rectángulo de color) repetido por celda. Se
     * agrupan los fondos por tamaño, se toma el grupo más numeroso (la celda
     * repetida real) y a cada fondo se le empareja cualquier otro elemento
     * (texto, ícono) cuyo CENTRO caiga dentro de su caja.
     */
    private function cellRecordsDesdeFondos(array $elements, array $backgrounds): array
    {
        $grupos = [];
        foreach ($backgrounds as $bg) {
            $clave = round((float) $bg['width_cm'], 2) . 'x' . round((float) $bg['height_cm'], 2);
            $grupos[$clave][] = $bg;
        }
        uasort($grupos, fn($a, $b) => count($b) <=> count($a));
        $grupoElegido = reset($grupos);
        $claveElegida = key($grupos);

        if (count($grupoElegido) < 2) {
            return [];
        }

        $otros = array_values(array_filter(
            $elements,
            fn($el) => is_array($el) && ($el['type'] ?? null) !== 'background'
        ));
        $reclamados = [];
        $cellRecords = [];

        foreach ($grupoElegido as $bg) {
            $x0 = (float) $bg['x_cm'] - self::TOLERANCIA_CM;
            $y0 = (float) $bg['y_cm'] - self::TOLERANCIA_CM;
            $x1 = (float) $bg['x_cm'] + (float) $bg['width_cm'] + self::TOLERANCIA_CM;
            $y1 = (float) $bg['y_cm'] + (float) $bg['height_cm'] + self::TOLERANCIA_CM;

            $companeros = [$bg];
            foreach ($otros as $el) {
                $id = $el['id'] ?? null;
                if ($id === null || isset($reclamados[$id])) {
                    continue;
                }
                $cx = (float) $el['x_cm'] + (float) $el['width_cm'] / 2;
                $cy = (float) $el['y_cm'] + (float) $el['height_cm'] / 2;
                if ($cx >= $x0 && $cx <= $x1 && $cy >= $y0 && $cy <= $y1) {
                    $companeros[] = $el;
                    $reclamados[$id] = true;
                }
            }

            $cellRecords[] = [
                'shape' => 'rebuilt-' . $claveElegida,
                'x_cm' => (float) $bg['x_cm'],
                'y_cm' => (float) $bg['y_cm'],
                'width_cm' => (float) $bg['width_cm'],
                'height_cm' => (float) $bg['height_cm'],
                'element_ids' => array_column($companeros, 'id'),
                'elements' => $companeros,
            ];
        }

        return $cellRecords;
    }

    /**
     * Diseños sin ningún elemento `background` (ej. variantes "blanco y
     * negro": la celda es un solo texto suelto, sin caja de fondo). Se
     * agrupan TODOS los elementos por tamaño (ancho×alto redondeado); los
     * grupos de un solo elemento se descartan (es el texto suelto del
     * pedido, nunca se repite). Si queda más de un grupo (ej. la primera
     * columna un poco más angosta que el resto por el margen) se funden
     * todos en una sola celda "shape" con el tamaño del grupo más grande,
     * para que detectGrids() los vea como una única grilla en vez de
     * partirla en dos por una diferencia de ancho de un par de mm.
     */
    private function cellRecordsSinFondo(array $elements): array
    {
        $candidatos = array_values(array_filter($elements, fn($el) => is_array($el) && isset($el['id'])));

        $grupos = [];
        foreach ($candidatos as $el) {
            $clave = round((float) $el['width_cm'], 2) . 'x' . round((float) $el['height_cm'], 2);
            $grupos[$clave][] = $el;
        }
        // Los grupos de un solo elemento son texto suelto (ej. pedido), no celdas repetidas.
        $grupos = array_filter($grupos, fn($g) => count($g) >= 2);
        if (count($grupos) < 1) {
            return [];
        }
        uasort($grupos, fn($a, $b) => count($b) <=> count($a));
        $masNumeroso = reset($grupos);
        $anchoRef = round((float) $masNumeroso[0]['width_cm'], 2);
        $altoRef = round((float) $masNumeroso[0]['height_cm'], 2);

        $cellRecords = [];
        foreach ($grupos as $grupo) {
            foreach ($grupo as $el) {
                $cellRecords[] = [
                    'shape' => 'rebuilt-sin-fondo',
                    'x_cm' => (float) $el['x_cm'],
                    'y_cm' => (float) $el['y_cm'],
                    'width_cm' => $anchoRef,
                    'height_cm' => $altoRef,
                    'element_ids' => [$el['id']],
                    'elements' => [$el],
                ];
            }
        }

        return $cellRecords;
    }
}
