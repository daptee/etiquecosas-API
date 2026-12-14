<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Habilita que el cupón deje la compra en $0 (acciones con
        // influencers, regalos, etc.). Mercado Pago no acepta preferencias
        // con monto 0, así que esas ventas se aprueban directo en el back.
        if (!Schema::hasColumn('coupons', 'allows_free_checkout')) {
            Schema::table('coupons', function (Blueprint $table) {
                $table->boolean('allows_free_checkout')->default(false)->after('flash_enabled');
            });
        }

        // Método de pago para identificar las ventas sin cargo en reportes.
        $exists = DB::table('payment_methods')->where('name', 'Sin cargo (cupón)')->exists();
        if (!$exists) {
            DB::table('payment_methods')->insert([
                'name' => 'Sin cargo (cupón)',
                'description' => 'Venta en $0 cubierta por un cupón que permite compra sin cargo',
                'status_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('allows_free_checkout');
        });
    }
};
