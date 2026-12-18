# Gestión de costos: "Aplicar a productos" (implementación front)

Respuesta del back al pedido de `GESTION_COSTOS_APLICAR_A_PRODUCTOS.md`. Ya están disponibles los dos
endpoints. Siguen lo que pidieron, salvo los detalles marcados con ⚠️.

Los dos usan el mismo token (`jwt.auth`) que el resto de `/costs`.

---

## Flujo

1. El usuario abre **"Aplicar a productos"** en un costo y elige el **alcance** (`with_cost` / `all`).
2. El front llama a `GET /costs/{id}/products-preview?scope=...`.
3. Con esa respuesta, el front calcula los precios nuevos según la estrategia y el redondeo elegidos,
   y arma la vista previa. El usuario puede sacar productos de la lista.
4. Al confirmar, el front llama a `POST /costs/{id}/apply` con los productos incluidos y sus precios
   finales.
5. Si responde OK, el front muestra el mensaje y refresca la lista de costos (y la de productos, si
   está en memoria).

> Si el usuario cambia el alcance en el diálogo, hay que volver a pedir la vista previa con el nuevo
> `scope`.

---

## 1. `GET /costs/{id}/products-preview`

**Query**

| Param | Requerido | Valores |
| --- | --- | --- |
| `scope` | sí | `with_cost` \| `all` |

**Respuesta 200**

```json
{
	"message": "OK",
	"data": [
		{
			"id": 13998,
			"name": "Combo escolar",
			"sku": "CET-13998",
			"has_cost": true,
			"total_cost": 6789,
			"price": 34692,
			"discounted_price": null,
			"wholesale_price": 0,
			"variants": [
				{
					"id": 984,
					"sku": "CET-1",
					"name": "Temática: Positive",
					"price": 33354.23,
					"discounted_price": null,
					"wholesale_price": 0
				}
			]
		}
	],
	"metaData": null
}
```

| Campo | Notas |
| --- | --- |
| `has_cost` | Si el producto ya tiene este costo. Con `with_cost` siempre es `true`. |
| `total_cost` | Suma de los costos del producto con sus valores actuales. Incluye este costo si `has_cost = true`. |
| `price` / `discounted_price` / `wholesale_price` | Número o `null`. ⚠️ Pueden venir en `0`: el front no los toca ("precios vacíos o en 0 no se tocan"). |
| `variants[]` | Ordenadas por su `order` y después por `id`. `[]` si el producto no tiene variantes. |
| `variants[].name` | Valores de atributo separados por `" · "`, por ejemplo `"Cantidad: 50 · Tamaño: Chica"`. Los atributos marcados como "Todos" salen como `"Atributo: Todos"`. Si la variante no tiene atributos, viene el sku o `"Variante #id"`. |
| `variants[].sku` | Puede venir `null`. |

- Sin paginar y ordenada por `name`. Con `scope=all` hoy son unos 530 productos.
- Solo trae productos no eliminados, de todos los estados.

**Errores**

- `404`: el costo no existe.
- `422`: falta `scope` o es inválido. Formato: `{ "message": "Error de validacion", "errors": { "scope": ["..."] } }`.

---

## 2. Cálculo en el front (recordatorio)

Para cada producto incluido, con `valor_actual` = el `price` actual del costo:

```
total_actual = producto.total_cost
total_nuevo  = total_actual − (has_cost ? valor_actual : 0) + nuevo_valor

Mantener margen:   precio_nuevo = precio × total_nuevo / total_actual
                   (si total_actual = 0 → usar "sumar diferencia" y avisarlo en la vista previa)
Sumar diferencia:  precio_nuevo = precio + (total_nuevo − total_actual)
No modificar:      precio_nuevo = precio
```

- Se aplica a `price`, `discounted_price` y `wholesale_price` del producto **y de cada variante**,
  siempre con el `total_cost` del producto padre.
- `null` o `0` → se mandan igual que vinieron.
- El redondeo (entero, múltiplo de 10, 50 o 100, siempre hacia arriba) se hace en el front. El back
  guarda exactamente lo que recibe.

---

## 3. `POST /costs/{id}/apply`

