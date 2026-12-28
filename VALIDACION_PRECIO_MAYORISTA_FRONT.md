# Validación del precio mayorista al crear la venta

## Qué cambió

`POST /v1/sales` ahora también valida el precio en las ventas mayoristas (`channel_id = 4`). Si el `unit_price` de una línea difiere en más de $1 del precio mayorista vigente, **la venta no se crea** y responde `422` con el código `CART_OUT_OF_DATE`, el mismo que ya existe para minoristas.

**Motivo:** el carrito queda en `localStorage` con el precio del día en que se agregó cada producto. Un mayorista pudo comprar con un precio viejo.

El request no cambia. Las ventas minoristas siguen igual.

## Respuesta

```json
{
  "message": "Algunos productos del carrito cambiaron. Revisalo antes de confirmar la compra.",
  "data": {
    "code": "CART_OUT_OF_DATE",
    "errors": {
      "products.2.product_id": [
        "El precio de \"Etiquetas para frascos\" cambió: ahora es $3.100,00. Quitalo del carrito y volvé a agregarlo."
      ]
    }
  }
}
```

El número de la clave (`products.2`) es la posición de la línea en el array `products` enviado.

En mayoristas, por ahora todos los errores vienen en `products.N.product_id` (cambia con la [mejora 1](#mejoras-recomendadas)):

| Mensaje | Cuándo |
|---|---|
| `El precio de "X" cambió: ahora es $Y. Quitalo del carrito y volvé a agregarlo.` | El precio no coincide con el mayorista vigente. |
| `La variante elegida de "X" ya no está disponible.` | La variante se borró. |
| `El producto ya no está disponible.` | El producto se borró. |

No se validan la personalización, los atributos ni el `subtotal` (se puede seguir mandando con IVA).

## Cómo se calcula el precio esperado

Son las mismas reglas que ya usa la página de producto:

1. **Precio base:** el primero que sea mayor a 0, en este orden:
   1. `variant.wholesale_price`
   2. `product.wholesale_price`
   3. `variant.price`
   4. `product.price`
2. **Descuento por cantidad:** de `product.wholesales`, se toma el escalón con mayor `amount` que no supere la cantidad **de esa línea**, y se resta su `discount` (%).
3. **Excepción:** si no hay `wholesale_price` en la variante ni en el producto, y `wholesales` está vacío, se usa el precio minorista vigente, con oferta si corresponde.

## Qué hay que hacer

### Para que funcione: nada

El manejo actual de `CART_OUT_OF_DATE` ya alcanza: ante un error en `product_id`, pide quitar el producto del carrito. Al agregarlo de nuevo, toma el precio correcto.

Solo hay que **probarlo** con un usuario mayorista:

1. Agregar un producto al carrito.
2. Cambiarle el precio mayorista en el admin.
3. Confirmar la compra: tiene que aparecer el aviso y no crearse la venta.
4. Quitar el producto, volver a agregarlo y confirmar: la compra tiene que salir con el precio nuevo.

### Mejoras recomendadas

1. **Refrescar el carrito con el precio mayorista.** Hoy, ante un error de `unit_price`, la línea se actualiza siempre con el precio minorista. Si el usuario es mayorista (`clientTypeId === 2`), hay que usar el cálculo de arriba y actualizar también `priceOriginal` y `wholesales`, porque se usan para recalcular al cambiar la cantidad.

   Con esta mejora, el error de precio pasa a venir en `products.N.unit_price`, y el cliente ya no tiene que quitar el producto a mano:

   ```json
   "products.2.unit_price": ["El precio de \"Etiquetas para frascos\" cambió: ahora es $3.100,00."]
   ```

   Los errores de producto o variante borrados siguen en `products.N.product_id`.

   El back ya lo tiene hecho, pero apagado. Los pasos son:

   1. Pedir al back que lo active en el entorno de prueba.
   2. Implementar y probar la mejora ahí.
   3. Publicar el front en producción y avisar al back, que lo activa en producción. **En ese orden:** si se activa antes, a los mayoristas con precios viejos les rebota la compra una y otra vez.

2. **Actualizar el precio al volver a agregar un producto.** Si la misma variante con la misma personalización ya está en el carrito, `addToCart` solo suma la cantidad y conserva el precio viejo. Tendría que tomar los datos de precio del producto recién agregado. Aplica también a minoristas.
