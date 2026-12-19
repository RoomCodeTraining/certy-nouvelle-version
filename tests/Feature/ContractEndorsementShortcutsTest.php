<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Organization;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** La fiche contrat propose en raccourci les avenants que son statut permet (hors renouvellement, qui a son bouton). */
class ContractEndorsementShortcutsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private function contract(string $status): Contract
    {
        $organization = Organization::create(['name' => 'Cabinet', 'slug' => 'cabinet-'.$status]);
        $this->user = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->user->organizations()->attach($organization->id, ['role' => 'admin']);
        $company = Company::create(['name' => 'SIDAM', 'code' => 'ASACI_SIDAM_'.$status, 'is_active' => true]);
        $client = Client::create(['organization_id' => $organization->id, 'owner_id' => $this->user->id, 'full_name' => 'KOUASSI Jean']);
        $brand = VehicleBrand::create(['name' => 'Toyota', 'slug' => 'toyota']);
        $model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Corolla', 'slug' => 'corolla']);
        $vehicle = Vehicle::create([
            'client_id' => $client->id, 'reference' => Vehicle::generateUniqueReference(), 'registration_number' => '1234AB01',
            'vehicle_brand_id' => $brand->id, 'vehicle_model_id' => $model->id,
        ]);

        return Contract::create([
            'organization_id' => $organization->id, 'client_id' => $client->id, 'vehicle_id' => $vehicle->id,
            'company_id' => $company->id, 'contract_type' => Contract::TYPE_VP, 'status' => $status,
            'start_date' => now()->toDateString(), 'end_date' => now()->addYear()->subDay()->toDateString(),
            'reference' => Contract::generateUniqueReference(),
        ]);
    }

    /** @return list<string> */
    private function shortcuts(Contract $contract): array
    {
        $this->withoutVite();
        $types = null;
        $this->actingAs($this->user)->get("/contracts/{$contract->id}")->assertInertia(function (AssertableInertia $page) use (&$types) {
            $page->component('Contracts/Show');
            $types = collect($page->toArray()['props']['endorsementTypes'])->pluck('value')->all();
        });

        return $types;
    }

    public function test_active_contract_offers_the_endorsements_of_an_active_policy(): void
    {
        $this->assertSame(
            ['registration_change', 'insured_change', 'suspension', 'extension', 'termination', 'cancellation_request'],
            $this->shortcuts($this->contract(Contract::STATUS_ACTIVE)),
        );
    }

    public function test_suspended_contract_offers_reinstatement(): void
    {
        $this->assertSame(
            ['reinstatement', 'termination', 'cancellation_request'],
            $this->shortcuts($this->contract(Contract::STATUS_SUSPENDED)),
        );
    }

    public function test_draft_contract_offers_none(): void
    {
        $this->assertSame([], $this->shortcuts($this->contract(Contract::STATUS_DRAFT)));
    }
}
