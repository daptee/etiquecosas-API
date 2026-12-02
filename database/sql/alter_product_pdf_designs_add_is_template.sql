-- Un diseño marcado como plantilla (ver PDF_PLANTILLAS_DISENO.md /
-- PDF_PLANTILLAS_DISENO_BACK.md): sus páginas se pueden vincular desde otros
-- diseños (data.pages[].template_ref) para reusar su distribución. Al
-- guardar la plantilla, TemplatePagePropagator reescribe y persiste esas
-- páginas vinculadas.
ALTER TABLE `product_pdf_designs`
  ADD COLUMN `is_template` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_published`;
