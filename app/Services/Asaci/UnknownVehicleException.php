<?php

namespace App\Services\Asaci;

/**
 * Immatriculation inconnue de la plateforme ASACI : le véhicule est à créer par saisie, ce n'est pas une panne.
 */
class UnknownVehicleException extends AsaciException
{
    public function __construct()
    {
        parent::__construct('Ce véhicule n’existe pas encore sur la plateforme ASACI : créez-le en remplissant le formulaire.');
    }
}
