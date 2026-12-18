<?php

declare(strict_types=1);

namespace NtMcp\Admin;

use WHMCS\Database\Capsule;

/** Remove tokens OAuth que já não podem mais autenticar e pedidos de autorização vencidos. */
final class ExpiredOAuthTokenCleaner
{
    private const CODES_BATCH = 200;

    public function clean(int $now): int
    {
        $deleted = Capsule::table('mod_nt_mcp_oauth_tokens')
            ->where('expires_at', '<=', $now)
            ->delete();

        $deleted += Capsule::table('mod_nt_mcp_oauth_refresh_tokens')
            ->where('expires_at', '<=', $now)
            ->delete();

        $this->cleanCodes($now);

        return $deleted;
    }

    /**
     * Pedidos/códigos de autorização vencidos. Nascem em /authorize sem
     * autenticação e nada mais os apagava. Fora da contagem de clean(): não são tokens.
     * Em lotes: roda na rota pública, e os vencidos são os ids mais baixos.
     */
    public function cleanCodes(int $now): int
    {
        return Capsule::table('mod_nt_mcp_oauth_codes')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->take(self::CODES_BATCH)
            ->delete();
    }
}
