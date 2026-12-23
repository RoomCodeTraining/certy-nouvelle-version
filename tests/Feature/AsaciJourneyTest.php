<?php

namespace Tests\Feature;

use App\Models\AsaciConnection;
use App\Models\AsaciPayment;
use App\Models\AsaciRequest;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Organization;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Services\Asaci\AsaciNewBusiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Nouvelle affaire et avenants de bout en bout, la plateforme ASACI étant simulée au niveau HTTP.
 */
class AsaciJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM = 'https://asaci.test';

    private User $user;

    private Organization $organization;

    private Company $company;

    /** @var array<string, mixed> réponses de la plateforme, modifiables par chaque test */
    private array $platform;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->organization = Organization::create(['name' => 'Cabinet', 'slug' => 'cabinet']);
        $this->user = User::factory()->create();
        $this->user->organizations()->attach($this->organization->id, ['role' => 'admin']);
        $this->company = Company::create(['name' => 'SIDAM', 'code' => 'ASACI_SIDAM', 'is_active' => true]);
        (new AsaciConnection(['base_url' => self::PLATFORM, 'workspace' => 'ws', 'broker_code' => 'BRK', 'api_key' => 'key', 'api_secret' => 'secret']))->save();

        $this->platform = [
            'category' => '01',
            'paid' => false,
            'payments' => [],
            'contract' => ['status' => 'DRAFT', 'proposal' => true, 'proposalNumber' => 'PR-1', 'effectiveDate' => today()->toDateString(), 'expiryDate' => today()->addYear()->subDay()->toDateString()],
            'breakdown' => $this->breakdown(69000),
            'endorsements' => [],
            'endorsement' => ['id' => 'END-1', 'reference' => 'AV-1', 'status' => 'QUOTE', 'premiumDelta' => 0],
        ];
        $this->fakePlatform();
    }

    public function test_new_business_goes_from_premium_to_issued_contract(): void
    {
        $this->actingAs($this->user)->get('/contracts/create')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Contracts/Create')
            ->where('platform.connected', true)
            // La compagnie existante est reconnue, pas dupliquée.
            ->where('platform.companies', [['id' => $this->company->id, 'name' => 'SIDAM']])
            ->where('platform.durations.0.months', 12));
        $this->assertSame(1, Company::count());
        $this->assertSame('SIDAM', $this->company->fresh()->asaci_code);

        $this->post('/contracts/create/vehicle/find', ['registration' => 'AB 123 CD 01', 'company_id' => $this->company->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('asaci_vehicle', fn (array $vehicle): bool => $vehicle['asaci_id'] === 'VEH-1' && $vehicle['category_code'] === '01');

        $this->post('/contracts', [...$this->newBusiness(), 'next' => 'simulation'])->assertSessionHasNoErrors()
            ->assertRedirect('/asaci-requests/'.AsaciRequest::sole()->id);
        $request = AsaciRequest::sole();
        $this->assertSame(AsaciRequest::STATUS_QUOTED, $request->status);
        $this->assertSame(69000, $request->amount);
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'POST' && str_ends_with($http->url(), '/provider/contracts')
            && $http['effectiveDate'] === today()->addDays(3)->toDateString().' 00:00:00'
            && $http['durationCode'] === '12_MOIS'
            && $http->hasHeader('X-Company-Code', 'SIDAM')
            && $http->hasHeader('X-Signature'));

        $this->put("/asaci-requests/{$request->id}/cover", ['formula' => 'TIERS_COMPLET', 'damage' => ['DMG_GLASS'], 'ipt' => 'IPT_1', 'discount_rate' => 5])->assertSessionHasNoErrors();
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'PUT' && str_ends_with($http->url(), '/cover')
            && $http['formulaCode'] === 'TIERS_COMPLET' && $http['damageGuarantees'] === ['DMG_GLASS'] && $http['withDamageGuarantee'] === true && $http['iptGuarantees'] === ['IPT_1']);
        Http::assertSent(fn (HttpRequest $http): bool => str_ends_with($http->url(), '/commercial-discount-rate') && $http['commercialDiscountRate'] === 5);
        $this->assertSame('Tiers complet', $request->fresh()->quotation['formula_label']);

        $this->post("/asaci-requests/{$request->id}/accept")->assertSessionHasNoErrors();
        $this->assertSame('https://pay.test/1', $request->fresh()->asaci['payment']['link']);
        $this->assertSame(AsaciRequest::STATUS_PAYMENT, $request->fresh()->status);

        $this->post("/asaci-requests/{$request->id}/check")->assertSessionHas('success', 'Paiement pas encore reçu.');
        $this->assertSame(0, Contract::count());

        $this->platform['paid'] = true;
        $this->platform['contract'] = [...$this->platform['contract'], 'status' => 'ACTIVE', 'proposal' => false, 'policyNumber' => 'POL-1'];
        $this->artisan('asaci:check-requests')->assertSuccessful();

        $contract = Contract::sole();
        $this->assertSame($contract->id, $request->fresh()->contract_id);
        $this->assertSame(['POL-1', Contract::STATUS_ACTIVE, Contract::TYPE_VP, 69000, 45000, 5000, 2500, 'ATT-1'], [
            $contract->policy_number, $contract->status, $contract->contract_type, $contract->total_amount, $contract->rc_amount,
            $contract->optional_guarantees_amount, $contract->agency_accessory, $contract->attestation_number,
        ]);
        $this->assertSame($this->user->id, $contract->created_by_id);
        $this->assertSame('Toyota', $contract->vehicle->brand->name);
        $this->assertSame(125, $contract->vehicle->engine_capacity);
        $this->assertTrue($contract->issued_on_asaci_platform);

        // La prime vient de la plateforme : elle n'est jamais recalculée par les grilles.
        $contract->computeAndFillStoredAmounts();
        $this->assertSame(69000, $contract->fresh()->total_amount);

        $this->get("/contracts/{$contract->id}")->assertOk();
        $this->get("/contracts/{$contract->id}/asaci-document")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/contracts')->assertOk();
        $this->get('/api/statistics')->assertJson(['contrats_actifs' => 1, 'revenus_totaux' => 69000]);
    }

    public function test_manual_vehicle_creation_sends_required_displacement_brand_and_model_to_asaci(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');

        $vehicle = [
            'company_id' => $this->company->id,
            'registration_number' => 'AB 123 CD 01',
            'brand_id' => 'B',
            'model_id' => 'M',
            'usage_id' => 'U',
            'vehicle_type_id' => 'T',
            'gender_id' => 'G',
            'vehicle_category_id' => 'CAT-05',
            'circulation_city_id' => 'CITY-1',
            'energy_id' => 'E',
            'engine_displacement_cc' => 125,
            'number_of_seats' => 2,
            'payload_tons' => 0,
            'first_registration_date' => today()->subYear()->toDateString(),
            'new_value' => 1000000,
        ];

        $this->post('/contracts/create/vehicle', [...$vehicle, 'engine_displacement_cc' => null])
            ->assertSessionHasErrors('engine_displacement_cc');

        $this->post('/contracts/create/vehicle', $vehicle)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('asaci_vehicle', fn (array $identified): bool => $identified['engine_capacity'] === 125);

        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'POST'
            && str_ends_with($http->url(), '/api/v1/vehicles')
            && $http['brandId'] === 'B'
            && $http['modelId'] === 'M'
            && $http['engineDisplacementCc'] === 125);
    }

    public function test_create_proposal_opens_cover_and_validation(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');

        $this->post('/contracts', [...$this->newBusiness(), 'next' => 'proposal'])->assertSessionHasNoErrors()
            ->assertRedirect('/asaci-requests/'.AsaciRequest::sole()->id.'?tab=cover');
        $this->assertSame(AsaciRequest::STATUS_QUOTED, AsaciRequest::sole()->status);

        $this->post('/contracts', [...$this->newBusiness(), 'next' => 'autre'])->assertSessionHasErrors('next');
    }

    public function test_unknown_registration_sends_to_manual_entry_but_an_outage_does_not(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');

        $this->platform['unknown_vehicle'] = true;
        $this->post('/contracts/create/vehicle/find', ['registration' => 'ZZ 404 ZZ 01', 'company_id' => $this->company->id])
            ->assertSessionHasErrors(['vehicle_unknown' => 'Ce véhicule n’existe pas encore sur la plateforme ASACI : créez-le en remplissant le formulaire.'])
            ->assertSessionDoesntHaveErrors('registration');

        // Une panne n'est pas un véhicule inconnu : elle reste sous le champ, sans basculer vers la saisie.
        $this->platform = [...$this->platform, 'unknown_vehicle' => false, 'vehicle_outage' => true];
        $this->post('/contracts/create/vehicle/find', ['registration' => 'AB 123 CD 01', 'company_id' => $this->company->id])
            ->assertSessionHasErrors('registration')
            ->assertSessionDoesntHaveErrors('vehicle_unknown');
    }

    public function test_company_vehicle_moves_to_category_12_before_the_proposal(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness(['insured' => ['type' => 'TAPM', 'last_name' => 'TRANS SARL', 'phone' => '0700000000']]))->assertSessionHasNoErrors();

        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'PUT' && str_contains($http->url(), '/vehicles/VEH-1') && $http['vehicleCategoryId'] === 'CAT-12');
        $this->assertSame('12', AsaciRequest::sole()->details['vehicle']['category_code']);
        Http::assertSent(fn (HttpRequest $http): bool => str_ends_with($http->url(), '/subscribers') && $http['personType'] === 'MORALE' && $http['companyName'] === 'TRANS SARL');
    }

    public function test_refused_premium_stays_correctable_and_is_not_duplicated(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $this->platform['refuse_proposal'] = 'Véhicule déjà assuré';
        $this->post('/contracts', $this->newBusiness())->assertRedirect('/asaci-requests/'.AsaciRequest::sole()->id);
        $request = AsaciRequest::sole();
        $this->assertSame(AsaciRequest::STATUS_DRAFT, $request->status);
        $this->assertSame('Plateforme ASACI : Véhicule déjà assuré', $request->error);
        $this->get("/asaci-requests/{$request->id}")->assertOk();
        $this->get("/contracts/create?request={$request->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('initial.draft.insured.last_name', 'KOUASSI'));

        unset($this->platform['refuse_proposal']);
        $this->post("/asaci-requests/{$request->id}/quote");
        $this->assertSame(AsaciRequest::STATUS_QUOTED, $request->fresh()->status);
        Http::assertSentCount(collect(Http::recorded())->count());
        $this->assertCount(1, Http::recorded(fn (HttpRequest $http): bool => str_ends_with($http->url(), '/subscribers')));
    }

    public function test_past_effective_date_and_missing_vehicle_are_refused(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', [...$this->newBusiness(), 'effective_date' => today()->subDay()->toDateString(), 'vehicle' => null])
            ->assertSessionHasErrors(['effective_date', 'vehicle.asaci_id']);
        $this->assertSame(0, AsaciRequest::count());
        $this->assertSame(0, Client::count());
    }

    public function test_registration_change_updates_the_contract_after_payment(): void
    {
        Storage::fake('local');
        $contract = $this->issuedContract();
        $this->platform['endorsement']['premiumDelta'] = 5000;

        $this->actingAs($this->user)->get("/contracts/{$contract->id}/endorse")->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Contracts/Endorse')
            ->where('contract.state', 'actif')
            ->where('types', fn ($types): bool => collect($types)->pluck('value')->contains('registration_change') && ! collect($types)->pluck('value')->contains('reinstatement')));

        $this->post("/contracts/{$contract->id}/endorse", [
            'type' => 'registration_change', 'new_registration' => 'zz 999 yy 01', 'effective_date' => today()->toDateString(),
            'reason' => 'Changement de série', 'card' => UploadedFile::fake()->image('carte.jpg'),
        ])->assertSessionHasNoErrors();
        $request = AsaciRequest::sole();
        $this->assertSame([AsaciRequest::STATUS_QUOTED, 5000], [$request->status, $request->amount]);
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'PATCH' && $http['newRegistrationNumber'] === 'ZZ999YY01' && $http['endorsementId'] === 'T-CHANGEMENT_IMMATRICULATION');

        // Un second avenant est refusé tant que le premier n'est pas terminé.
        $this->post("/contracts/{$contract->id}/endorse", ['type' => 'extension', 'duration_months' => 1])->assertSessionHasErrors('type');

        $this->post("/asaci-requests/{$request->id}/accept");
        $this->platform['paid'] = true;
        $this->platform['endorsement']['status'] = 'ISSUED';
        $this->post("/asaci-requests/{$request->id}/check")->assertSessionHas('success', 'Avenant émis.');

        $this->assertSame('ZZ 999 YY 01', $contract->vehicle->fresh()->registration_number);
        $child = Contract::where('parent_id', $contract->id)->sole();
        $this->assertSame(['registration_change', 5000, Contract::STATUS_VALIDATED], [$child->endorsement_type, $child->total_amount, $child->status]);
        $this->assertTrue($child->issued_on_asaci_platform);
        $this->assertTrue(Contract::query()->forDealScope('endorsement')->whereKey($child->id)->exists());
        $this->get("/contracts/{$child->id}")->assertOk();
    }

    public function test_suspension_applies_at_once_and_allows_only_a_return(): void
    {
        $contract = $this->issuedContract();
        $this->platform['endorsement']['status'] = 'ISSUED';
        $this->platform['after_endorsement'] = 'SUSPENDED';

        $this->actingAs($this->user)->post("/contracts/{$contract->id}/endorse", ['type' => 'suspension', 'effective_date' => today()->toDateString(), 'reason' => 'Véhicule immobilisé'])->assertSessionHasNoErrors();

        $this->assertSame(AsaciRequest::STATUS_ISSUED, AsaciRequest::sole()->status);
        $this->assertSame(Contract::STATUS_SUSPENDED, $contract->fresh()->status);
        $this->post("/contracts/{$contract->id}/endorse", ['type' => 'extension', 'duration_months' => 1])->assertSessionHasErrors('type');
        $this->get("/contracts/{$contract->id}/endorse")->assertInertia(fn (AssertableInertia $page) => $page->where('types.0.value', 'reinstatement'));
    }

    public function test_renewal_opens_a_new_period_with_the_full_premium(): void
    {
        $contract = $this->issuedContract();
        $start = $contract->end_date->copy()->addDay()->toDateString();
        $this->actingAs($this->user)->get("/contracts/{$contract->id}/renew")->assertRedirect("/contracts/{$contract->id}/endorse?type=renewal");
        $this->post("/contracts/{$contract->id}/endorse", ['type' => 'renewal', 'duration_months' => 12, 'effective_date' => today()->toDateString()])->assertSessionHasErrors('effective_date');

        $this->platform['endorsement'] = [...$this->platform['endorsement'], 'premiumDelta' => 69000];
        $this->post("/contracts/{$contract->id}/endorse", ['type' => 'renewal', 'duration_months' => 12, 'effective_date' => $start])->assertSessionHasNoErrors();
        $request = AsaciRequest::sole();
        $this->post("/asaci-requests/{$request->id}/accept");
        $this->platform['paid'] = true;
        $this->platform['endorsement']['status'] = 'ISSUED';
        $this->platform['contract']['expiryDate'] = $contract->end_date->copy()->addYear()->toDateString();
        $this->post("/asaci-requests/{$request->id}/check");

        $child = Contract::where('parent_id', $contract->id)->sole();
        $this->assertSame([$start, 45000, 69000, null], [$child->start_date->toDateString(), $child->rc_amount, $child->total_amount, $child->endorsement_type]);
        $this->assertTrue(Contract::query()->forDealScope('renewal')->whereKey($child->id)->exists());
        $this->assertTrue($contract->fresh()->end_date->equalTo($contract->end_date));
    }

    public function test_older_contract_is_attached_only_if_the_plate_matches(): void
    {
        $contract = $this->issuedContract(['asaci_id' => null, 'policy_number' => 'ANCIEN']);
        $this->platform['contracts'] = [['id' => 'CTR-1', 'policyNumber' => 'POL-1', 'company' => ['companyCode' => 'SIDAM']]];
        $this->actingAs($this->user)->post("/contracts/{$contract->id}/attach", ['policy_number' => 'POL-9'])->assertSessionHasErrors('policy_number');

        $contract->vehicle->update(['registration_number' => 'AUTRE']);
        $this->post("/contracts/{$contract->id}/attach", ['policy_number' => 'POL-1'])->assertSessionHasErrors('policy_number');

        $contract->vehicle->update(['registration_number' => 'AB-123-CD-01']);
        $this->post("/contracts/{$contract->id}/attach", ['policy_number' => 'pol-1'])->assertSessionHasNoErrors();
        $this->assertSame(['CTR-1', 'POL-1'], [$contract->fresh()->asaci_id, $contract->fresh()->policy_number]);
        // Rattaché à sa police, il n'a pas été émis par la plateforme.
        $this->assertFalse($contract->fresh()->issued_on_asaci_platform);
    }

    public function test_payment_links_are_tracked_from_pending_to_failed_cancelled_and_received(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness());
        $request = AsaciRequest::sole();

        $this->post("/asaci-requests/{$request->id}/accept")->assertSessionHasNoErrors();
        $payment = AsaciPayment::sole();
        $this->assertSame([AsaciPayment::STATUS_PENDING, 69000, 'https://pay.test/1', $this->user->id], [$payment->status, $payment->amount, $payment->link, $payment->created_by_id]);
        $this->get('/encaissements?tab=pending')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Finance/Payments')
            ->where('summary.pending', ['count' => 1, 'amount' => 69000])
            ->where('payments.data.0.link', 'https://pay.test/1'));

        // ASAPay signale le lien expiré : le paiement passe en échec, la demande le signale.
        $this->platform['payments'][0]['status'] = 'EXPIRED';
        $this->artisan('asaci:check-requests')->assertSuccessful();
        $this->assertSame([AsaciPayment::STATUS_FAILED, 'EXPIRED'], [$payment->fresh()->status, $payment->fresh()->asaci_status]);
        $this->get("/asaci-requests/{$request->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('request.payment_failed', true));

        $this->post("/asaci-requests/{$request->id}/cancel-payment")->assertSessionHasNoErrors();
        $this->assertSame(AsaciPayment::STATUS_CANCELLED, $payment->fresh()->status);
        $this->get('/encaissements?tab=failed')->assertInertia(fn (AssertableInertia $page) => $page->where('summary.failed.count', 1)->has('payments.data', 1));

        // Nouveau lien, payé : il est reçu, l'ancien reste annulé.
        $this->platform['payments'] = [];
        $this->post("/asaci-requests/{$request->id}/accept")->assertSessionHasNoErrors();
        $this->platform['paid'] = true;
        $this->platform['contract'] = [...$this->platform['contract'], 'status' => 'ACTIVE', 'proposal' => false, 'policyNumber' => 'POL-1'];
        $this->post("/asaci-requests/{$request->id}/check")->assertSessionHasNoErrors();

        $this->assertSame([AsaciPayment::STATUS_CANCELLED, AsaciPayment::STATUS_PAID], AsaciPayment::query()->orderBy('id')->pluck('status')->all());
        $this->assertNotNull(AsaciPayment::query()->where('status', AsaciPayment::STATUS_PAID)->sole()->paid_at);
        $this->get('/encaissements')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('summary.all.count', 2)
            ->where('summary.paid', ['count' => 1, 'amount' => 69000])
            ->where('payments.data.0.status_label', 'Reçu')
            ->where('payments.data.0.link', null));

        // Un autre producteur ne voit pas ces paiements.
        $other = User::factory()->create();
        $other->organizations()->attach($this->organization->id, ['role' => 'member']);
        $this->actingAs($other)->get('/encaissements')->assertInertia(fn (AssertableInertia $page) => $page->where('summary.all.count', 0));
    }

    public function test_commissions_are_attributed_to_their_producer(): void
    {
        $contract = $this->issuedContract(['created_by_id' => $this->user->id]);
        $this->platform['commissions'] = [
            ['id' => 'COM-1', 'accrualDate' => now()->toIso8601String(), 'contractId' => 'CTR-1', 'policyNumber' => 'POL-1', 'endorsementCode' => 'AFFAIRE_NOUVELLE',
                'subscriberName' => 'KOUASSI Jean', 'companyLabel' => 'SIDAM', 'baseAmount' => 50000, 'rate' => 12.5, 'commissionAmount' => 6250, 'taxAmount' => 469, 'netAmount' => 5781, 'status' => 'INTEGRATED'],
            ['id' => 'COM-2', 'accrualDate' => now()->toIso8601String(), 'contractId' => 'AUTRE', 'policyNumber' => 'POL-X', 'endorsementCode' => 'AFFAIRE_NOUVELLE',
                'baseAmount' => 40000, 'rate' => 10, 'commissionAmount' => 4000, 'taxAmount' => 300, 'netAmount' => 3700, 'status' => 'PAID'],
            ['id' => 'COM-OLD', 'accrualDate' => now()->subMonths(2)->toIso8601String(), 'contractId' => 'CTR-1', 'baseAmount' => 1, 'commissionAmount' => 1, 'netAmount' => 1, 'status' => 'PAID'],
        ];

        // Mes commissions est réservée à l'administrateur principal.
        $this->actingAs($this->user)->get('/commissions')->assertForbidden();
        $this->assertSame($this->user->id, $contract->created_by_id);

        // L'administrateur du cabinet voit tout, y compris la commission non rattachée, et filtre par producteur et statut.
        $admin = User::factory()->create(['is_root' => true]);
        $admin->organizations()->attach($this->organization->id, ['role' => 'admin']);
        $this->actingAs($admin)->get('/commissions')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Finance/Commissions')
            ->where('error', null)
            ->where('totals.net', 9481)
            ->where('summary.all', 2)
            ->where('summary.PAID', 1));
        $this->get("/commissions?user_id={$this->user->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('totals', ['base' => 50000, 'commission' => 6250, 'tax' => 469, 'net' => 5781, 'count' => 1])
            ->where('commissions.data.0.policy_number', 'POL-1')
            ->where('commissions.data.0.status_label', 'Intégrée'));
        $this->get('/commissions?status=PAID')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('totals.count', 1)
            ->where('commissions.data.0.producer', null));
    }

    public function test_commissions_are_shared_with_offices_and_producers_at_the_rates_set_by_the_main_administrator(): void
    {
        $this->issuedContract(['created_by_id' => $this->user->id]);
        $this->user->forceFill(['name' => 'Yao Brou', 'office_code' => 'BUR-1', 'commission_share_rate' => 50])->save();
        $officeAdmin = User::factory()->create(['name' => 'Awa Koné', 'office_code' => 'bur-1', 'user_role_code' => 'office_admin']);
        $officeAdmin->organizations()->attach($this->organization->id, ['role' => 'member']);
        $admin = User::factory()->create(['is_root' => true]);
        $admin->organizations()->attach($this->organization->id, ['role' => 'admin']);
        $this->platform['commissions'] = [
            ['id' => 'COM-1', 'accrualDate' => now()->toIso8601String(), 'contractId' => 'CTR-1', 'policyNumber' => 'POL-1', 'endorsementCode' => 'AFFAIRE_NOUVELLE',
                'subscriberName' => 'KOUASSI Jean', 'baseAmount' => 50000, 'rate' => 12.5, 'commissionAmount' => 6250, 'taxAmount' => 469, 'netAmount' => 5781, 'status' => 'INTEGRATED'],
            ['id' => 'COM-2', 'accrualDate' => now()->toIso8601String(), 'contractId' => 'AUTRE', 'baseAmount' => 40000, 'commissionAmount' => 4000, 'netAmount' => 3700, 'status' => 'PAID'],
        ];

        // Tant que le bureau n'a pas de taux, rien n'est dû.
        $this->actingAs($this->user)->get('/commissions/part')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Finance/CommissionShare')
            ->where('mode', 'producer')
            ->where('office', ['name' => 'BUR-1', 'rate' => null])
            ->where('totals.commission', 6250)
            ->where('totals.share', 0));

        // Seul l'administrateur principal fixe les taux.
        $this->actingAs($officeAdmin)->get('/commissions')->assertForbidden();
        $this->get('/commissions/taux')->assertForbidden();
        $this->put('/commissions/taux/bureaux', ['office' => 'BUR-1', 'rate' => 40])->assertForbidden();

        $this->actingAs($admin)->put('/commissions/taux/bureaux', ['office' => 'BUR-1', 'rate' => 40])->assertSessionHas('success', 'Taux de BUR-1 fixé à 40 %.');
        $this->put("/commissions/taux/utilisateurs/{$this->user->id}", ['rate' => 150])->assertSessionHasErrors(['rate' => 'Le taux ne peut pas dépasser 100 %.']);
        $this->get('/commissions/part')->assertRedirect('/commissions/taux');

        // Le bureau reçoit 40 % de la commission (2 500), le producteur 50 % de la part du bureau (1 250).
        $this->get('/commissions/taux')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Finance/CommissionRates')
            ->where('totals', ['commission' => 10250, 'shared' => 2500, 'unattributed' => 4000, 'unattributed_count' => 1])
            ->where('offices.0.key', 'bur-1')
            ->where('offices.0.name', 'BUR-1')
            ->where('offices.0.rate', 40)
            ->where('offices.0.share', 2500)
            ->where('offices.0.users.1.name', $this->user->name)
            ->where('offices.0.users.1.share', 1250));

        // L'administrateur représentation voit la prime, la commission et la part de son bureau, sans le taux ASACI.
        $this->actingAs($officeAdmin)->get('/commissions/part')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mode', 'office')
            ->where('office.rate', 40)
            ->where('totals', ['count' => 1, 'base' => 50000, 'commission' => 6250, 'office_share' => 2500, 'allocated' => 1250])
            ->where('producers.0', ['user_id' => $this->user->id, 'name' => $this->user->name, 'count' => 1, 'base' => 50000, 'commission' => 6250, 'rate' => 50, 'share' => 1250]));

        // Le producteur voit la commission générée et sa part : 20 % de la commission.
        $this->actingAs($this->user)->get('/commissions/part')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('totals', ['count' => 1, 'commission' => 6250, 'share' => 1250, 'effective_rate' => 20])
            ->where('commissions.0.share', 1250)
            ->missing('commissions.0.rate'));

        $this->actingAs($admin)->put("/commissions/taux/utilisateurs/{$this->user->id}", ['rate' => null])->assertSessionHas('success');
        $this->assertNull($this->user->fresh()->commission_share_rate);
    }

    public function test_quote_pdf_comes_from_the_platform_with_a_local_fallback(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness());
        $request = AsaciRequest::sole();
        $this->assertSame(50000, $request->quotation['net']);
        $this->put("/asaci-requests/{$request->id}/cover", ['formula' => 'TIERS_COMPLET', 'damage' => ['DMG_GLASS'], 'ipt' => 'IPT_1', 'discount_rate' => 5])->assertSessionHasNoErrors();
        $request->refresh();

        // Devis de la plateforme ASACI, établi avec le véhicule, la période et la couverture de la demande.
        $response = $this->get("/asaci-requests/{$request->id}/devis")->assertOk();
        $this->assertSame('%PDF-1.7 ASACI', $response->getContent());
        $this->assertStringContainsString("devis-{$request->reference}.pdf", (string) $response->headers->get('Content-Disposition'));
        $start = $request->details['effective_date'];
        Http::assertSent(fn (HttpRequest $http): bool => str_ends_with($http->url(), '/pricing/proposal/pdf')
            && $http['clientName'] === 'KOUASSI Jean'
            && $http['simulation']['startsAt'] === "{$start}T00:00:00"
            && $http['simulation']['endsAt'] === Carbon::parse($start)->addYear()->subDay()->toDateString().'T23:59:59'
            && $http['simulation']['commercialDiscountRate'] == 5
            && $http['simulation']['vehicles'] === [[
                'reference' => 'AB123CD01', 'categoryCode' => '01', 'usageCode' => 'UV01', 'brand' => 'Toyota', 'model' => 'Yaris', 'energy' => 'SEES',
                'horsepower' => 7, 'engineDisplacementCc' => 125, 'numberOfSeats' => 5, 'firstRegistrationDate' => '2019-05-01', 'formulaCode' => 'TIERS_COMPLET',
                'withDamageGuarantee' => true, 'damageGuarantees' => ['DMG_GLASS'], 'iptGuarantees' => ['IPT_1'],
            ]]);

        // Plateforme indisponible : notre devis, avec la prime nette, est transmis à la place.
        $this->platform['pdf_outage'] = true;
        $response = $this->get("/asaci-requests/{$request->id}/devis")->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertNotSame('%PDF-1.7 ASACI', $response->getContent());
        $html = view('asaci.quote', ['request' => $request->load('company'), 'quotation' => $request->quotation, 'details' => $request->details, 'organization' => 'Cabinet', 'start' => null, 'end' => null, 'logo' => null])->render();
        $this->assertStringContainsString('Prime nette', $html);
        $this->assertStringContainsString('50 000 F CFA', $html);

        // Un autre producteur ne peut pas le télécharger.
        $other = User::factory()->create();
        $other->organizations()->attach($this->organization->id, ['role' => 'member']);
        $this->actingAs($other)->get("/asaci-requests/{$request->id}/devis")->assertForbidden();
    }

    public function test_a_vehicle_created_by_mistake_can_be_deleted_from_the_platform(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $manual = ['company_id' => $this->company->id, 'registration_number' => 'AB 123 CD 01', 'brand_id' => 'B', 'model_id' => 'M', 'energy_id' => 'E', 'usage_id' => 'U',
            'vehicle_type_id' => 'T', 'gender_id' => 'G', 'vehicle_category_id' => 'CAT-01', 'circulation_city_id' => 'C', 'number_of_seats' => 5, 'payload_tons' => 0,
            'first_registration_date' => '2019-05-01', 'new_value' => 10000000];
        $deleted = fn (): int => count(Http::recorded(fn (HttpRequest $http): bool => $http->method() === 'DELETE' && str_ends_with($http->url(), '/provider/vehicles/VEH-1')));

        // Un véhicule retrouvé par son immatriculation n'est pas supprimable : il peut servir à d'autres.
        $this->post('/contracts/create/vehicle/find', ['registration' => 'AB 123 CD 01', 'company_id' => $this->company->id])
            ->assertSessionHas('asaci_vehicle', fn (array $vehicle): bool => ! isset($vehicle['created']));
        $this->delete('/contracts/create/vehicle/VEH-1')->assertForbidden();

        // Créé par saisie : supprimable, une fois.
        $this->post('/contracts/create/vehicle', $manual)->assertSessionHasNoErrors()
            ->assertSessionHas('asaci_vehicle', fn (array $vehicle): bool => $vehicle['asaci_id'] === 'VEH-1' && $vehicle['created'] === true);
        $this->platform['refuse_vehicle_delete'] = true;
        $this->delete('/contracts/create/vehicle/VEH-1')->assertSessionHasErrors(['vehicle_delete' => 'Plateforme ASACI : Véhicule rattaché à un contrat']);
        $this->platform['refuse_vehicle_delete'] = false;
        $this->delete('/contracts/create/vehicle/VEH-1')->assertSessionHasNoErrors()->assertSessionHas('success', 'Véhicule supprimé de la plateforme ASACI.');
        $this->assertSame(2, $deleted());
        $this->delete('/contracts/create/vehicle/VEH-1')->assertForbidden();

        // Utilisé par une demande : il faut d'abord l'abandonner.
        $this->post('/contracts/create/vehicle', $manual)->assertSessionHasNoErrors();
        $this->post('/contracts', $this->newBusiness());
        $reference = AsaciRequest::sole()->reference;
        $this->delete('/contracts/create/vehicle/VEH-1')->assertSessionHasErrors(['vehicle_delete' => "Ce véhicule est utilisé par la demande {$reference} : abandonnez-la d’abord."]);
        $this->assertSame(2, $deleted());
    }

    public function test_a_two_wheeler_is_created_with_its_engine_displacement(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $manual = ['company_id' => $this->company->id, 'registration_number' => 'AB 123 CD 01', 'brand_id' => 'B', 'model_id' => 'M', 'energy_id' => 'E', 'usage_id' => 'U',
            'vehicle_type_id' => 'T', 'gender_id' => 'G', 'vehicle_category_id' => 'CAT-05', 'circulation_city_id' => 'C', 'number_of_seats' => 2, 'payload_tons' => 0,
            'first_registration_date' => '2019-05-01', 'new_value' => 1500000];
        $created = fn (): bool => Http::recorded(fn (HttpRequest $http): bool => $http->method() === 'POST' && str_ends_with($http->url(), '/vehicles'))->isNotEmpty();

        // Catégorie 05 (deux-roues) : la cylindrée est obligatoire.
        $this->post('/contracts/create/vehicle', $manual)->assertSessionHasErrors(['engine_displacement_cc' => 'Indiquez la cylindrée du deux-roues.']);
        $this->assertFalse($created());

        $this->post('/contracts/create/vehicle', [...$manual, 'engine_displacement_cc' => 125])->assertSessionHasNoErrors();
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'POST' && str_ends_with($http->url(), '/vehicles') && $http['engineDisplacementCc'] === 125);

        // Une autre catégorie ne la demande pas.
        $this->post('/contracts/create/vehicle', [...$manual, 'vehicle_category_id' => 'CAT-01'])->assertSessionHasNoErrors();
    }

    public function test_main_administrator_withdraws_commissions_from_the_wallet(): void
    {
        $this->platform['wallet'] = ['balance' => 120000];
        $this->platform['accounts'] = [['id' => 'ACC-1', 'type' => 'BANK', 'bankName' => 'SGCI', 'accountNumber' => 'CI0080100123456789', 'holderName' => 'Cabinet SA']];
        $admin = User::factory()->create(['is_root' => true]);
        $admin->organizations()->attach($this->organization->id, ['role' => 'admin']);

        // Le portefeuille est celui du cabinet : ni le producteur ni l'administrateur représentation n'y accèdent.
        $this->actingAs($this->user)->get('/commissions/retraits')->assertForbidden();
        $this->post('/commissions/retraits', ['payout_account_id' => 'ACC-1', 'amount' => 1000])->assertForbidden();

        $this->actingAs($admin)->get('/commissions/retraits')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Finance/CommissionWallet')
            ->where('error', null)
            ->where('balance', 120000)
            ->where('accounts', [['id' => 'ACC-1', 'type' => 'BANK', 'label' => 'SGCI', 'detail' => '•••• 6789', 'holder' => 'Cabinet SA']])
            ->where('withdrawals', []));

        // Moyen Mobile Money : numéro réduit aux chiffres.
        $this->post('/commissions/moyens-de-reversement', ['type' => 'MOBILE_MONEY', 'operator' => 'ORANGE', 'phone_number' => '07 00 00 00 00', 'holder_name' => 'Awa Koné'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Moyen de reversement ajouté.');
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'POST' && str_ends_with($http->url(), '/provider/commission-wallet/accounts')
            && $http->data() === ['type' => 'MOBILE_MONEY', 'operator' => 'ORANGE', 'phoneNumber' => '0700000000', 'holderName' => 'Awa Koné']);
        $this->post('/commissions/moyens-de-reversement', ['type' => 'BANK', 'holder_name' => 'X'])->assertSessionHasErrors(['bank_name', 'account_number']);

        // Retrait : au plus le solde, relu avant la demande.
        $this->post('/commissions/retraits', ['payout_account_id' => 'ACC-1', 'amount' => 150000])->assertSessionHasErrors(['amount' => 'Le montant dépasse le solde disponible (120 000 F CFA).']);
        $this->post('/commissions/retraits', ['payout_account_id' => 'ACC-1', 'amount' => 50000])->assertSessionHasNoErrors()->assertSessionHas('success', 'Retrait RET-1 de 50 000 F CFA demandé.');
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'POST' && str_ends_with($http->url(), '/provider/commission-wallet/withdrawals') && $http->data() === ['payoutAccountId' => 'ACC-1', 'amount' => 50000]);
        $this->get('/commissions/retraits')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('balance', 70000)
            ->where('withdrawals.0.reference', 'RET-1')
            ->where('withdrawals.0.status_label', 'En attente')
            ->where('withdrawals.0.account', 'SGCI · •••• 6789'));

        $this->delete('/commissions/moyens-de-reversement/ACC-2')->assertSessionHasNoErrors();
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'DELETE' && str_ends_with($http->url(), '/provider/commission-wallet/accounts/ACC-2'));

        // Compte ASACI sans le rôle BROKER_ADMIN : le motif est expliqué.
        $this->platform['wallet_forbidden'] = true;
        $this->get('/commissions/retraits')->assertInertia(fn (AssertableInertia $page) => $page->where('error', fn (string $error): bool => str_contains($error, 'BROKER_ADMIN')));
    }

    public function test_paid_link_cannot_be_cancelled(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness());
        $request = AsaciRequest::sole();
        $this->post("/asaci-requests/{$request->id}/accept");
        $this->platform['paid'] = true;
        $this->post("/asaci-requests/{$request->id}/cancel-payment")->assertSessionHasErrors('action');
        $this->assertSame(AsaciRequest::STATUS_PAYMENT, $request->fresh()->status);

        $this->platform['paid'] = false;
        $this->post("/asaci-requests/{$request->id}/cancel-payment")->assertSessionHasNoErrors();
        $this->assertSame(AsaciRequest::STATUS_QUOTED, $request->fresh()->status);
    }

    public function test_brown_card_is_told_apart_from_the_cima_attestation(): void
    {
        $this->platform['attestations'] = [
            ['id' => 'A1', 'attestationNumber' => 'ATT-1', 'attestationType' => 'CIMA_JAUNE', 'documentUrl' => 'https://files.test/a1.pdf', 'issuedDate' => '2026-01-01 10:00:00'],
            // Émise après l'attestation CIMA : elle ne doit pas prendre sa place.
            ['id' => 'B1', 'attestationNumber' => 'CB-1', 'attestationType' => ['code' => 'BROWN_CARD', 'label' => 'Carte brune'], 'documentUrl' => 'https://files.test/b1.pdf', 'issuedDate' => '2026-01-01 10:05:00'],
            ['id' => 'B0', 'attestationNumber' => 'CB-0', 'type' => 'CEDEAO', 'status' => 'CANCELLED', 'documentUrl' => 'https://files.test/b0.pdf', 'issuedDate' => '2026-01-01 10:10:00'],
        ];
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness());
        $this->post('/asaci-requests/'.AsaciRequest::sole()->id.'/accept');
        $this->platform['paid'] = true;
        $this->platform['contract'] = [...$this->platform['contract'], 'status' => 'ACTIVE', 'proposal' => false, 'policyNumber' => 'POL-1'];
        $this->artisan('asaci:check-requests')->assertSuccessful();

        $contract = Contract::sole();
        $this->assertSame(['ATT-1', 'CB-1'], [$contract->attestation_number, $contract->metadata['brown_card_number'] ?? null]);
        $this->get("/contracts/{$contract->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->where('asaciDocuments', [['id' => 'A1', 'name' => 'Attestation ATT-1', 'kind' => 'attestation'], ['id' => 'B1', 'name' => 'Carte brune CEDEAO CB-1', 'kind' => 'brown_card']])));

        // Sans document précisé, c'est l'attestation CIMA ; la carte brune se télécharge à part.
        $this->get("/contracts/{$contract->id}/asaci-document")->assertOk();
        Http::assertSent(fn (HttpRequest $http): bool => $http->url() === 'https://files.test/a1.pdf');
        $this->get("/contracts/{$contract->id}/asaci-document?document=B1")->assertOk();
        Http::assertSent(fn (HttpRequest $http): bool => $http->url() === 'https://files.test/b1.pdf');
        Http::assertNotSent(fn (HttpRequest $http): bool => $http->url() === 'https://files.test/b0.pdf');

        // L'aperçu de la fiche reçoit le refus en JSON (et non une redirection vers la fiche).
        $this->getJson("/contracts/{$contract->id}/asaci-document?document=B0&preview=1")->assertStatus(502)->assertJsonStructure(['message']);
        $this->get("/contracts/{$contract->id}/asaci-document?document=B0")->assertRedirect("/contracts/{$contract->id}");
    }

    public function test_requests_and_contracts_of_another_user_are_hidden(): void
    {
        $contract = $this->issuedContract();
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness());
        $request = AsaciRequest::sole();

        $other = User::factory()->create();
        $other->organizations()->attach($this->organization->id, ['role' => 'member']);
        $this->actingAs($other);
        $this->get("/asaci-requests/{$request->id}")->assertForbidden();
        $this->post("/asaci-requests/{$request->id}/accept")->assertForbidden();
        $this->get("/contracts/{$contract->id}/endorse")->assertForbidden();
        $this->get("/contracts/{$contract->id}/asaci-document")->assertForbidden();
        $this->get('/asaci-requests')->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data', []));
    }

    public function test_asaci_contract_changes_only_by_endorsement(): void
    {
        $contract = $this->issuedContract();
        $this->actingAs($this->user)->post("/contracts/{$contract->id}/cancel")->assertSessionHas('error');
        $this->get("/contracts/{$contract->id}/edit")->assertRedirect("/contracts/{$contract->id}");
        $this->assertSame(Contract::STATUS_ACTIVE, $contract->fresh()->status);
    }

    public function test_connection_is_tested_before_being_saved_and_reserved_to_the_administrator(): void
    {
        $input = ['mode' => 'api_key', 'base_url' => self::PLATFORM, 'workspace' => 'ws2', 'broker_code' => 'BRK', 'api_key' => 'key2', 'api_secret' => ''];
        $this->actingAs($this->user)->put('/settings/asaci', $input);
        $this->assertSame(1, AsaciConnection::count());

        $root = User::factory()->create();
        $root->forceFill(['is_root' => true])->save();
        $root->organizations()->attach($this->organization->id, ['role' => 'admin']);
        $this->actingAs($root);
        $this->platform['unauthorized'] = true;
        $this->put('/settings/asaci', $input)->assertSessionHasErrors('connection');
        $this->assertSame(1, AsaciConnection::count());

        unset($this->platform['unauthorized']);
        $this->put('/settings/asaci', $input)->assertSessionHasNoErrors();
        $this->assertSame(['ws2', 'secret'], [AsaciConnection::current()->workspace, AsaciConnection::current()->api_secret]);
        $this->get('/settings/asaci')->assertOk()->assertDontSee('secret"', false);
    }

    public function test_broker_administrator_connects_the_brokerage(): void
    {
        $this->user->forceFill(['user_role_code' => 'broker_admin', 'user_role_name' => 'Administrateur courtier'])->save();
        $this->actingAs($this->user);
        AsaciConnection::query()->delete();

        $this->get('/contracts/create')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('platform.connected', false)
            ->where('auth.user.can_manage_asaci_connection', true)
            ->where('auth.user.is_root', true));
        $this->get('/settings/asaci')->assertOk();
        $this->put('/settings/asaci', ['mode' => 'api_key', 'base_url' => self::PLATFORM, 'workspace' => 'ws', 'broker_code' => 'BRK', 'api_key' => 'key', 'api_secret' => 'secret'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($this->user->id, AsaciConnection::current()->connected_by_id);
        $this->get('/settings/report-period')->assertOk();
    }

    public function test_broker_administrator_sees_the_whole_brokerage_after_login(): void
    {
        $this->signInWithRole('broker_admin', 'Administrateur courtier');

        $this->assertTrue((bool) $this->user->fresh()->is_root);
        $this->assertSame(1, Client::accessibleBy($this->user->fresh())->count());
    }

    public function test_producer_only_sees_own_clients_after_login(): void
    {
        $this->signInWithRole('standard_user', 'Producteur');

        $this->assertFalse((bool) $this->user->fresh()->is_root);
        $this->assertSame(0, Client::accessibleBy($this->user->fresh())->count());
    }

    /** Se connecte avec un rôle donné par ASACI, alors qu'un client appartient à un autre producteur. */
    private function signInWithRole(string $role, string $label): void
    {
        config(['app.asaci_core_url' => 'https://core.test']);
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake([
            'core.test/auth/tokens' => Http::response(['token' => 'jeton']),
            'core.test/auth/user' => Http::response(['data' => ['email' => $this->user->email, 'name' => 'Admin', 'role' => ['name' => $role, 'label' => $label]]]),
        ]);
        $other = Organization::create(['name' => 'Autre', 'slug' => 'autre']);
        Client::forceCreate(['organization_id' => $other->id, 'owner_id' => User::factory()->create()->id, 'full_name' => 'Client du cabinet']);

        $this->post('/login', ['email' => $this->user->email, 'password' => 'secret'])->assertRedirect('/dashboard');
    }

    public function test_other_roles_cannot_open_the_connection(): void
    {
        foreach (['standard_user', 'office_admin', null] as $role) {
            $this->user->forceFill(['user_role_code' => $role])->save();
            $this->actingAs($this->user->fresh())->get('/settings/asaci')->assertForbidden();
            $this->put('/settings/asaci', [])->assertForbidden();
        }
    }

    public function test_bns_is_capped_by_the_platform_applied_and_removed_with_null(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness())->assertSessionHasNoErrors();
        $request = AsaciRequest::sole();

        $this->get("/asaci-requests/{$request->id}")->assertOk();
        $this->assertSame(10.0, app(AsaciNewBusiness::class)->options($request->fresh())['max_bns']);

        $this->put("/asaci-requests/{$request->id}/cover", ['bns_rate' => 15])->assertSessionHasErrors(['bns_rate' => 'BNS limité à 10 % pour ce véhicule.']);
        Http::assertNotSent(fn (HttpRequest $http): bool => str_ends_with($http->url(), '/bns-rate'));

        $this->put("/asaci-requests/{$request->id}/cover", ['bns_rate' => 10])->assertSessionHasNoErrors();
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'PATCH' && str_ends_with($http->url(), '/tarification/CTR-1/bns-rate') && $http->data() === ['bnsRate' => 10]);
        $this->assertEquals(10, $request->fresh()->details['cover']['bns_rate']);

        $this->put("/asaci-requests/{$request->id}/cover", ['bns_rate' => 0])->assertSessionHasNoErrors();
        Http::assertSent(fn (HttpRequest $http): bool => str_ends_with($http->url(), '/bns-rate') && $http->data() === ['bnsRate' => null]);
    }

    public function test_simulation_prices_another_cover_without_changing_the_proposal(): void
    {
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness())->assertSessionHasNoErrors();
        $request = AsaciRequest::sole();

        $this->postJson("/asaci-requests/{$request->id}/simulate", ['formula' => 'TIERS_COMPLET', 'damage' => ['DMG_GLASS'], 'ipt' => 'IPT_1'])
            ->assertOk()
            ->assertJson(['total' => 81000, 'net' => 50000, 'formula_label' => 'Tiers complet', 'reference' => 'PR-1']);
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'POST' && str_ends_with($http->url(), '/contracts/CTR-1/vehicles/VEH-1/cover/simulate')
            && $http['contractVehicleId'] === 'CV-1' && $http['formulaCode'] === 'TIERS_COMPLET' && $http['damageGuarantees'] === ['DMG_GLASS'] && $http['iptGuarantees'] === ['IPT_1']);

        // Rien n'est enregistré : ni sur la plateforme, ni sur la demande.
        Http::assertNotSent(fn (HttpRequest $http): bool => $http->method() === 'PUT' || str_ends_with($http->url(), '/calculate'));
        $this->assertSame(69000, $request->fresh()->amount);
        $this->assertArrayNotHasKey('cover', $request->fresh()->details);

        $this->postJson("/asaci-requests/{$request->id}/simulate", ['formula' => 'MOTO'])->assertJsonValidationErrors(['formula' => 'Ce choix n’est pas proposé pour ce véhicule.']);

        $this->platform['refuse_simulation'] = true;
        $this->postJson("/asaci-requests/{$request->id}/simulate", ['formula' => 'TIERS_COMPLET'])->assertUnprocessable()->assertJson(['message' => 'Plateforme ASACI : Garantie indisponible']);

        $request->update(['status' => AsaciRequest::STATUS_PAYMENT]);
        $this->postJson("/asaci-requests/{$request->id}/simulate", ['formula' => 'TIERS_COMPLET'])->assertConflict();

        $other = User::factory()->create();
        $other->organizations()->attach($this->organization->id, ['role' => 'member']);
        $this->actingAs($other)->postJson("/asaci-requests/{$request->id}/simulate", [])->assertForbidden();
    }

    public function test_a_zero_bns_cap_does_not_block_the_bns(): void
    {
        // Deux-roues et engins de chantier ouvrent aussi droit au BNS : un plafond de 0 n'en est pas un.
        $this->platform['bns_max'] = 0;
        $this->actingAs($this->user)->get('/contracts/create');
        $this->post('/contracts', $this->newBusiness())->assertSessionHasNoErrors();
        $request = AsaciRequest::sole();

        $this->assertNull(app(AsaciNewBusiness::class)->options($request->fresh())['max_bns']);

        $this->put("/asaci-requests/{$request->id}/cover", ['bns_rate' => 5])->assertSessionHasNoErrors();
        Http::assertSent(fn (HttpRequest $http): bool => $http->method() === 'PATCH' && str_ends_with($http->url(), '/tarification/CTR-1/bns-rate') && $http->data() === ['bnsRate' => 5]);
    }

    public function test_retired_screens_are_gone(): void
    {
        $this->actingAs($this->user);
        foreach (['/settings/pricing-grids', '/settings/config', '/settings/guarantees', '/referential/brands', '/referential/models'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function newBusiness(array $overrides = []): array
    {
        return [
            'company_id' => $this->company->id,
            'effective_date' => today()->addDays(3)->toDateString(),
            'duration_months' => 12,
            'insured' => ['type' => 'TAPP', 'last_name' => 'KOUASSI', 'first_name' => 'Jean', 'phone' => '07 00 00 00 00'],
            'vehicle' => ['asaci_id' => 'VEH-1', 'registration' => 'AB123CD01', 'make' => 'Toyota', 'model' => 'Yaris', 'category_code' => '01'],
            ...$overrides,
        ];
    }

    public function test_cedeao_brown_card_not_served_by_the_platform_is_read_on_the_cedeao_service(): void
    {
        config(['app.eatci_cedeao_api_url' => 'https://cedeao.test']);
        $contract = $this->issuedContract(['cedeao_amount' => 1000]);
        $this->actingAs($this->user)->get("/contracts/{$contract->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->where('asaciDocuments.0', ['id' => 'A1', 'name' => 'Attestation ATT-1', 'kind' => 'attestation'])
                ->where('asaciDocuments.1', ['id' => 'cedeao-A1', 'name' => 'Carte brune CEDEAO', 'kind' => 'brown_card', 'cedeao' => 'ATT-1'])));

        // Fichier renvoyé tel quel, lien direct suivi (relu ici en aperçu), certificat imprimé (base64) servi en image.
        $this->platform['cedeao']['ATT-1'] = Http::response('%PDF-1.4 CEDEAO', 200, ['Content-Type' => 'application/pdf']);
        $this->get("/contracts/{$contract->id}/cedeao?attestation=ATT-1")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename="carte-brune-cedeao-att-1.pdf"');
        $this->platform['cedeao']['ATT-1'] = Http::response(['data' => ['download_link' => 'https://files.test/att-1.pdf']]);
        $this->get("/contracts/{$contract->id}/cedeao?attestation=ATT-1")->assertRedirect('https://files.test/att-1.pdf');
        $this->get("/contracts/{$contract->id}/cedeao?attestation=ATT-1&preview=1")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->platform['cedeao']['ATT-1'] = Http::response(['data' => ['printed_certificate' => 'data:image/png;base64,'.base64_encode('PNG')]]);
        $this->get("/contracts/{$contract->id}/cedeao?attestation=ATT-1")->assertOk()->assertHeader('Content-Type', 'image/png');

        // Pas encore émise : message sur le contrat, ou en JSON pour l'aperçu. Attestation d'un autre contrat : refusée.
        unset($this->platform['cedeao']['ATT-1']);
        $this->get("/contracts/{$contract->id}/cedeao?attestation=ATT-1")->assertRedirect("/contracts/{$contract->id}")->assertSessionHas('error', 'Certificat introuvable');
        $this->get("/contracts/{$contract->id}/cedeao?attestation=ATT-1&preview=1")->assertStatus(502)->assertJson(['message' => 'Certificat introuvable']);
        $this->get("/contracts/{$contract->id}/cedeao?attestation=ATT-AUTRE")->assertNotFound();
        Http::assertNotSent(fn (HttpRequest $http): bool => str_ends_with($http->url(), '/related/ATT-AUTRE'));

        // Sans carte brune dans la prime : pas de carte brune CEDEAO.
        $contract->forceFill(['cedeao_amount' => 0])->save();
        $this->get("/contracts/{$contract->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload->count('asaciDocuments', 1)));
    }

    public function test_payment_receipt_is_shown_with_the_documents_when_the_platform_provides_one(): void
    {
        $contract = $this->issuedContract();
        $this->platform['payments'] = [
            ['id' => 'P0', 'status' => 'EXPIRED', 'paymentReference' => 'PAY-0', 'receiptUrl' => 'https://files.test/old.pdf'],
            ['id' => 'P1', 'status' => 'PAID', 'paymentReference' => 'PAY-1', 'receiptUrl' => 'https://files.test/receipt.pdf'],
        ];
        $this->actingAs($this->user)->get("/contracts/{$contract->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->count('asaciDocuments', 2)
                ->where('asaciDocuments.1', ['id' => 'receipt-P1', 'name' => 'Reçu de paiement PAY-1', 'kind' => 'receipt'])));
        $this->get("/contracts/{$contract->id}/asaci-document?document=receipt-P1")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        Http::assertSent(fn (HttpRequest $http): bool => $http->url() === 'https://files.test/receipt.pdf');

        // Une quittance déjà dans le dossier du contrat suffit : le reçu du paiement n'est pas ajouté.
        $this->platform['documents'] = [['id' => 'Q1', 'name' => 'Quittance.pdf', 'file' => 'https://files.test/q1.pdf']];
        $this->get("/contracts/{$contract->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->count('asaciDocuments', 2)
                ->where('asaciDocuments.1', ['id' => 'Q1', 'name' => 'Quittance.pdf', 'kind' => 'receipt'])));

        // Pas de reçu fourni : rien de plus que l'attestation.
        $this->platform['documents'] = [];
        $this->platform['payments'] = [['id' => 'P1', 'status' => 'PAID', 'paymentReference' => 'PAY-1']];
        $this->get("/contracts/{$contract->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload->count('asaciDocuments', 1)));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function issuedContract(array $overrides = []): Contract
    {
        $this->company->forceFill(['asaci_code' => 'SIDAM'])->save();
        $this->platform['contract'] = [...$this->platform['contract'], 'status' => 'ACTIVE', 'proposal' => false, 'policyNumber' => 'POL-1'];
        $client = Client::create(['organization_id' => $this->organization->id, 'owner_id' => $this->user->id, 'full_name' => 'KOUASSI Jean', 'type_assure' => 'TAPP', 'reference' => Client::generateUniqueReference()]);
        $brand = VehicleBrand::create(['name' => 'Toyota', 'slug' => 'toyota']);
        $model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Yaris', 'slug' => 'yaris']);
        $vehicle = Vehicle::create(['client_id' => $client->id, 'vehicle_brand_id' => $brand->id, 'vehicle_model_id' => $model->id, 'registration_number' => 'AB 123 CD 01', 'reference' => Vehicle::generateUniqueReference()]);
        $vehicle->forceFill(['asaci_id' => 'VEH-1'])->save();
        $contract = new Contract;
        $contract->forceFill([
            'reference' => Contract::generateUniqueReference(), 'organization_id' => $this->organization->id, 'client_id' => $client->id, 'vehicle_id' => $vehicle->id,
            'company_id' => $this->company->id, 'contract_type' => 'VP', 'status' => 'active', 'policy_number' => 'POL-1', 'asaci_id' => 'CTR-1',
            'start_date' => today(), 'end_date' => today()->addYear()->subDay(), 'total_amount' => 69000, ...$overrides,
        ])->save();

        return $contract;
    }

    /**
     * @return array<string, mixed>
     */
    private function breakdown(int $total): array
    {
        return ['total' => $total, 'totalBrokerAccessoryAmount' => 2500, 'feeBreakdownAfterReductions' => [
            ['key' => 'RC', 'label' => 'RESPONSABILITE CIVILE', 'amount' => 45000], ['key' => 'BDG', 'label' => 'BRIS DE GLACES', 'amount' => 5000],
            ['key' => 'PRIME_NETTE', 'amount' => 50000], ['key' => 'ACCESSOIRE', 'amount' => 5000], ['key' => 'TAXE', 'amount' => 9600],
            ['key' => 'FGA', 'amount' => 900], ['key' => 'CEDEAO', 'amount' => 1000],
        ]];
    }

    private function fakePlatform(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $http) {
            $path = str_replace([self::PLATFORM.'/api/v1', '/provider'], '', strtok($http->url(), '?'));
            $method = $http->method();
            $vehicle = fn (): array => [
                'id' => 'VEH-1', 'registrationNumber' => 'AB123CD01', 'numberOfSeats' => 5, 'horsepower' => 7, 'engineDisplacementCc' => 125, 'firstRegistrationDate' => '2019-05-01',
                'brand' => ['id' => 'B', 'brandLabel' => 'Toyota'], 'model' => ['id' => 'M', 'modelLabel' => 'Yaris'], 'energy' => ['id' => 'E', 'energyCode' => 'SEES', 'energyLabel' => 'Essence'],
                'usage' => ['id' => 'U', 'usageCode' => 'UV01', 'usageLabel' => 'Promenade'], 'vehicleType' => ['id' => 'T', 'typeCode' => 'TV09'], 'vehicleGender' => ['id' => 'G', 'genderCode' => 'GV04'],
                'vehicleCategory' => ['id' => 'CAT-'.$this->platform['category'], 'categoryCode' => $this->platform['category'], 'categoryLabel' => 'Tourisme'],
            ];

            if ($this->platform['unauthorized'] ?? false) {
                return Http::response(['detail' => 'Clé inconnue'], 401);
            }

            if ($method === 'PUT' && $path === '/vehicles/VEH-1') {
                $this->platform['category'] = str_replace('CAT-', '', $http['vehicleCategoryId']);
            }

            if ($method === 'POST' && str_ends_with($path, '/pay') || str_ends_with($path, '/payment/init')) {
                $this->platform['payments'] = [['status' => 'PENDING', 'paymentLink' => 'https://pay.test/1', 'createdDate' => '2026-01-01']];
            }

            if ($method === 'POST' && $path === '/commission-wallet/accounts') {
                $this->platform['accounts'][] = ['id' => 'ACC-2', ...$http->data()];

                return Http::response(['id' => 'ACC-2'], 201);
            }

            if ($method === 'POST' && $path === '/commission-wallet/withdrawals') {
                $this->platform['withdrawals'][] = ['id' => 'W-1', 'reference' => 'RET-1', 'status' => 'PENDING', 'createdDate' => now()->toIso8601String(), ...$http->data()];
                $this->platform['wallet']['balance'] -= $http['amount'];

                return Http::response(['id' => 'W-1', 'reference' => 'RET-1', 'status' => 'PENDING'], 201);
            }

            if ($method === 'PATCH' && $path === '/endorsements/CTR-1' && isset($this->platform['after_endorsement'])) {
                $this->platform['contract']['status'] = $this->platform['after_endorsement'];
            }

            return match (true) {
                str_contains($http->url(), '/api/v1/certificates/related/') => $this->platform['cedeao'][basename($http->url())] ?? Http::response(['errors' => [['detail' => 'Certificat introuvable']]], 404),
                str_starts_with($http->url(), 'https://files.test') => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
                $path === '/lnk-broker-companies' => Http::response([['id' => 'LNK', 'brokerId' => 'BR', 'canCreateProposal' => true, 'maxReductionRate' => 10, 'company' => ['id' => 'CO', 'companyCode' => 'SIDAM', 'legalName' => 'SIDAM SA']]]),
                $path === '/durations' => Http::response([['id' => 'D1', 'numberOfMonths' => 1], ['id' => 'D12', 'numberOfMonths' => 12]]),
                $path === '/endorsement-types' => Http::response(collect(['CHANGEMENT_IMMATRICULATION', 'SUSPENSION', 'RENOUVELLEMENT', 'PROROGATION'])->map(fn (string $code): array => ['id' => "T-{$code}", 'endorsementCode' => $code])->all()),
                str_starts_with($path, '/reasons/type/') => Http::response([['label' => 'Véhicule immobilisé']]),
                $path === '/vehicles/combinations' => Http::response([
                    ['usageCode' => 'UV01', 'typeCode' => 'TV09', 'genderCode' => 'GV04', 'categoryCode' => '01', 'personType' => 'PHYSIQUE'],
                    ['usageCode' => 'UV01', 'typeCode' => 'TV09', 'genderCode' => 'GV04', 'categoryCode' => '12', 'personType' => 'MORALE'],
                ]),
                $path === '/vehicles/categories' => Http::response([['id' => 'CAT-01', 'categoryCode' => '01', 'categoryLabel' => 'Tourisme'], ['id' => 'CAT-05', 'categoryCode' => '05', 'categoryLabel' => 'Deux-roues'], ['id' => 'CAT-12', 'categoryCode' => '12', 'categoryLabel' => 'Professionnel']]),
                in_array($path, ['/vehicles/brands', '/vehicles/models', '/vehicles/energies', '/vehicles/usages', '/vehicles/types', '/vehicles/genders', '/vehicles/circulation-cities'], true) => Http::response([]),
                $path === '/vehicles' && $method === 'POST' => Http::response($vehicle()),
                str_starts_with($path, '/vehicles/registration-number/') && ($this->platform['unknown_vehicle'] ?? false) => Http::response(['detail' => 'Vehicle not found'], 404),
                str_starts_with($path, '/vehicles/registration-number/') && ($this->platform['vehicle_outage'] ?? false) => Http::response('', 503),
                $method === 'DELETE' && str_starts_with($path, '/vehicles/') => ($this->platform['refuse_vehicle_delete'] ?? false)
                    ? Http::response(['message' => 'Véhicule rattaché à un contrat'], 409)
                    : Http::response('', 204),
                $method === 'POST' && $path === '/vehicles' => Http::response($vehicle(), 201),
                str_starts_with($path, '/vehicles/') => Http::response($vehicle()),
                $path === '/subscribers' => Http::response(['id' => 'SUB-1']),
                $path === '/contracts/proposals' => Http::response([]),
                $path === '/commissions' => Http::response($this->platform['commissions'] ?? []),
                str_starts_with($path, '/commission-wallet') && ($this->platform['wallet_forbidden'] ?? false) => Http::response(['detail' => 'Forbidden'], 403, ['Content-Type' => 'application/json']),
                $path === '/commission-wallet' => Http::response($this->platform['wallet'] ?? ['balance' => 0]),
                $path === '/commission-wallet/accounts' => Http::response($this->platform['accounts'] ?? []),
                str_starts_with($path, '/commission-wallet/accounts/') => Http::response('', 204),
                $path === '/commission-wallet/withdrawals' => Http::response($this->platform['withdrawals'] ?? []),
                $path === '/pricing/proposal/pdf' => ($this->platform['pdf_outage'] ?? false) ? Http::response('', 503) : Http::response('%PDF-1.7 ASACI', 200, ['Content-Type' => 'application/pdf']),
                $path === '/contracts/cover/catalog' => Http::response([
                    'formulas' => [['code' => 'TIERS_COMPLET', 'label' => 'Tiers complet', 'applicableCategories' => '01,12'], ['code' => 'MOTO', 'applicableCategories' => '05']],
                    'optionalGuarantees' => ['damage' => [['code' => 'DMG_GLASS', 'label' => 'Bris de glaces', 'applicableCategories' => '01,12']], 'ipt' => [['code' => 'IPT_1', 'label' => 'Option 1']]],
                ]),
                $path === '/contracts' && $method === 'POST' => isset($this->platform['refuse_proposal']) ? Http::response(['message' => $this->platform['refuse_proposal']], 422) : Http::response(['id' => 'CTR-1', 'proposalNumber' => 'PR-1']),
                $path === '/contracts' => Http::response($this->platform['contracts'] ?? []),
                $path === '/contracts/CTR-1' => Http::response(['contract' => ['id' => 'CTR-1', ...$this->platform['contract']], 'breakdown' => $this->platform['breakdown']]),
                str_ends_with($path, '/tarification/CTR-1/bns-reductions/max-rates') => Http::response(['contractId' => 'CTR-1', 'scope' => 'MONO', 'maxRate' => $this->platform['bns_max'] ?? 10]),
                str_ends_with($path, '/cover/simulate') => ($this->platform['refuse_simulation'] ?? false)
                    ? Http::response(['message' => 'Garantie indisponible'], 422)
                    : Http::response(['breakdown' => $this->breakdown(81000), 'total' => 81000]),
                $path === '/contracts/CTR-1/covers' => Http::response([['vehicleId' => 'VEH-1', 'vehicle' => $vehicle(), 'cover' => ['contractVehicleId' => 'CV-1']]]),
                str_ends_with($path, '/payments/status') => Http::response(['status' => $this->platform['paid']]),
                str_ends_with($path, '/payments') => Http::response($this->platform['payments']),
                $path === '/contracts/CTR-1/endorsements' => Http::response($this->platform['endorsements']),
                $path === '/endorsements/CTR-1' => Http::response(['id' => 'END-1']),
                $path === '/endorsements/END-1' => Http::response(['endorsement' => $this->platform['endorsement']]),
                $path === '/attestations/contract/CTR-1' => Http::response($this->platform['attestations'] ?? [['id' => 'A1', 'attestationNumber' => 'ATT-1', 'documentUrl' => 'https://files.test/a1.pdf', 'issuedDate' => '2026-01-01']]),
                str_ends_with($path, '/documents') => Http::response($this->platform['documents'] ?? []),
                default => Http::response([]),
            };
        });
    }
}
