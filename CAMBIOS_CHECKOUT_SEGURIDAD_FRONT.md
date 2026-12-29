# Checkout: cambios que tiene que hacer el front

## Contexto

El back ahora vuelve a calcular todo lo que define cuánto se cobra: precios, descuentos, envío y estado de la venta. Si algo de lo que manda la web no coincide, **la venta no se crea** y responde `422`.

El request de `POST /v1/sales` no cambia. Lo que cambia es qué errores puede devolver y con qué venta se sigue al pago.

## Resumen

| # | Cambio | Dónde | Prioridad |
|---|---|---|---|
| 1 | Pagar con el `id` que devuelve `POST /v1/sales` | Carrito recuperado y checkout | **Obligatorio** |
| 2 | Manejar los errores nuevos de `POST /v1/sales` | Checkout y carrito recuperado | **Obligatorio** |
| 3 | Manejar el rechazo de `create-preference` | Paso a Mercado Pago | **Obligatorio** |
| 4 | Mandar siempre el `payment_id` real y tolerar la respuesta corta | Página de retorno del pago | **Obligatorio** |
| 5 | Pedir un teléfono válido | Formulario de checkout | **Obligatorio** |
| 6 | Recalcular el envío cuando cambia el carrito | Checkout y carrito recuperado | **Obligatorio** |
| 7 | Mandar `client_id` al validar un cupón | Campo de cupón | Recomendado |

---

## 1. Pagar con el `id` que devuelve `POST /v1/sales`

En un carrito recuperado, si cambió algo (por ejemplo, el precio), el back crea una **venta nueva**. La original queda con el precio viejo.

```js
const { data: sale } = await post('/v1/sales', { ...cart, recovered_sale_id: abandonedCart.sale_id });

await post('/v1/mercadopago/create-preference', { sale_id: sale.id });                // ✅
await post('/v1/mercadopago/create-preference', { sale_id: abandonedCart.sale_id });  // ❌ precio viejo
```

- `recovered_sale_id` se sigue mandando siempre, con el `sale_id` de `GET /v1/abandoned-cart/{uid}`.
- Aplicar el cupón `ETIQUECARRITO` ahora también crea una venta nueva, porque cambia el total.
- `GET /v1/abandoned-cart/{uid}` ya devuelve `shipping_cost` y `total` con la tarifa de envío vigente. Los `unit_price` siguen siendo los de la compra original: si cambiaron, avisa `POST /v1/sales`.

## 2. Errores de `POST /v1/sales`

Ante cualquier `422`: **no** ir a Mercado Pago, mostrar el mensaje y dejar corregir.

Hay dos formatos. Los errores de formulario vienen en `errors`, en la raíz. Los demás traen un código en `data.code`.

| Cómo se reconoce | Qué hacer |
|---|---|
| `errors.client_phone` | Marcar el campo teléfono con ese mensaje. |
| `data.code = "CART_OUT_OF_DATE"` | Como hasta ahora: mostrar `data.errors`, actualizar los productos y volver a confirmar. |
| `data.code = "COUPON_INVALID"` 🆕 | Mostrar `message`, quitar el cupón y recalcular el total. |
| `data.code = "SHIPPING_OUT_OF_DATE"` 🆕 | Reemplazar el envío por `data.shipping_cost`, mostrar el total nuevo y volver a confirmar. |
| `data.code = "WHOLESALE_NOT_ALLOWED"` 🆕 | Mostrar `message`. |
| `data.code = "FREE_CHECKOUT_NOT_ALLOWED"` | Sin cambios. |
| Cualquier otro | Mostrar `message`. |

Ejemplos:

```json
{
  "message": "El cupón HOTDAYS está vencido o aún no está vigente",
  "data": { "code": "COUPON_INVALID" }
}
```

```json
{
  "message": "El costo de envío cambió: ahora es $7.800,00.",
  "data": { "code": "SHIPPING_OUT_OF_DATE", "shipping_cost": 7800 }
}
```

El back responde un error por vez: después de corregir uno puede aparecer otro.

### Cuándo se rechaza un cupón

- No existe, está vencido o todavía no está vigente.
- Llegó al máximo de usos, en total o de ese cliente. **Antes este tope no se aplicaba.**
- Está aplicado dos veces.
- La compra no llega al monto mínimo.
- El `discount_amount` es mayor al que corresponde (se tolera $1).
- Es `ETIQUECARRITO` y no se le ofreció a ese cliente para ese carrito.

Al calcular el descuento, solo cuentan los productos habilitados para el cupón. Los productos **en oferta** no suman si el cupón tiene `applies_to_sale_price = false`.

### Otros campos del request

- `sale_status_id`: hay que seguir mandándolo, pero el back lo ignora. Toda venta nace "Pendiente de pago".
- `channel_id`: solo acepta `1` (Web) o `4` (Mayorista).
- `subtotal`: en minoristas tiene que ser la suma de las líneas. En mayoristas puede ser mayor por el IVA, pero no menor.

## 3. Rechazo de `POST /v1/mercadopago/create-preference`

Si la venta quedó pendiente y sus precios ya no son los vigentes, responde `422`:

