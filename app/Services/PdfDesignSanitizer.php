<?php

namespace App\Services;

class PdfDesignSanitizer
{
    private const ALLOWED_SVG_TAGS = ['svg', 'path', 'rect', 'circle', 'ellipse', 'polygon', 'polyline', 'g'];
    private const ALLOWED_ELEMENT_TYPES = ['background', 'icon', 'text', 'shape'];
    private const ALLOWED_EDITABLE_FIELDS = ['text', 'color', 'icon'];
    private const ALLOWED_TEXT_ALIGN = ['left', 'center', 'right'];
    private const ALLOWED_VERTICAL_ALIGN = ['top', 'middle', 'bottom'];
    private const ALLOWED_TEXT_TRANSFORM = ['none', 'uppercase', 'lowercase', 'capitalize'];
    private const ALLOWED_DYNAMIC_FIELDS = ['nombre_apellido', 'nombre', 'apellido', 'fecha', 'numero_pedido'];
    private const ALLOWED_RADIUS_MODES = ['straight', 'rounded'];
    private const ALLOWED_LAYOUT_DIRECTIONS = ['vertical', 'horizontal'];
    private const ALLOWED_LAYOUT_ALIGNS = ['start', 'center', 'end'];
    private const ALLOWED_LAYOUT_MEMBER_TYPES = ['text', 'icon'];
    private const ALLOWED_LAYOUT_SIDES = ['after', 'before'];
    private const MAX_LAYOUT_GAP_CM = 50;
    public const ALLOWED_FILL_TYPES = ['none', 'color', 'image'];
    private const ALLOWED_LABEL_VARIANT_PARTS = ['fill', 'border', 'corners', 'padding', 'cut'];
    // Path que devuelve POST /product-pdf-designs/{id}/element-image. El
    // nombre de archivo no puede arrancar con "." (descarta "..").
    private const FILL_IMAGE_PATH_PATTERN = '#^pdf-element-images/\d+/[A-Za-z0-9_][A-Za-z0-9._-]*$#';

    /**
     * Deja pasar únicamente primitivos de forma SVG. Rechaza cualquier otra
     * etiqueta (script, foreignObject, style, etc.) y cualquier atributo on*=
     * o href/xlink:href, para que nunca se persista markup ejecutable.
     */
    public static function sanitizeSvg(string $svg): string
    {
        $svg = preg_replace('/<!--.*?-->/s', '', $svg) ?? '';

        return preg_replace_callback('/<\/?([a-zA-Z0-9]+)([^>]*)>/', function ($m) {
            $tag = strtolower($m[1]);
            if (!in_array($tag, self::ALLOWED_SVG_TAGS, true)) {
                return '';
            }

            $isClosing = str_starts_with($m[0], '</');
            if ($isClosing) {
                return "</{$tag}>";
            }

            $attrs = $m[2] ?? '';
            $cleanAttrs = '';
            if (preg_match_all('/([a-zA-Z0-9_:-]+)\s*=\s*"([^"]*)"/', $attrs, $attrMatches, PREG_SET_ORDER)) {
                foreach ($attrMatches as $attrMatch) {
                    $attrName = strtolower($attrMatch[1]);
                    if (str_starts_with($attrName, 'on') || in_array($attrName, ['href', 'xlink:href'], true)) {
                        continue;
                    }
                    $cleanAttrs .= " {$attrName}=\"{$attrMatch[2]}\"";
                }
            }

            $selfClosing = str_ends_with(trim($m[0]), '/>');
            return "<{$tag}{$cleanAttrs}" . ($selfClosing ? ' />' : '>');
        }, $svg);
    }

