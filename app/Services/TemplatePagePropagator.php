<?php

namespace App\Services;

use App\Models\ProductPdfDesign;

/**
 * Plantillas de diseño (ver PDF_PLANTILLAS_DISENO_BACK.md): un diseño
 * marcado `is_template` puede tener sus páginas "seguidas" por páginas de
 * otros diseños (`data.pages[].template_ref`). Al guardar la plantilla, esta
 * clase reescribe y persiste (`$design->save()`) cada página vinculada con
 * la distribución NUEVA de su página de la plantilla.
 *
 * A diferencia de `LabelShapeVariantPropagator` (variantes de etiqueta, que
 * solo propaga si la variante puntual cambió), acá se repropaga TODO de
 * nuevo en cada guardado de la plantilla, sin comparar qué cambió — una
 * plantilla es una página entera, no vale la pena el diffing, y de paso
 * resuelve solo la propagación de una variante de etiqueta que vive DENTRO
 * de la plantilla (basta con volver a guardar la plantilla para que llegue a
 * los diseños vinculados).
 *
 * Regla de propiedad (sección 3 de PDF_PLANTILLAS_DISENO.md, SIN
 * `template_overrides`: decisión tomada en PDF_PLANTILLAS_DISENO_BACK.md de
 * no sumar esa complejidad para la v1): la plantilla manda en todo salvo una
 * lista fija de claves "propias" del diseño (ícono/color/contenido) — todo
 * o nada por elemento, igual que la decisión ya tomada para las variantes.
 */
class TemplatePagePropagator
{
    private const OWNED_KEYS_ALL = ['color', 'fill', 'background_image'];
    private const OWNED_KEYS_ICON = ['icon_id', 'theme_id', 'theme_icon_index', 'icon_svg', 'custom_icon_path', 'value_mode', 'editable_by_customer', 'editable_field', 'dynamic_attribute_id'];
    private const OWNED_KEYS_TEXT = ['content', 'value_mode', 'dynamic_field', 'variable_key', 'custom_variable', 'editable_by_customer'];
    private const OWNED_SHEET_KEYS = ['background_color', 'background_image'];
    private const TEMPLATE_PAGE_KEYS = ['margin_vertical_cm', 'margin_horizontal_cm', 'cut_lines'];

    /**
     * Diseños con páginas vinculadas a esta plantilla (para GET .../template-usage),
     * sin modificar nada.
     */
    public static function usageForTemplate(int $templateDesignId): array
    {
        $usage = [];
        foreach (self::candidateDesigns($templateDesignId) as $design) {
            $pageIds = [];
            foreach (($design->data['pages'] ?? []) as $page) {
                $ref = is_array($page) ? ($page['template_ref'] ?? null) : null;
                if (is_array($ref) && (int) ($ref['design_id'] ?? 0) === $templateDesignId) {
                    $pageIds[] = $page['id'] ?? null;
                }
            }
            $pageIds = array_values(array_filter($pageIds));
            if ($pageIds) {
                $usage[] = ['id' => $design->id, 'name' => $design->name, 'pages' => $pageIds];
            }
        }
        return $usage;
    }

    /**
     * Reescribe y persiste cada página vinculada a esta plantilla. Devuelve
     * los diseños actualizados (id, name) para `updated_designs`.
     */
    public static function propagateTemplate(ProductPdfDesign $template): array
    {
        $templatePagesById = [];
        foreach (($template->data['pages'] ?? []) as $tp) {
            if (is_array($tp) && isset($tp['id'])) {
                $templatePagesById[(string) $tp['id']] = $tp;
            }
        }
        if (!$templatePagesById) {
            return [];
        }

        $updated = [];
        foreach (self::candidateDesigns($template->id) as $design) {
            $data = $design->data;
            if (empty($data['pages']) || !is_array($data['pages'])) {
                continue;
            }

            $changed = false;
            foreach ($data['pages'] as $pi => $page) {
                if (!is_array($page)) {
                    continue;
                }
                $ref = $page['template_ref'] ?? null;
                if (!is_array($ref) || (int) ($ref['design_id'] ?? 0) !== $template->id) {
                    continue;
                }
                $templatePage = $templatePagesById[(string) ($ref['page_id'] ?? '')] ?? null;
                if (!$templatePage) {
                    // La página de la plantilla ya no existe — se deja como
                    // está (ver unlinkTemplate(), que se encarga de este caso
                    // cuando se borra una página puntual de la plantilla).
                    continue;
                }

                $data['pages'][$pi] = self::rebuildPage($page, $templatePage);
                $changed = true;
            }

            if ($changed) {
                $design->data = $data;
                $design->save();
                $updated[] = ['id' => $design->id, 'name' => $design->name];
            }
        }

        return $updated;
    }

