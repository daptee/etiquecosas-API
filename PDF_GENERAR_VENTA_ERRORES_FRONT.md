# Generar PDF de una venta: manejo de errores

Endpoint: `GET /api/sales/generate-pdf/{id}` (botón "Generar PDF" del admin de ventas).

## Qué cambió

Antes el endpoint respondía **siempre 200** con `"PDF generado correctamente"`, aunque no se hubiera generado ningún PDF: los errores solo quedaban en el log del servidor. Ahora responde con error cuando algo falla o cuando no se genera nada, y explica el motivo.

Además, los PDFs de **diseños acumulables** (el PDF del día que se va completando con los pedidos) ahora se devuelven en un campo propio, `acumulables_paths`. Antes no aparecían en ningún lado de la respuesta.

## Respuestas posibles

| Código | Cuándo | Qué mostrar |
|---|---|---|
| **200** | Se generó todo lo que correspondía. | Éxito. Si `metaData.avisos` no está vacío, mostrar los avisos como advertencia. |
| **422** | No hubo errores, pero no se generó ningún PDF (ej. el producto no tiene diseño vinculado para esa variante). | Advertencia con `message`. |
| **500** | Falló la generación de al menos un PDF (puede que otros sí se hayan generado). | Error con `message`. El detalle por línea está en `data.errores`. |

> **Ojo con la clave:** en el 200 el detalle viene en `metaData` (porque `data` es la venta). En el 422 y el 500 el mismo detalle viene en `data`.

### 200: éxito

```json
{
  "message": "PDF generado correctamente [DEBUG-ICON-FIX-2026-09-29]",
  "data": { "id": 1234, "products": [ ... ] },
  "metaData": {
    "pdf_paths": ["/.../pdf/14-12-2026/1234-Juan-Perez.pdf"],
    "acumulables_paths": ["/.../pdf/disenos-acumulables/42/14-12-2026.pdf"],
    "errores": [],
    "avisos": [],
    "debug_icon_fix": []
  }
}
```

- `pdf_paths`: PDFs propios del pedido.
- `acumulables_paths`: PDF del día de cada diseño acumulable al que se sumó el pedido. Ese PDF es compartido con los otros pedidos del día, no es solo de esta venta.
- `avisos`: líneas de la venta que no generaron nada porque no tienen diseño configurado, mientras otras líneas sí generaron. No es un error, pero conviene mostrarlo.
- Sellos, bandas y cintas no devuelven path: se suman a su PDF del día como siempre. Por eso una venta que tiene solo esos productos puede responder 200 con `pdf_paths` vacío. Es normal.

### 422: no se generó ningún PDF

```json
{
  "message": "No se generó ningún PDF para la venta: Producto #51529 (Etiquetas escolares), variante #880 [línea #9876]: No hay diseño publicado vinculado a este producto / variante #880 ni temática legacy que coincida",
  "data": {
    "pdf_paths": [],
    "acumulables_paths": [],
    "errores": [],
    "avisos": [
      "Producto #51529 (Etiquetas escolares), variante #880 [línea #9876]: No hay diseño publicado vinculado a este producto / variante #880 ni temática legacy que coincida"
    ],
    "debug_icon_fix": []
  }
}
```

### 500: error al generar

```json
{
  "message": "No se pudieron generar todos los PDFs de la venta: Producto #51529 (Etiquetas escolares), variante #880 [línea #9876]: Diseño acumulable #42 (Banda genérica): No se generó el PDF del diseño acumulable #42 (14-12-2026): no se encontró la etiqueta (elemento background) 'bg-2' en la página del diseño",
  "data": {
    "pdf_paths": ["..."],
    "acumulables_paths": [],
    "errores": [
      "Producto #51529 (Etiquetas escolares), variante #880 [línea #9876]: Diseño acumulable #42 (Banda genérica): No se generó el PDF del diseño acumulable #42 (14-12-2026): no se encontró la etiqueta (elemento background) 'bg-2' en la página del diseño"
    ],
    "avisos": [],
    "debug_icon_fix": []
  }
}
```

Un 500 puede ser parcial: `data.pdf_paths` lista lo que sí se generó. Igual hay que mostrarlo como error, porque al generar se borran los PDFs anteriores de la venta y faltan los de las líneas que fallaron.

Si el error es inesperado (por ejemplo, la venta no existe), la respuesta trae solo `message` y no trae `data`:

```json
{ "message": "Error al generar PDF: No query results for model [App\\Models\\Sale] 1234" }
```

## Formato de cada mensaje

Cada entrada de `errores` y `avisos` empieza con la línea de la venta a la que corresponde:

```
Producto #<product_id> (<nombre>), variante #<variant_id> [línea #<id de la línea de venta>]: <motivo>
```

Así se puede mostrar en qué producto de la venta está el problema sin cruzar datos.

Motivos más comunes:

| Motivo | Qué revisar |
|---|---|
| `No hay diseño publicado vinculado a este producto / variante #X ni temática legacy que coincida` | El producto no tiene diseño vinculado para esa variante, o el diseño no está publicado o activo. |
| `El pedido no tiene nombre ...` (diseño acumulable) | La línea no tiene nombre/apellido en el formulario ni comentario. |
| `no se encontró la etiqueta (elemento background) ...` (diseño acumulable) | El vínculo apunta a una etiqueta que ya no existe en la página del diseño. |
| `El diseño #X no generó ningún PDF` | El diseño vinculado está vacío o mal armado. |
| `error agregando sello / banda / etiqueta de cinta ...` | Falló la generación de sellos, bandas o cintas. |

## Sugerencia de manejo en el front

```js
try {
  const res = await api.get(`/sales/generate-pdf/${saleId}`);
  const { avisos = [] } = res.data.metaData ?? {};
  toast.success('PDF generado');
  if (avisos.length) toast.warning(avisos.join('\n'));
} catch (err) {
  const status = err.response?.status;
  const body = err.response?.data ?? {};
  const detalle = [...(body.data?.errores ?? []), ...(body.data?.avisos ?? [])];

  if (status === 422) {
    toast.warning(detalle.length ? detalle.join('\n') : body.message);
  } else {
    toast.error(detalle.length ? detalle.join('\n') : (body.message ?? 'Error al generar PDF'));
  }
}
```

Si los mensajes son largos para un toast, conviene un modal o una lista con un renglón por línea de la venta.

## Lo que no cambia

- `GET /api/sales/generate-pdf/{id}` sigue siendo la misma URL y el mismo método.
- En el 200, `data` sigue siendo la venta con sus productos y `metaData.pdf_paths` sigue existiendo.
- Generación masiva (`POST /generate-bulk-pdfs`) y regenerar desde Directorios PDF no cambian por ahora.