    /**
     * Sanea la lista de elementos del diseño (product_pdf_designs.data.elements):
     * texto sin HTML (solo placeholders de texto plano) y solo tipos/campos
     * editables reconocidos. Nunca deja pasar markup ejecutable desde el front.
     */
    public static function sanitizeElements(array $elements): array
    {
        return array_map(function ($el) {
            if (!is_array($el)) {
                return $el;
            }

            if (isset($el['type']) && !in_array($el['type'], self::ALLOWED_ELEMENT_TYPES, true)) {
                $el['type'] = 'text';
            }

            if (isset($el['content']) && is_string($el['content'])) {
                $el['content'] = strip_tags($el['content']);
            }

            if (isset($el['editable_field']) && !in_array($el['editable_field'], self::ALLOWED_EDITABLE_FIELDS, true)) {
                $el['editable_field'] = null;
            }

            $el['editable_by_customer'] = ($el['editable_by_customer'] ?? false) === true;

            if (isset($el['max_lines'])) {
                $el['max_lines'] = max(1, min(20, (int) $el['max_lines']));
            }
            if (isset($el['min_lines'])) {
                $el['min_lines'] = max(1, min(20, (int) $el['min_lines']));
            }
            if (isset($el['max_chars_per_line'])) {
                $el['max_chars_per_line'] = max(1, min(200, (int) $el['max_chars_per_line']));
            }
            $sanitizeRules = function ($rules) {
                return array_slice(array_map(function ($rule) {
                    return [
                        'max_chars' => isset($rule['max_chars']) ? max(0, (int) $rule['max_chars']) : null,
                        'font_size_px' => isset($rule['font_size_px']) ? max(1, min(500, (int) $rule['font_size_px'])) : null,
                    ];
                }, $rules), 0, 20);
            };
            if (!empty($el['font_size_rules']) && is_array($el['font_size_rules'])) {
                $el['font_size_rules'] = $sanitizeRules($el['font_size_rules']);
            }
            if (!empty($el['length_rules']) && is_array($el['length_rules'])) {
                $el['length_rules'] = $sanitizeRules($el['length_rules']);
            }
            if (isset($el['length_rules_enabled'])) {
                $el['length_rules_enabled'] = $el['length_rules_enabled'] === true;
            }
            // Ver PDF_APELLIDO_NUEVA_LINEA.md: sin el campo (diseños viejos),
            // EtiquetaService::dividirEnRenglones() lo toma como true — acá
            // solo se castea si vino, no se fuerza un default.
            if (isset($el['surname_new_line'])) {
                $el['surname_new_line'] = $el['surname_new_line'] === true;
            }
            if (!empty($el['line_height_rules']) && is_array($el['line_height_rules'])) {
                $el['line_height_rules'] = array_slice(array_map(function ($rule) {
                    return [
                        'max_chars' => isset($rule['max_chars']) ? max(0, (int) $rule['max_chars']) : null,
                        'line_height' => isset($rule['line_height']) ? max(0.5, min(5, (float) $rule['line_height'])) : null,
                    ];
                }, $el['line_height_rules']), 0, 20);
            }
            if (!empty($el['letter_spacing_rules']) && is_array($el['letter_spacing_rules'])) {
                $el['letter_spacing_rules'] = array_slice(array_map(function ($rule) {
                    return [
                        'max_chars' => isset($rule['max_chars']) ? max(0, (int) $rule['max_chars']) : null,
                        'letter_spacing_px' => isset($rule['letter_spacing_px']) ? max(-50, min(200, (float) $rule['letter_spacing_px'])) : null,
                    ];
                }, $el['letter_spacing_rules']), 0, 20);
            }
            // Ver PDF_ESCALA_ICONO_POR_TEXTO.md: escala del ícono (type:"icon")
            // según la longitud del texto agrupado con él (mismo group_id) —
            // mismo esquema que font_size_rules pero para icon_scale_pct.
            // icon_length_rules/icon_length_rules_enabled son el estado
            // editable del editor (igual que length_rules/length_rules_enabled
            // para el texto); icon_size_rules es lo que de verdad usa el
            // backend (ya con el catch-all resuelto por el editor).
            if (!empty($el['icon_size_rules']) && is_array($el['icon_size_rules'])) {
                $el['icon_size_rules'] = array_slice(array_map(function ($rule) {
                    return [
                        'max_chars' => isset($rule['max_chars']) ? max(0, (int) $rule['max_chars']) : null,
                        'icon_scale_pct' => isset($rule['icon_scale_pct']) ? max(10, min(100, (int) round((float) $rule['icon_scale_pct']))) : null,
                    ];
                }, $el['icon_size_rules']), 0, 20);
            }
            if (!empty($el['icon_length_rules']) && is_array($el['icon_length_rules'])) {
                $el['icon_length_rules'] = array_slice(array_map(function ($rule) {
                    return [
                        'max_chars' => isset($rule['max_chars']) ? max(0, (int) $rule['max_chars']) : null,
                        'icon_scale_pct' => isset($rule['icon_scale_pct']) ? max(10, min(100, (int) round((float) $rule['icon_scale_pct']))) : null,
                    ];
                }, $el['icon_length_rules']), 0, 20);
            }
            if (isset($el['icon_length_rules_enabled'])) {
                $el['icon_length_rules_enabled'] = $el['icon_length_rules_enabled'] === true;
            }

            if (isset($el['text_align']) && !in_array($el['text_align'], self::ALLOWED_TEXT_ALIGN, true)) {
                $el['text_align'] = 'center';
            }
            if (isset($el['vertical_align']) && !in_array($el['vertical_align'], self::ALLOWED_VERTICAL_ALIGN, true)) {
                $el['vertical_align'] = 'middle';
            }
            if (isset($el['text_transform']) && !in_array($el['text_transform'], self::ALLOWED_TEXT_TRANSFORM, true)) {
                $el['text_transform'] = 'none';
            }
            if (isset($el['dynamic_field']) && !in_array($el['dynamic_field'], self::ALLOWED_DYNAMIC_FIELDS, true)) {
                $el['dynamic_field'] = null;
            }
            if (isset($el['value_mode']) && is_string($el['value_mode'])) {
                $el['value_mode'] = strip_tags($el['value_mode']);
            }
            if (isset($el['rotation_deg'])) {
                $el['rotation_deg'] = max(-360, min(360, (float) $el['rotation_deg']));
            }
            if (isset($el['vertical_offset_cm'])) {
                $el['vertical_offset_cm'] = max(-50, min(50, (float) $el['vertical_offset_cm']));
            }
            if (isset($el['padding_cm'])) {
                $el['padding_cm'] = max(0, min(50, (float) $el['padding_cm']));
            }
            // Ver PDF_ESCALA_ICONO_Y_COLOR_DE_LA_COMPRA.md: tamaño del ícono
            // dibujado, en % del bloque (type:"icon" únicamente, pero acá no
            // hace falta chequear el tipo — en cualquier otro elemento
            // RENDER.blade.php simplemente no lo lee). Ausente = 100% (todo
            // el bloque, comportamiento de siempre). Si no es numérico, se
            // descarta (se trata como ausente) en vez de guardar basura.
            if (array_key_exists('icon_scale_pct', $el)) {
                if (is_numeric($el['icon_scale_pct'])) {
                    $el['icon_scale_pct'] = max(10, min(100, (int) round((float) $el['icon_scale_pct'])));
                } else {
                    unset($el['icon_scale_pct']);
                }
            }
            if (isset($el['font_weight'])) {
                $el['font_weight'] = max(100, min(900, (int) $el['font_weight']));
            }
            if (isset($el['line_height'])) {
                $el['line_height'] = max(0.5, min(5, (float) $el['line_height']));
            }
            if (isset($el['letter_spacing_px'])) {
                $el['letter_spacing_px'] = max(-50, min(200, (float) $el['letter_spacing_px']));
            }
            if (isset($el['group_id']) && is_string($el['group_id'])) {
                $el['group_id'] = strip_tags($el['group_id']);
            }
            if (isset($el['radius_mode']) && !in_array($el['radius_mode'], self::ALLOWED_RADIUS_MODES, true)) {
                $el['radius_mode'] = 'straight';
            }
            if (isset($el['radius_pct'])) {
                $el['radius_pct'] = max(0, min(100, (float) $el['radius_pct']));
            }
            if (isset($el['border']['width_cm'])) {
                $el['border']['width_cm'] = max(0, min(5, (float) $el['border']['width_cm']));
            }
            // Contorno de letra (ver PDF_CONTORNO_LETRA.md): solo en textos y
            // con grosor y color válidos; si no, se descarta (= sin contorno).
            if (array_key_exists('text_stroke', $el)) {
                $textStroke = ($el['type'] ?? null) === 'text' ? self::sanitizeTextStroke($el['text_stroke']) : null;
                if ($textStroke === null) {
                    unset($el['text_stroke']);
                } else {
                    $el['text_stroke'] = $textStroke;
                }
            }
            if (isset($el['background_image']) && is_string($el['background_image'])) {
                $el['background_image'] = strip_tags($el['background_image']);
            }
            if (isset($el['custom_icon_path']) && is_string($el['custom_icon_path'])) {
                $el['custom_icon_path'] = strip_tags($el['custom_icon_path']);
            }
            if (array_key_exists('fill', $el)) {
                if ($el['fill'] === null) {
                    unset($el['fill']);
                } else {
                    $el['fill'] = self::sanitizeFill($el['fill']);
                }
            }
            // `color` de un `text` (color de la letra) no pasaba por acá
            // antes de PDF_TEMATICAS_EN_VIVO.md — se agrega para poder
            // limpiar/clampear `theme_id`/`theme_color_index` (mismo
            // whitelist que ya usa `fill.color` de un `background`, ver
            // sanitizeColorObject()).
            if (isset($el['color']) && is_array($el['color'])) {
                $el['color'] = self::sanitizeColorObject($el['color']);
            }
            // `icon` (type:"icon"): referencia opcional a un ícono de una
            // PdfTheme por posición (ver PDF_TEMATICAS_EN_VIVO.md) — mismo
            // criterio que `icon_scale_pct`: no hace falta chequear el tipo,
            // en cualquier otro elemento EtiquetaService simplemente no lo lee.
            if (array_key_exists('theme_id', $el)) {
                $el['theme_id'] = is_numeric($el['theme_id']) ? (int) $el['theme_id'] : null;
            }
            if (array_key_exists('theme_icon_index', $el)) {
                $el['theme_icon_index'] = is_numeric($el['theme_icon_index']) ? max(0, (int) $el['theme_icon_index']) : null;
            }
            // Referencia a la variante de label_shapes.data.variants[] que armó
            // esta etiqueta/elemento (ver PDF_VARIANTES_ETIQUETA_PROPAGACION.md).
            // Al guardar la variante, el back busca estas referencias y
            // reescribe los diseños — acá solo se whitelistea la forma del dato.
            // Referencia al elemento de la plantilla (label_shapes... no, de
            // otro product_pdf_design marcado `is_template`) que armó este
            // elemento al vincular una página (ver PDF_PLANTILLAS_DISENO_BACK.md).
            // Al guardar la plantilla, TemplatePagePropagator busca estas
            // referencias para reescribir la página vinculada.
            if (isset($el['template_element_id']) && is_scalar($el['template_element_id'])) {
                $el['template_element_id'] = strip_tags((string) $el['template_element_id']);
            } elseif (array_key_exists('template_element_id', $el)) {
                unset($el['template_element_id']);
            }

            if (array_key_exists('label_variant_ref', $el)) {
                $ref = is_array($el['label_variant_ref']) ? self::sanitizeLabelVariantRef($el['label_variant_ref']) : null;
                if ($ref === null) {
                    unset($el['label_variant_ref']);
                } else {
                    $el['label_variant_ref'] = $ref;
                }
            }

            return $el;
        }, $elements);
    }

