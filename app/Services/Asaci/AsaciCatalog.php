<?php

namespace App\Services\Asaci;

use App\Enums\EndorsementTypeEnum;
use App\Models\AsaciConnection;
use App\Models\Company;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Listes fournies par la plateforme ASACI : compagnies du cabinet, durées, motifs, référentiel véhicule et
 * garanties. Mises en cache par connexion, pour ne jamais mélanger deux comptes.
 */
class AsaciCatalog
{
    /** Motifs documentés par la plateforme, absents de son référentiel. */
    private const REASONS = [
        'registration_change' => ['Immatriculation définitive (fin de WW)', 'Changement de série', 'Correction d’une erreur de saisie'],
        'insured_change' => ['Vente du véhicule', 'Donation du véhicule', 'Changement de carte grise', 'Transfert du véhicule à un proche', 'Héritage du véhicule', 'Autre motif'],
        'cancellation_request' => ['Demande du client avant prise d’effet', 'Double souscription', 'Erreur de souscription', 'Erreur tarifaire', 'Non-paiement de la prime par le client', 'Autre motif'],
    ];

    /** Familles de garanties optionnelles ; plusieurs choix possibles pour les dommages seulement. */
    private const GUARANTEE_GROUPS = [
        'damage' => ['Dommages au véhicule', true],
        'ipt' => ['Personnes transportées', false],
        'ic' => ['Individuelle conducteur', false],
        'assistance' => ['Assistance', false],
    ];

    public function __construct(private AsaciClient $client) {}

    /**
     * Compagnies auprès desquelles le cabinet peut produire, reliées à celles déjà enregistrées.
     *
     * @return Collection<int, Company>
     *
     * @throws AsaciException
     */
    public function companies(): Collection
    {
        return collect($this->brokerLinks())
            ->filter(fn (array $link): bool => filled($link['company']['companyCode'] ?? null) && (bool) ($link['canCreateProposal'] ?? true))
            ->map(fn (array $link): Company => $this->company((string) $link['company']['companyCode'], $link['company']['legalName'] ?? $link['company']['companyLabel'] ?? null))
            ->unique('id')
            ->sortBy('name')
            ->values();
    }

    /**
     * Compagnie enregistrée correspondant à un code ASACI. Les compagnies existantes sont reconnues à leur
     * code (« SIDAM » ou « ASACI_SIDAM ») ou à leur nom, pour garder leurs contrats et leur commission.
     */
    public function company(string $asaciCode, ?string $name = null): Company
    {
        $company = Company::query()->where('asaci_code', $asaciCode)->first()
            ?? Company::query()->whereNull('asaci_code')->get()->first(fn (Company $company): bool => strcasecmp((string) $company->code, $asaciCode) === 0
                || str_ends_with(mb_strtoupper((string) $company->code), '_'.mb_strtoupper($asaciCode))
                || ($name !== null && strcasecmp(trim((string) $company->name), trim($name)) === 0))
            ?? new Company(['name' => $name ?? $asaciCode, 'code' => $asaciCode, 'is_active' => true]);

        if ($company->asaci_code !== $asaciCode) {
            $company->asaci_code = $asaciCode;
            $company->save();
        }

        return $company;
    }

    /**
     * Partenariat du cabinet avec la compagnie (droit de proposer, plafonds de réduction et d'accessoire).
     *
     * @return array<string, mixed>
     *
     * @throws AsaciException
     */
    public function brokerLink(Company $company): array
    {
        $link = collect($this->brokerLinks())->first(fn (array $link): bool => filled($company->asaci_code)
            && ($link['company']['companyCode'] ?? null) === $company->asaci_code
            && (bool) ($link['canCreateProposal'] ?? true));

        if (blank($link['id'] ?? null)) {
            throw AsaciException::refused("Aucun partenariat ASACI n’autorise la création de propositions pour la compagnie {$company->name}.");
        }

        return $link;
    }

    /**
     * @return list<array{id: string, months: int, label: string}>
     *
     * @throws AsaciException
     */
    public function durations(): array
    {
        return $this->remember('durations', fn (): array => collect($this->client->durations())
            ->filter(fn (array $duration): bool => (bool) ($duration['active'] ?? $duration['isActive'] ?? true) && filled($duration['id'] ?? null) && (int) ($duration['numberOfMonths'] ?? 0) > 0)
            ->map(fn (array $duration): array => ['id' => (string) $duration['id'], 'months' => (int) $duration['numberOfMonths'], 'label' => $duration['numberOfMonths'].' mois'])
            ->unique('months')
            ->sortByDesc('months')
            ->values()
            ->all());
    }

    /**
     * @throws AsaciException
     */
    public function durationId(int $months): string
    {
        return collect($this->durations())->firstWhere('months', $months)['id']
            ?? throw AsaciException::refused("La plateforme ASACI ne propose pas de durée de {$months} mois.");
    }

