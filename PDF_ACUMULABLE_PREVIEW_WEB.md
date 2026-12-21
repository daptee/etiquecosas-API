# PDFs acumulables: flag de vista previa en la web

## Contexto

Cada PDF asignado a un producto (`ProductPdfDesign`) puede ser de dos tipos, según su columna `fill_mode`:

- `single` (normal): el PDF se genera completo en cada pedido.
- `accumulating` (acumulable): el PDF se va completando página a página con los pedidos del día.

El endpoint de detalle de producto ya devolvía estos diseños, pero **no indicaba cuál era acumulable**, y no existía forma de decidir si la web debía o no renderizar la vista previa de un diseño acumulable. Esto ya se corrigió en el backend; esta guía es para consumir los cambios desde el front.

### Bug de origen (ya corregido)

El `fill_mode` (la columna que distingue `single` de `accumulating`) existía en la base hace tiempo, pero el `select` del eager-load de `pdfDesigns` en `ProductController::show()` y `ProductController::slug()` solo pedía `id, label_shape_id, name, data` — nunca incluía `fill_mode`. Por eso la columna ni siquiera llegaba al modelo cargado, y no había forma de derivar si un diseño era acumulable desde ese endpoint, aunque la lógica (`ProductPdfDesign::esAcumulable()`) ya existiera y se usara en otras partes del backend (generación real del PDF, admin). Se agregó `fill_mode` a ambos `select` y ahora el detalle de producto expone tanto el valor crudo (`fill_mode`) como el booleano derivado (`es_acumulable`).

## 1. Nuevos campos en el detalle de producto

Endpoints afectados (sin cambios de URL ni de auth, solo de payload):

- `GET /api/v1/products/{id}`
- `GET /api/v1/products/slug/{slug}`

Cada elemento de `data.pdf_designs[]` ahora incluye `fill_mode` (ya existía en la base, pero no viajaba en este endpoint) y dos campos nuevos calculados por el backend:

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
        "mostrar_preview_pdf_acumulable": true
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
- **`es_acumulable`** (`boolean`): `true` si ese diseño puntual es acumulable, calculado a partir de `fill_mode`. Es por diseño, no global.
- **`mostrar_preview_pdf_acumulable`** (`boolean`): interruptor **global** del sitio (mismo valor en todos los diseños de todos los productos). Indica si la web debe mostrar la vista previa (`data.pages`) cuando `es_acumulable` es `true`.

`data` (las páginas del diseño) **siempre viaja completo**, incluso cuando `mostrar_preview_pdf_acumulable` es `false`. La decisión de ocultar la vista previa es responsabilidad del front: por diseño, el backend no filtra nada automáticamente, para no tener que volver a tocar el backend si mañana cambia el criterio de "qué significa ocultar".

### Lógica sugerida en la web de clientes

```js
const mostrarPreview = !design.es_acumulable || design.mostrar_preview_pdf_acumulable;
```

Para diseños normales (`es_acumulable: false`) esto siempre da `true` (sin cambios de comportamiento). Para diseños acumulables, depende del interruptor global.

## 2. Dónde vive el interruptor global (`mostrar_preview_pdf_acumulable`)

No es una tabla nueva: se guarda dentro de la configuración general del sitio, que ya existe y ya tiene pantalla en el admin.

- **Lectura pública** (para que el front sepa su valor sin estar logueado, si hiciera falta en otro contexto): `GET /api/v1/general-content`
- **Lectura/escritura admin** (JWT): `GET|POST|PUT /api/general-content`

Estructura esperada dentro de `content`:

```json
{
  "upper_banner": [ /* ... */ ],
  "location": { /* ... */ },
  "newsletter": "...",
  "configuracion": {
    "mostrar_preview_pdf_acumulable": true
  }
}
```

### ⚠️ Importante: `PUT /api/general-content` reemplaza TODO el contenido

El endpoint de actualización **no mergea**, hace `content = $body.content` directo. Si el admin del front solo envía `{ "content": { "configuracion": { "mostrar_preview_pdf_acumulable": false } } }`, se **pierden** `upper_banner`, `location`, `newsletter` y cualquier otra clave existente.

Flujo correcto al guardar el toggle desde el admin:

1. `GET /api/general-content` → traer el `content` completo actual.
2. Modificar solo `content.configuracion.mostrar_preview_pdf_acumulable`.
3. `PUT /api/general-content` con el `content` completo (todas las claves, no solo `configuracion`).

Si `general-content` todavía no tiene ningún registro (`GET` devuelve `data: null`), usar `POST` en vez de `PUT` para crearlo.

## 3. UI sugerida para el admin

Un toggle simple, por ejemplo dentro de la misma pantalla donde ya se edita "Contenido general" (banner, ubicación, newsletter):

> ☐ Mostrar vista previa de PDFs acumulables en la web

Es un único interruptor para todo el sitio, no por producto ni por diseño individual.

## 4. Valor por defecto

Si la clave `configuracion.mostrar_preview_pdf_acumulable` todavía no existe (sitio recién migrado, nadie la tocó), el backend devuelve `true` — comportamiento actual sin cambios hasta que alguien explícitamente la desactive.