    /**
     * Whitelist de un objeto `color` (data.pages[].elements[].color, o
     * .fill.color de un `background`): mode/value + value_mode/
     * dynamic_attribute_id (color "De la compra": EtiquetaService lo resuelve
     * con el color del atributo de la variante, ver
     * PDF_COLOR_ICONO_DE_LA_COMPRA.md) + editable_by_customer +
     * `theme_id`/`theme_color_index` (PDF_TEMATICAS_EN_VIVO.md: referencia a
     * un color de una PdfTheme por posición — si están los dos,
     * EtiquetaService resuelve el hex REAL de esa temática en cada
     * generación y pisa `value`, en vez de confiar en el valor baked de acá;
     * ninguno de los dos = comportamiento de siempre).
     */
    private static function sanitizeColorObject(array $color): array
    {
        $mode = $color['mode'] ?? 'hex';
        return [
            'mode' => in_array($mode, ['hex', 'cmyk'], true) ? $mode : 'hex',
            'value' => isset($color['value']) ? strip_tags((string) $color['value']) : null,
            // Sin esto el editor reabría el color como "Fijo".
            // Sin value_mode (diseños viejos), un color con editable_by_customer
            // ya era "De la compra".
            'value_mode' => ($color['value_mode'] ?? null) === 'dynamic'
                || (!isset($color['value_mode']) && ($color['editable_by_customer'] ?? false) === true)
                ? 'dynamic' : 'fixed',
            'dynamic_attribute_id' => is_numeric($color['dynamic_attribute_id'] ?? null) ? (int) $color['dynamic_attribute_id'] : null,
            'editable_by_customer' => ($color['editable_by_customer'] ?? false) === true,
            'theme_id' => is_numeric($color['theme_id'] ?? null) ? (int) $color['theme_id'] : null,
            'theme_color_index' => is_numeric($color['theme_color_index'] ?? null) ? max(0, (int) $color['theme_color_index']) : null,
        ];
    }

