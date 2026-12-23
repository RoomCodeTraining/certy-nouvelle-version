<?php

use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\StatisticsController;
use App\Http\Controllers\Asaci\AsaciRequestController;
use App\Http\Controllers\Asaci\EndorsementController;
use App\Http\Controllers\Asaci\NewBusinessController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\BordereauController;
use App\Http\Controllers\CertyIaController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\ContractGatewayController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DigitalController;
use App\Http\Controllers\Finance\CommissionController;
use App\Http\Controllers\Finance\CommissionShareController;
use App\Http\Controllers\Finance\CommissionWalletController;
use App\Http\Controllers\Finance\PaymentController;
use App\Http\Controllers\RedirectController;
use App\Http\Controllers\Reports\ProductionController;
use App\Http\Controllers\Settings\AsaciConnectionController;
use App\Http\Controllers\Settings\CertyIaSettingsController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\ReportSettingController;
use App\Http\Controllers\VehicleController;
use Illuminate\Support\Facades\Route;

// Point d'entrée : redirection vers login (invités) ou dashboard (connectés)
Route::get('/', [RedirectController::class, 'home'])->name('home');

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('login', [AuthenticatedSessionController::class, 'store']);
    Route::get('register', [RedirectController::class, 'registerRedirect']);
    Route::post('register', [RedirectController::class, 'registerRedirect']);
});

