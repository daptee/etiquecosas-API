-- ============================================================
-- Compras sin cargo con cupón (ej. acciones con influencers).
-- Mercado Pago no acepta preferencias con monto 0: si el cupón tiene
-- allows_free_checkout = 1 y la venta queda en $0, el back la aprueba
-- directamente sin pasar por Mercado Pago.
-- Equivalente en SQL crudo a la migración
-- database/migrations/2026_12_11_000000_add_allows_free_checkout_to_coupons_table.php
-- ============================================================

ALTER TABLE coupons
    ADD COLUMN allows_free_checkout TINYINT(1) NOT NULL DEFAULT 0 AFTER flash_enabled;

-- Método de pago para identificar estas ventas en reportes
INSERT INTO payment_methods (name, description, status_id, created_at, updated_at)
SELECT 'Sin cargo (cupón)', 'Venta en $0 cubierta por un cupón que permite compra sin cargo', 1, NOW(), NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM payment_methods WHERE name = 'Sin cargo (cupón)');
