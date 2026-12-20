<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Taux de rétrocession fixés par l'administrateur principal : la part de la commission ASACI accordée à chaque
 * bureau, puis la part de celle du bureau accordée à chacun de ses utilisateurs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('office_commission_rates', function (Blueprint $table) {
            $table->id();
            $table->string('office_code')->unique()->comment('Code bureau ASACI, en minuscules ; vide pour les utilisateurs sans bureau');
            $table->decimal('rate', 5, 2)->comment('Part (en %) de la commission ASACI accordée au bureau');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->decimal('commission_share_rate', 5, 2)->nullable()->comment('Part (en %) de la part du bureau accordée à l’utilisateur');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('commission_share_rate');
        });
        Schema::dropIfExists('office_commission_rates');
    }
};
