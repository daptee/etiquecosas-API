# Directorios de PDF — carpeta "prueba" (pruebas de la pantalla de diseños)

Hasta ahora, cuando se descargaba/previsualizaba un PDF desde la pantalla de diseños (editor), ese archivo se guardaba mezclado con los PDFs de pedidos reales dentro de `storage/.../planchas/{fecha}/`. Eso ensuciaba el módulo de directorios (`/pdf-directories`) con archivos que no son de ninguna venta real.

Ahora esas descargas de prueba van a una subcarpeta `prueba/` dentro de la carpeta del día, y el back las separa en una lista aparte.

---

## `GET /pdf-directories/{fecha}` — nuevo campo `pdfs_prueba`

La respuesta ahora trae una tercera lista, al mismo nivel que `pdfs_pedidos` y `extras`:

```json
{
  "fecha": "06-12-2026",
  "pdfs_pedidos": [ ... ],
  "pdfs_prueba": [
    {
      "nombre": "111111-import-test-Etiquetas temáticas-EMOJIS-1.pdf",
      "ruta": "...",
      "tamanio": 58212,
      "fecha_modificacion": "2026-12-06 14:03:11",
      "design_id": 121
    }
  ],
  "extras": [ ... ]
}
```

Mismo formato de item que `pdfs_pedidos` (incluye `design_id`, con la misma lógica de "mejor esfuerzo" que ya documenta `PDF_DIRECTORIOS_VER_EDITAR_REGENERAR.md`). La diferencia es solo el origen: estos archivos no corresponden a una línea de venta real, sino a una descarga hecha desde el editor (preview).

**Sugerencia de UI**: mostrar `pdfs_prueba` como una sección separada dentro de la carpeta del día (p. ej. "Pruebas de diseño"), no mezclada con los PDFs de pedidos.

---

## Ver / descargar un PDF de `pdfs_prueba`

Funcionan los mismos endpoints que ya usás para `pdfs_pedidos`, pasando el `nombre` tal cual viene en el item:

```
GET  /pdf-directories/{fecha}/view/{nombrePdf}
GET  /pdf-directories/{fecha}/download/{nombrePdf}
```

No hace falta ningún parámetro ni ruta distinta — el back ya sabe buscar también dentro de `prueba/`.

---

## Permisos

Un PDF de `pdfs_prueba` no tiene un pedido/venta real detrás, así que no aplica el chequeo de "¿este pedido es de este diseñador?": cualquier usuario con acceso al módulo de directorios puede verlos/descargarlos, sean admin o diseñador.

---

## Qué NO cambió

- El ZIP de la carpeta completa (`POST /pdf-directories/{fecha}/download-zip`) **todavía no incluye** los PDFs de `prueba/`. Si lo necesitan ahí también, avisen y se agrega.
- Los PDFs de pedidos reales (`pdfs_pedidos`) no se tocaron: siguen generándose y listándose exactamente igual que antes.
