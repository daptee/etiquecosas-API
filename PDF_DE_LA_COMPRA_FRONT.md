# Front: tipografía, color e ícono "De la compra" en el PDF

Cambios que hacen falta en el admin (`etiquecosas-admin-main`) para acompañar los del back. Ya están
hechos en la copia local del admin (`storage/app/etiquecosas-admin-main`). Este doc sirve para
pasarlos al repo del front o para revisarlos.

Docs del back relacionadas: `PDF_COLOR_ICONO_DE_LA_COMPRA_RESPUESTA.md`, `PDF_DISENOS_ACUMULABLES.md`.

---

## 1. Qué cambió en el back (contexto)

- **Tipografía, color e ícono "De la compra" en diseños acumulables:** antes se imprimía el
  respaldo. Ahora cada pedido del día guarda los suyos y se aplican.
- **Color "De la compra" marcado en el propio color** (`value_mode: "dynamic"` /
  `editable_by_customer: true` dentro de `color`, `fill.color`, `border.color` o
  `text_stroke.color`):
  1. Si tiene `dynamic_attribute_id` y el pedido trae ese atributo, se usa el color del atributo.
  2. Si no, se usa el color que eligió el cliente en la personalización (`customization_data.color`).
  3. Si no hay ninguno de los dos, queda el respaldo `mode`/`value`.
- **El formato viejo sigue igual:** `editable_field: "color"` en el elemento, que es el que deja el
  importador de PDF, usa el color de la personalización.
- **El back ahora guarda `value_mode`** en `color` y `fill.color`. Antes lo descartaba y el editor
  reabría el color como "Fijo".
- **Atributos "Todos" de la variante:** el valor que eligió el cliente (`selected_attributes`) ahora
  también resuelve tipografía, color e ícono.

### Parámetros nuevos de la vista previa

`GET /product-pdf-designs/{id}/preview`

| Parámetro | Formato | Para qué |
|---|---|---|
| `color` | hex, ej. `#E91E63` | Color libre de la personalización (como `customization_data.color`). |
| `selectedAttributes` | `attributeId:valueId,...`, ej. `2:7,24:586` | Valores elegidos en los atributos "Todos" de la variante (como `selected_attributes` de una venta). |
| `icon`, `variantId` | sin cambios | — |

---

## 2. Cambios en el front

### 2.1 `utils/PdfAccumulationHelper.ts`

Sacar de `accumulationIssues()` los avisos de color y tipografía "De la compra", porque ahora se
aplican en los diseños acumulables:

```ts
// borrar
if (page.elements.some(usesCustomerColor)) {
	issues.push('Los colores "De la compra" no se aplican: se imprime el color de respaldo.');
}
if (page.elements.some(element => element.font_value_mode === 'dynamic')) {
	issues.push('Las tipografías "De la compra" no se aplican: se usa la tipografía fija.');
}
```

También borrar `usesCustomerColor` y el import de `PdfDesignElement`, que quedan sin uso. Actualizar
el comentario de la función: por cada pedido ahora se completan nombre y apellido, íconos del
cliente, y tipografías y colores "De la compra".

### 2.2 `services/productPdfDesigns/productPdfDesigns.service.ts`

Agregar `color` y `selectedAttributes` a los parámetros de la vista previa:

```ts
export interface PreviewProductPdfDesignParams {
	// ...
	icon?: string;
	// Hex of the free color the customer would pick at checkout (customization_data.color), for
	// "De la compra" colors with no attribute of the product behind them.
	color?: string;
	variantId?: number;
	// Values picked for the variant's "Todos" attributes, "attributeId:valueId,...": the backend
	// treats them as the sale's selected_attributes (icon/color/font "De la compra").
	selectedAttributes?: string;
	// ...
}

// en previewProductPdfDesign()
if (params?.color) query.color = params.color;
if (params?.selectedAttributes) query.selectedAttributes = params.selectedAttributes;
```

