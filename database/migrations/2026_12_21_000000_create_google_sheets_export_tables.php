<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Planillas de Google (la interna que ya usan y una por proveedor).
        // La planilla tiene que estar compartida como Editor con el email de
        // la service account (GET /sheet-destinations/service-account).
        Schema::create('sheet_destinations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('type', ['internal', 'supplier']);
            $table->string('spreadsheet_id');
            // Pestañas compartidas por material (solo planilla interna).
            $table->string('textil_tab')->default('Textil');
            $table->string('vinilo_tab')->default('Vinilo');
            // Filas con "Fecha" más vieja que esto se borran en cada corrida.
            $table->unsignedSmallInteger('retention_months')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('product_sheet_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->foreignId('sheet_destination_id')->nullable()->constrained('sheet_destinations')->nullOnDelete();
            // textil | vinilo | own. En planillas de proveedor siempre "own".
            $table->enum('tab', ['textil', 'vinilo', 'own'])->default('own');
            // Nombre de la pestaña propia; null = nombre del producto.
            $table->string('own_tab_name')->nullable();
            // column = una fila con columna "Cantidad"; rows = una fila por unidad.
            $table->enum('quantity_mode', ['column', 'rows'])->default('column');
            // Si está activo, las ventas de estos productos combo también se
            // vuelcan en la planilla/pestaña de este producto.
            $table->boolean('apply_to_combos')->default(false);
            $table->json('combo_product_ids')->nullable();
            $table->timestamps();
        });

        // Qué línea de venta ya se escribió y dónde: evita duplicados si el
        // proceso corre dos veces y permite reintentar las que fallaron.
        Schema::create('sheet_export_logs', function (Blueprint $table) {
            $table->id();
            // sales_products.id es BIGINT con signo (tabla creada fuera de migraciones).
            $table->bigInteger('sale_product_id');
            $table->foreign('sale_product_id')->references('id')->on('sales_products')->cascadeOnDelete();
            $table->foreignId('product_sheet_config_id')->constrained('product_sheet_configs')->cascadeOnDelete();
            $table->unsignedBigInteger('sale_id');
            $table->unsignedBigInteger('sheet_destination_id')->nullable();
            $table->string('tab')->nullable();
            $table->unsignedInteger('rows_written')->default(0);
            $table->enum('status', ['success', 'error']);
            $table->text('error')->nullable();
            $table->timestamp('exported_at')->nullable();
            $table->timestamps();

            $table->unique(['sale_product_id', 'product_sheet_config_id'], 'sheet_export_logs_line_config_unique');
            $table->index('sale_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_export_logs');
        Schema::dropIfExists('product_sheet_configs');
        Schema::dropIfExists('sheet_destinations');
    }
};
