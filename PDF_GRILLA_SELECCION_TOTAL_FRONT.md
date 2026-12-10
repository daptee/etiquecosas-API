# Front: "Generar grilla" no reconoce una grilla existente al seleccionar toda la hoja

Reporte real: cualquier diseño Super Mini (no es un caso puntual de un diseño con datos rotos — pasa en
cualquiera, incluso uno con una sola grilla perfectamente guardada) muestra, al arrastrar el mouse y
seleccionar TODA la hoja, el panel "Generar grilla" con **"1 columna, 1 fila, gap 0.3 / 0.3"** — y cambiar
esos valores no mueve nada. Parece que "no hay ninguna grilla", pero la grilla existe y está bien guardada.

## Causa exacta

**`composables/productPdfDesigns/useDesignEditor.ts`**, `selectedGrid` (línea ~1313):

```ts
const selectedGrid = computed<PdfGrid | null>(() => {
	if (!selection.value.length) return null;
	const grid = gridOfElement(selection.value[0]);
	if (!grid) return null;
	return selection.value.every(id => gridOfElement(id)?.id === grid.id) ? grid : null;
});
```

Exige que **TODOS** los elementos seleccionados pertenezcan a la MISMA grilla. El "PEDIDO #" (número de
pedido) es, a propósito, un texto suelto que nunca forma parte de ninguna grilla (así lo arma el
importador — ver `PdfDesignImportService::import()`, "texto suelto"). Apenas la selección incluye ese
único elemento (inevitable si se selecciona "todo"), `gridOfElement()` devuelve `null` para él,
`selection.value.every(...)` da `false`, y `selectedGrid` termina siendo `null` — como si no hubiera
ninguna grilla.

**`components/productPdfDesigns/editor/ElementConfig.vue`** (línea ~1381-1384) recibe ese `null` como
`props.grid` y cae a los valores por defecto del formulario para "crear una grilla nueva desde cero":

```ts
const gridCols = ref(props.grid?.cols ?? 1);
const gridRows = ref(props.grid?.rows ?? 1);
const gridGapX = ref(props.grid?.gap_x_cm ?? 0.3);
const gridGapY = ref(props.grid?.gap_y_cm ?? 0.3);
```

De ahí sale el "1, 1, 0.3, 0.3" que se ve siempre igual — **no son datos de ninguna grilla real**, son el
placeholder del formulario vacío. Y como no hay `selectedGrid`, cambiar esos campos no edita nada existente
(`onPreviewGrid` en `useDesignEditor.ts` arranca un pending grid NUEVO en vez de tocar el real).

