<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Liens de paiement ASAPay transmis aux clients, avec leur issue : en attente, reçu, échoué ou annulé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asaci_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asaci_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->index();
            $table->string('asaci_status', 40)->nullable();
            $table->string('reference', 100)->nullable();
            $table->text('link');
            $table->unsignedBigInteger('amount');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        // Liens déjà générés : en attente, ou reçus si la demande a avancé jusqu'à l'émission.
        DB::table('asaci_requests')->whereIn('status', ['payment', 'issuing', 'issued'])->orderBy('id')
            ->each(function (object $request): void {
                $payment = json_decode((string) $request->asaci, true)['payment'] ?? null;

                if (! is_array($payment) || blank($payment['link'] ?? null)) {
                    return;
                }

                $paid = $request->status !== 'payment';
                DB::table('asaci_payments')->insert([
                    'asaci_request_id' => $request->id,
                    'created_by_id' => $request->created_by_id,
                    'status' => $paid ? 'paid' : 'pending',
                    'reference' => $payment['reference'] ?? null,
                    'link' => $payment['link'],
                    'amount' => (int) ($payment['amount'] ?? $request->amount ?? 0),
                    'due_at' => $payment['due_at'] ?? null,
                    'paid_at' => $paid ? ($request->issued_at ?? $request->updated_at) : null,
                    'created_at' => $request->updated_at,
                    'updated_at' => $request->updated_at,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('asaci_payments');
    }
};
