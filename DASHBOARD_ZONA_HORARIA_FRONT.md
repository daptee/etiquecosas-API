# Dashboard: ventas que aparecen en el día siguiente

## Problema

A las 23:00 del día 23, el gráfico de ventas del dashboard ya muestra ventas del 24.

`GET sales/dashboard-stats` devuelve `sales[].date` **en hora argentina** (`"2026-12-23 23:00:00"`). El gráfico la pasa por `toISOString()`, que la convierte a UTC (+3 h), así que toda venta posterior a las 21:00 se cuenta en el día siguiente.

La tabla de ventas está bien, porque usa `sale.date.split(' ')[0]`.

## Qué hay que cambiar

En `components/dashboard/SalesMetrics.vue`:

**1. Agrupar por el día que manda el back, sin convertir** (`salesByDay`):

```ts
// Antes
const d = new Date(sale.date);
const key = d.toISOString().split('T')[0];

// Después
const key = sale.date.split(' ')[0]; // yyyy-mm-dd, ya viene en hora argentina
```

**2. Ubicar cada punto en la medianoche local** (`totalSalesPerDay` y `saleAmountPerDay`):

```ts
// Antes
new Date(day)

// Después
new Date(`${day}T00:00:00`)
```

`new Date('2026-12-23')` es medianoche UTC, o sea las 21:00 del 22 en Argentina. Por eso el punto queda corrido en el eje, y el del primer día del rango queda antes del mínimo del eje.

El tooltip no hace falta tocarlo.

## Filtro de fechas

No hay que cambiar nada. El back ahora interpreta bien tanto `YYYY-MM-DD` como el ISO que manda hoy el panel (`2026-12-23T03:00:00.000Z`). Antes, con el ISO, cortaba el día a las 21:00.

## Cómo probarlo

Con una venta aprobada entre las 21:00 y las 23:59, el gráfico y la tabla tienen que mostrarla en el mismo día.
