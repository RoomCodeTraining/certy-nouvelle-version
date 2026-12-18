@php
    $green = '#219150';
    $money = fn ($amount) => number_format((int) $amount, 0, ',', ' ').' F CFA';
    $insured = $details['insured'] ?? [];
    $vehicle = $details['vehicle'] ?? [];
    $fees = array_filter([
        'Accessoires' => $quotation['accessory'] ?? 0,
        'Accessoire courtier' => $quotation['broker_accessory'] ?? 0,
        'Taxes' => $quotation['taxes'] ?? 0,
        'FGA' => $quotation['fga'] ?? 0,
        'Carte brune CEDEAO' => $quotation['cedeao'] ?? 0,
        'Certificat CIMA' => $quotation['cima'] ?? 0,
    ]);
    $insuredName = trim(($insured['last_name'] ?? '').' '.($insured['first_name'] ?? '')) ?: $request->client?->full_name;
    $rows = fn (array $items) => array_filter($items, fn ($value) => filled($value));
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Devis {{ $request->reference }}</title>
    <style>
        @page { size: A4; margin: 14mm 14mm 18mm; }
        * { margin: 0; padding: 0; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #0f172a; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }
        .header td { vertical-align: middle; }
        .logo img { height: 48px; max-width: 120px; }
        .title { text-align: right; }
        .title h1 { font-size: 17px; color: {{ $green }}; text-transform: uppercase; letter-spacing: 0.5px; }
        .muted { color: #64748b; }
        .rule { border-bottom: 2px solid {{ $green }}; margin: 10px 0 14px; }
        .blocks td.block { width: 50%; vertical-align: top; padding-right: 10px; }
        .blocks td.block + td.block { padding-right: 0; padding-left: 10px; }
        h2 { font-size: 10px; text-transform: uppercase; letter-spacing: 0.5px; color: {{ $green }}; border-bottom: 1px solid #e2e8f0; padding-bottom: 3px; margin-bottom: 4px; }
        .info td { padding: 2px 0; }
        .info td.label { color: #64748b; width: 42%; }
        .premium { margin-top: 18px; }
        .premium th { background: {{ $green }}; color: #fff; text-align: left; padding: 6px 8px; font-size: 10px; }
        .premium th.amount, .premium td.amount { text-align: right; white-space: nowrap; }
        .premium td { padding: 5px 8px; border-bottom: 1px solid #e2e8f0; }
        .premium tr.net td { background: #ecfdf3; font-weight: bold; color: #14532d; border-top: 1px solid {{ $green }}; border-bottom: 1px solid {{ $green }}; }
        .premium tr.total td { background: #0f3d24; color: #fff; font-size: 13px; font-weight: bold; padding: 8px; border: 0; }
        .note { margin-top: 16px; font-size: 8.5px; color: #64748b; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td class="logo">@if ($logo)<img src="{{ $logo }}" alt="Logo">@endif</td>
            <td class="title">
                <h1>Devis d’assurance automobile</h1>
                <p class="muted">N° {{ $request->reference }}@if (filled($quotation['reference'] ?? null)) · Proposition ASACI {{ $quotation['reference'] }}@endif</p>
                <p class="muted">Établi le {{ now()->format('d/m/Y') }}@if ($organization) par {{ $organization }}@endif</p>
            </td>
        </tr>
    </table>
    <div class="rule"></div>

    <table class="blocks">
        <tr>
            <td class="block">
                <h2>Assuré</h2>
                <table class="info">
                    @foreach ($rows(['Nom' => $insuredName, 'Téléphone' => $insured['phone'] ?? $request->client?->phone, 'E-mail' => $insured['email'] ?? $request->client?->email]) as $label => $value)
                        <tr><td class="label">{{ $label }}</td><td>{{ $value }}</td></tr>
                    @endforeach
                </table>
            </td>
            <td class="block">
                <h2>Véhicule</h2>
                <table class="info">
                    @foreach ($rows([
                        'Immatriculation' => $vehicle['registration'] ?? null,
                        'Marque et modèle' => trim(($vehicle['make'] ?? '').' '.($vehicle['model'] ?? '')),
                        'Catégorie' => trim(($vehicle['category_code'] ?? '').' '.($vehicle['category_label'] ?? '')),
                        'Énergie' => $vehicle['energy'] ?? null,
                        'Puissance fiscale' => filled($vehicle['fiscal_power'] ?? null) ? $vehicle['fiscal_power'].' CV' : null,
                        'Usage' => $vehicle['usage'] ?? null,
                    ]) as $label => $value)
                        <tr><td class="label">{{ $label }}</td><td>{{ $value }}</td></tr>
                    @endforeach
                </table>
            </td>
        </tr>
        <tr><td colspan="2" style="height: 12px"></td></tr>
        <tr>
            <td class="block" colspan="2">
                <h2>Couverture</h2>
                <table class="info">
                    @foreach ($rows([
                        'Compagnie' => $request->company?->name,
                        'Formule' => $quotation['formula_label'] ?? null,
                        'Période' => $start ? 'Du '.$start->format('d/m/Y').($end ? ' au '.$end->format('d/m/Y') : '').(filled($details['duration_months'] ?? null) ? ' ('.$details['duration_months'].' mois)' : '') : null,
                        'Conseiller' => $request->createdBy?->name,
                    ]) as $label => $value)
                        <tr><td class="label" style="width: 21%">{{ $label }}</td><td>{{ $value }}</td></tr>
                    @endforeach
                </table>
            </td>
        </tr>
    </table>

    <table class="premium">
        <thead>
            <tr><th>Garanties</th><th class="amount">Montant</th></tr>
        </thead>
        <tbody>
            @foreach ($quotation['guarantees'] ?? [] as $guarantee)
                <tr><td>{{ $guarantee['label'] }}</td><td class="amount">{{ $money($guarantee['amount']) }}</td></tr>
            @endforeach
            <tr class="net"><td>Prime nette</td><td class="amount">{{ $money($quotation['net'] ?? 0) }}</td></tr>
            @foreach ($fees as $label => $amount)
                <tr><td>{{ $label }}</td><td class="amount">{{ $money($amount) }}</td></tr>
            @endforeach
            <tr class="total"><td>Prime TTC à payer</td><td class="amount">{{ $money($quotation['total'] ?? $request->amount) }}</td></tr>
        </tbody>
    </table>

    <p class="note">
        Prime calculée par la plateforme ASACI à la date du devis, sous réserve de l’exactitude des informations transmises.
        Ce devis n’est pas une attestation d’assurance : la garantie prend effet après paiement de la prime et émission du contrat.
    </p>

</body>
</html>