    /**
     * data.pages[].elements[].label_variant_ref (ver PDF_VARIANTES_ETIQUETA_PROPAGACION.md).
     * Dos formas según de qué elemento viene: la etiqueta (`label_shape_id` +
     * `variant_id` + partes/elementos importados) o un sub-elemento (solo
     * `variant_element_id`, se identifica por tener esa clave). `instance_id`
     * es obligatorio en los dos casos — sin él no hay forma de unir la
     * etiqueta con sus elementos ni de propagar nada. null = sin vínculo
     * (el front lo manda así al desvincular un elemento retocado a mano).
     */
    private static function sanitizeLabelVariantRef(array $ref): ?array
    {
        $instanceId = isset($ref['instance_id']) && is_scalar($ref['instance_id']) ? strip_tags((string) $ref['instance_id']) : null;
        if (!$instanceId) {
            return null;
        }

        if (array_key_exists('variant_element_id', $ref)) {
            $variantElementId = is_scalar($ref['variant_element_id']) ? strip_tags((string) $ref['variant_element_id']) : null;
            return $variantElementId !== null && $variantElementId !== ''
                ? ['instance_id' => $instanceId, 'variant_element_id' => $variantElementId]
                : null;
        }

        $labelShapeId = is_numeric($ref['label_shape_id'] ?? null) ? (int) $ref['label_shape_id'] : null;
        $variantId = isset($ref['variant_id']) && is_scalar($ref['variant_id']) ? strip_tags((string) $ref['variant_id']) : null;
        if (!$labelShapeId || !$variantId) {
            return null;
        }

        $labelParts = is_array($ref['label_parts'] ?? null)
            ? array_values(array_intersect($ref['label_parts'], self::ALLOWED_LABEL_VARIANT_PARTS))
            : [];

        $elementIds = is_array($ref['element_ids'] ?? null)
            ? array_values(array_filter(array_map(
                fn($id) => is_scalar($id) ? strip_tags((string) $id) : null,
                $ref['element_ids']
            )))
            : [];

        return [
            'label_shape_id' => $labelShapeId,
            'variant_id' => $variantId,
            'instance_id' => $instanceId,
            'label_parts' => $labelParts,
            'element_ids' => $elementIds,
            'all_elements' => ($ref['all_elements'] ?? false) === true,
        ];
    }