```json
{
  "error": "Algunos productos del carrito cambiaron. Revisalo antes de confirmar la compra.",
  "message": "Algunos productos del carrito cambiaron. Revisalo antes de confirmar la compra.",
  "code": "CART_OUT_OF_DATE",
  "data": {
    "code": "CART_OUT_OF_DATE",
    "errors": {
      "products.0.unit_price": ["El precio de \"Etiquetas para frascos\" cambió: ahora es $24.053,00."]
    }
  }
}
```

Hay que tratarlo igual que en `POST /v1/sales`: actualizar el carrito y **crear la venta de nuevo**. Reintentar con el mismo `sale_id` vuelve a fallar.

## 4. Página de retorno del pago

`PUT /v1/sales/change-status/{id}` ya no aplica el estado que manda la web. Consulta el pago en Mercado Pago y decide.

- Mandar **siempre** el `payment_id` que llega en la URL de retorno. Sin él, la venta no se aprueba por esta vía.
- Si el pago todavía no se puede confirmar, responde `200` con una versión corta, **sin `client` ni `products`**:

```json
{
  "message": "El pago todavía no está confirmado",
  "data": { "id": 116700, "sale_status_id": 8, "total": "8500.00" }
}
```

La página no tiene que romperse si faltan esos datos. Conviene decidir qué mostrar según `data.sale_status_id`:

| `sale_status_id` | Mostrar |
|---|---|
| `1` | Compra aprobada |
| `8` | Estamos confirmando tu pago. Te avisamos por mail. |
| `9` | Pago rechazado, con opción de reintentar |

Una venta en `8` no es un error: la aprueba el back cuando Mercado Pago avisa.

## 5. Teléfono obligatorio

- Entre 8 y 15 dígitos. Se aceptan espacios, guiones, paréntesis y `+`.
- No se aceptan `-`, `0` ni un mismo dígito repetido.
- Si el cliente ya tiene un teléfono válido guardado, la compra pasa aunque no se mande.

```js
const digits = phone.replace(/\D/g, '');
const isValidPhone = /^\d{8,15}$/.test(digits) && !/^(\d)\1+$/.test(digits);
```

Un cliente logueado sin teléfono válido tiene que poder cargarlo en el checkout. Si no, no puede comprar.

## 6. Envío

El `shipping_cost` tiene que ser una tarifa activa de la zona del código postal, o la de la zona "todo el país" si no se encuentra. Con retiro en local (`shipping_method_id = 1`) va en `0`.

- **Envío gratis:** solo si `subtotal - descuentos` llega a `free_shipping_min` (de `GET /v1/shipping-config`).
- **Recalcular el envío** cada vez que cambian los productos, los precios, los cupones o el código postal. Por ejemplo, un cupón puede dejar la compra por debajo del mínimo.
- **Buscar la zona por los 4 dígitos:** `C1428ABC` y `B1636` son `1428` y `1636`. Hubo ventas de CABA y GBA con la tarifa general de $10.000 en lugar de la de su zona, más barata. Revisar si es por este motivo.

```js
const zipCode = postalCode.match(/\d{4}/)?.[0];
```

En ventas mayoristas el envío no se valida.

## 7. Validar el cupón con el cliente

`PATCH /v1/coupons/validate` ahora sí controla el máximo de usos. El tope por cliente solo se puede controlar si se manda `client_id`: sin él, el cupón parece válido y recién falla al confirmar la compra.

```json
{ "code": "ETIQUEVIP", "client_id": 1234 }
```

Para `ETIQUECARRITO` hay que seguir mandando también `sale_id`.

---

## Qué probar

1. **Carrito recuperado con precio nuevo:** abandonar un carrito, cambiar el precio en el admin, recuperarlo y confirmar. Mercado Pago tiene que mostrar el precio nuevo.
2. **Carrito recuperado sin cambios:** tiene que llegar al pago con normalidad.
3. **Carrito recuperado con `ETIQUECARRITO`:** Mercado Pago tiene que mostrar el total con descuento.
4. **Cupón que vence** entre que se aplica y se confirma: se muestra el mensaje y se puede seguir sin el cupón.
5. **Tarifa de envío modificada** en el admin con el checkout abierto: se actualiza el total y la compra sale al confirmar de nuevo.
6. **Envío gratis que se pierde** al aplicar un cupón: se vuelve a cobrar el envío.
7. **Teléfono `-`:** el formulario lo rechaza.
8. **Pago aprobado, rechazado y pendiente:** la página de retorno muestra lo correcto en los tres casos.
9. **Compra mayorista:** funciona con un cliente mayorista y muestra el mensaje con uno que no lo es.

## Más detalle

- [VALIDACION_CARRITO_VENTA_FRONT.md](VALIDACION_CARRITO_VENTA_FRONT.md): todos los errores de `CART_OUT_OF_DATE`.
- [VALIDACION_PRECIO_MAYORISTA_FRONT.md](VALIDACION_PRECIO_MAYORISTA_FRONT.md): precio mayorista.
- [CARRITO_ABANDONADO.md](CARRITO_ABANDONADO.md): flujo del carrito recuperado.
