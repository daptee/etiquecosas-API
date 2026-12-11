# Compra sin cargo con cupón

## Contexto

Mercado Pago no acepta cobros de $0. Cuando un cupón cubría el total de la compra (por ejemplo, el cupón de una influencer), la preferencia de pago fallaba y el checkout quedaba trabado en la pantalla de pago.

Ahora el cupón tiene una opción **"Permite compra sin cargo"**. Si la venta queda en $0 y alguno de los cupones aplicados tiene esa opción, el back **aprueba la venta directamente al crearla**, sin pasar por Mercado Pago. Se envían los mails, se descuenta stock y se generan los PDFs, igual que en una venta pagada.

Hay que hacer cambios en dos lugares: el **admin** (formulario de cupones) y la **web** (checkout).

---

## 1. Admin: formulario de cupones

Campo nuevo en el cupón:

| Campo | Tipo | Default | Descripción |
|---|---|---|---|
| `allows_free_checkout` | boolean | `false` | Permite que la compra quede en $0 con este cupón |

- Agregar un switch/checkbox **"Permite compra sin cargo"** en el alta y la edición del cupón.
- Mandarlo en `POST /coupons` y en `PUT /coupons/{id}`.
  - ⚠️ En el `PUT`, si no se manda, se guarda como `false`, igual que los demás booleanos del cupón. El formulario de edición siempre tiene que enviar el valor actual.
- El campo ya viene en el listado (`GET /coupons`) y en el detalle (`GET /coupons/{id}`) del admin.
- Texto de ayuda sugerido debajo del switch:
  > Usar solo para cupones que cubren el 100% de la compra (influencers, regalos). Recomendado: limitar "Usos por código" a 1.

---

## 2. Web: checkout

### 2.1 Cálculo del descuento

No cambia nada: el front sigue calculando el descuento y lo manda en `coupons[].discount_amount` (o en `coupon_code` + `discount_amount`), como ahora.

Lo único a revisar es que, si el descuento cubre todo, el total quede en **0** y no negativo. El back de todas formas lo deja en 0 como mínimo.

`PATCH /v1/coupons/validate` ahora también devuelve `allows_free_checkout`, por si quieren mostrar algo distinto en el resumen (por ejemplo, el botón "Confirmar pedido" en lugar de "Ir a pagar"). Es opcional.

### 2.2 `POST /v1/sales`: nuevo campo en la respuesta

La respuesta de crear la venta ahora incluye **`data.requires_payment`** (boolean):

| `requires_payment` | `sale_status_id` | Qué hacer |
|---|---|---|
| `true` | `8` (Pendiente de pago) | Flujo normal: llamar a `POST /v1/mercadopago/create-preference` y redirigir al `init_point`. |
| `false` | `1` (Aprobado) | **No llamar a Mercado Pago.** Redirigir directo a `/payment/success`. |

Ejemplo de respuesta de una compra sin cargo:

```json
{
  "message": "Venta creada correctamente",
  "data": {
    "id": 12345,
    "sale_status_id": 1,
    "subtotal": "25000.00",
    "discount_amount": "25000.00",
    "total": "0.00",
    "requires_payment": false,
    "...": "..."
  }
}
```

Pseudocódigo:

```js
const { data: sale } = await api.post('/v1/sales', payload);

if (sale.requires_payment === false) {
  // Compra sin cargo: ya está aprobada
  router.push(`/payment/success?sale_id=${sale.id}`); // con los mismos params que usen hoy
  return;
}

const { data } = await api.post('/v1/mercadopago/create-preference', { sale_id: sale.id });
window.location.href = data.init_point;
```

> Si hoy la pantalla `/payment/success` lee parámetros que manda Mercado Pago (`status`, `payment_id`, `external_reference`, etc.), hay que contemplar que en este caso no van a venir. Pueden mandar `external_reference=<sale.id>&status=approved` a mano para que la pantalla funcione igual.

### 2.3 Errores nuevos

**`POST /v1/sales` → 422** cuando la venta queda en $0 pero no corresponde:

```json
{
  "message": "Los cupones aplicados no permiten realizar una compra sin cargo",
  "data": { "code": "FREE_CHECKOUT_NOT_ALLOWED" }
}
```

Mensajes posibles en `message` (se pueden mostrar tal cual):
- `El total de la compra no puede ser $0` (total en 0 sin cupón)
- `Los cupones aplicados no permiten realizar una compra sin cargo`
- `El cupón XXX no está activo`
- `El cupón XXX está vencido o aún no está vigente`
- `El cupón XXX alcanzó el máximo de usos permitidos`
- `Ya usaste el cupón XXX el máximo de veces permitidas`

**`POST /v1/sales` → 422** `Stock insuficiente para confirmar el pedido`: como la venta se aprueba en el momento, el stock se valida al crearla. Mismo formato que ya devuelven las ventas mayoristas.

**`POST /v1/mercadopago/create-preference`**: antes devolvía `200` con `init_point: null` cuando algo fallaba. Ahora devuelve error:

| Status | `code` | Cuándo |
|---|---|---|
| 422 | `NO_PAYMENT_REQUIRED` | La venta está en $0 (no debería pasar si se respeta `requires_payment`) |
| 502 | `PREFERENCE_ERROR` | Mercado Pago rechazó la preferencia. Mostrar "No se pudo generar el pago, intentá nuevamente". |

Formato: `{ "error": "...", "code": "..." }`

---

## Checklist

**Admin**
- [ ] Switch "Permite compra sin cargo" en alta y edición de cupón (`allows_free_checkout`)
- [ ] Enviarlo siempre en el `PUT` de edición

**Web**
- [ ] Después de `POST /v1/sales`, si `requires_payment === false`, ir directo a `/payment/success` sin llamar a Mercado Pago
- [ ] `/payment/success` funciona sin los parámetros de Mercado Pago
- [ ] Mostrar el `message` del 422 de `POST /v1/sales`
- [ ] Manejar errores de `create-preference` (422 / 502) en lugar de quedar trabado

## Cómo probar

1. Crear un cupón tipo `Porcentaje` con valor `100`, `applies_to_shipping = true` si hay envío, **Permite compra sin cargo** activado y "Usos por código" en 1.
2. Hacer una compra en la web con ese cupón → debería ir directo a la pantalla de éxito, llegar el mail y aparecer la venta como **Aprobada** con método de pago "Sin cargo (cupón)".
3. Repetir con el mismo cupón → 422 "alcanzó el máximo de usos permitidos".
4. Desactivar "Permite compra sin cargo" en el cupón y repetir con un cupón nuevo → 422 "no permiten realizar una compra sin cargo".