    /**
     * Saca `template_ref`/`template_element_id`/`template_group_id` de las
     * páginas vinculadas a esta plantilla, sin tocar ningún otro dato —
     * quedan como estaban. `$onlyPageIds` restringe a páginas de la
     * plantilla puntuales (se borró esa página de la plantilla, pero sigue
     * siendo plantilla); `null` = todas (se desmarcó `is_template`, se borró
     * la plantilla entera).
     */
    public static function unlinkTemplate(int $templateDesignId, ?array $onlyPageIds = null): array
    {
        $onlyPageIds = $onlyPageIds !== null ? array_map('strval', $onlyPageIds) : null;

        $updated = [];
        foreach (self::candidateDesigns($templateDesignId) as $design) {
            $data = $design->data;
            if (empty($data['pages']) || !is_array($data['pages'])) {
                continue;
            }

            $changed = false;
            foreach ($data['pages'] as $pi => $page) {
                if (!is_array($page)) {
                    continue;
                }
                $ref = $page['template_ref'] ?? null;
                if (!is_array($ref) || (int) ($ref['design_id'] ?? 0) !== $templateDesignId) {
                    continue;
                }
                if ($onlyPageIds !== null && !in_array((string) ($ref['page_id'] ?? ''), $onlyPageIds, true)) {
                    continue;
                }

                unset($data['pages'][$pi]['template_ref']);

                $elements = is_array($page['elements'] ?? null) ? $page['elements'] : [];
                foreach ($elements as $ei => $el) {
                    if (is_array($el)) {
                        unset($elements[$ei]['template_element_id']);
                    }
                }
                $data['pages'][$pi]['elements'] = $elements;

                $groups = is_array($page['layout_groups'] ?? null) ? $page['layout_groups'] : [];
                foreach ($groups as $gi => $g) {
                    if (is_array($g)) {
                        unset($groups[$gi]['template_group_id']);
                    }
                }
                $data['pages'][$pi]['layout_groups'] = $groups;

                $changed = true;
            }

            if ($changed) {
                $design->data = $data;
                $design->save();
                $updated[] = ['id' => $design->id, 'name' => $design->name];
            }
        }

        return $updated;
    }

    /**
     * Pre-filtro barato (LIKE sobre el JSON) antes de parsear cada diseño —
     * mismo criterio que LabelShapeVariantResolver. A esta escala (un puñado
     * de plantillas) alcanza.
     */
    private static function candidateDesigns(int $templateDesignId)
    {
        return ProductPdfDesign::where('id', '!=', $templateDesignId)
            ->where('data', 'like', '%"design_id":' . $templateDesignId . '%')
            ->get(['id', 'name', 'data']);
    }

