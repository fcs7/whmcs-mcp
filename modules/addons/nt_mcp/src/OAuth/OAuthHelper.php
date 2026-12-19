<?php

declare(strict_types=1);

namespace NtMcp\OAuth;

/**
 * Shared OAuth error response helper.
 */
final class OAuthHelper
{
    /** Teto da representação recebida; metadados DCR e pedidos de token normais ficam bem abaixo. */
    public const MAX_BODY_BYTES = 65536;

    /**
     * Corpo cru com teto, checado pelo header E pela leitura (Content-Length
     * ausente/mentiroso, chunked) — mesmo padrão M-02 do Server.php.
     * null = acima do teto, 413 já emitido.
     */
    public static function readBody(string $source = 'php://input'): ?string
    {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) <= self::MAX_BODY_BYTES) {
            $body = (string) file_get_contents($source, false, null, 0, self::MAX_BODY_BYTES + 1);
            if (strlen($body) <= self::MAX_BODY_BYTES) {
                return $body;
            }
        }
        self::error(413, 'invalid_request', 'Request body too large');
        return null;
    }

    public static function error(int $httpCode, string $error, string $description): void
    {
        http_response_code($httpCode);
        header('Content-Type: application/json');
        echo json_encode([
            'error'             => $error,
            'error_description' => $description,
        ], JSON_UNESCAPED_SLASHES);
    }
}
