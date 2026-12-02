# Plantillas de diseño — evaluación del back

Resumen corto: **sí, es viable, y el enfoque general (igual al de las variantes de etiqueta) es el
correcto.** Pero la propuesta tal como está escrita trae una pieza (`template_overrides`, overrides
por campo) que es bastante más compleja de lo que el pedido real necesita, y que además introduce un
riesgo de mantenimiento a largo plazo que las variantes evitaron a propósito. Recomiendo sacarla para
la v1. El resto del documento (campos, endpoints, algoritmo) queda prácticamente igual.

## El pedido real, en una línea

Reacomodar la distribución de las termoadhesivas en UN diseño, guardarlo como plantilla, y que los
demás diseños de termoadhesivas (~10, cada uno con sus propios íconos/colores) se actualicen solos.
Nada en el pedido real pide poder "retocar a mano un campo puntual de un elemento vinculado y que
quede pegado a ese valor salvo que se lo resetee" — eso es una capacidad extra que agregó el
documento del front, no algo que vinieron a buscar.

## Lo que recomiendo sacar: `template_overrides`

La sección 2.3 del documento del front agrega `template_overrides` (lista de claves que el admin tocó
a mano en un elemento vinculado, por ejemplo `["x_cm","font_id"]`) para que la propagación no las pise,
más un botón "Restablecer según la plantilla" por elemento.

Problemas:

1. **No hace falta para el caso real.** El pedido es "estructura de la plantilla, íconos/colores del
   diseño" — eso ya lo cubre la tabla de la sección 3 (claves propias fijas por tipo de elemento), sin
   necesitar que el admin pueda además apartarse campo por campo de cualquier otra cosa.
2. **Es side-channel state además del dato en sí** (parecido a por qué elegimos que la variante de
   etiqueta "siempre gane completo": evitar un segundo estado tipo "¿está al día o no?" que hay que
   mantener). Acá es peor todavía porque es **por campo**, no por elemento: cada elemento vinculado
   necesita su propia lista de excepciones, el front tiene que armarla bien al detectar cada edición
   manual, y un bug ahí (una clave que se queda pegada quien sabe por qué) es mucho más difícil de
   diagnosticar que "esta etiqueta entera está desvinculada o no".
3. **Con `template_overrides` en juego, la tabla fija de la sección 3 deja de alcanzar.** Al propagar
   hay que combinar TRES fuentes por cada clave de cada elemento (plantilla / tabla fija de "propio" /
   `template_overrides` del elemento puntual) en vez de dos — más superficie para que un caso raro
   (ej. un override sobre una clave que la tabla fija ya consideraba "propia") quede mal definido.

**Propuesta para v1 (igual de capaz para el caso real, mucho más simple):** la plantilla manda en TODO
salvo la tabla fija de la sección 3 (eso se queda igual) — sin overrides por campo. Si el admin quiere
un elemento completamente distinto al de la plantilla en un diseño puntual, la salida es
`removed_element_ids` (lo saca de la plantilla) + lo agrega como elemento propio del diseño (sin
`template_element_id`) — ya contemplado en el documento del front, sección 2.2/4.2. Es exactamente el
mismo criterio "todo o nada" que ya eligieron ustedes mismos para las variantes de etiqueta
(`PDF_VARIANTES_ETIQUETA_PROPAGACION_BACK.md`), aplicado acá.

Si en el futuro aparece un caso real que SÍ necesite retocar un campo puntual sin desvincular el
elemento entero, se agrega `template_overrides` en ese momento, con el caso concreto en mano para
diseñarlo bien — no antes.

## El otro punto a simplificar: diffear o no la plantilla

El documento no lo dice explícito, pero por paralelismo con las variantes (que comparan la variante
vieja contra la nueva para decidir si propagar) podría pensarse que la plantilla necesita lo mismo.
**No hace falta.** Una plantilla es una página completa, no 5 variantes sueltas en un array — cada vez
que se guarda un diseño marcado `isTemplate`, se repropagan TODAS sus páginas vinculadas sin comparar
nada antes. Es más simple de implementar y, de paso, resuelve solo la pregunta 4 de ustedes (ver abajo).

## Respuestas a las 5 preguntas

1. **Nombres de campo:** sirven `isTemplate`, `template_ref`, `template_element_id`,
   `template_group_id`. Sacamos `template_overrides` (ver arriba) — el resto queda igual.
2. **Búsqueda:** igual que con las variantes, JSON `LIKE` como pre-filtro. Con el volumen real (un
   puñado de plantillas, ~10 diseños vinculados cada una) no hace falta tabla auxiliar.
3. **Dónde corre:** dentro del mismo `POST /product-pdf-designs/{id}`, síncrono. Mismo criterio que
   las variantes — con este volumen no justifica un job aparte.
4. **¿Se encadena la propagación de variante → plantilla → diseños vinculados?** No para v1, y de
   hecho el propio punto 4.2.6 del documento del front ya responde esto solo: al copiar un elemento de
   la plantilla a un diseño vinculado se le borra `label_variant_ref`, así que una variante editada
   nunca viaja más allá de la plantilla por esta vía. Si quieren que un cambio de variante llegue a los
   10 diseños, alcanza con volver a guardar la plantilla (como no diffeamos nada, repropaga todo de
   nuevo, variante ya resuelta en la plantilla incluida) — no hace falta construir ningún encadenado
   especial. Avisen si en la práctica esto no alcanza.
5. **Pedidos ya hechos:** mismo comportamiento ya confirmado para las variantes — el PDF de un pedido
   se regenera siempre desde el diseño actual, nunca hay copia fijada al momento de la venta. No cambia
   con esta feature.

## Lo que queda igual del documento del front

Todo lo demás se puede implementar tal cual está escrito: `isTemplate` + filtro en `index()`,
`template_ref`/`template_element_id`/`template_group_id` en el sanitizer, la tabla de claves propias de
la sección 3 (sin tocar), el algoritmo de la sección 4.2 (salvo el paso de `template_overrides`), el
`GET .../template-usage`, `updated_designs` en la respuesta, la validación "una plantilla no puede
enlazar a otra plantilla", y que borrar/desmarcar una plantilla deja las páginas vinculadas como están
y solo les saca la referencia.

## Siguiente paso

Si están de acuerdo con sacar `template_overrides`, lo armo igual que `LabelShapeVariantPropagator`:
mismo estilo de servicio, mismo patrón de trigger en el controller, mismo endpoint de uso previo. Si
en cambio el override por campo es algo que ya saben que van a necesitar pronto (no solo "por las
dudas"), avisen y lo diseñamos bien desde ahora en vez de agregarlo después.
