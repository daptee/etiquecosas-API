# Front: plantillas de diseño

Contexto completo en `PDF_PLANTILLAS_DISENO.md` (la propuesta que armaron) y
`PDF_PLANTILLAS_DISENO_BACK.md` (la respuesta del back). Ya está implementado tal cual se decidió
ahí, con una sola diferencia importante respecto al documento original: **se sacó
`template_overrides`** (el override campo por campo de un elemento vinculado). No hace falta
implementarlo — ver la sección "Qué NO existe" más abajo.

## 1. `isTemplate`

Campo nuevo en el diseño, igual que `isPublished`:

- Se manda en `POST /product-pdf-designs` y `POST /product-pdf-designs/{id}` como `isTemplate`
  (boolean).
- Se devuelve en la lectura/listado (`is_template` del modelo, igual que ya pasa con `is_published`).
- Filtro nuevo en `GET /product-pdf-designs`: `isTemplate=1` / `isTemplate=0`.

**Validación:** si se manda `isTemplate: true` y el diseño tiene alguna página con `template_ref`
(sigue a otra plantilla), el back responde 422 — un diseño no puede ser plantilla y a la vez seguir
a otra. Mostrar el error de `errors.isTemplate`.

## 2. Campos a guardar al aplicar una plantilla a una página

### 2.1 En la página

```json
{
  "id": "page-1763...",
  "template_ref": {
    "design_id": 254,
    "page_id": "page-1762...",
    "removed_element_ids": ["el-1762...-7"]
  }
}
```

- `template_ref.design_id` / `template_ref.page_id`: qué página de qué diseño-plantilla sigue esta
  página.
- `template_ref.removed_element_ids`: ids **dentro de la plantilla** (`template_element_id`) de los
  elementos que el admin borró en ESTA página puntual, para que la próxima propagación no los
  vuelva a agregar. Se actualiza cada vez que el admin borra un elemento vinculado.

### 2.2 En cada elemento que vino de la plantilla

```json
{ "id": "el-1763...-9", "type": "text", "...": "...", "template_element_id": "el-1762...-4" }
```

`template_element_id` es el `id` del elemento **dentro de la página de la plantilla**
(`template_designId.data.pages[].elements[].id`). El `id` del elemento en el diseño es propio, no
se reutiliza el de la plantilla.

Un elemento **sin** `template_element_id` en una página vinculada es propio del diseño (agregado a
mano) — la propagación nunca lo toca ni lo borra.

### 2.3 En cada relación (`layout_groups`) que vino de la plantilla

`template_group_id`: el `id` de la relación dentro de la plantilla. Una relación sin este campo es
propia del diseño.

## 3. Qué manda la plantilla y qué es propio del diseño (ya implementado así, fijo)

**Todo o nada por elemento** — no hay override parcial por campo. Esto es lo que de verdad
implementó el back (sección 3 de `PDF_PLANTILLAS_DISENO.md`, tal cual, sin `template_overrides`):

| Tipo de elemento | Claves propias del diseño (se conservan) |
|---|---|
| Todos | `id`, `color`, `fill`, `background_image`, `border.color`, `text_stroke.color` |
| `icon` | `icon_id`, `theme_id`, `theme_icon_index`, `icon_svg`, `custom_icon_path`, `value_mode`, `editable_by_customer`, `editable_field`, `dynamic_attribute_id` |
| `text` | `content`, `value_mode`, `dynamic_field`, `variable_key`, `custom_variable`, `editable_by_customer` |

Todo lo demás de un elemento vinculado (posición, tamaño, rotación, `z_index`, `group_id`, forma de
la etiqueta, tipografía, líneas/caracteres por línea, tamaño de ícono, etc.) lo pisa la plantilla en
cada propagación — no hace falta, y no sirve de nada, mandar un valor distinto ahí para un elemento
vinculado: se va a pisar en el próximo guardado de la plantilla.

De la **página**, la plantilla manda en `sheet.width_cm`, `sheet.height_cm`, `margin_vertical_cm`,
`margin_horizontal_cm` y `cut_lines`. Son propios de la página: `sheet.background_color`,
`sheet.background_image` y `name`.

Al copiar un elemento de la plantilla, el back le saca `label_variant_ref` si lo tenía — una
variante de etiqueta que viva dentro de la plantilla no viaja a los diseños vinculados (ver
pregunta 4 de `PDF_PLANTILLAS_DISENO_BACK.md`: si se quiere que un cambio de variante llegue a los
diseños vinculados, alcanza con volver a guardar la plantilla).

## 4. Qué hace el front (lo mismo que ya tenían pensado en la sección 6 de su documento)

- **Aplicar plantilla** a una página (diseño existente o nuevo): emparejar las etiquetas y, dentro
  de cada una, sus elementos por tipo y orden de lectura (igual que al aplicar una variante),
  mostrar un preview de qué se reemplaza/agrega/sobra, y guardar los campos de la sección 2.
- **Página vinculada en el editor:** se edita todo como siempre, salvo que cualquier cambio en una
  clave que NO esté en la tabla de la sección 3 se va a perder en el próximo guardado de la
  plantilla — está bien avisar esto en la UI (ej. un ícono de "vinculado a plantilla" en la
  etiqueta/elemento). Si el admin borra un elemento vinculado, agregar su `template_element_id` a
  `template_ref.removed_element_ids` de la página.
- **"Desvincular de la plantilla"**: borrar `template_ref` de la página y `template_element_id`/
  `template_group_id` de todos sus elementos/relaciones. El contenido queda tal cual estaba — el
  back hace exactamente esto mismo del lado del servidor cuando se desmarca `isTemplate` o se borra
  la plantilla, así que el front puede ofrecerlo también como acción manual por página.
- **Antes de guardar una plantilla:** llamar a `GET /product-pdf-designs/{id}/template-usage` y
  avisar "esto va a actualizar N diseños" con la lista que devuelve:
  ```json
  { "data": [{ "id": 260, "name": "Termoadhesivas Dinosaurios", "pages": ["page-1763..."] }] }
  ```
- **Al guardar la plantilla** (`POST /product-pdf-designs/{id}` con `isTemplate: true`), la
  respuesta trae `metaData.updated_designs` con los diseños que se acaban de actualizar — mostrar
  una confirmación tipo "Se actualizaron 12 diseños".

## 5. Qué NO existe (no hace falta implementarlo)

- **`template_overrides`**: no se implementó. Retocar a mano un campo puntual de un elemento
  vinculado (ej. moverlo 2mm sin desvincularlo) no está soportado — la única forma de que un
  elemento vinculado no siga a la plantilla es sacarlo (`removed_element_ids`) y, si hace falta,
  agregar uno propio en su lugar (sin `template_element_id`).
- No hay comparación de "¿cambió la plantilla?" antes de propagar: CADA guardado de un diseño con
  `isTemplate: true` repropaga TODAS sus páginas vinculadas de nuevo, aunque el contenido de la
  plantilla no haya cambiado en los hechos.
- No hay rechazo por versión vieja (`updated_at`/409) si alguien tiene un diseño vinculado abierto
  mientras se guarda la plantilla — mismo criterio que se usó para las variantes de etiqueta: se
  acepta el riesgo por ahora, se agrega más adelante si en la práctica molesta.
