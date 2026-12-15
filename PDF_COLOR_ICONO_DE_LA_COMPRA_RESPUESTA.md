# Color "De la compra" en el PDF — respuesta del back

Respuesta a `PDF_COLOR_ICONO_DE_LA_COMPRA.md` (front). El color atado a un atributo ya se aplica al generar el PDF.

## Qué hace el back

- Lee `value_mode: "dynamic"` + `dynamic_attribute_id` en `color`, `border.color`, `fill.color` y `text_stroke.color`.
- Busca el valor de ese atributo en la línea de venta: valores fijos de la variante y, en atributos "Todos", el que eligió el cliente (`selected_attributes`).
- `metadata` del valor → id de `personalization_colors` (acepta número, array, string JSON o `{ "value": ... }`) → `color_code[0]`.
- Si el valor tiene varios colores (ej. "Blanco y Negro"), usa **el primero**, igual que la vista previa del editor.
- Si no se puede resolver (el pedido no trae ese atributo, sin metadata, color borrado), queda el respaldo `mode`/`value`.
- **Sin atributo** (`dynamic_attribute_id: null`, el producto no tiene atributos de color — ej. "Etiquetas combinadas") o si el pedido no trae ese atributo: se usa el color que eligió el cliente en la personalización (`customization_data.color`), igual que el formato viejo `editable_field: "color"` del elemento. Un color cuenta como "De la compra" con `value_mode: "dynamic"` o `editable_by_customer: true` en el propio color.
- El color del atributo gana sobre la temática (`theme_id`/`theme_color_index`).
- Funciona en diseños normales, combinados (páginas prestadas) y **acumulables**: en estos cada ítem del día guarda sus colores (`colores_atributo`). Los ítems agregados antes del cambio no los tienen: hay que reprocesar la venta.
- El sanitizer ahora **conserva `value_mode`** en `color` y `fill.color` (antes se descartaba y el editor lo reabría como "Fijo"). Los diseños guardados antes sin `value_mode` se toman como "De la compra" si tienen `dynamic_attribute_id` (en "Fijo" el front lo manda en `null`).

## Vista previa

`GET /product-pdf-designs/{id}/preview?variantId=..&selectedAttributes=2:7,24:586`

- `selectedAttributes` (`attributeId:valueId`, separados por coma): valores elegidos para los atributos **"Todos"** de la variante, como `selected_attributes` de una venta. Sin esto, un ícono/color/tipografía atado a un atributo "Todos" sale con el respaldo en la vista previa.
- `color` (hex) e `icon` (path): color e ícono libres de la personalización. El diálogo los pide cuando un color/ícono "De la compra" no tiene atributo de los productos detrás.
- El diálogo de vista previa del admin ya lo manda con lo que se elige en los atributos que la variante tiene en "Todos".

## Acumulables

Cada ítem del día guarda `fuentes_atributo`, `colores_atributo` e `iconos_atributo` de su pedido.

## Pendiente
- Un color distinto por etiqueta del mismo valor (`dynamic_color_index`): no implementado.