    /**
     * Fondo de un elemento (data.pages[].elements[].fill): solo la opción
     * activa, con el color/path limpios. Cualquier cosa que no se pueda
     * dibujar (tipo desconocido, color sin value, path que no es de
     * pdf-element-images/) queda como transparente.
     */
    public static function sanitizeFill($fill): array
    {
        $type = is_array($fill) ? ($fill['type'] ?? null) : null;

        if ($type === 'color' && is_array($fill['color'] ?? null) && isset($fill['color']['value'])) {
            return [
                'type' => 'color',
                'color' => self::sanitizeColorObject($fill['color']),
            ];
        }

        if ($type === 'image' && is_string($fill['image'] ?? null) && preg_match(self::FILL_IMAGE_PATH_PATTERN, $fill['image'])) {
            return ['type' => 'image', 'image' => $fill['image']];
        }

        return ['type' => 'none'];
    }

    /**
     * Contorno de letra de un texto (data.pages[].elements[].text_stroke, ver
     * PDF_CONTORNO_LETRA.md). Null = sin contorno (grosor <= 0, sin color o
     * formato inválido). Conserva value_mode/dynamic_attribute_id del color
     * para que el editor lo siga mostrando como "De la compra".
     */
    public static function sanitizeTextStroke($stroke): ?array
    {
        if (!is_array($stroke) || !is_numeric($stroke['width_cm'] ?? null) || (float) $stroke['width_cm'] <= 0) {
            return null;
        }

        $color = $stroke['color'] ?? null;
        if (!is_array($color) || !isset($color['value']) || trim((string) $color['value']) === '') {
            return null;
        }
        $mode = $color['mode'] ?? 'hex';

        $cleanColor = [
            'mode' => in_array($mode, ['hex', 'cmyk'], true) ? $mode : 'hex',
            'value' => strip_tags((string) $color['value']),
        ];
        if (isset($color['value_mode']) && is_string($color['value_mode'])) {
            $cleanColor['value_mode'] = $color['value_mode'] === 'dynamic' ? 'dynamic' : 'fixed';
        }
        if (array_key_exists('dynamic_attribute_id', $color)) {
            $cleanColor['dynamic_attribute_id'] = is_numeric($color['dynamic_attribute_id']) ? (int) $color['dynamic_attribute_id'] : null;
        }
        if (array_key_exists('editable_by_customer', $color)) {
            $cleanColor['editable_by_customer'] = $color['editable_by_customer'] === true;
        }

        return [
            // El editor llega hasta 0,1 cm; tope holgado para no guardar basura.
            'width_cm' => min(0.5, (float) $stroke['width_cm']),
            'color' => $cleanColor,
            'position' => ($stroke['position'] ?? null) === 'inside' ? 'inside' : 'outside',
            'join' => ($stroke['join'] ?? null) === 'miter' ? 'miter' : 'round',
        ];
    }

    /**
     * El fondo a dibujar de un elemento. Si trae `fill`, manda `fill` (y en la
     * etiqueta se ignoran `color`/`background_image`). Si no (diseños
     * guardados antes de `fill`), etiqueta: background_image → imagen; si no,
     * color → color; si no, transparente. Ícono/texto/forma sin `fill`: sin
     * fondo (su `color` es el de la letra/forma, no un fondo).
     */
    public static function fillDelElemento(array $el): array
    {
        if (isset($el['fill'])) {
            return self::sanitizeFill($el['fill']);
        }

        if (($el['type'] ?? null) !== 'background') {
            return ['type' => 'none'];
        }

        if (!empty($el['background_image']) && is_string($el['background_image'])) {
            return ['type' => 'image', 'image' => $el['background_image']];
        }
        if (is_array($el['color'] ?? null) && isset($el['color']['value'])) {
            return self::sanitizeFill(['type' => 'color', 'color' => $el['color']]);
        }

        return ['type' => 'none'];
    }

    /**
     * data.pages[].template_ref (ver PDF_PLANTILLAS_DISENO_BACK.md): a qué
     * página de qué diseño-plantilla sigue esta página. `removed_element_ids`
     * son ids DENTRO de la plantilla que el admin sacó a propósito de esta
     * página puntual — TemplatePagePropagator no los vuelve a agregar. null =
     * sin vínculo (el front lo manda así al desvincular la página a mano).
     */
    public static function sanitizeTemplateRef($ref): ?array
    {
        if (!is_array($ref)) {
            return null;
        }

        $designId = is_numeric($ref['design_id'] ?? null) ? (int) $ref['design_id'] : null;
        $pageId = isset($ref['page_id']) && is_scalar($ref['page_id']) ? strip_tags((string) $ref['page_id']) : null;
        if (!$designId || !$pageId) {
            return null;
        }

        $removedElementIds = is_array($ref['removed_element_ids'] ?? null)
            ? array_values(array_filter(array_map(
                fn($id) => is_scalar($id) ? strip_tags((string) $id) : null,
                $ref['removed_element_ids']
            )))
            : [];

        return [
            'design_id' => $designId,
            'page_id' => $pageId,
            'removed_element_ids' => $removedElementIds,
        ];
    }

