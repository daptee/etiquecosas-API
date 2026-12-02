# Front: "Mínimo de líneas" no tiene que redistribuir el texto, solo rellenar con líneas vacías

## El bug

`min_lines` (cantidad mínima de renglones) hoy en el editor **redistribuye las palabras** para
llenar esa cantidad de líneas (ej. "Juan Pérez" con `min_lines: 2` se separa en "Juan" / "Pérez",
aunque entre perfecto en una sola línea). El PDF real hace algo completamente distinto: deja el
texto como salió naturalmente y **rellena con renglones en blanco abajo** hasta llegar al mínimo.
Por eso el editor muestra una cosa y el PDF imprime otra — es el mismo síntoma que ya se arregló
para "Máximo de líneas" (`PDF_LINEAS_MAXIMAS_FRONT.md`), pero del lado de "Mínimo".

Confirmado contra el backend real (`EtiquetaService::dividirEnRenglones()` +
`renglonesAHtml()`, que es lo único que de verdad arma el PDF — no hay ningún otro lugar que
redistribuya):

| Texto | firstName | max_lines | max_chars_per_line | min_lines | PDF real (lo correcto) | Editor hoy (equivocado) |
|---|---|---|---|---|---|---|
| "Juan Perez" | — | 3 | 15 | 2 | `Juan Perez` + 1 línea en blanco | `Juan` / `Perez` |
| "Juan Perez" | "Juan" | 3 | 15 | 2 | `Juan Perez` + 1 línea en blanco | `Juan` / `Perez` |
| "Ana" | "Ana" | 3 | 15 | 3 | `Ana` + 2 líneas en blanco | `Ana` + 2 líneas en blanco (bien, por casualidad: 1 sola palabra) |
| "Esteban Nahuel Carrizo Gonzalez" | — | 2 | 10 | 1 | `Esteban` / `Nahuel` (se descarta el resto, ya arreglado) | igual (no afectado, `min_lines` no entra en juego acá) |

La clave: el PDF **nunca** junta/separa palabras para llegar al mínimo de líneas — eso ya lo
decide el ancho (`max_chars_per_line`) y el ancho solo. `min_lines` es pura reserva de espacio
vertical de abajo, no reacomoda el contenido.

## Dónde está (`utils/PdfDesignHelper.ts`, `wrapByCharsPerLine()`, líneas ~584-645)

Dos problemas en la misma función:

1. **Línea 599**, la condición de corte corto cuando se conoce `firstName`:
   ```ts
   if (full.length <= maxCharsPerLine && !(lastName && minLines >= 2 && maxLines >= 2))
       return [full];
   if (lastName) return maxLines === 1 ? [`${name}…`] : [name, lastName];
   ```
   Con `minLines >= 2` y hay apellido, esto **fuerza** la separación nombre/apellido aunque el
   texto completo entre en una línea. El backend jamás hace esto: si entra en una línea, se queda
   en una línea, sin mirar `min_lines` para nada.

2. **Líneas 640-644**, el relleno final:
   ```ts
   const target = Math.min(minLines, maxLines, chunks.length);
   return lines.length >= target ? lines : PdfDesignHelper.splitEvenly(chunks, target);
   ```
   `splitEvenly()` reparte TODAS las palabras de nuevo en `target` líneas (acomodando el salto para
   que ninguna quede muy larga). El backend no reparte nada — a `lines` (la salida natural del
   wrap por ancho) le agrega líneas vacías al final hasta llegar al mínimo.

## El fix

Sacar la redistribución en los dos puntos y reemplazarla por un relleno uniforme al final, el
mismo criterio en los tres casos (nombre corto, nombre separado en 2, wrap genérico):

```ts
static wrapByCharsPerLine(
    text: string,
    maxCharsPerLine: number,
    maxLines: number,
    firstName?: string,
    minLines = 1
): string[] {
    // Igual que EtiquetaService::renglonesAHtml(): min_lines solo agrega renglones VACÍOS abajo,
    // nunca reparte ni junta palabras — eso ya lo decidió el wrap por ancho de más abajo.
    const pad = (ls: string[]): string[] => {
        const target = Math.min(minLines, maxLines);
        while (ls.length < target) ls.push('');
        return ls;
    };

    const name = String(firstName ?? '').trim();
    if (name) {
        const full = String(text).trim();
        const lastName = full.slice(name.length).trim();
        // Igual que dividirEnRenglones(): si entra en una línea, se queda en una línea — sin mirar
        // minLines para nada.
        if (full.length <= maxCharsPerLine) return pad([full]);
        if (lastName) return pad(maxLines === 1 ? [`${name}…`] : [name, lastName]);
    }

    const words = String(text).split(/\s+/).filter(Boolean);
    if (!words.length) return [];

    const chunks: string[] = [];
    for (let i = 0; i < words.length; i++) {
        let chunk = words[i];
        while (TEXT_LINE_CONNECTORS.has(words[i].toUpperCase()) && i + 1 < words.length) {
            i += 1;
            chunk += ` ${words[i]}`;
        }
        chunks.push(chunk);
    }

    const lines: string[] = [];
    let cur = '';
    for (let i = 0; i < chunks.length; i++) {
        if (lines.length === maxLines - 1) {
            for (; i < chunks.length; i++) {
                const lastCandidate = cur ? `${cur} ${chunks[i]}` : chunks[i];
                if (cur !== '' && lastCandidate.length > maxCharsPerLine) break;
                cur = lastCandidate;
            }
            break;
        }
        const candidate = cur ? `${cur} ${chunks[i]}` : chunks[i];
        if (cur === '' || candidate.length <= maxCharsPerLine) {
            cur = candidate;
        } else {
            lines.push(cur);
            cur = chunks[i];
        }
    }
    if (cur) lines.push(cur);

    return pad(lines);
}
```

`splitEvenly()` (líneas ~649-675) queda sin uso después de esto — se puede borrar entera (no la
llama nadie más, es `private` y no se usa en ningún otro archivo).

Una línea vacía (`''`) en el array que después se unen con `\n` (`wrappedDisplayText`,
`PdfDesignElementGlyph.vue`) se ve igual que el `&nbsp;` del backend: ocupa el alto de un renglón
sin mostrar nada — no hace falta cambiar nada más en ese componente ni en los otros llamadores de
`wrapByCharsPerLine()` (los que solo miran `lines.length` para estimar alto/tamaño de fuente ya
funcionan bien, porque `pad()` ya les da el largo correcto).

## Dónde probarlo

Un texto corto (ej. "Juan Perez", con o sin `wrap_first_name`/nombre conocido) con `min_lines: 2`
o `3` tiene que verse en **una sola línea con el contenido**, más líneas en blanco abajo — nunca
separado en "Juan" / "Perez". Esto es justamente lo que hoy se ve mal y es la causa de que el
editor no coincida con el PDF.
