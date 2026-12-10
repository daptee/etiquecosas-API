<?php

namespace App\Console\Commands;

use App\Models\ProductPdfDesign;
use App\Services\PdfDesignImportService;
use App\Services\PdfDesignSanitizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Unifica la separación vertical entre etiquetas de la línea "Etiquetas
 * SUPER MINI - {temática}" (Emojis, Básquet, Aire, Bosque, etc.) con la de
 * "100 etiquetas SUPER MINI para lápices y marcadores": las temáticas se
 * importaron con 0.32cm de gap vertical entre filas, lápices y marcadores
 * con 0.30cm — una diferencia real (no un bug de generación) que se nota al
 * superponer ambas planchas (reporte: "el de emojis es un cachito menos
 * alto en su contenido").
 *
 * Reposiciona cada fila (`members["col,fila"]`, fila=0 es la plantilla y
 * queda fija arriba) corriéndola hacia arriba (0.32 - 0.30 = 0.02cm) por
 * cada fila de diferencia, y actualiza `gap_y_cm` de la grilla. Solo toca
 * `y_cm` — ancho/gap horizontal, tamaño de fuente, etc. no cambian.
 *
 * Por defecto solo muestra lo que haría. Con --apply lo escribe.
 */
class NormalizarGapSuperMini extends Command
{
    protected $signature = 'pdf-designs:unificar-gap-super-mini
        {--design=* : Solo estos diseños (id); sin esto, autodetecta por nombre "Etiquetas SUPER MINI - %"}
        {--objetivo=0.30 : Gap vertical (cm) al que se lleva cada grilla}
        {--apply : Escribir los cambios (sin esto solo muestra qué haría)}';
    protected $description = 'Lleva el gap_y_cm de la línea "Etiquetas SUPER MINI - {temática}" al mismo valor que "lápices y marcadores" (0.30cm por defecto)';

    public function handle(): int
    {
        $objetivo = round((float) $this->option('objetivo'), 2);
        $tolerancia = 0.005;

        $designIds = $this->option('design');
        $designs = ProductPdfDesign::query()
            ->when($designIds, fn($q, $ids) => $q->whereIn('id', $ids))
            ->when(!$designIds, fn($q) => $q->where('name', 'like', 'Etiquetas SUPER MINI - %'))
            ->get();

        $filas = [];
        $cambios = [];

        foreach ($designs as $design) {
            if (empty($design->data['pages']) || !is_array($design->data['pages'])) {
                continue;
            }

            $data = $design->data;
            $tocoAlgo = false;

            foreach ($data['pages'] as $pageIdx => $page) {
                $elements = $page['elements'] ?? [];
                $grids = $page['grids'] ?? [];
                if (!$elements || !$grids) {
                    continue;
                }

                $indexById = [];
                foreach ($elements as $idx => $el) {
                    if (is_array($el) && isset($el['id'])) {
                        $indexById[$el['id']] = $idx;
                    }
                }

                foreach ($grids as $gridIdx => $grid) {
                    $gapActual = round((float) ($grid['gap_y_cm'] ?? 0), 2);
                    if (abs($gapActual - $objetivo) <= $tolerancia || (int) ($grid['rows'] ?? 1) < 2) {
                        continue;
                    }

                    $delta = $gapActual - $objetivo; // cuánto se achica cada fila (cm)
                    $filasDesplazadas = 0;

                    foreach ($grid['members'] as $slot => $miembros) {
                        $partes = explode(',', (string) $slot);
                        if (count($partes) !== 2) {
                            continue;
                        }
                        $fila = (int) $partes[1];
                        if ($fila <= 0) {
                            continue;
                        }
                        $corrimiento = round($fila * $delta, 2);

                        foreach ((array) $miembros as $i => $miembro) {
                            $id = $miembro['id'] ?? null;
                            if ($id === null || !isset($indexById[$id])) {
                                continue;
                            }
                            $idx = $indexById[$id];
                            $data['pages'][$pageIdx]['elements'][$idx]['y_cm'] = round(
                                $data['pages'][$pageIdx]['elements'][$idx]['y_cm'] - $corrimiento,
                                2
                            );
                            // El `sig` guardado en members queda desactualizado en cuanto se
                            // mueve el elemento: "Generar grilla" (front) lo compara contra el
                            // elemento actual para decidir si la celda "sigue intacta" al
                            // reescalar — si no se recalcula acá, el front la ve como "ya
                            // modificada" y deja de regenerarla (bug real, visto en las
                            // "Etiquetas SUPER MINI - {temática}" después de correr este mismo
                            // comando).
                            $data['pages'][$pageIdx]['grids'][$gridIdx]['members'][$slot][$i]['sig'] =
                                PdfDesignImportService::elementSignature($data['pages'][$pageIdx]['elements'][$idx]);
                        }
                        $filasDesplazadas++;
                    }

                    $data['pages'][$pageIdx]['grids'][$gridIdx]['gap_y_cm'] = $objetivo;
                    $tocoAlgo = true;

                    $filas[] = [$design->id, $design->name, $pageIdx, "{$gapActual}cm -> {$objetivo}cm", $filasDesplazadas];
                }
            }

            if ($tocoAlgo) {
                // Mismo chequeo que corre el backend al guardar desde el editor
                // — acá no debería dar error nunca (achicar el gap siempre dejó
                // todo más adentro de la hoja), pero si algo no cuadra no se
                // guarda ese diseño.
                $sinErrores = true;
                foreach ($data['pages'] as $page) {
                    if (empty($page['sheet']) || empty($page['elements'])) {
                        continue;
                    }
                    if (PdfDesignSanitizer::validateElementsWithinSheet($page['elements'], $page['sheet'])) {
                        $sinErrores = false;
                        break;
                    }
                }
                if (!$sinErrores) {
                    $this->error("Diseño {$design->id} ({$design->name}): quedaría con elementos fuera de la hoja, NO se toca.");
                    continue;
                }
                $cambios[$design->id] = $data;
            }
        }

        if (!$filas) {
            $this->info('Nada para unificar: ningún diseño tiene un gap distinto de ' . $objetivo . 'cm.');
            return self::SUCCESS;
        }

        $this->table(['Diseño', 'Nombre', 'Página', 'Gap vertical', 'Filas desplazadas'], $filas);

        if (!$this->option('apply')) {
            $this->warn('Simulación: no se escribió nada. Correr con --apply para actualizar ' . count($cambios) . ' diseño(s).');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($cambios) {
            foreach ($cambios as $id => $data) {
                ProductPdfDesign::find($id)->update(['data' => $data]);
            }
        });
        $this->info('Actualizados ' . count($cambios) . ' diseño(s).');

        return self::SUCCESS;
    }
}
