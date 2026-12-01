<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken as BaseRefreshToken;

/**
 * Refresh token stocké en base (table refresh_tokens, mapping : Persistence/Doctrine/SecurityMapping, distinct du
 * répertoire Mapping des entités du Domain).
 *
 * Opaque et à usage unique : Gesdinet le supprime à chaque refresh et en émet un nouveau
 * (docs/adr/0009-jwt-sans-etat-refresh-token.md). « username » porte l'identifiant de connexion
 * de SecurityUser (l'adresse e-mail).
 */
class RefreshToken extends BaseRefreshToken {}
