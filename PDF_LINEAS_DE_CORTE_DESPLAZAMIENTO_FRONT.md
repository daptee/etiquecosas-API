# Líneas de corte: desplazamiento en mm y grosor fijo (front)

Dos cambios en la configuración de líneas de corte de cada página del editor de PDFs:

1. **Campo nuevo "Desplazar línea (mm)"**: mueve todas las líneas de corte de la página hacia afuera o hacia adentro.
2. **Se quita el campo de grosor**: el grosor es fijo de 0.2 mm.

El back ya está listo: el PDF de corte (`/product-pdf-designs/{id}/preview?cut_lines=1`) y los pliegos ya usan los dos cambios. No hay cambios en la base de datos ni endpoints nuevos.

## 1. Desplazar línea (mm)

### Dónde se guarda

Va en `data.pages[].cut_lines`, junto a lo que ya se guarda:

```json
"cut_lines": {
  "enabled": true,
  "color": { "mode": "hex", "value": "#FF00FF" },
  "offset_mm": 1.5
}
```

| Campo | Tipo | Default | Descripción |
|---|---|---|---|
| `offset_mm` | número, admite decimales y negativos | `0` | Positivo lleva la línea hacia afuera y negativo hacia adentro. |

- El rango es de −50 a 50. Si se manda algo fuera de rango, el back lo recorta a ±50.
- Si no es un número, el back usa `0`.
- Las páginas que ya existen no lo tienen, así que se toman como `0` y no cambian.

### El campo en `PageConfig.vue`

- Etiqueta: **"Desplazar línea (mm)"**.
- Input numérico, con paso de `0.1`, mínimo `-50`, máximo `50` y valor inicial `0`.
- Texto de ayuda: *"Positivo: hacia afuera. Negativo: hacia adentro."*
- Mostrarlo solo con las líneas de corte activadas (`cut_lines.enabled`), igual que el color.
- Si el campo queda vacío, guardar `0`.

### Cómo afecta la línea

`offset_mm` se aplica a **todas** las etiquetas de la página: los elementos `type: "background"` que no tienen `cut_line: "hidden"`. Se **suma** al desplazamiento propio de cada etiqueta (`cut_vertical_cm` y `cut_horizontal_cm`), que sigue funcionando igual.

Para que el canvas del editor coincida con el PDF, la línea de cada etiqueta se calcula así (todo en cm):

```js
const offsetCm = (Number(page.cut_lines?.offset_mm) || 0) / 10

const v = (el.cut_vertical_cm ?? 0) + offsetCm     // bordes de arriba y abajo
const h = (el.cut_horizontal_cm ?? 0) + offsetCm   // bordes izquierdo y derecho

// Caja de la línea: mismo centro que la etiqueta, mínimo 0.1 cm.
const w  = Math.max(0.1, el.width_cm  + 2 * h)
const hh = Math.max(0.1, el.height_cm + 2 * v)
const cx = el.x_cm + el.width_cm / 2
const cy = el.y_cm + el.height_cm / 2
const x  = cx - w / 2
const y  = cy - hh / 2
```

Es la misma fórmula que ya usan `cut_vertical_cm` y `cut_horizontal_cm`. Solo cambia que se les suma `offsetCm`. Si el canvas ya dibuja esos dos campos, alcanza con sumarles el desplazamiento.

Según la forma:

| Forma | Línea |
|---|---|
| `rect` | Rectángulo `x, y, w, hh`. Ver el radio abajo. |
| `circle` | Elipse con centro `cx, cy` y radios `w / 2`, `hh / 2`. |
| `custom` | El contorno (`outline_svg`) escalado a la caja `x, y, w, hh`. |

Radio de las esquinas en `rect`: el radio de la etiqueta (`base`) crece o se achica con el desplazamiento:

```js
// base: 0 con radius_mode "straight";
//       min(width_cm, height_cm) * (radius_pct ?? 14) / 100 con "rounded";
//       si no, el radio de la forma (resolved_shape_corner_radius_cm).
const radius = base > 0 ? Math.max(0, base + Math.min(v, h)) : 0
```

La rotación (`rotation_deg`) se aplica después, sobre el centro `cx, cy`, igual que hoy.

**Ejemplo:** una etiqueta de 40 × 20 mm con `offset_mm: 2` tiene una línea de 44 × 24 mm. Con `offset_mm: -1.5`, la línea es de 37 × 17 mm. En los dos casos tiene el mismo centro.

### Páginas prestadas (`source`)

Una página con `source: { designId, pageId }` toma todo `cut_lines` de la página origen, incluido `offset_mm`. El campo se edita en la página origen. En la prestada se muestra el valor de la origen, igual que el resto de `cut_lines`.

## 2. Quitar el grosor

- Sacar el campo de grosor de `PageConfig.vue`. Hoy muestra `width_cm`, por ejemplo `0.02`.
- El grosor es fijo: **0.2 mm**, es decir `0.02` cm. Si el canvas dibuja la línea con un grosor, usar ese valor fijo.
- No hace falta borrar `width_cm` de los diseños ya guardados: el back lo ignora. Tampoco hace falta seguir mandándolo.

## 3. Pliegos

- **Grosor**: sacar el campo de grosor de la configuración de líneas de corte del pliego. El grosor es fijo de 0.2 mm, y si se manda `cutLines.width_cm`, se ignora.
- **Desplazamiento**: no hay que hacer nada. Las líneas que el pliego toma de los diseños ya vienen con el `offset_mm` de su página. Esto incluye las etiquetas de cada hoja, los lugares que toman las líneas de otro diseño y los diseños ubicados libremente. Los endpoints de líneas (`/pliegos/{id}/cut-lines`, `/pliegos/sheet-cut-lines` y `/pliegos/design-cut-lines`) también las devuelven ya desplazadas.

## Checklist

- [ ] `PageConfig.vue`: quitar el campo de grosor.
- [ ] `PageConfig.vue`: agregar "Desplazar línea (mm)", que se guarda en `page.cut_lines.offset_mm`.
- [ ] Canvas del editor: sumar `offset_mm / 10` a `cut_vertical_cm` y `cut_horizontal_cm` al dibujar la línea, y usar grosor fijo de 0.02 cm.
- [ ] Pliegos: quitar el campo de grosor.
- [ ] Probar: poner `offset_mm` en 3 y en −2, descargar "Líneas de corte" y comprobar que el PDF coincide con lo que se ve en el editor.
