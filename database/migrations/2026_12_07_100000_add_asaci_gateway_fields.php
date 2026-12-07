<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            // Données de tarification transmises au marché (réductions calculées par la plateforme ASACI)
            $table->string('socio_professional_category', 20)->nullable()->after('reduction_on_profession_amount');
            $table->unsignedTinyInteger('claim_free_years')->nullable()->after('socio_professional_category');

            // Suivi du parcours de souscription gateway
            $table->string('gateway_request_id', 26)->nullable()->unique();
            $table->uuid('gateway_idempotency_key')->nullable();
            $table->string('gateway_status', 40)->nullable();
            $table->text('gateway_magic_link')->nullable();
            $table->timestamp('gateway_magic_link_expires_at')->nullable();
            $table->text('gateway_payment_link')->nullable();
            $table->unsignedBigInteger('gateway_amount_due')->nullable();
            $table->unsignedBigInteger('gateway_declared_rc')->nullable();
            $table->unsignedBigInteger('gateway_declared_ttc')->nullable();
            $table->json('gateway_data')->nullable();
            $table->timestamp('gateway_synced_at')->nullable();
        });

        Schema::table('vehicles', function (Blueprint $table) {
            // PTAC en kg : obligatoire côté gateway pour les catégories 02 et 03
            $table->unsignedInteger('gross_vehicle_weight')->nullable()->after('payload_capacity');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropUnique(['gateway_request_id']);
            $table->dropColumn([
                'socio_professional_category',
                'claim_free_years',
                'gateway_request_id',
                'gateway_idempotency_key',
                'gateway_status',
                'gateway_magic_link',
                'gateway_magic_link_expires_at',
                'gateway_payment_link',
                'gateway_amount_due',
                'gateway_declared_rc',
                'gateway_declared_ttc',
                'gateway_data',
                'gateway_synced_at',
            ]);
        });

        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropColumn('gross_vehicle_weight');
        });
    }
};
