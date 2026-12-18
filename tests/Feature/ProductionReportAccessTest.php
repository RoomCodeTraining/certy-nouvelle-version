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
use Tests\TestCase;

/**
 * Rapport de production : tout le cabinet pour l'administrateur du cabinet,
 * les collaborateurs de son bureau pour l'administrateur représentation, rien pour un producteur.
 */
class ProductionReportAccessTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $mainAdmin;

    private User $officeAdmin;

    private User $colleague;

    private User $otherOffice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->organization = Organization::create(['name' => 'Cabinet', 'slug' => 'cabinet-test']);
        $this->mainAdmin = $this->member(['name' => 'Admin cabinet', 'office_code' => 'MAIN', 'is_root' => true, 'user_role_code' => 'main_office_admin']);
        $this->officeAdmin = $this->member(['name' => 'Admin Divo', 'office_code' => 'BUR01', 'user_role_code' => 'office_admin']);
        $this->colleague = $this->member(['name' => 'Agent Divo', 'office_code' => 'bur01', 'user_role_code' => 'agent']);
        $this->otherOffice = $this->member(['name' => 'Agent Gagnoa', 'office_code' => 'BUR02', 'user_role_code' => 'agent']);

        $company = Company::create(['name' => 'NSIA', 'code' => 'NSIA']);
        $brand = VehicleBrand::create(['name' => 'Toyota', 'slug' => 'toyota']);
        $model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Corolla', 'slug' => 'corolla']);

        foreach ([$this->officeAdmin, $this->colleague, $this->otherOffice, $this->mainAdmin] as $index => $user) {
            $client = Client::create(['organization_id' => $this->organization->id, 'owner_id' => $user->id, 'full_name' => "Client {$index}"]);
            $vehicle = Vehicle::create([
                'client_id' => $client->id,
                'pricing_type' => 'VP',
                'vehicle_brand_id' => $brand->id,
                'vehicle_model_id' => $model->id,
                'registration_number' => "AB{$index}234CI",
            ]);
            Contract::create([
                'organization_id' => $this->organization->id,
                'client_id' => $client->id,
                'vehicle_id' => $vehicle->id,
                'company_id' => $company->id,
                'contract_type' => Contract::TYPE_VP,
                'status' => Contract::STATUS_VALIDATED,
                'start_date' => now()->startOfMonth()->toDateString(),
                'end_date' => now()->startOfMonth()->addYear()->toDateString(),
                'created_by_id' => $user->id,
            ])->forceFill(['issued_on_asaci_platform' => $user->is($this->colleague)])->save();
        }
    }

    public function test_main_admin_sees_the_whole_firm(): void
    {
        $this->actingAs($this->mainAdmin)->get('/reports/production')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('rows', 4)->where('contracts.total', 4));
    }

    public function test_office_admin_sees_the_production_of_their_office_only(): void
    {
        $this->actingAs($this->officeAdmin)->get('/reports/production')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('auth.user.can_view_production', true)
                ->where('users', fn ($users) => collect($users)->pluck('name')->sort()->values()->all() === ['Admin Divo', 'Agent Divo'])
                ->where('contracts.total', 2));

        // Vue détaillée d'un producteur : ses contrats, avec leur origine.
        $this->actingAs($this->officeAdmin)->get('/reports/production?user_id='.$this->colleague->id)
            ->assertInertia(fn ($page) => $page
                ->where('contracts.total', 1)
                ->where('contracts.data.0.producer', 'Agent Divo')
                ->where('contracts.data.0.issued_on_asaci_platform', true));

        // Filtrer sur un producteur d'un autre bureau ne révèle rien.
        $this->actingAs($this->officeAdmin)->get('/reports/production?user_id='.$this->otherOffice->id)
            ->assertInertia(fn ($page) => $page->has('rows', 0)->where('contracts.total', 0));

        $this->actingAs($this->officeAdmin)->get('/reports/production/export')->assertOk();
    }

    public function test_producer_cannot_open_the_report(): void
    {
        $this->actingAs($this->colleague)->get('/reports/production')->assertForbidden();
        $this->actingAs($this->colleague)->get('/reports/production/export')->assertForbidden();
    }

    private function member(array $attributes): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now(), ...$attributes]);
        $this->organization->users()->attach($user->id, ['role' => 'member']);

        return $user;
    }
}