Route::middleware(['auth', 'ensure.organization'])->group(function () {
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::get('/dashboard', [DashboardController::class, '__invoke'])->name('dashboard');
    Route::get('/api/statistics', [StatisticsController::class, '__invoke'])->name('api.statistics');
    Route::get('/api/search', [SearchController::class, '__invoke'])->name('api.search');

    // Certy IA — assistant (question/réponse sur clients, véhicules, contrats, bordereaux)
    Route::get('/certy-ia', [CertyIaController::class, 'index'])->name('certy-ia.index');
    Route::post('/certy-ia/ask', [CertyIaController::class, 'ask'])->name('certy-ia.ask');

    Route::middleware('root')->group(function () {
        Route::get('/settings/profile', [ProfileController::class, 'edit'])->name('settings.profile');
        Route::put('/settings/profile', [ProfileController::class, 'update']);
        Route::get('/settings/report-period', [ReportSettingController::class, 'edit'])->name('settings.report-period.edit');
        Route::put('/settings/report-period', [ReportSettingController::class, 'update'])->name('settings.report-period.update');
        Route::get('/settings/certy-ia', [CertyIaSettingsController::class, 'edit'])->name('settings.certy-ia.edit');
        Route::put('/settings/certy-ia', [CertyIaSettingsController::class, 'update'])->name('settings.certy-ia.update');
    });

    // Connexion ASACI du cabinet : administrateur du cabinet (main_office_admin ou broker_admin)
    Route::middleware('can.manage.asaci_connection')->group(function () {
        Route::get('/settings/asaci', [AsaciConnectionController::class, 'edit'])->name('settings.asaci.edit');
        Route::put('/settings/asaci', [AsaciConnectionController::class, 'update'])->name('settings.asaci.update');
    });

    // CRUD Clients
    Route::resource('clients', ClientController::class);

    // CRUD Véhicules : formulaire création avec choix du client (ou pré-rempli depuis fiche client)
    Route::get('/vehicles', [VehicleController::class, 'index'])->name('vehicles.index');
    Route::get('/vehicles/create', [VehicleController::class, 'create'])->name('vehicles.create');
    Route::get('/clients/{client}/vehicles/create', [RedirectController::class, 'vehiclesCreateForClient'])->name('vehicles.create.for_client');
    Route::post('/vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
    Route::get('/vehicles/{vehicle}', [VehicleController::class, 'show'])->name('vehicles.show');
    Route::get('/vehicles/{vehicle}/edit', [VehicleController::class, 'edit'])->name('vehicles.edit');
    Route::put('/vehicles/{vehicle}', [VehicleController::class, 'update'])->name('vehicles.update');
    Route::delete('/vehicles/{vehicle}', [VehicleController::class, 'destroy'])->name('vehicles.destroy');

    // Nouvelle affaire et avenants : prime, paiement et émission par la plateforme ASACI
    Route::get('/contracts/create', [NewBusinessController::class, 'create'])->name('contracts.create');
    Route::post('/contracts', [NewBusinessController::class, 'store'])->name('contracts.store');
    Route::post('/contracts/create/vehicle/find', [NewBusinessController::class, 'findVehicle'])->name('contracts.vehicle.find');
    Route::post('/contracts/create/vehicle', [NewBusinessController::class, 'createVehicle'])->name('contracts.vehicle.create');
    Route::delete('/contracts/create/vehicle/{vehicle}', [NewBusinessController::class, 'destroyVehicle'])->name('contracts.vehicle.destroy');
    Route::get('/contracts/endorse', [EndorsementController::class, 'select'])->name('contracts.endorse.select');
    Route::get('/contracts/{contract}/endorse', [EndorsementController::class, 'create'])->name('contracts.endorse');
    Route::post('/contracts/{contract}/endorse', [EndorsementController::class, 'store'])->name('contracts.endorse.store');
    Route::post('/contracts/{contract}/attach', [EndorsementController::class, 'attach'])->name('contracts.attach');
    Route::get('/contracts/{contract}/asaci-document', [ContractController::class, 'asaciDocument'])->name('contracts.asaci-document');
    Route::get('/contracts/{contract}/cedeao', [ContractController::class, 'cedeaoCard'])->name('contracts.cedeao');
    Route::get('/asaci-requests', [AsaciRequestController::class, 'index'])->name('asaci-requests.index');
    Route::get('/asaci-requests/{asaciRequest}', [AsaciRequestController::class, 'show'])->name('asaci-requests.show');
    Route::get('/asaci-requests/{asaciRequest}/devis', [AsaciRequestController::class, 'quotePdf'])->name('asaci-requests.quote-pdf');
    Route::post('/asaci-requests/{asaciRequest}/quote', [AsaciRequestController::class, 'quote'])->name('asaci-requests.quote');
    Route::put('/asaci-requests/{asaciRequest}/cover', [AsaciRequestController::class, 'cover'])->name('asaci-requests.cover');
    Route::post('/asaci-requests/{asaciRequest}/simulate', [AsaciRequestController::class, 'simulate'])->middleware('throttle:60,1')->name('asaci-requests.simulate');
    Route::post('/asaci-requests/{asaciRequest}/accept', [AsaciRequestController::class, 'accept'])->name('asaci-requests.accept');
    Route::post('/asaci-requests/{asaciRequest}/check', [AsaciRequestController::class, 'check'])->name('asaci-requests.check');
    Route::post('/asaci-requests/{asaciRequest}/cancel-payment', [AsaciRequestController::class, 'cancelPayment'])->name('asaci-requests.cancel-payment');
    Route::post('/asaci-requests/{asaciRequest}/abandon', [AsaciRequestController::class, 'abandon'])->name('asaci-requests.abandon');

    // Contrats
    Route::get('/contracts', [ContractController::class, 'index'])->name('contracts.index');
    Route::get('/contracts/export', [ContractController::class, 'export'])->name('contracts.export');
    Route::get('/contracts/{contract}', [ContractController::class, 'show'])->name('contracts.show');
    Route::get('/contracts/{contract}/pdf', [ContractController::class, 'pdf'])->name('contracts.pdf');
    Route::get('/contracts/{contract}/renew', [ContractController::class, 'renew'])->name('contracts.renew');
    Route::get('/contracts/{contract}/edit', [ContractController::class, 'edit'])->name('contracts.edit');
    Route::put('/contracts/{contract}', [ContractController::class, 'update'])->name('contracts.update');
    Route::put('/contracts/{contract}/reductions', [ContractController::class, 'updateReductions'])->name('contracts.update-reductions');
    Route::post('/contracts/{contract}/validate', [ContractController::class, 'validate'])->name('contracts.validate');
    Route::post('/contracts/{contract}/cancel', [ContractController::class, 'cancel'])->name('contracts.cancel');
    Route::post('/contracts/{contract}/mark-attestation-issued', [ContractController::class, 'markAttestationIssued'])->name('contracts.mark-attestation-issued');
    Route::post('/contracts/{contract}/generate-attestation', [ContractController::class, 'generateAttestation'])->name('contracts.generate-attestation');
    // Parcours de souscription gateway ASACI (eAttestation CI v3)
    Route::get('/contracts/{contract}/gateway/status', [ContractGatewayController::class, 'status'])->name('contracts.gateway.status');
    Route::post('/contracts/{contract}/gateway/start', [ContractGatewayController::class, 'start'])->name('contracts.gateway.start');
    Route::post('/contracts/{contract}/gateway/refresh', [ContractGatewayController::class, 'refresh'])->name('contracts.gateway.refresh');
    Route::post('/contracts/{contract}/gateway/link', [ContractGatewayController::class, 'regenerateLink'])->name('contracts.gateway.link');
    Route::post('/contracts/{contract}/gateway/cancel', [ContractGatewayController::class, 'cancel'])->name('contracts.gateway.cancel');
    Route::post('/contracts/{contract}/gateway/premium', [ContractGatewayController::class, 'premium'])->name('contracts.gateway.premium');
    Route::post('/contracts/{contract}/gateway/payment', [ContractGatewayController::class, 'payment'])->name('contracts.gateway.payment');

    // Bordereaux — réservé aux utilisateurs root
    Route::middleware('root')->group(function () {
        Route::get('/bordereaux', [BordereauController::class, 'index'])->name('bordereaux.index');
        Route::get('/bordereaux/create', [BordereauController::class, 'create'])->name('bordereaux.create');
        Route::post('/bordereaux', [BordereauController::class, 'store'])->name('bordereaux.store');
        Route::get('/bordereaux/{bordereau}', [BordereauController::class, 'show'])->name('bordereaux.show');
        Route::post('/bordereaux/{bordereau}/validate', [BordereauController::class, 'validate'])->name('bordereaux.validate');
        Route::delete('/bordereaux/{bordereau}', [BordereauController::class, 'destroy'])->name('bordereaux.destroy');
        Route::get('/bordereaux/{bordereau}/pdf', [BordereauController::class, 'pdf'])->name('bordereaux.pdf');
        Route::get('/bordereaux/{bordereau}/excel', [BordereauController::class, 'excel'])->name('bordereaux.excel');
    });

    // Encaissements : chacun les siens, son bureau pour l'administrateur représentation, tout pour le root
    Route::get('/encaissements', [PaymentController::class, 'index'])->name('payments.index');
    // Commissions ASACI du cabinet et taux de rétrocession : administrateur principal
    Route::get('/commissions', [CommissionController::class, 'index'])->name('commissions.index');
    Route::get('/commissions/taux', [CommissionShareController::class, 'rates'])->name('commissions.rates');
    Route::put('/commissions/taux/bureaux', [CommissionShareController::class, 'updateOffice'])->name('commissions.rates.office');
    Route::put('/commissions/taux/utilisateurs/{user}', [CommissionShareController::class, 'updateUser'])->name('commissions.rates.user');
    // Part des commissions : son bureau pour l'administrateur représentation, la sienne pour le producteur
    Route::get('/commissions/part', [CommissionShareController::class, 'share'])->name('commissions.share');
    // Retrait des commissions : administrateur principal (BROKER_ADMIN sur la plateforme ASACI)
    Route::get('/commissions/retraits', [CommissionWalletController::class, 'index'])->name('commissions.wallet');
    Route::post('/commissions/retraits', [CommissionWalletController::class, 'storeWithdrawal'])->name('commissions.withdrawals.store');
    Route::post('/commissions/moyens-de-reversement', [CommissionWalletController::class, 'storeAccount'])->name('commissions.accounts.store');
    Route::delete('/commissions/moyens-de-reversement/{account}', [CommissionWalletController::class, 'destroyAccount'])->name('commissions.accounts.destroy');

    // Rapport de production : tout le cabinet pour le root, son bureau pour l'administrateur représentation
    Route::get('/reports/production', [ProductionController::class, 'index'])->name('reports.production.index');
    Route::get('/reports/production/export', [ProductionController::class, 'export'])->name('reports.production.export');

    // Digital (service externe ASACI)
    Route::get('/digital/attestations', [DigitalController::class, 'attestations'])->name('digital.attestations');
    Route::get('/digital/attestations-externes', [DigitalController::class, 'attestationsExternes'])->name('digital.attestations-externes');
    Route::get('/digital/attestations-externes/export-check', [DigitalController::class, 'exportCheckAttestationsExternes'])->name('digital.attestations-externes.export-check');
    Route::get('/digital/attestations-externes/export', [DigitalController::class, 'exportAttestationsExternes'])->name('digital.attestations-externes.export');
    Route::post('/digital/attestations-externes/export-send', [DigitalController::class, 'sendExportAttestationsExternes'])->name('digital.attestations-externes.export-send');
    Route::get('/digital/attestations/{reference}/download', [DigitalController::class, 'downloadAttestation'])->name('digital.attestations.download');
    Route::get('/digital/attestations/{reference}/download-url', [DigitalController::class, 'downloadUrlAttestation'])->name('digital.attestations.download_url');
    Route::get('/digital/attestations/{reference}/view', [DigitalController::class, 'viewAttestation'])->name('digital.attestations.view');
    Route::middleware('root')->group(function () {
        Route::get('/digital/rattachements', [DigitalController::class, 'rattachements'])->name('digital.rattachements');
        Route::get('/digital/stock', [DigitalController::class, 'stock'])->name('digital.stock');
        Route::get('/digital/stock/create', [DigitalController::class, 'createTransaction'])->name('digital.stock.create');
        Route::post('/digital/transactions', [DigitalController::class, 'storeTransactionRequest'])->name('digital.transactions.store');
        Route::post('/digital/transactions/{reference}/cancel', [DigitalController::class, 'cancelTransaction'])->name('digital.transactions.cancel');
        Route::get('/digital/bureaux', [DigitalController::class, 'bureaux'])->name('digital.bureaux');
        Route::get('/digital/bureaux/create', [DigitalController::class, 'createBureau'])->name('digital.bureaux.create');
        Route::post('/digital/bureaux', [DigitalController::class, 'storeBureau'])->name('digital.bureaux.store');
        Route::get('/digital/bureaux/{id}/edit', [DigitalController::class, 'editBureau'])->name('digital.bureaux.edit');
        Route::put('/digital/bureaux/{id}', [DigitalController::class, 'updateBureau'])->name('digital.bureaux.update');
        Route::post('/digital/bureaux/{id}/enable', [DigitalController::class, 'enableBureau'])->name('digital.bureaux.enable');
        Route::post('/digital/bureaux/{id}/disable', [DigitalController::class, 'disableBureau'])->name('digital.bureaux.disable');
    });
    // Utilisateurs : root ou office_admin (liste, création, modification, activer/désactiver)
    Route::middleware('can.manage.utilisateurs')->group(function () {
        Route::get('/digital/utilisateurs', [DigitalController::class, 'utilisateurs'])->name('digital.utilisateurs');
        Route::get('/digital/utilisateurs/create', [DigitalController::class, 'createUtilisateur'])->name('digital.utilisateurs.create');
        Route::post('/digital/utilisateurs', [DigitalController::class, 'storeUtilisateur'])->name('digital.utilisateurs.store');
        Route::get('/digital/utilisateurs/{id}/edit', [DigitalController::class, 'editUtilisateur'])->name('digital.utilisateurs.edit');
        Route::put('/digital/utilisateurs/{id}', [DigitalController::class, 'updateUtilisateur'])->name('digital.utilisateurs.update');
        Route::post('/digital/utilisateurs/{id}/enable', [DigitalController::class, 'enableUtilisateur'])->name('digital.utilisateurs.enable');
        Route::post('/digital/utilisateurs/{id}/disable', [DigitalController::class, 'disableUtilisateur'])->name('digital.utilisateurs.disable');
    });
});