Confirmado con datos reales: el diseño 145 (una de las variantes de "100 etiquetas SUPER MINI para lápices
y marcadores") tiene una sola grilla guardada que cubre 228 de sus 229 elementos — el único que le falta es
justo el texto del pedido. Seleccionar "todo" siempre agarra esos 229, nunca los 228 exactos de la grilla.

## Qué hay que cambiar

En `selectedGrid`, no exigir que CADA elemento seleccionado esté en la grilla — alcanza con que los que SÍ
están en alguna grilla estén todos en la MISMA, ignorando los que no pertenecen a ninguna (el texto del
pedido, o cualquier otro elemento suelto que se cuele en el arrastre). Algo como:

```ts
const selectedGrid = computed<PdfGrid | null>(() => {
	if (!selection.value.length) return null;
	const grids = selection.value.map(id => gridOfElement(id)).filter((g): g is PdfGrid => g !== null);
	if (!grids.length) return null;
	return grids.every(g => g.id === grids[0].id) ? grids[0] : null;
});
```

Con esto, seleccionar toda la hoja (celdas de la grilla + el texto del pedido) sí reconocería la grilla real
y mostraría sus cols/rows/gap verdaderos, y cambiar el gap la editaría en lugar de no hacer nada.

**Ojo**: si la selección mezcla elementos de DOS grillas distintas, debe seguir devolviendo `null` (sigue sin
tener sentido "una" grilla ahí) — el cambio de arriba ya contempla eso (`grids.every(g => g.id === grids[0].id)`).

## Actualización: reconocida la grilla, cambiar cols/filas/gap no hace nada

Después de corregir los datos del diseño 144 en el backend (ver más abajo), el panel ya reconoce la grilla
real al seleccionar un solo elemento de la celda (`Columnas: 6, Filas: 19, Gap X: 0.16, Gap Y: 0.3` — los
valores reales guardados). Pero al cambiar esos campos (ej. Filas a 13, Gap Y a 0.4), **el canvas no se
mueve nada** — la grilla sigue viéndose exactamente igual que antes del cambio.

### Descartado: no es un problema de `sig` (firma de celda)

Mi primera sospecha fue que la firma (`elementSignature`) de cada celda no coincidiera con la guardada
(`PdfGrid.members[].sig`) — si no coincide, `applyGridParams()` trata esa celda como "modificada a mano" y
no la toca. Lo descarté corriendo el algoritmo REAL del front (`PdfDesignHelper.elementSignature`, copiado
tal cual de `utils/PdfDesignHelper.ts`) en Node contra los 226 miembros de la grilla del diseño 144:
**0 discrepancias**. Las firmas están perfectas.

### Confirmado con una simulación: `applyGridParams()` en sí funciona bien

Para asegurarme de que no era un bug de cálculo, porté `applyGridParams()` (`useDesignEditor.ts` línea
~1352) a un script de Node y lo corrí con los datos reales del diseño 144 y los mismos parámetros del
reporte (`cols=2, rows=13, gapXCm=0.16, gapYCm=0.4`):

```
ANTES: { cols: 6, rows: 19, gap_x_cm: 0.16, gap_y_cm: 0.3 }
elementos antes: 229
toRemove.size = 226 (de 226 miembros)
generated.length = 50
grid ahora: cols=2 rows=13 gapX=0.16 gapY=0.4
total elementos en pagina ahora: 53
```

O sea: la función, SI se ejecuta, regenera todo perfecto (pasa de 229 a 53 elementos, grilla 2×13 con el
gap nuevo) — un cambio bien visible en el canvas. Como en el editor real no pasa nada, la conclusión es que
**`applyGridParams()` no se está llamando** (o su resultado no dispara un re-render), no que su lógica esté
mal.

### Dónde mirar

La cadena es: `ElementConfig.vue` (`watch([gridCols, gridRows, gridGapX, gridGapY], ...)`, línea ~1393) →
emite `preview-grid` → `RightSidebar.vue` (línea ~262) → `editor.onPreviewGrid(cols, rows, gapXCm, gapYCm)`
(`useDesignEditor.ts` línea ~1241) → si `selectedGrid.value` no es `null`, llama directo a
`applyGridParams()` (sin pasar por el preview "fantasma" de una grilla nueva).

Como la selección no cambió entre que se mostraron los valores reales (6/19/0.16/0.3) y que se tipearon los
nuevos (2/13/0.16/0.4), `selectedGrid.value` debería seguir siendo la misma grilla todo el tiempo — así que
candidatos a revisar con breakpoint/console.log:

1. ¿Se dispara el `watch` de `ElementConfig.vue` al cambiar `gridRows`/`gridGapY` con `v-model.number`? (podría no estar emitiendo `preview-grid` por algún motivo puntual del binding).
2. ¿Llega el evento a `onPreviewGrid` en `useDesignEditor.ts` con los valores esperados?
3. ¿`selectedGrid.value` sigue siendo no-nulo en ese momento (no se volvió a perder por algo que pasó entremedio)?
4. Si `applyGridParams()` SÍ se ejecuta: `Object.assign(grid, {...})` muta el objeto `grid` en el lugar — si ese objeto no es una referencia reactiva de Vue (por ejemplo si en algún punto se clonó con `structuredClone`/`JSON.parse(JSON.stringify(...))` en vez de mantenerse como la misma referencia reactiva de `activePage.value.grids`), la mutación no dispararía un re-render aunque los datos en memoria sí hayan cambiado.

## No confundir con otro problema ya resuelto del lado del backend

Esto es independiente de la reparación de datos que se hizo para el diseño 144 (grilla duplicada/con
referencias rotas) y de la unificación del gap vertical entre "lápices y marcadores" (0.30cm) y las
temáticas (que estaban en 0.32cm) — esos eran problemas reales en los datos guardados de ESOS diseños
puntuales. Este, en cambio, pasa en CUALQUIER diseño con grilla apenas la selección incluye un elemento
suelto que no pertenece a ella — es puramente de esta lógica del editor.
