<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asaci_connections', function (Blueprint $table) {
            $table->id();
            $table->string('base_url');
            $table->string('workspace', 100);
            $table->string('broker_code', 100)->nullable();
            $table->string('api_key')->nullable();
            $table->text('api_secret')->nullable();
            $table->string('email')->nullable();
            $table->text('password')->nullable();
            $table->foreignId('connected_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->string('asaci_code', 100)->nullable()->unique()->after('code');
        });
        Schema::table('clients', function (Blueprint $table) {
            $table->string('asaci_id', 64)->nullable()->index();
        });
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('asaci_id', 64)->nullable()->index();
        });
        Schema::table('contracts', function (Blueprint $table) {
            // Police ASACI ; partagée par l'affaire nouvelle et ses avenants.
            $table->string('asaci_id', 64)->nullable()->index();
            $table->string('asaci_endorsement_id', 64)->nullable()->unique();
        });

        Schema::create('asaci_requests', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();
            $table->string('kind', 20);
            $table->string('endorsement_type', 40)->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            // Contrat visé par l'avenant, ou contrat renouvelé par une affaire nouvelle.
            $table->foreignId('parent_contract_id')->nullable()->constrained('contracts')->nullOnDelete();
            // Contrat issu de la demande.
            $table->foreignId('contract_id')->nullable()->constrained('contracts')->nullOnDelete();
            $table->json('details');
            $table->json('quotation')->nullable();
            $table->json('asaci')->nullable();
            $table->unsignedBigInteger('amount')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asaci_requests');

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropIndex(['asaci_id']);
            $table->dropUnique(['asaci_endorsement_id']);
            $table->dropColumn(['asaci_id', 'asaci_endorsement_id']);
        });
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropIndex(['asaci_id']);
            $table->dropColumn('asaci_id');
        });
        Schema::table('clients', function (Blueprint $table) {
            $table->dropIndex(['asaci_id']);
            $table->dropColumn('asaci_id');
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropUnique(['asaci_code']);
            $table->dropColumn('asaci_code');
        });

        Schema::dropIfExists('asaci_connections');
    }
};