**Body (JSON)**

```json
{
	"cost_price": 300,
	"scope": "all",
	"products": [
		{
			"id": 12,
			"price": 2200,
			"discounted_price": 1980,
			"wholesale_price": null,
			"variants": [
				{ "id": 85, "price": 2750, "discounted_price": null, "wholesale_price": 1650 }
			]
		}
	]
}
```

| Campo | Reglas |
| --- | --- |
| `cost_price` | Requerido, número ≥ 0. |
| `scope` | Requerido, `with_cost` \| `all`. Mandar el mismo que se usó en la vista previa. |
| `products` | ⚠️ **Siempre tiene que venir**, aunque sea `[]`. Si no viene da 422. |
| `products[].id` | Producto existente y no eliminado. No se puede repetir. Con `with_cost`, el producto tiene que tener el costo. |
| `products[].price` / `discounted_price` / `wholesale_price` | Número ≥ 0 o `null`. Si un campo no viene, se guarda como `null`, así que hay que mandar siempre los tres. |
| `products[].variants` | Opcional. Mandar **todas** las variantes con sus precios finales. Si una variante no viene, su precio queda igual. |
| `products[].variants[].id` | Tiene que existir y pertenecer a ese producto. |

**Qué hace el back** (todo en una sola transacción):

1. Pone `cost_price` como nuevo valor del costo.
2. Con `scope = all`, asocia el costo a los productos enviados que no lo tenían. A los que no vienen
   en la lista no les hace nada.
3. Guarda los tres precios de cada producto y de cada variante enviada. No toca ningún otro campo.
4. ⚠️ Recalcula el margen % y el descuento % guardados de cada producto y variante enviados, con el
   costo total nuevo. Así el formulario de producto muestra márgenes coherentes, y un cambio posterior
   del costo con `PUT /costs/{id}` no vuelve a recalcular precios con el margen viejo.

**Respuesta 200**

```json
{
	"message": "Costo aplicado a 34 productos",
	"data": {
		"id": 1,
		"name": "Tela",
		"price": "300.00",
		"status_id": 1,
		"created_at": "...",
		"updated_at": "...",
		"deleted_at": null,
		"general_status": { "id": 1, "name": "Activo" }
	},
	"metaData": null
}
```

- ⚠️ `data.price` viene como **string** (`"300.00"`), igual que en el resto de `/costs`. Si lo usan
  para cálculos, conviértanlo a número.
- `message` se puede mostrar tal cual en el toast ("Costo aplicado a 1 producto" / "a N productos").

**Errores**

- `404`: el costo no existe.
- `422` de validación: `{ "message": "Error de validacion", "errors": { ... } }`. Las claves de
  `errors` siguen el índice del array, así que se pueden marcar los productos con error en la vista
  previa:

```json
{
	"message": "Error de validacion",
	"errors": {
		"products.1.id": ["El producto 30694 no tiene asociado este costo."],
		"products.0.variants.0.id": ["La variante 4628 no existe o no pertenece al producto 13998."]
	}
}
```

- `422` por un fallo al guardar: `{ "message": "No se pudo aplicar el costo: ..." }`. Este viene sin
  `errors`. Se hizo rollback y no se guardó nada.

---

## A tener en cuenta en la UI

- **`with_cost` con productos excluidos**: el costo es uno solo, así que esos productos también pasan
  a usar el valor nuevo. Lo único que no cambia son sus precios, y por lo tanto su margen real baja o
  sube. Conviene avisarlo en el diálogo (ya lo tenían previsto).
- **`all` con productos excluidos**: no se les asocia el costo ni se tocan sus precios.
- **Lista vacía**: se puede confirmar con `products: []`. Con `with_cost` sirve para cambiar solo el
  valor del costo, sin tocar precios. Con `all` no hace nada más que eso.
- No usen `PUT /costs/{id}` para este flujo: cuando cambia el precio del costo, ese endpoint
  recalcula solo los precios de los productos con el margen guardado, y pisaría lo que vio el
  usuario.
- No hay cache de productos en el back. La tienda toma los precios nuevos apenas se guardan.
