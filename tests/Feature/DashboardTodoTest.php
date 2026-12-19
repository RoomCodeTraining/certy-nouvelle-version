<?php

namespace Tests\Feature;

use App\Models\AsaciPayment;
use App\Models\AsaciRequest;
use App\Models\Client;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Le bloc « À traiter » du tableau de bord compte ce qui attend une action du courtier. */
class DashboardTodoTest extends TestCase
{
    use RefreshDatabase;

    public function test_todo_counts_requests_by_what_they_wait_for(): void
    {
        $this->withoutVite();
        $organization = Organization::create(['name' => 'Cabinet', 'slug' => 'cabinet']);
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->organizations()->attach($organization->id, ['role' => 'admin']);
        $company = Company::create(['name' => 'SIDAM', 'code' => 'ASACI_SIDAM', 'is_active' => true]);
        $client = Client::create(['organization_id' => $organization->id, 'owner_id' => $user->id, 'full_name' => 'KOUASSI Jean']);

        $request = fn (string $status, ?string $link = null) => AsaciRequest::create([
            'reference' => AsaciRequest::generateUniqueReference(),
            'kind' => 'new_business',
            'status' => $status,
            'organization_id' => $organization->id,
            'created_by_id' => $user->id,
            'company_id' => $company->id,
            'client_id' => $client->id,
            'details' => [],
            'asaci' => $link ? ['payment' => ['link' => $link]] : [],
        ]);

        $request(AsaciRequest::STATUS_QUOTED);
        $request(AsaciRequest::STATUS_PAYMENT, 'https://pay/en-attente');
        $failed = $request(AsaciRequest::STATUS_PAYMENT, 'https://pay/nouveau');
        // Le lien échoué est l'ancien : un nouveau lien a été généré depuis, le paiement reste en attente.
        AsaciPayment::create(['asaci_request_id' => $failed->id, 'status' => AsaciPayment::STATUS_FAILED, 'link' => 'https://pay/ancien', 'amount' => 1000]);
        $stillFailing = $request(AsaciRequest::STATUS_PAYMENT, 'https://pay/echoue');
        AsaciPayment::create(['asaci_request_id' => $stillFailing->id, 'status' => AsaciPayment::STATUS_FAILED, 'link' => 'https://pay/echoue', 'amount' => 1000]);
        $request(AsaciRequest::STATUS_ISSUED);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Dashboard')
            ->where('todo.to_validate', 1)
            ->where('todo.awaiting_payment', 2)
            ->where('todo.failed_payment', 1)
            ->where('todo.expiring', 0));
    }
}