### 2.3 `pages/productPdfDesigns/edit/[id].vue`

**a) `neededPreviewSamples()`: cuándo pedir el color libre.** Antes, a un color "De la compra" sin
atributo le asignaba el primer atributo de color del producto y pedía solo la variante. Pero los
elementos viejos con `editable_field: "color"` se guardan **sin** atributo (`legacyColorForSave`),
y el back usa el color de la personalización, que la vista previa nunca mandaba. Por eso la vista
previa salía con el gris de respaldo.

```ts
const neededPreviewSamples = () => {
	const attributes = {
		icon: editor.productIconAttributes.value,
		color: editor.productColorAttributes.value,
		typography: editor.productTypographyAttributes.value
	};
	let needsVariant = false;
	let needsFreeIcon = false;
	let needsFreeColor = false;
	PdfDesignHelper.collectNeededAttributes(editor.design.value.data).forEach(
		({ type, attributeId }) => {
			// A color with no attribute of its own is the customer's personalization color for the
			// backend: legacy `editable_field: 'color'` elements are saved without one
			// (legacyColorForSave), so the product's first color attribute must not stand in for it.
			if (type === 'color' && attributeId == null) {
				needsFreeColor = true;
				return;
			}
			const id = attributeId ?? attributes[type][0]?.id ?? null;
			if (id != null && attributes[type].some(attribute => attribute.id === id)) {
				needsVariant = true;
			} else if (type === 'icon') needsFreeIcon = true;
			else if (type === 'color') needsFreeColor = true;
			// If the variant doesn't carry the color's attribute, the backend falls back to the
			// personalization color.
			if (type === 'color' && editor.personalizationColors.value.length) needsFreeColor = true;
		}
	);
	return { needsVariant, needsFreeIcon, needsFreeColor };
};
```

Se cubren estos casos:

| Caso | Antes | Ahora |
|---|---|---|
| Ícono o color atado a un atributo que el producto **no** tiene (ej. ícono con `dynamic_attribute_id: 24` en "Etiquetas combinadas") | Pedía variante; el ícono o color no salía | Pide el ícono o color libre |
| Color sin atributo (formato viejo `editable_field: "color"`) | Pedía variante; salía gris | Pide el color libre |

**b) Pasar el estado nuevo al diálogo:**

```ts
const pendingPreviewNeedsFreeColor = ref(false);

// en continuePreview()
const { needsVariant, needsFreeIcon, needsFreeColor } = neededPreviewSamples();
if (!fields.length && !needsVariant && !needsFreeIcon && !needsFreeColor) { /* sin diálogo */ }
pendingPreviewNeedsFreeColor.value = needsFreeColor;
```

```html
<PreviewVariablesDialog
	...
	:needs-free-icon="pendingPreviewNeedsFreeIcon"
	:needs-free-color="pendingPreviewNeedsFreeColor"
	:free-colors="editor.personalizationColors.value"
	...
/>
```

**c) `handlePreviewVariablesConfirm()`: mandar los valores nuevos:**

```ts
if (values.color) params.color = values.color;
if (values.variantId) params.variantId = Number(values.variantId);
if (values.selectedAttributes) params.selectedAttributes = values.selectedAttributes;
```

### 2.4 `components/productPdfDesigns/editor/PreviewVariablesDialog.vue`

**a) Props nuevas:**

```ts
// Same for a "De la compra" color with no attribute of the product behind it: it is the free color
// picked at checkout (`color` = its hex, customization_data.color in a real sale).
needsFreeColor: { type: Boolean, default: false },
// The products' personalization colors (what the customer can pick); empty = the whole catalog.
freeColors: {
	type: Array as PropType<{ id: number; name: string; hex: string | null }[]>,
	default: () => []
}
```

**b) Opciones de color.** Se usan los colores de personalización del producto y, si no hay, todo el
catálogo:

