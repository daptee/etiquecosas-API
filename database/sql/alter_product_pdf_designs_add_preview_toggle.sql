-- Permite ocultar la vista previa (data.pages) de un diseño acumulable
-- puntual en el detalle de producto de la web de clientes, sin afectar a
-- los demás diseños acumulables del sitio. Es por diseño, no global.
-- Se ignora para diseños fill_mode='single' (siempre se muestran).
ALTER TABLE `product_pdf_designs`
  ADD COLUMN `mostrar_preview_pdf_acumulable` TINYINT(1) NOT NULL DEFAULT 1 AFTER `fill_mode`;
