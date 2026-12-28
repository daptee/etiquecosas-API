# Exportación diaria de ventas a Google Sheets

Cada mañana el sistema agrega a las planillas de Google (la interna y las de proveedores) las ventas **aprobadas el día anterior** de los productos que tengan la exportación activa. Después borra las filas más viejas que la retención configurada en cada planilla.

Las planillas se arman de cero: se crea una planilla vacía en Drive, se comparte con la cuenta de servicio y se carga en el sistema. **El sistema crea solo las pestañas** (Textil, Vinilo y la propia de cada producto) **y sus encabezados** la primera vez que tiene ventas para escribir. La pestaña "Hoja 1" que trae Google por defecto se puede borrar.

Después las pueden editar a mano. El proceso está pensado para convivir con eso:

- **Ubica las columnas por el texto del encabezado** (fila 1), no por posición. Si mueven columnas o agregan las suyas, se sigue escribiendo en el lugar correcto. Al comparar no importan mayúsculas ni tildes.
- **Las columnas que faltan se agregan al final**, sin tocar las existentes.
- **Las filas se agregan abajo de todo**, sin pisar nada.
- **Solo borra filas de las pestañas que maneja el sistema** (Textil, Vinilo y las propias de cada producto configurado), y solo si la columna "Fecha" tiene una fecha que se puede leer y es anterior a la retención. Las filas sin fecha no se tocan.
- Cada línea de venta se escribe **una sola vez**. Si el proceso corre dos veces, no se duplica. Si falla (por ejemplo, porque la planilla no está compartida), se reintenta en la corrida siguiente.

> Si renombran la columna **Fecha**, el borrado automático deja de funcionar en esa pestaña y el sistema crea una columna "Fecha" nueva al final.

## Qué se exporta

| Columna | Cuándo |
|---|---|
| Fecha | siempre (fecha de aprobación de la venta) |
| Pedido | siempre (nro de venta) |
| Producto | en las pestañas Textil / Vinilo, o en la pestaña propia si recibe ventas de combos |
| Cantidad | si la cantidad es "en columna". Si es "en filas", se repite la fila una vez por unidad |
| Nombre, Apellido, Texto, Lista, Color, Ícono | un dato de personalización por columna (solo los que vinieron cargados) |
| Un atributo por columna | por ejemplo "Gama de color". Si se llama igual que un dato de personalización, queda "Color (atributo)" |

Entran las ventas cuya **primera aprobación** fue ese día (de 00:00 a 23:59, hora argentina) y que hoy no estén Canceladas, Pendientes de pago ni con Pago rechazado.

## Puesta en marcha (una sola vez)

1. **Planillas**: crear en Drive una planilla vacía para uso interno y una por cada proveedor.
2. **Google Cloud**: crear un proyecto, habilitar **Google Sheets API** y crear una **cuenta de servicio** (Service Account). Generar una clave JSON.
3. **Servidor**: subir el JSON a `storage/app/google/service-account.json`. Si va en otra ruta, setear `GOOGLE_SHEETS_CREDENTIALS=/ruta/al/archivo.json` en `.env`. No va al repo.
4. **Compartir cada planilla** (la interna y la de cada proveedor) con el email de la cuenta de servicio, **como Editor**. El email aparece en `GET /api/sheet-exports/service-account`.
5. `php artisan migrate`
6. Cargar las planillas desde el panel y probar el acceso (`POST /destinations/{id}/test`).
7. **Cron del hosting**: agregar un cron diario a la mañana (por ejemplo, 07:00) igual que los otros:
   `GET https://<api>/api/export-sales-sheets`
   Opcional: si se setea `GOOGLE_SHEETS_CRON_TOKEN` en `.env`, la URL tiene que llevar `?token=<valor>`.

Comando equivalente, útil para probar o re-correr un día:

```bash
php artisan sheets:export-sales                    # ayer
php artisan sheets:export-sales --date=2026-12-20  # un día puntual (no duplica lo ya exportado)
php artisan sheets:export-sales --dry-run          # muestra qué escribiría, sin tocar nada
php artisan sheets:export-sales --skip-cleanup     # no borra filas viejas
```

## Endpoints para el front

Todos con `jwt.auth` y prefijo `/api/sheet-exports`. Las respuestas usan el formato habitual (`message`, `data`, `metaData`).

### Cuenta de servicio

`GET /service-account` → `{ configured: bool, email: string|null }`

Conviene mostrar el email en la pantalla de planillas, con el texto "Compartí la planilla como Editor con este email".

### Planillas (destinos)

| Método | Ruta | |
|---|---|---|
| GET | `/destinations?type=internal\|supplier` | listado (incluye `product_configs_count` y `url`) |
| GET | `/destinations/{id}` | detalle con los productos que la usan |
| POST | `/destinations` | crear |
| PUT | `/destinations/{id}` | editar |
| DELETE | `/destinations/{id}` | borrar (los productos que la usaban quedan sin planilla y no se exportan) |
| POST | `/destinations/{id}/test` | prueba de acceso: devuelve `{ title, tabs[] }`, o 422 si no está compartida |

Body de POST/PUT:

```json
{
  "name": "Planilla interna",
  "type": "internal",
  "spreadsheet": "https://docs.google.com/spreadsheets/d/1AbC.../edit#gid=0",
  "textilTab": "Textil",
  "viniloTab": "Vinilo",
  "retentionMonths": 2,
  "isActive": true
}
```

- `spreadsheet`: se puede pegar la URL completa o solo el ID.
- `textilTab` / `viniloTab`: solo para `internal`. Son opcionales, y por defecto valen "Textil" y "Vinilo". Si después renombran la pestaña en Google, hay que actualizar el nombre acá; si no, el sistema crea otra pestaña con el nombre viejo.
- `retentionMonths`: de 1 a 36. Si no se manda, el valor por defecto es 2 para la interna y 3 para las de proveedor.

### Configuración por producto

`GET /products/{productId}` → configuración actual (si nunca se configuró, devuelve los valores por defecto con `enabled: false`).

`PUT /products/{productId}`:

```json
{
  "enabled": true,
  "sheetDestinationId": 1,
  "tab": "textil",
  "ownTabName": null,
  "quantityMode": "column",
  "applyToCombos": true,
  "comboProductIds": [79, 141]
}
```

| Campo | Valores | Notas |
|---|---|---|
| `enabled` | bool | |
| `sheetDestinationId` | id | obligatorio si `enabled` |
| `tab` | `textil` / `vinilo` / `own` | Solo si la planilla es interna. Si es de proveedor, el back guarda siempre `own`. En el front, ocultar el selector cuando la planilla elegida es de proveedor |
| `ownTabName` | string, máx. 100 | nombre de la pestaña propia. Vacío = nombre del producto |
| `quantityMode` | `column` / `rows` | "Cantidad en columna" o "una fila por unidad" |
| `applyToCombos` | bool | |
| `comboProductIds` | ids de productos | Combos cuyas ventas también se vuelcan en la planilla/pestaña de este producto. Mostrar el selector solo si `applyToCombos` |

### Ejecución manual y log

- `POST /run` `{ "date": "2026-12-20", "dryRun": true, "cleanup": false }`: corre la exportación de ese día (por defecto, ayer). Con `dryRun` devuelve las filas que escribiría, sin tocar la planilla. Sirve para el botón "Vista previa" o "Exportar ahora".
- `GET /logs?status=error&saleId=&destinationId=&quantity=50&page=1`: qué se exportó y dónde, y los errores con su mensaje.