```ts
const colorOptions = computed(() => {
	const own = props.freeColors.flatMap(color =>
		color.hex ? [{ id: color.id, name: color.name, hex: color.hex }] : []
	);
	if (own.length) return own;
	return (catalogs?.colorsList.value ?? []).flatMap(color =>
		color.color_code?.[0] ? [{ id: color.id, name: color.name, hex: color.color_code[0] }] : []
	);
});
```

**c) Bloque "Color" en el template,** antes del de "Ícono". Usa la misma grilla que los íconos:

```html
<div v-if="needsFreeColor" class="pvd-field">
	<p class="pvd-icon-label">Color</p>
	<div v-if="!colorOptions.length" class="pvd-icon-empty">No hay colores cargados.</div>
	<div v-else class="pvd-icon-grid">
		<v-tooltip v-for="color in colorOptions" :key="color.id" location="top">
			<template #activator="{ props: tooltipProps }">
				<button
					v-bind="tooltipProps"
					type="button"
					class="pvd-icon-opt pvd-color-opt"
					:class="{ on: values.color === color.hex }"
					:style="{ background: color.hex }"
					@click="values.color = color.hex"
				/>
			</template>
			<span>{{ color.name }}</span>
		</v-tooltip>
	</div>
</div>
```

```scss
.pvd-color-opt {
	padding: 0;
}
```

**d) Sumar `color` a los valores y a la validación:**

```ts
watch(
	() => [props.fields, props.needsVariant, props.needsFreeIcon, props.needsFreeColor] as const,
	([fields, needsVariant, needsFreeIcon, needsFreeColor]) => {
		const keys: string[] = fields.map(f => f.key);
		if (needsFreeIcon) keys.push('icon');
		if (needsFreeColor) keys.push('color');
		// ...
	},
	{ immediate: true }
);

// en allFilled
const colorFilled = !props.needsFreeColor || !!values.value.color;
return fieldsFilled && variantFilled && iconFilled && colorFilled;
```

**e) Valores elegidos en atributos "Todos".** Si la variante elegida tiene un atributo en "Todos",
el `variantId` solo no dice qué valor eligió el usuario en el diálogo. Ese valor se manda como
`selectedAttributes`:

```ts
// Picks on attributes the matched variant has as "Todos": the variant alone doesn't say which value
// it is (the customer picks it at checkout), so they travel as `selectedAttributes`
// ("attributeId:valueId,..."), the same as a sale's selected_attributes. Without them the backend
// prints the fallback icon/color/font of every "De la compra" element bound to that attribute.
const wildcardPicks = computed(() => {
	const variant = matchedVariant.value;
	if (!variant) return '';
	return Object.entries(selection.value)
		.filter(([attributeId]) => variant.values.get(Number(attributeId)) === 'all')
		.map(([attributeId, valueId]) => `${attributeId}:${valueId}`)
		.join(',');
});

// en onConfirm()
emit('confirm', {
	...values.value,
	...(props.needsVariant && matchedVariant.value
		? {
				variantId: String(matchedVariant.value.id),
				...(wildcardPicks.value ? { selectedAttributes: wildcardPicks.value } : {})
			}
		: {})
});
```

---

## 3. Cómo probarlo

1. **Diseño "Etiquetas combinadas - 2 tamaños - Maxi - supermini"** (color e ícono de la
   personalización): en Vista previa, el diálogo tiene que pedir **Color** e **Ícono**. Los 78
   fondos salen del color elegido y las 18 Maxi con el ícono.
2. **Variante con un atributo en "Todos"** (ej. "Color: Todos"): elegir un valor en el diálogo. El
   PDF tiene que salir con ese valor, no con el respaldo.
3. **Diseño acumulable** (ej. sellos) con un texto en Tipografía → "De la compra": ya no aparece el
   aviso "no se aplican" en la configuración de acumulación.

No se corrió ESLint ni el chequeo de tipos sobre estos cambios: hay que correrlos en el repo del
front.