    /**
     * Sanea data.pages[].sheet: color y ruta de imagen de fondo de la hoja.
     * La ruta de la imagen nunca se acepta como URL/HTML libre — tiene que
     * venir del endpoint de subida (POST .../background-image), así que acá
     * solo se limpia texto ejecutable, no se valida que el archivo exista.
     */
    public static function sanitizeSheet(array $sheet): array
    {
        if (isset($sheet['background_color']) && is_array($sheet['background_color'])) {
            $mode = $sheet['background_color']['mode'] ?? 'hex';
            $sheet['background_color'] = [
                'mode' => in_array($mode, ['hex', 'cmyk'], true) ? $mode : 'hex',
                'value' => isset($sheet['background_color']['value']) ? strip_tags((string) $sheet['background_color']['value']) : null,
            ];
        }

        if (isset($sheet['background_image']) && is_string($sheet['background_image'])) {
            $sheet['background_image'] = strip_tags($sheet['background_image']);
        }

        return $sheet;
    }

    /**
     * Sanea data.pages[].layout_groups: solo deja pasar los campos conocidos
     * (v2: links/anchor; modelo 1: direction/gap_cm/align), con los ids
     * limpios y los números como números. No decide si el grupo es válido —
     * eso lo hace validateLayoutGroups() (422 al guardar, descarte con
     * warning al generar).
     */
    public static function sanitizeLayoutGroups(array $groups): array
    {
        $cleanId = fn($id) => is_scalar($id) && (string) $id !== '' ? strip_tags((string) $id) : null;
        $number = fn($value) => is_numeric($value) ? (float) $value : $value;

        $cleanRule = function ($rule) use ($number) {
            if (!is_array($rule)) {
                return $rule;
            }
            $clean = ['mode' => $rule['mode'] ?? null];
            if (array_key_exists('side', $rule)) {
                $clean['side'] = $rule['side'];
            }
            if (array_key_exists('cm', $rule)) {
                $clean['cm'] = $number($rule['cm']);
            }
            if (array_key_exists('value', $rule)) {
                $clean['value'] = $rule['value'];
            }
            return $clean;
        };

        return array_values(array_map(function ($group) use ($cleanId, $number, $cleanRule) {
            if (!is_array($group)) {
                return $group;
            }

            $clean = [
                'id' => $cleanId($group['id'] ?? null),
                'members' => is_array($group['members'] ?? null)
                    ? array_values(array_map(fn($id) => is_scalar($id) ? strip_tags((string) $id) : $id, $group['members']))
                    : ($group['members'] ?? null),
                'container_element_id' => $cleanId($group['container_element_id'] ?? null),
            ];

            // Relación creada al aplicar una variante de etiqueta (ver
            // PDF_VARIANTES_ETIQUETA_PROPAGACION.md): une esta relación con la
            // instancia de la etiqueta para poder reemplazarla al propagar.
            if (array_key_exists('label_variant_instance_id', $group)) {
                $clean['label_variant_instance_id'] = $cleanId($group['label_variant_instance_id']);
            }
            // Relación que vino de una página de plantilla (ver
            // PDF_PLANTILLAS_DISENO_BACK.md): id de la relación DENTRO de la
            // plantilla, para que TemplatePagePropagator la vuelva a armar en
            // cada propagación.
            if (array_key_exists('template_group_id', $group)) {
                $clean['template_group_id'] = $cleanId($group['template_group_id']);
            }

            if (array_key_exists('links', $group) && $group['links'] !== null) {
                $clean['links'] = is_array($group['links'])
                    ? array_values(array_map(fn($link) => is_array($link)
                        ? ['x' => $cleanRule($link['x'] ?? null), 'y' => $cleanRule($link['y'] ?? null)]
                        : $link, $group['links']))
                    : $group['links'];
            }
            if (array_key_exists('anchor', $group) && $group['anchor'] !== null) {
                $clean['anchor'] = is_array($group['anchor'])
                    ? ['x_cm' => $number($group['anchor']['x_cm'] ?? null), 'y_cm' => $number($group['anchor']['y_cm'] ?? null)]
                    : $group['anchor'];
            }

            // Modelo 1 (compatibilidad): solo se usan si no hay links.
            foreach (['direction', 'gap_cm', 'align'] as $field) {
                if (array_key_exists($field, $group)) {
                    $clean[$field] = $field === 'gap_cm' ? $number($group[$field]) : $group[$field];
                }
            }

            return $clean;
        }, $groups));
    }

