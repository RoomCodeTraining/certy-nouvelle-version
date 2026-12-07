<?php

namespace App\Exceptions;

use RuntimeException;

/** Erreur métier ou technique du parcours gateway ASACI ; le message est affichable à l'utilisateur. */
class AsaciGatewayException extends RuntimeException {}
