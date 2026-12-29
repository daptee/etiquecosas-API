# Validación del carrito al crear la venta

## Contexto

Un cliente puede armar el carrito hoy y confirmarlo días después. En el medio el admin pudo cambiar el producto: el precio, el estado, una variante o la personalización. Hasta ahora el back creaba la venta con los datos viejos que mandaba el front.

Ahora `POST /v1/sales` valida cada producto del carrito contra los datos actuales del admin. Si algo no coincide, **la venta no se crea** y el back responde un `422` con el código `CART_OUT_OF_DATE` y el detalle de qué cambió en cada producto.

- **No cambia nada del carrito ni del request.** Se sigue mandando lo mismo de siempre.
- En ventas **minoristas** se valida todo lo de este documento. En las **mayoristas** (`channel_id = 4`) solo se valida el precio: ver [Ventas mayoristas](#ventas-mayoristas).
- La validación corre antes de crear el cliente o la venta, así que si rebota no queda nada a medio crear y se puede reintentar.

---

## Qué hay que hacer en el front

1. Al confirmar la compra, si `POST /v1/sales` responde **422** con `data.code === "CART_OUT_OF_DATE"`:
   - **No** ir a Mercado Pago.
   - Mostrarle al cliente que algunos productos cambiaron, con los mensajes de `data.errors`.
   - Volver a pedir los productos afectados (`GET` del producto) para actualizar el carrito: precio nuevo, variantes y opciones disponibles, campos de personalización.
   - Si el producto ya no está disponible, sacarlo del carrito o pedirle al cliente que lo saque.
2. Cuando el cliente revisó el carrito, volver a confirmar normalmente.

---

## Formato de la respuesta

```json
{
  "message": "Algunos productos del carrito cambiaron. Revisalo antes de confirmar la compra.",
  "data": {
    "code": "CART_OUT_OF_DATE",
    "errors": {
      "products.0.unit_price": [
        "El precio de \"Etiquetas para frascos\" cambió: ahora es $24.053,00."
      ],
      "products.2.customization_data": [
        "Falta completar el nombre de \"Botinero personalizado\".",
        "El apellido de \"Botinero personalizado\" admite hasta 15 caracteres."
      ]
    }
  }
}
```

- `data.errors` tiene la misma forma que los errores de validación de Laravel: clave → lista de mensajes.
- La clave es `products.N.campo`, donde **`N` es la posición del producto en el array `products` que mandó el front** (empieza en 0). Con eso se sabe qué línea del carrito marcar.
- Los mensajes ya están en español y se pueden mostrar tal cual.
- Puede venir más de una clave y más de un mensaje por clave.

> ⚠️ Ojo con la ubicación de los errores: en este caso vienen en **`data.errors`**. En los errores de validación comunes (campos faltantes, formato inválido) vienen en **`errors`**, en la raíz de la respuesta. Ver la tabla del final.

---

## Errores posibles

### `products.N.product_id`: el producto ya no está disponible

| Mensaje | Cuándo |
|---|---|
| `El producto "X" ya no está disponible.` | El producto ya no está **Publicado** (pasó a Borrador o Pausado). |
| `El producto ya no está disponible.` | El producto se borró (por eso el mensaje no trae el nombre). |

**Qué hacer:** sacar el producto del carrito. Cuando aparece este error no se valida nada más de esa línea.

### `products.N.variant_id`: la variante cambió

| Mensaje | Cuándo |
|---|---|
| `La variante elegida de "X" ya no está disponible.` | La variante se borró o no pertenece a ese producto. |
| `El producto "X" ya no tiene variantes.` | El producto pasó a ser simple y el carrito manda `variant_id`. |

**Qué hacer:** volver a pedir el producto y que el cliente elija una variante de nuevo (o ninguna, si ya no tiene). Cuando aparece este error no se valida nada más de esa línea.

### `products.N.selected_attributes`: las opciones "Todos" cambiaron

Aplica a las variantes con atributos comodín ("Todos"), donde el cliente elige el valor. Ver [VARIANTES_TODOS.md](VARIANTES_TODOS.md).

| Mensaje | Cuándo |
|---|---|
| `Falta elegir una opción para "X".` | La variante tiene un atributo "Todos" y el carrito no manda la elección en `selected_attributes`. También pasa si el admin agregó un atributo "Todos" después de que se armó el carrito. |
| `Una de las opciones elegidas para "X" ya no está disponible.` | El valor elegido ya no está entre los valores habilitados del atributo. |
| `Las opciones de "X" cambiaron.` | El carrito manda una elección de un atributo que la variante ya no tiene como "Todos". |

**Qué hacer:** volver a pedir el producto y que el cliente elija de nuevo las opciones.

> ⚠️ Importante: ahora **siempre** hay que mandar en `selected_attributes` una elección por cada atributo "Todos" de la variante: `{ "attribute_id": ..., "attribute_value_id": ... }`. Si algún flujo del front no la manda, esas ventas van a rebotar.

### `products.N.unit_price`: el precio cambió

| Mensaje | Cuándo |
|---|---|
| `El precio de "X" cambió: ahora es $Y.` | El `unit_price` que mandó el front difiere en más de **$1** del precio actual. |

El precio actual se calcula así:

1. Si la línea tiene variante y la variante tiene precio propio (> 0), se usa el precio de la variante. Si no, el del producto.
2. Si ese precio tiene **precio de oferta** (`discounted_price` > 0 y menor al precio) y hoy está dentro de `discounted_start` / `discounted_end` (inclusive), se usa el precio de oferta.

Se tolera hasta $1 de diferencia por unidad, por el redondeo a pesos enteros. Típicamente este error aparece porque subió el precio o porque terminó (o empezó) una oferta entre que se armó el carrito y se confirmó.

**Qué hacer:** actualizar el precio de la línea con el del producto, recalcular el subtotal y los cupones, y mostrárselo al cliente antes de volver a confirmar.

### `products.N.customization_data`: la personalización cambió

Se valida contra la configuración de personalización actual del producto (`customization` en el admin).

**Campos de texto:** nombre (`form.name`), apellido (`form.lastName`), texto (`form.text`) y listado (`form.list`).

| Mensaje | Cuándo |
|---|---|
| `"X" ya no lleva {nombre/apellido/texto/listado} en la personalización.` | El campo viene completo pero el admin lo desactivó, o el producto dejó de ser personalizable. |
| `Falta completar el {nombre/apellido/texto/listado} de "X".` | El campo está activo, es **obligatorio** y viene vacío. También pasa si el admin lo agregó como obligatorio después de que se armó el carrito. |
| `El {nombre/apellido/texto} de "X" admite hasta N caracteres.` | El valor supera el máximo de caracteres configurado. El listado no tiene máximo. |

**Color e ícono:**

| Mensaje | Cuándo |
|---|---|
| `El color elegido para "X" ya no está disponible.` | La opción de color está activa, el producto tiene una lista de colores permitidos y el color elegido (`color.id`) ya no está en esa lista. |
| `El ícono elegido para "X" ya no está disponible.` | Lo mismo para el ícono (`icon.id`). |

Si la opción de color o ícono está desactivada en el producto, lo que mande el front en `color` / `icon` se ignora y no da error.

**Qué hacer:** volver a pedir el producto, mostrarle al cliente el formulario de personalización actualizado y que lo complete o corrija.

### `subtotal`: el subtotal no coincide

| Mensaje | Cuándo |
|---|---|
| `El subtotal ($A) no coincide con la suma de los productos ($B).` | `subtotal` difiere en más de $1 de la suma de `unit_price × quantity` de todos los productos. |

Esta clave no lleva `products.N.` adelante. No es un cambio del admin sino un error de cálculo del front: el `subtotal` tiene que ser la suma de las líneas **antes** de cupones y envío. Lo normal es que salga junto con un error de precio, si el front actualizó un precio pero no recalculó el subtotal.

---

## Cupones, envío y estado de la venta

El back también recalcula lo que no es precio de producto. Estos errores vienen con el texto en `message` y el código en `data.code`:

| `data.code` | Cuándo | Qué hacer |
|---|---|---|
| `COUPON_INVALID` | El cupón no existe, venció, llegó al máximo de usos, está repetido, no llega al monto mínimo o el `discount_amount` es mayor al que corresponde. | Mostrar `message`, quitar el cupón y recalcular el total. |
| `SHIPPING_OUT_OF_DATE` | El `shipping_cost` no es una tarifa vigente para ese código postal, o llega en $0 sin alcanzar el mínimo de envío gratis (subtotal menos descuentos). | Usar `data.shipping_cost`, que es el costo vigente, mostrar el nuevo total y volver a confirmar. |
| `WHOLESALE_NOT_ALLOWED` | `channel_id = 4` y el cliente no es mayorista. | Mostrar `message`. |

- `sale_status_id` se sigue mandando, pero **se ignora**: toda venta nace "Pendiente de pago".
- `channel_id` solo acepta `1` (Web) y `4` (Mayorista).
- Los productos en oferta no reciben descuento si el cupón tiene `applies_to_sale_price = false`.

### `POST /v1/mercadopago/create-preference`

Si la venta quedó pendiente y sus precios ya no son los vigentes, responde `422` con `code = "CART_OUT_OF_DATE"` y el detalle en `data.errors`. Hay que actualizar el carrito y crear la venta de nuevo.

### `PUT /v1/sales/change-status/{id}`

El estado que se manda ya no se usa: el back consulta el `payment_id` en Mercado Pago y decide. **Hay que mandar siempre el `payment_id`** que llega en la URL de retorno. Si el pago todavía no se puede confirmar responde `200` con `id`, `sale_status_id` y `total` (sin `client` ni `products`), y la venta la aprueba el webhook.

---

## Ventas mayoristas

Con `channel_id = 4` solo se valida el **precio** de cada línea (más de $1 de diferencia rebota) y que el producto y la variante sigan existiendo. No se validan personalización ni atributos. El `subtotal` puede ser mayor a la suma de las líneas (por el IVA), pero no menor. El cliente tiene que estar dado de alta como mayorista.

El precio esperado se calcula igual que en la web:

1. `wholesale_price` de la variante si es > 0; si no, el del producto; si no, el precio normal (variante o producto).
2. Se resta el descuento por cantidad (`wholesales`) del escalón más alto que alcance la cantidad **de esa línea**.
3. Si el producto no tiene precio mayorista ni escalones, se usa el precio minorista vigente (con oferta).

El error viene en `products.N.product_id`, no en `unit_price`:

`El precio de "X" cambió: ahora es $Y. Quitalo del carrito y volvé a agregarlo.`

Es así porque hoy el front, ante un error de `unit_price`, refresca la línea con el precio **minorista** y la compra volvería a rebotar. Con `product_id` le pide al cliente que quite el producto.

---

## Resumen de todos los 422 de `POST /v1/sales`

| Caso | `message` | Dónde vienen los errores | Código |
|---|---|---|---|
| Campos faltantes o con formato inválido | `Error de validacion` | `errors` (raíz) | — |
| Producto variable sin variante elegida | `Faltan variantes por seleccionar` | `errors` (raíz) | — |
| **El carrito no coincide con el admin** | `Algunos productos del carrito cambiaron. Revisalo antes de confirmar la compra.` | **`data.errors`** | **`data.code = "CART_OUT_OF_DATE"`** |
| Compra en $0 sin cupón que lo permita | (mensaje del cupón) | — | `data.code = "FREE_CHECKOUT_NOT_ALLOWED"` (ver [COMPRA_SIN_CARGO_CUPON.md](COMPRA_SIN_CARGO_CUPON.md)) |
| Cupón no válido o descuento de más | (mensaje del cupón) | — | `data.code = "COUPON_INVALID"` |
| Costo de envío no vigente | `El costo de envío cambió: ahora es $X.` | — | `data.code = "SHIPPING_OUT_OF_DATE"` |
| Cliente no mayorista con `channel_id = 4` | `Tu cuenta no está habilitada para compras mayoristas` | — | `data.code = "WHOLESALE_NOT_ALLOWED"` |
| Mayorista sin stock suficiente | `Stock insuficiente para confirmar el pedido` | `data` | — |

Si falta un campo obligatorio no se llega a validar el carrito, y si el carrito no coincide no se llega a validar cupones ni envío.

---

## Recuperación de carrito abandonado

La validación también corre cuando se confirma un carrito recuperado (`recovered_sale_id`), incluso si el carrito llega sin cambios. Si el producto cambió desde que se armó la venta original, la confirmación rebota con `CART_OUT_OF_DATE` igual que cualquier otra compra, y el front tiene que actualizar el carrito como se describe arriba.