    /**
     * Valida los layout_groups de UNA página contra sus elementos. Devuelve
     * [índice del grupo => mensaje] solo para los grupos inválidos (vacío =
     * todo bien).
     *
     * $alGuardar = true (POST del diseño, cada error es un 422): un
     * container_element_id que no existe o que es miembro del grupo es error.
     * $alGuardar = false (al generar el PDF, datos guardados antes): ese
     * contenedor se ignora y se usa anchor; solo es error si tampoco hay anchor.
     *
     * Un miembro repetido en dos grupos es error para el SEGUNDO grupo (al
     * generar, el primero lo conserva).
     */
    /**
     * Valida que NINGÚN elemento de la página quede fuera de los límites
     * físicos de la hoja (data.pages[].sheet.width_cm/height_cm) — evita
     * que una etiqueta se guarde con una posición que termine impresa
     * cortada o directamente fuera del papel (ver PDF_LIMITES_DE_HOJA.md:
     * el diseño 111 terminó con filas de una grilla por debajo del borde
     * de la hoja porque nada lo impedía al guardar).
     *
     * Usa la caja YA ROTADA (si el elemento tiene `rotation_deg`) — un
     * elemento girado cuya caja SIN girar nominalmente se "sale" de la hoja
     * puede entrar perfectamente una vez rotado (ver
     * PdfDesignImportService::rotatedTextElement/clampCenter, mismo
     * cálculo). $tolCm es solo margen de error de redondeo — un elemento
     * realmente fuera de la hoja siempre es un error, no hay tolerancia
     * para bleed intencional (nada se imprime fuera del papel físico).
     *
     * Devuelve [índice del elemento => mensaje], vacío si todos entran.
     */
    public static function validateElementsWithinSheet(array $elements, array $sheet, float $tolCm = 0.05): array
    {
        $sheetWidth = (float) ($sheet['width_cm'] ?? 0);
        $sheetHeight = (float) ($sheet['height_cm'] ?? 0);
        if ($sheetWidth <= 0 || $sheetHeight <= 0) {
            return [];
        }

        $errors = [];
        foreach ($elements as $idx => $el) {
            if (!is_array($el) || !isset($el['x_cm'], $el['y_cm'], $el['width_cm'], $el['height_cm'])) {
                continue;
            }

            $widthCm = (float) $el['width_cm'];
            $heightCm = (float) $el['height_cm'];
            $centerX = (float) $el['x_cm'] + $widthCm / 2;
            $centerY = (float) $el['y_cm'] + $heightCm / 2;

            $rotationDeg = (float) ($el['rotation_deg'] ?? 0);
            if ($rotationDeg !== 0.0) {
                $rad = deg2rad($rotationDeg);
                $cos = abs(cos($rad));
                $sin = abs(sin($rad));
                $halfW = ($widthCm / 2) * $cos + ($heightCm / 2) * $sin;
                $halfH = ($widthCm / 2) * $sin + ($heightCm / 2) * $cos;
            } else {
                $halfW = $widthCm / 2;
                $halfH = $heightCm / 2;
            }

            $left = $centerX - $halfW;
            $right = $centerX + $halfW;
            $top = $centerY - $halfH;
            $bottom = $centerY + $halfH;

            if ($left < -$tolCm || $right > $sheetWidth + $tolCm || $top < -$tolCm || $bottom > $sheetHeight + $tolCm) {
                $errors[$idx] = sprintf(
                    'El elemento "%s" queda fuera de la hoja (%.2fx%.2fcm): su caja va de (%.2f, %.2f) a (%.2f, %.2f)cm.',
                    $el['id'] ?? $idx,
                    $sheetWidth,
                    $sheetHeight,
                    round($left, 2),
                    round($top, 2),
                    round($right, 2),
                    round($bottom, 2)
                );
            }
        }

        return $errors;
    }

    public static function validateLayoutGroups(array $groups, array $elements, bool $alGuardar = true): array
    {
        $elementsById = [];
        foreach ($elements as $el) {
            if (is_array($el) && isset($el['id']) && is_scalar($el['id']) && $el['id'] !== '') {
                $elementsById[(string) $el['id']] ??= $el;
            }
        }

        $errors = [];
        $seenGroupIds = [];
        $usedMembers = [];

        foreach ($groups as $idx => $group) {
            if (!is_array($group)) {
                $errors[$idx] = 'El grupo tiene que ser un objeto.';
                continue;
            }

            $groupId = $group['id'] ?? null;
            if (!is_scalar($groupId) || (string) $groupId === '') {
                $errors[$idx] = 'Falta el id del grupo.';
                continue;
            }
            $groupId = (string) $groupId;
            if (isset($seenGroupIds[$groupId])) {
                $errors[$idx] = "El id de grupo \"{$groupId}\" está repetido en la página.";
                continue;
            }
            $seenGroupIds[$groupId] = true;

            $error = self::validarMiembros($group, $groupId, $elementsById, $usedMembers)
                ?? self::validarReglasLayout($group, $groupId)
                ?? self::validarCentrado($group, $groupId, $elementsById, $alGuardar);

            if ($error) {
                $errors[$idx] = $error;
                continue;
            }

            foreach ($group['members'] as $memberId) {
                $usedMembers[(string) $memberId] = $groupId;
            }
        }

        return $errors;
    }

