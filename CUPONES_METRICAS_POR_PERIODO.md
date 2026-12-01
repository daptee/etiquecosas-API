# Cupones: métricas por período

Un mismo código se reutiliza año a año (Hot Days, Black Friday, Cyber Monday...). Antes, `sales_count` sumaba todas las ventas del código desde que existe, así que las de este año se mezclaban con las del año pasado. Ahora las métricas se pueden pedir **por período**.

No hay cambios en la base de datos.

## Reglas comunes

- **Fecha que se usa:** la fecha de compra de la venta (`sales.created_at`), en hora Argentina.
- **Parámetros de período** (sirven en el listado, el detalle y las métricas):

| Parámetro | Descripción |
|---|---|
| `period=current` | Solo la vigencia que el cupón tiene cargada ahora (`date_from` → `date_to`). Si se reactivó el código con fechas nuevas, quedan afuera los usos de la vez anterior. |
| `from_date`, `to_date` | Rango libre, `YYYY-MM-DD`, hora Argentina. Se puede mandar uno solo. Si viene `period=current`, se ignoran. |
| *(ninguno)* | Histórico completo, igual que antes. |

- Errores de validación: 422 `{ message, errors }`. Por ejemplo, `to_date` anterior a `from_date`.

## Listado y detalle: `GET /coupons` y `GET /coupons/{id}`

Aceptan los parámetros de período. `sales_count` cuenta solo las ventas de ese período. Sin parámetros responde igual que antes.

Para que la columna de usos del listado no mezcle años, conviene mandar `period=current` por defecto.

> `sales_count` cuenta todas las ventas con el cupón, **incluidas** las canceladas, pendientes de pago y con pago rechazado (como antes). Las métricas de abajo no las cuentan como usos.

## Métricas de un cupón: `GET /coupons/{id}/metrics`

| Parámetro | Descripción |
|---|---|
| `period`, `from_date`, `to_date` | Período, ver arriba. Sin período = histórico completo. |
| `group_by` | `year` (por defecto), `month` o `none`. Arma el desglose de `periods`. |

**Usos válidos:** ventas que no están Canceladas (5), Pendientes de pago (8) ni con Pago rechazado (9). Es el mismo criterio que usa la validación del cupón en el checkout.

### Respuesta

```json
{
  "message": "Métricas del cupón obtenidas",
  "data": {
    "coupon": { "id": 5, "name": "black Friday", "code": "ETIQUEFRIDAY", "date_from": "...", "date_to": "..." },
    "range": { "from": null, "to": null },
    "group_by": "year",
    "totals": {
      "uses": 173,
      "discount_total": 1314217.64,
      "sales_total": 9612247.71,
      "average_ticket": 55562.13,
      "unique_clients": 171,
      "first_use_at": "2025-11-27T05:40:44-03:00",
      "last_use_at": "2026-11-28T12:00:00-03:00",
      "excluded_count": 42
    },
    "periods": [
      { "period": "2025", "uses": 172, "discount_total": 1313217.64, "sales_total": 9550384.71, "average_ticket": 55525.49, "unique_clients": 170, "first_use_at": "...", "last_use_at": "..." },
      { "period": "2026", "uses": 1, "discount_total": 1000, "sales_total": 61863, "average_ticket": 61863, "unique_clients": 1, "first_use_at": "...", "last_use_at": "..." }
    ]
  }
}
```

| Campo | Qué es |
|---|---|
| `uses` | Cantidad de ventas válidas que usaron el cupón. |
| `discount_total` | Suma del descuento que dio **este** cupón en esas ventas. |
| `sales_total` | Suma del `total` de esas ventas. |
| `average_ticket` | `sales_total / uses`. |
| `unique_clients` | Clientes distintos. |
| `first_use_at`, `last_use_at` | Primera y última compra con el cupón, en hora Argentina. |
| `excluded_count` | Solo en `totals`: ventas del período que no se cuentan (canceladas, pendientes o rechazadas). |
| `range` | El rango aplicado, en hora Argentina. `null` = sin límite. Con `period=current` muestra la vigencia del cupón. |
| `periods[].period` | `"2025"` con `group_by=year` o `"2025-11"` con `group_by=month`. Vacío con `group_by=none`. Solo aparecen los períodos que tienen usos. |

### Ejemplos de uso en la pantalla

- **Tarjetas "este período"**: `GET /coupons/5/metrics?period=current&group_by=none` y mostrar `totals`.
- **Comparar años** (Black Friday 2025 contra 2026): `GET /coupons/5/metrics` y mostrar `periods`, una fila o barra por año.
- **Selector de fechas libre**: `GET /coupons/5/metrics?from_date=2025-11-01&to_date=2025-12-31&group_by=month`.