    /**
     * Reconstruye una página vinculada (`$designPage`) a partir de la página
     * actual de la plantilla (`$templatePage`), conservando del diseño: su
     * `id`/`name`, el fondo de la hoja, y las claves propias (íconos/colores/
     * contenido) de cada elemento ya vinculado.
     */
    private static function rebuildPage(array $designPage, array $templatePage): array
    {
        $elementsT = is_array($templatePage['elements'] ?? null) ? $templatePage['elements'] : [];
        $elementsP = is_array($designPage['elements'] ?? null) ? $designPage['elements'] : [];

        $byTemplateId = [];
        foreach ($elementsP as $el) {
            if (is_array($el) && isset($el['template_element_id'])) {
                $byTemplateId[(string) $el['template_element_id']] = $el;
            }
        }
        $removedIds = array_map('strval', $designPage['template_ref']['removed_element_ids'] ?? []);

        $idMap = [];
        $newElements = [];
        foreach ($elementsT as $t) {
            if (!is_array($t) || !isset($t['id'])) {
                continue;
            }
            $tid = (string) $t['id'];
            $existing = $byTemplateId[$tid] ?? null;

            if (!$existing) {
                if (in_array($tid, $removedIds, true)) {
                    continue; // el admin lo sacó a propósito de esta página
                }
                $fresh = $t;
                $fresh['id'] = self::uid('el');
                $fresh['template_element_id'] = $tid;
                unset($fresh['label_variant_ref']);
                $newElements[] = $fresh;
                $idMap[$tid] = $fresh['id'];
                continue;
            }

            $merged = self::applyOwnedKeys($t, $existing);
            $merged['id'] = $existing['id'];
            $merged['template_element_id'] = $tid;
            unset($merged['label_variant_ref']);
            $newElements[] = $merged;
            $idMap[$tid] = $existing['id'];
        }

        // Propios del diseño (sin template_element_id, agregados a mano) van
        // después, en su orden original — la propagación nunca los toca.
        foreach ($elementsP as $el) {
            if (is_array($el) && !isset($el['template_element_id'])) {
                $newElements[] = $el;
            }
        }

        $layoutGroupsP = is_array($designPage['layout_groups'] ?? null) ? $designPage['layout_groups'] : [];
        $newLayoutGroups = array_values(array_filter(
            $layoutGroupsP,
            fn($g) => !is_array($g) || !isset($g['template_group_id'])
        ));

        foreach (($templatePage['layout_groups'] ?? []) as $tg) {
            if (!is_array($tg) || !is_array($tg['members'] ?? null) || !$tg['members']) {
                continue;
            }
            $mappedMembers = [];
            $ok = true;
            foreach ($tg['members'] as $m) {
                if (!isset($idMap[(string) $m])) {
                    $ok = false;
                    break;
                }
                $mappedMembers[] = $idMap[(string) $m];
            }
            if (!$ok) {
                continue;
            }

            $mappedContainer = null;
            $containerId = $tg['container_element_id'] ?? null;
            if ($containerId !== null && $containerId !== '') {
                if (!isset($idMap[(string) $containerId])) {
                    continue;
                }
                $mappedContainer = $idMap[(string) $containerId];
            }

            $newGroup = $tg;
            $newGroup['id'] = self::uid('layout');
            $newGroup['members'] = $mappedMembers;
            $newGroup['container_element_id'] = $mappedContainer;
            $newGroup['template_group_id'] = (string) ($tg['id'] ?? '');
            $newLayoutGroups[] = $newGroup;
        }

        // Hoja: el tamaño/columnas/filas son de la plantilla; el fondo es propio del diseño.
        $sheet = is_array($templatePage['sheet'] ?? null) ? $templatePage['sheet'] : [];
        $designSheet = is_array($designPage['sheet'] ?? null) ? $designPage['sheet'] : [];
        foreach (self::OWNED_SHEET_KEYS as $key) {
            if (array_key_exists($key, $designSheet)) {
                $sheet[$key] = $designSheet[$key];
            } else {
                unset($sheet[$key]);
            }
        }

        $newPage = $designPage;
        $newPage['sheet'] = $sheet;
        $newPage['elements'] = $newElements;
        $newPage['layout_groups'] = $newLayoutGroups;
        foreach (self::TEMPLATE_PAGE_KEYS as $key) {
            if (array_key_exists($key, $templatePage)) {
                $newPage[$key] = $templatePage[$key];
            } else {
                unset($newPage[$key]);
            }
        }
        // Grillas recordadas del editor ("Generar grilla"): memoria propia de
        // cada diseño, una página vinculada no se edita así.
        unset($newPage['grids']);

        return $newPage;
    }

    /**
     * Devuelve el elemento de la plantilla `$templateEl` con las claves
     * "propias" del diseño (ícono/color/contenido, sección 3 de
     * PDF_PLANTILLAS_DISENO.md) tomadas de `$designEl` en su lugar. Todo lo
     * demás (posición, tamaño, tipografía, forma, etc.) es de la plantilla.
     */
    private static function applyOwnedKeys(array $templateEl, array $designEl): array
    {
        $merged = $templateEl;
        $type = $templateEl['type'] ?? $designEl['type'] ?? null;

        $ownedKeys = self::OWNED_KEYS_ALL;
        if ($type === 'icon') {
            $ownedKeys = array_merge($ownedKeys, self::OWNED_KEYS_ICON);
        } elseif ($type === 'text') {
            $ownedKeys = array_merge($ownedKeys, self::OWNED_KEYS_TEXT);
        }

        foreach ($ownedKeys as $key) {
            if (array_key_exists($key, $designEl)) {
                $merged[$key] = $designEl[$key];
            } else {
                unset($merged[$key]);
            }
        }

        // border.color / text_stroke.color son propios; width_cm/position/join de la plantilla.
        if (isset($designEl['border']['color'])) {
            $merged['border'] = is_array($merged['border'] ?? null) ? $merged['border'] : [];
            $merged['border']['color'] = $designEl['border']['color'];
        }
        if (isset($designEl['text_stroke']['color'])) {
            $merged['text_stroke'] = is_array($merged['text_stroke'] ?? null) ? $merged['text_stroke'] : [];
            $merged['text_stroke']['color'] = $designEl['text_stroke']['color'];
        }

        return $merged;
    }

    private static function uid(string $prefix): string
    {
        return $prefix . '_' . bin2hex(random_bytes(6));
    }
}