    private static function validarMiembros(array $group, string $groupId, array $elementsById, array $usedMembers): ?string
    {
        $members = $group['members'] ?? null;
        if (!is_array($members) || count($members) === 0) {
            return "Grupo \"{$groupId}\": members no puede estar vacío.";
        }

        $groupMembers = [];
        foreach ($members as $memberId) {
            $memberKey = is_scalar($memberId) ? (string) $memberId : null;
            $member = $memberKey !== null ? ($elementsById[$memberKey] ?? null) : null;
            if (!$member) {
                return "Grupo \"{$groupId}\": el miembro \"" . ($memberKey ?? '?') . '" no existe en la página.';
            }
            if (!in_array($member['type'] ?? null, self::ALLOWED_LAYOUT_MEMBER_TYPES, true)) {
                return "Grupo \"{$groupId}\": el miembro \"{$memberKey}\" tiene que ser de tipo text o icon.";
            }
            if (isset($usedMembers[$memberKey]) || isset($groupMembers[$memberKey])) {
                $otherGroup = $usedMembers[$memberKey] ?? $groupId;
                return "Grupo \"{$groupId}\": el elemento \"{$memberKey}\" ya está en el grupo \"{$otherGroup}\".";
            }
            $groupMembers[$memberKey] = true;
        }

        return null;
    }

    /**
     * Con links (v2) valida cada regla por eje; sin links, los campos del
     * modelo 1 (direction/align/gap_cm). Si hay links, el modelo 1 se ignora.
     */
    private static function validarReglasLayout(array $group, string $groupId): ?string
    {
        if (array_key_exists('links', $group)) {
            $links = $group['links'];
            $expected = count($group['members']) - 1;
            if (!is_array($links) || count($links) !== $expected) {
                return "Grupo \"{$groupId}\": links tiene que tener {$expected} elemento(s) (uno menos que members).";
            }

            foreach (array_values($links) as $linkIdx => $link) {
                foreach (['x', 'y'] as $axis) {
                    $ruleError = self::validarReglaEje(is_array($link) ? ($link[$axis] ?? null) : null);
                    if ($ruleError) {
                        return "Grupo \"{$groupId}\": links[{$linkIdx}].{$axis} {$ruleError}";
                    }
                }
            }

            return null;
        }

        if (!in_array($group['direction'] ?? null, self::ALLOWED_LAYOUT_DIRECTIONS, true)) {
            return "Grupo \"{$groupId}\": direction tiene que ser vertical u horizontal (o mandar links).";
        }
        if (!in_array($group['align'] ?? 'center', self::ALLOWED_LAYOUT_ALIGNS, true)) {
            return "Grupo \"{$groupId}\": align tiene que ser start, center o end.";
        }
        $gap = $group['gap_cm'] ?? null;
        if (!is_numeric($gap) || (float) $gap < 0 || (float) $gap > self::MAX_LAYOUT_GAP_CM) {
            return "Grupo \"{$groupId}\": gap_cm tiene que ser un número entre 0 y " . self::MAX_LAYOUT_GAP_CM . '.';
        }

        return null;
    }

    private static function validarReglaEje($rule): ?string
    {
        if (!is_array($rule)) {
            return 'falta o no es un objeto.';
        }

        return match ($rule['mode'] ?? null) {
            'gap' => match (true) {
                !in_array($rule['side'] ?? null, self::ALLOWED_LAYOUT_SIDES, true) => 'tiene un side inválido (after o before).',
                !is_numeric($rule['cm'] ?? null) || !is_finite((float) $rule['cm']) || abs((float) $rule['cm']) > self::MAX_LAYOUT_GAP_CM
                    => 'tiene que tener cm entre -' . self::MAX_LAYOUT_GAP_CM . ' y ' . self::MAX_LAYOUT_GAP_CM . '.',
                default => null,
            },
            'align' => in_array($rule['value'] ?? null, self::ALLOWED_LAYOUT_ALIGNS, true)
                ? null
                : 'tiene un value inválido (start, center o end).',
            default => 'tiene un mode inválido (gap o align).',
        };
    }

    /**
     * Punto de centrado: el centro de container_element_id (cualquier elemento
     * que no sea miembro) o, si no, anchor.
     */
    private static function validarCentrado(array $group, string $groupId, array $elementsById, bool $alGuardar): ?string
    {
        $anchor = $group['anchor'] ?? null;
        $hasAnchor = $anchor !== null;
        if ($hasAnchor && !self::esAnchorValido($anchor)) {
            return "Grupo \"{$groupId}\": anchor tiene que tener x_cm e y_cm numéricos.";
        }

        $containerId = $group['container_element_id'] ?? null;
        if ($containerId !== null && $containerId !== '') {
            $containerError = null;
            if (!isset($elementsById[(string) $containerId])) {
                $containerError = "Grupo \"{$groupId}\": el container_element_id \"{$containerId}\" no existe en la página.";
            } elseif (in_array((string) $containerId, array_map('strval', $group['members']), true)) {
                $containerError = "Grupo \"{$groupId}\": el container_element_id no puede ser uno de los members.";
            }

            if (!$containerError) {
                return null;
            }
            if ($alGuardar || !$hasAnchor) {
                return $containerError;
            }
        }

        if (!$hasAnchor) {
            return "Grupo \"{$groupId}\": falta anchor o container_element_id para saber dónde centrar.";
        }

        return null;
    }

    public static function esAnchorValido($anchor): bool
    {
        return is_array($anchor)
            && is_numeric($anchor['x_cm'] ?? null) && is_finite((float) $anchor['x_cm'])
            && is_numeric($anchor['y_cm'] ?? null) && is_finite((float) $anchor['y_cm']);
    }
}
