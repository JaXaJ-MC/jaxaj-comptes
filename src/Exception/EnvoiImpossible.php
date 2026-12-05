<?php

namespace App\Exception;

use App\Entity\Compte;

/**
 * L'e-mail ne peut pas partir : l'adresse d'envoi n'est pas configurée, ou le serveur de messagerie la refuse. Le
 * message est fait pour être lu par la personne qui invite. `compte` est renseigné quand le compte a déjà été créé
 * (l'invitation peut alors être renvoyée), `lien` est le lien d'activation à transmettre autrement (ligne de commande).
 */
final class EnvoiImpossible extends \RuntimeException
{
    public function __construct(string $message, public readonly ?Compte $compte = null, public readonly ?string $lien = null, ?\Throwable $precedent = null)
    {
        parent::__construct($message, 0, $precedent);
    }
}
