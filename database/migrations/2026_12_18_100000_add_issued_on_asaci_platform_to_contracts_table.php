<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contrat émis par la nouvelle plateforme ASACI (affaire nouvelle, renouvellement ou avenant passés par une
 * demande ASACI). Un ancien contrat seulement rattaché à sa police ASACI garde false, même avec un asaci_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->boolean('issued_on_asaci_platform')->default(false)->index()->after('asaci_endorsement_id');
        });

        // Contrats déjà émis : ceux qu'une demande ASACI a produits.
        DB::table('contracts')
            ->whereIn('id', DB::table('asaci_requests')->whereNotNull('contract_id')->select('contract_id'))
            ->update(['issued_on_asaci_platform' => true]);
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropIndex(['issued_on_asaci_platform']);
            $table->dropColumn('issued_on_asaci_platform');
        });
    }
};
