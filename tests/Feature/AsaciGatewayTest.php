<?php

namespace Tests\Feature;

use App\Actions\UpdateContractAction;
use App\Exceptions\AsaciGatewayException;
use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\EnergySource;
use App\Models\Organization;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleCategory;
use App\Models\VehicleGender;
use App\Models\VehicleModel;
use App\Models\VehicleType;
use App\Models\VehicleUsage;
use App\Models\VpPricingGrid;
use App\Services\AsaciGatewayService;
use App\Services\ContractPremiumGuard;
use App\Services\ContractPricingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AsaciGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const GATEWAY = 'https://gateway.test/api/v1';

    /** Grille VP essence 12 mois 3–6 CV (annexe A). */
    private const GRID_RC = 66885;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.asaci_gateway.enabled' => true,
            'services.asaci_gateway.base_url' => self::GATEWAY,
            'services.asaci_gateway.token' => 'gw-token',
            'services.asaci_gateway.office_code' => 'BROKER_FALLBACK',
            'services.asaci_gateway.webhook_secret' => 'whsec',
        ]);
    }

    private function makeContract(array $attributes = []): Contract
    {
        $org = Organization::create(['name' => 'Org', 'slug' => 'org']);
        $company = Company::create(['name' => 'Compagnie', 'code' => 'CIE', 'is_active' => true]);
        $energy = EnergySource::create(['name' => 'Essence', 'code' => 'SEES']);
        $brand = VehicleBrand::create(['name' => 'Toyota', 'slug' => 'toyota']);
        $model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Corolla', 'slug' => 'corolla']);

        VpPricingGrid::create([
            'energy_source_id' => $energy->id, 'duration' => '12_months', 'power_range' => '3_6',
            'base_amount' => 104627, 'rc_amount' => self::GRID_RC, 'defence_appeal_amount' => 7950,
            'person_transport_amount' => 7500, 'accessory_amount' => 7000, 'taxes_amount' => 12954,
            'cedeao_amount' => 1000, 'cp_amount' => 1000, 'fga_amount' => 1338, 'is_active' => true,
        ]);

        $client = Client::create([
            'organization_id' => $org->id, 'full_name' => 'Kouassi Jean', 'email' => 'jean@example.test',
            'phone' => '+225 07 01 02 03 04', 'postal_address' => '01 BP 123 Abidjan', 'type_assure' => 'TAPP',
            'reference' => Client::generateUniqueReference(),
        ]);

        $vehicle = Vehicle::create([
            'client_id' => $client->id, 'reference' => Vehicle::generateUniqueReference(),
            'registration_number' => '1234 ab-01', 'chassis_number' => 'vf1abc123', 'fiscal_power' => 5,
            'seat_count' => 5, 'energy_source_id' => $energy->id, 'vehicle_brand_id' => $brand->id,
            'vehicle_model_id' => $model->id,
            'vehicle_category_id' => VehicleCategory::create(['name' => 'Tourisme', 'code' => '01'])->id,
            'vehicle_gender_id' => VehicleGender::create(['name' => 'Voiture', 'code' => 'GV04'])->id,
            'vehicle_type_id' => VehicleType::create(['name' => 'VP', 'code' => 'TV10'])->id,
            'vehicle_usage_id' => VehicleUsage::create(['name' => 'Promenade', 'code' => 'UV01'])->id,
        ]);

        $start = Carbon::tomorrow();
        $contract = Contract::create(array_merge([
            'organization_id' => $org->id, 'client_id' => $client->id, 'vehicle_id' => $vehicle->id,
            'company_id' => $company->id, 'contract_type' => Contract::TYPE_VP, 'status' => Contract::STATUS_VALIDATED,
            'start_date' => $start->toDateString(), 'end_date' => $start->copy()->addMonths(12)->subDay()->toDateString(),
            'policy_number' => 'POL-001', 'reference' => Contract::generateUniqueReference(),
        ], $attributes));

        app(ContractPricingService::class)->applyToContract($contract);
        $contract->computeAndFillStoredAmounts();

        return $contract->fresh();
    }

    public function test_contract_without_reduction_passes_the_premium_guard(): void
    {
        $contract = $this->makeContract();
        $guard = app(ContractPremiumGuard::class);

        $this->assertSame(self::GRID_RC, $guard->declaredRcAmount($contract));
        $this->assertSame(105627, $guard->declaredTtcAmount($contract));
        $this->assertNull($guard->violation($contract));
    }

    public function test_heavy_reductions_putting_ttc_below_grid_rc_are_blocked(): void
    {
        $contract = $this->makeContract(['reduction_bns' => 50]);

        $this->assertSame(57820, (int) $contract->prime_ttc);
        $message = app(ContractPremiumGuard::class)->violation($contract);
        $this->assertNotNull($message);
        $this->assertStringContainsString('plateforme ASACI', $message);
    }

    public function test_rc_override_below_grid_is_blocked(): void
    {
        $contract = $this->makeContract();
        $contract->update(['rc_amount' => 50000]);
        $contract->computeAndFillStoredAmounts();

        $this->assertStringContainsString('inférieure à celle de la grille', (string) app(ContractPremiumGuard::class)->violation($contract->fresh()));
    }

    public function test_endorsements_are_not_subject_to_the_guard(): void
    {
        $contract = $this->makeContract(['endorsement_type' => 'other', 'reduction_bns' => 100]);

        $this->assertNull(app(ContractPremiumGuard::class)->violation($contract));
    }

    public function test_update_with_excessive_reduction_is_rolled_back(): void
    {
        $contract = $this->makeContract(['status' => Contract::STATUS_DRAFT]);

        try {
            DB::transaction(fn () => app(UpdateContractAction::class)->execute($contract, ['reduction_bns' => 50]));
            $this->fail('ValidationException attendue');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('prime_ttc', $e->errors());
        }

        $this->assertEquals(0, (float) $contract->fresh()->reduction_bns);
        $this->assertSame(105627, (int) $contract->fresh()->prime_ttc);
    }

    public function test_create_subscription_sends_grid_rc_and_stores_magic_link(): void
    {
        Http::fake([
            self::GATEWAY.'/souscriptions' => Http::response([
                'statut' => '0',
                'numero_demande' => '01JABCDEFGHJKMNPQRSTVWXYZ0',
                'infos' => [['lien_pdf' => 'https://gateway.test/m/abc']],
                'additional_information' => [
                    'request_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0',
                    'status' => 'EN_ATTENTE_DOCUMENTS',
                    'magic_link_expires_at' => '2026-12-09T10:00:00Z',
                    'required_documents' => [['type' => 'CARTE_GRISE', 'faces' => ['RECTO', 'VERSO']]],
                ],
            ], 201),
        ]);

        $contract = $this->makeContract(['socio_professional_category' => 'SAR_01', 'claim_free_years' => 3]);
        $broker = new User(['name' => 'Courtier']);
        $broker->external_entity_code = 'ASACI_CRT_296';
        app(AsaciGatewayService::class)->createSubscription($contract, $broker);

        Http::assertSent(function (HttpRequest $request) use ($contract) {
            $p = $request['productions'][0];

            return $request->url() === self::GATEWAY.'/souscriptions'
                && $request->hasHeader('Authorization', 'Bearer gw-token')
                && $request->hasHeader('Idempotency-Key')
                && $request['organization_code'] === 'CIE'
                && $request['office_code'] === 'ASACI_CRT_296'
                && $p['PRIME_RC'] === self::GRID_RC
                && $p['PRIME_TTC'] === 105627
                && $p['IMMATRICULATION_DU_VEHICULE'] === '1234AB01'
                && $p['NUMERO_DE_TELEPHONE_DU_SOUSCRIPTEUR'] === '0701020304'
                && $p['CATEGORIE_SOCIO_PROFESSIONNELLE'] === 'SAR_01'
                && $p['NOMBRE_D_ANNEES_SANS_SINISTRE'] === 3
                && $p['DATE_D_ECHEANCE_DU_CONTRAT'] === $contract->end_date->format('Y-m-d');
        });

        $contract->refresh();
        $this->assertSame('01JABCDEFGHJKMNPQRSTVWXYZ0', $contract->gateway_request_id);
        $this->assertSame('EN_ATTENTE_DOCUMENTS', $contract->gateway_status);
        $this->assertSame('https://gateway.test/m/abc', $contract->gateway_magic_link);
        $this->assertSame(self::GRID_RC, $contract->gateway_declared_rc);
        $this->assertNotNull($contract->gateway_idempotency_key);
    }

    public function test_organization_code_is_the_code_of_the_company_chosen_at_contract_creation(): void
    {
        $contract = $this->makeContract();
        // Compagnie issue des rattachements ASACI (owner.code), choisie à la création du contrat
        $chosen = Company::create(['name' => 'Compagnie choisie', 'code' => 'ASACI_CIE_042', 'is_active' => true]);
        $contract->update(['company_id' => $chosen->id]);

        $payload = app(AsaciGatewayService::class)->buildPayload($contract->fresh());

        $this->assertSame('ASACI_CIE_042', $payload['organization_code']);
    }

    public function test_office_code_falls_back_to_config_and_company_code_is_required(): void
    {
        $contract = $this->makeContract();
        $service = app(AsaciGatewayService::class);

        $this->assertSame('BROKER_FALLBACK', $service->buildPayload($contract)['office_code']);

        $contract->company->update(['code' => '']);
        $this->assertContains(
            'Code ASACI de la compagnie manquant : renseignez le code de la compagnie du contrat.',
            $service->missingRequirements($contract->fresh())
        );
    }

    public function test_create_subscription_is_refused_before_any_call_when_ttc_is_not_above_rc(): void
    {
        Http::fake();
        $contract = $this->makeContract(['reduction_bns' => 50]);

        $this->expectException(AsaciGatewayException::class);
        try {
            app(AsaciGatewayService::class)->createSubscription($contract);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_premium_refusal_rc_below_market_is_explained(): void
    {
        Http::fake([
            self::GATEWAY.'/souscriptions/REQ1/prime' => Http::response([
                'status' => 'KO', 'errors' => [['code' => 'RC_BELOW_MARKET']], 'amount_due' => null,
            ], 200),
        ]);
        $contract = $this->makeContract(['gateway_request_id' => 'REQ1', 'gateway_status' => 'VALID']);

        try {
            app(AsaciGatewayService::class)->requestPremium($contract);
            $this->fail('AsaciGatewayException attendue');
        } catch (AsaciGatewayException $e) {
            $this->assertStringContainsString('RC calculée par le marché', $e->getMessage());
        }
        $this->assertSame('KO', $contract->fresh()->gateway_data['premium_check']['status']);
    }

    public function test_settlement_copies_certificates_and_activates_contract(): void
    {
        Http::fake([
            self::GATEWAY.'/souscriptions/REQ1/reglement' => Http::response([
                'payment' => ['status' => 'PAID', 'paid' => true],
                'certificates' => ['issued' => true, 'items' => [['reference' => 'ATT-1', 'download_link' => 'https://dl.test/1']]],
                'quote' => ['amount_due' => 105627],
            ]),
        ]);
        $contract = $this->makeContract(['gateway_request_id' => 'REQ1', 'gateway_status' => 'CLOTURE']);

        app(AsaciGatewayService::class)->syncSettlement($contract);

        $contract->refresh();
        $this->assertSame('ATT-1', $contract->attestation_number);
        $this->assertSame('https://dl.test/1', $contract->attestation_link);
        $this->assertSame(Contract::STATUS_ACTIVE, $contract->status);
    }

    public function test_signed_webhook_updates_status_and_rejects_bad_signature(): void
    {
        $contract = $this->makeContract(['gateway_request_id' => 'REQ1', 'gateway_status' => 'EN_ATTENTE_DOCUMENTS']);
        $body = json_encode([
            'request_id' => 'REQ1', 'from_status' => 'TRANSMIS_ELINK', 'to_status' => 'A_CORRIGER',
            'rejected_documents' => [['type' => 'CARTE_GRISE', 'face' => 'RECTO', 'code' => 'unreadable']],
            'magic_link' => ['url' => 'https://gateway.test/m/new', 'expires_at' => '2026-12-09T10:00:00Z'],
        ]);
        $ts = (string) time();

        $this->call('POST', '/api/v1/webhooks/asaci-gateway', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_TIMESTAMP' => $ts,
            'HTTP_X_GATEWAY_SIGNATURE' => 'bad',
        ], $body)->assertStatus(401);
        $this->assertSame('EN_ATTENTE_DOCUMENTS', $contract->fresh()->gateway_status);

        $this->call('POST', '/api/v1/webhooks/asaci-gateway', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_TIMESTAMP' => $ts,
            'HTTP_X_GATEWAY_SIGNATURE' => hash_hmac('sha256', $ts.'.'.$body, 'whsec'),
        ], $body)->assertOk();

        $contract->refresh();
        $this->assertSame('A_CORRIGER', $contract->gateway_status);
        $this->assertSame('https://gateway.test/m/new', $contract->gateway_magic_link);
        $this->assertSame('unreadable', $contract->gateway_data['rejected_documents'][0]['code']);
    }

    public function test_polling_syncs_payment_and_attestation_then_stops(): void
    {
        Http::fake([
            self::GATEWAY.'/souscriptions/REQ1/statut' => Http::sequence()
                ->push(['status' => 'VALID', 'steps' => [], 'next_action' => null])
                ->push(['status' => 'CLOTURE', 'steps' => [], 'completed' => true]),
            self::GATEWAY.'/souscriptions/REQ1/reglement' => Http::sequence()
                ->push(['payment' => ['status' => 'AWAITING_PAYMENT', 'paid' => false, 'link' => 'https://pay.test/x'],
                    'certificates' => ['issued' => false], 'quote' => ['amount_due' => 105627]])
                ->push(['payment' => ['status' => 'PAID', 'paid' => true, 'paid_at' => '2026-12-07T10:00:00Z'],
                    'certificates' => ['issued' => true, 'items' => [['reference' => 'ATT-9', 'download_link' => 'https://dl.test/9']]],
                    'quote' => ['amount_due' => 105627]]),
        ]);
        $service = app(AsaciGatewayService::class);
        $contract = $this->makeContract(['gateway_request_id' => 'REQ1', 'gateway_status' => 'VALID']);

        // 1er passage : paiement en attente
        $this->assertNull($service->pollRefresh($contract));
        $state = $service->present($contract->fresh());
        $this->assertSame('AWAITING_PAYMENT', $state['payment']['status']);
        $this->assertSame('https://pay.test/x', $state['payment_link']);
        $this->assertFalse($state['is_final']);

        // Appel immédiat : limité (pas de nouvel appel à la gateway)
        $service->pollRefresh($contract->fresh());
        Http::assertSentCount(2);

        // Passage suivant : payé + attestation → parcours terminé
        $this->travel(5)->seconds();
        $service->pollRefresh($contract->fresh());
        $state = $service->present($contract->fresh());
        $this->assertTrue($state['is_final']);
        $this->assertSame('ATT-9', $state['attestations'][0]['number']);
        $this->assertSame(Contract::STATUS_ACTIVE, $state['contract_status']);

        // Parcours terminé : plus aucun appel
        $this->travel(10)->seconds();
        $service->pollRefresh($contract->fresh());
        Http::assertSentCount(4);
    }

    public function test_cancel_detaches_request_and_allows_a_new_link(): void
    {
        Http::fake();
        $service = app(AsaciGatewayService::class);
        $contract = $this->makeContract([
            'gateway_request_id' => 'REQ1', 'gateway_status' => 'EN_ATTENTE_DOCUMENTS',
            'gateway_magic_link' => 'https://gateway.test/m/old', 'gateway_idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $this->assertTrue($service->present($contract)['can_cancel']);

        $service->cancelSubscription($contract, null, 'Énergie erronée');
        $contract->refresh();

        $this->assertNull($contract->gateway_request_id);
        $this->assertNull($contract->gateway_magic_link);
        $this->assertNull($contract->gateway_idempotency_key);
        $this->assertSame('REQ1', $contract->metadata['gateway_cancelled_requests'][0]['request_id']);
        $state = $service->present($contract);
        $this->assertTrue($state['can_start']);
        $this->assertSame('Énergie erronée', $state['last_cancelled']['reason']);

        // Webhook de l'ancienne demande ignoré
        $this->assertNull($service->applyWebhook(['request_id' => 'REQ1', 'to_status' => 'DOCUMENTS_RECUS']));
        Http::assertNothingSent();
    }

    public function test_cancel_is_refused_once_payment_is_open(): void
    {
        $service = app(AsaciGatewayService::class);
        $contract = $this->makeContract([
            'gateway_request_id' => 'REQ1', 'gateway_status' => 'VALID', 'gateway_payment_link' => 'https://pay.test/x',
        ]);
        $this->assertFalse($service->present($contract)['can_cancel']);
        $this->expectException(AsaciGatewayException::class);
        $service->cancelSubscription($contract);
    }

    public function test_helpers(): void
    {
        $start = Carbon::parse('2027-05-01');
        // 1 mois : effet + 1 mois − 1 jour refusé par la gateway → relevé au minimum accepté
        $this->assertSame('2027-06-01', AsaciGatewayService::expiryDateForGateway($start, '2027-05-31')->toDateString());
        $this->assertSame('2028-04-30', AsaciGatewayService::expiryDateForGateway($start, '2028-04-30')->toDateString());
        $this->assertSame('2028-04-30', AsaciGatewayService::expiryDateForGateway($start, '2028-06-01')->toDateString());

        $this->assertSame('0701020304', AsaciGatewayService::normalizePhone('00225 07-01-02-03-04'));
        $this->assertNull(AsaciGatewayService::normalizePhone('0701'));

        $sig = hash_hmac('sha256', '1700000000.{}', 's');
        $this->assertTrue(AsaciGatewayService::verifySignature('{}', '1700000000', $sig, 's', 1700000100));
        $this->assertFalse(AsaciGatewayService::verifySignature('{}', '1700000000', $sig, 's', 1700000400));
    }
}
