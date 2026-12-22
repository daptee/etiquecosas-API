# PDFs acumulables: flag de vista previa en la web

## Contexto

Cada PDF asignado a un producto (`ProductPdfDesign`) puede ser de dos tipos, según su columna `fill_mode`:

- `single` (normal): el PDF se genera completo en cada pedido.
- `accumulating` (acumulable): el PDF se va completando página a página con los pedidos del día.

El endpoint de detalle de producto ya devolvía estos diseños, pero **no indicaba cuál era acumulable**, y no existía forma de decidir si la web debía o no renderizar la vista previa de un diseño acumulable puntual. Esto ya se corrigió en el backend; esta guía es para consumir los cambios desde el front.

### Bug de origen (ya corregido)

El `fill_mode` (la columna que distingue `single` de `accumulating`) existía en la base hace tiempo, pero el `select` del eager-load de `pdfDesigns` en `ProductController::show()` y `ProductController::slug()` solo pedía `id, label_shape_id, name, data` — nunca incluía `fill_mode`. Por eso la columna ni siquiera llegaba al modelo cargado, y no había forma de derivar si un diseño era acumulable desde ese endpoint, aunque la lógica (`ProductPdfDesign::esAcumulable()`) ya existiera y se usara en otras partes del backend (generación real del PDF, admin). Se agregó `fill_mode` al `select` y ahora el detalle de producto expone tanto el valor crudo (`fill_mode`) como el booleano derivado (`es_acumulable`).

## 1. Nuevos campos en el detalle de producto

Endpoints afectados (sin cambios de URL ni de auth, solo de payload):

- `GET /api/v1/products/{id}`
- `GET /api/v1/products/slug/{slug}`

Cada elemento de `data.pdf_designs[]` ahora incluye `fill_mode` y dos campos más:

```json
{
  "data": {
    "id": 1291,
    "name": "Etiquetas temáticas - LLAMAS",
    "pdf_designs": [
      {
        "id": 196,
        "label_shape_id": 3,
        "name": "Diseño acumulable navideño",
        "data": { "pages": [ /* ... */ ] },
        "fill_mode": "accumulating",
        "es_acumulable": true,
        "mostrar_preview_pdf_acumulable": false
      },
      {
        "id": 34,
        "label_shape_id": 3,
        "name": "Etiqueta normal",
        "data": { "pages": [ /* ... */ ] },
        "fill_mode": "single",
        "es_acumulable": false,
        "mostrar_preview_pdf_acumulable": true
      }
    ]
  }
}
```

- **`fill_mode`** (`string`): valor crudo de la columna, `"single"` o `"accumulating"`. Se expone por si hace falta el dato original, pero para decidir UI conviene usar `es_acumulable` en vez de comparar este string a mano.
- **`es_acumulable`** (`boolean`): `true` si ese diseño puntual es acumulable, calculado a partir de `fill_mode`.
- **`mostrar_preview_pdf_acumulable`** (`boolean`): **por diseño** (no es un interruptor global del sitio). Indica si la web debe mostrar la vista previa (`data.pages`) de ESE diseño puntual cuando `es_acumulable` es `true`. Cada diseño acumulable configura el suyo de forma independiente desde el editor de diseños del admin. Para diseños `single` siempre viene en `true` (el valor por defecto de la columna) y no debería usarse para ocultar nada, ya que no aplica a diseños normales.

`data` (las páginas del diseño) **siempre viaja completo**, incluso cuando `mostrar_preview_pdf_acumulable` es `false`. La decisión de ocultar la vista previa es responsabilidad del front: por diseño, el backend no filtra nada automáticamente, para no tener que volver a tocar el backend si mañana cambia el criterio de "qué significa ocultar".

### Lógica sugerida en la web de clientes

```js
const mostrarPreview = !design.es_acumulable || design.mostrar_preview_pdf_acumulable;
```

Para diseños normales (`es_acumulable: false`) esto siempre da `true` (sin cambios de comportamiento). Para un diseño acumulable puntual, depende de lo que se haya configurado para ESE diseño.

## 2. Dónde se edita `mostrar_preview_pdf_acumulable`

Es una columna más de `ProductPdfDesign` (tabla `product_pdf_designs`), igual que `fill_mode`. Se edita desde el mismo lugar donde hoy se edita el modo de llenado del diseño (editor de diseños del admin):

- `PUT /product-pdf-designs/{id}` — body: `{ "mostrarPreviewPdfAcumulable": false, ... }` (junto a los demás campos del diseño, mismo patrón que `fillMode`).

No hace falta mandar este campo en cada guardado: si se omite, se conserva el valor que ya tenía el diseño.

## 3. UI sugerida para el admin

En la pantalla donde ya se configura `fillMode`/el modo de llenado del diseño (acumulable vs normal), agregar un toggle que solo aparezca o tenga efecto cuando el diseño es acumulable:

> ☐ Mostrar vista previa de este PDF acumulable en la web

Es por diseño individual, no un ajuste global del sitio.

## 4. Valor por defecto

La columna tiene `DEFAULT 1` (`true`) en la base, así que todos los diseños existentes (y los nuevos que se creen) muestran su vista previa hasta que alguien la desactive explícitamente para ese diseño puntual.