    /**
     * Motifs proposés pour un avenant (vide : pas de motif).
     *
     * @return list<string>
     *
     * @throws AsaciException
     */
    public function reasons(EndorsementTypeEnum $type): array
    {
        if (! in_array($type, [EndorsementTypeEnum::Suspension, EndorsementTypeEnum::Termination], true)) {
            return self::REASONS[$type->value] ?? [];
        }

        return $this->remember("reasons.{$type->value}", fn (): array => collect($this->client->reasons($type->asaciCode()))
            ->filter(fn (array $reason): bool => (bool) ($reason['isActive'] ?? true) && ! ($reason['isDeleted'] ?? false) && filled($reason['label'] ?? null))
            ->pluck('label')
            ->unique()
            ->values()
            ->all());
    }

    /**
     * @throws AsaciException
     */
    public function endorsementTypeId(Company $company, string $code): string
    {
        $types = $this->remember("endorsement_types.{$company->asaci_code}", fn (): array => collect($this->client->forCompany($company)->endorsementTypes())
            ->pluck('id', 'endorsementCode')
            ->all());

        return (string) ($types[$code] ?? throw AsaciException::refused('Ce type d’avenant n’est pas proposé par la plateforme ASACI pour cette compagnie.'));
    }

    /**
     * Listes nécessaires à la saisie d'un véhicule.
     *
     * @return array<string, list<array<string, mixed>>>
     *
     * @throws AsaciException
     */
    public function vehicleReferences(): array
    {
        return $this->remember('vehicle_references', function (): array {
            $active = fn (string $name, string $prefix): array => collect($this->client->vehicleReference($name))
                ->filter(fn (array $item): bool => (bool) ($item['isActive'] ?? true))
                ->map(fn (array $item): array => [
                    'id' => (string) $item['id'],
                    'code' => (string) ($item[$prefix.'Code'] ?? ''),
                    'name' => (string) ($item[$prefix.'Label'] ?? $item[$prefix.'Code'] ?? ''),
                    ...($prefix === 'model' ? ['brand_id' => (string) ($item['brandId'] ?? '')] : []),
                ])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all();

            return [
                'brands' => $active('brands', 'brand'),
                'models' => $active('models', 'model'),
                'energies' => $active('energies', 'energy'),
                'usages' => $active('usages', 'usage'),
                'types' => $active('types', 'type'),
                'genders' => $active('genders', 'gender'),
                'categories' => $active('categories', 'category'),
                'cities' => $active('circulation-cities', 'city'),
                'combinations' => collect($this->client->vehicleReference('combinations'))
                    ->map(fn (array $item): array => [
                        'usage' => (string) $item['usageCode'],
                        'type' => (string) $item['typeCode'],
                        'gender' => (string) $item['genderCode'],
                        'category' => (string) $item['categoryCode'],
                        'person_type' => $item['personType'] ?? null,
                    ])
                    ->all(),
            ];
        });
    }

    /**
     * Formules et garanties optionnelles de la compagnie, pour la catégorie du véhicule.
     *
     * @return array{formulas: list<array{code: string, label: string, description: string}>, groups: list<array{key: string, label: string, multiple: bool, options: list<array{code: string, label: string}>}>}
     *
     * @throws AsaciException
     */
    public function covers(Company $company, ?string $category): array
    {
        $catalog = $this->remember("covers.{$company->asaci_code}", fn (): array => $this->client->forCompany($company)->coverCatalog());
        $applies = fn (array $item): bool => $category === null || blank($item['applicableCategories'] ?? null)
            || in_array($category, array_map(trim(...), explode(',', (string) $item['applicableCategories'])), true);

        return [
            'formulas' => collect($catalog['formulas'] ?? [])
                ->filter($applies)
                ->sortBy(fn (array $formula): int => (int) ($formula['coverageLevel'] ?? 0))
                ->map(fn (array $formula): array => ['code' => (string) $formula['code'], 'label' => (string) ($formula['label'] ?? $formula['code']), 'description' => (string) ($formula['description'] ?? '')])
                ->values()
                ->all(),
            'groups' => collect(self::GUARANTEE_GROUPS)
                ->map(fn (array $group, string $key): array => [
                    'key' => $key,
                    'label' => $group[0],
                    'multiple' => $group[1],
                    'options' => collect($catalog['optionalGuarantees'][$key] ?? [])
                        ->filter(fn (mixed $item): bool => is_array($item) && filled($item['code'] ?? null) && $applies($item))
                        ->map(fn (array $item): array => ['code' => (string) $item['code'], 'label' => (string) ($item['label'] ?? $item['code'])])
                        ->unique('code')
                        ->values()
                        ->all(),
                ])
                ->filter(fn (array $group): bool => $group['options'] !== [])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws AsaciException
     */
    private function brokerLinks(): array
    {
        return $this->remember('broker_links', fn (): array => $this->client->brokerLinks(), 10);
    }

    private function remember(string $key, Closure $resolve, int $minutes = 720): array
    {
        return Cache::remember('asaci_platform.'.(AsaciConnection::current()?->id ?? 0).".{$key}", now()->addMinutes($minutes), $resolve);
    }
}
