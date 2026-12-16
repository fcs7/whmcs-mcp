<?php
// src/Mcp/McpSdkAdapter.php
declare(strict_types=1);

namespace NtMcp\Mcp;

use Mcp\Capability\Discovery\DiscoveryState;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server as McpServer;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use NtMcp\Crm\CapsuleAdminIdentityResolver;
use NtMcp\Crm\CapsuleQueryPort;
use NtMcp\Crm\CapsuleSchemaProbe;
use NtMcp\Crm\CrmSchema;
use NtMcp\Crm\CrmSchemaGuard;
use NtMcp\Crm\MgCrmRepository;
use NtMcp\Tools\BillingTools;
use NtMcp\Tools\ChipTools;
use NtMcp\Tools\ClientTools;
use NtMcp\Tools\DashboardTools;
use NtMcp\Tools\CrmTools;
use NtMcp\Tools\DomainTools;
use NtMcp\Tools\OrderTools;
use NtMcp\Tools\ProjectManagerTools;
use NtMcp\Tools\QuoteTools;
use NtMcp\Tools\ServiceTools;
use NtMcp\Tools\SupportInfoTools;
use NtMcp\Tools\SystemTools;
use NtMcp\Tools\TicketTools;
use NtMcp\Tools\TranslationCatalogExtrasTools;
use NtMcp\Tools\TranslationCatalogTools;
use NtMcp\Tools\TranslationContentTools;
use NtMcp\Tools\TranslationTools;
use NtMcp\Whmcs\CompatContainer;
use NtMcp\Whmcs\LocalApiClient;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Adapter sobre o SDK oficial `mcp/sdk` (StreamableHttpTransport, PSR-7).
 *
 * Decisões fixas aqui (ver CLAUDE.md → "SDK oficial"):
 *  - Middleware externo do SDK vazio de propósito: CorsMiddleware e
 *    DnsRebindingProtection não conhecem a topologia do WHMCS e essas
 *    fronteiras já são aplicadas em mcp.php (CORS, IP, TLS e Bearer), antes do
 *    adapter. No SDK 0.8 a validação de versão NÃO depende dessa lista: o
 *    transporte classifica a era primeiro, aplica ProtocolVersionMiddleware
 *    na perna legada e StandardHeaderValidator na perna moderna.
 *  - Duas eras no mesmo endpoint: initialize/sessão negocia até
 *    `PROTOCOL_VERSION`; requests stateless declaram `MODERN_PROTOCOL_VERSION`
 *    em headers + `_meta` e não criam `Mcp-Session-Id`.
 *  - `maxBodyBytes` = 1 MiB (M-02) — o default do SDK é 4 MiB; o guard em
 *    Server.php rejeita antes, este é o segundo cinto.
 *  - Sessões LEGADAS em `data/sessions/` (um arquivo por sessão, 0600, TTL 1h,
 *    GC 1/20) via SecureFileSessionStore. SessionLock (Server.php) serializa
 *    apenas requests que carregam `Mcp-Session-Id`; a era moderna é stateless.
 *  - Discovery das Tools por atributo, cacheado em `data/cache/mcp_elements.json`
 *    (FileElementCache), invalidado em nt_mcp_upgrade().
 *  - Logger anônimo sem type-hints: WHMCS pré-carrega psr/log v1; o SDK nunca
 *    deve instanciar o NullLogger v3 por conta própria.
 */
final class McpSdkAdapter implements ServerAdapterInterface
{
    public const SERVER_NAME = 'NT Web WHMCS MCP Server';
    public const SERVER_VERSION = '2.9.2';
    public const MAX_BODY_BYTES = 1048576;
    public const SESSION_TTL = 3600;
    public const ELEMENTS_CACHE_FILE = 'mcp_elements.json';
    public const PROTOCOL_VERSION = ProtocolVersion::V2025_11_25;
    public const MODERN_PROTOCOL_VERSION = ProtocolVersion::V2026_07_28;

    private readonly string $dataDir;
    private readonly MgCrmRepository $crm;

    /**
     * @param string               $baseDir Diretório src/ do addon (base do scan de Tools).
     * @param string|null          $dataDir Diretório data/ (sessões + cache); default baseDir/../data.
     * @param MgCrmRepository|null $crm     Injetável para testes sem WHMCS.
     */
    public function __construct(
        private readonly LocalApiClient $localApi,
        private readonly string $baseDir,
        ?string $dataDir = null,
        ?MgCrmRepository $crm = null,
    ) {
        $this->dataDir = $dataDir ?? ($baseDir . '/../data');
        $this->crm = $crm ?? self::capsuleCrmRepository();
    }

    private static function capsuleCrmRepository(): MgCrmRepository
    {
        $port = new CapsuleQueryPort();
        $guard = new CrmSchemaGuard(new CapsuleSchemaProbe($port));

        return new MgCrmRepository($guard, $port, new CapsuleAdminIdentityResolver($guard, $port));
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $logger = self::compatLogger();
        $server = $this->buildServer($logger);

        $psr17 = new Psr17Factory();
        $transport = new StreamableHttpTransport(
            $request,
            $psr17,
            $psr17,
            $logger,
            // CORS/DNS são tratados na fronteira mcp.php. A validação de
            // versão das duas eras é interna ao transporte no SDK 0.8.
            middleware: [],
            maxBodyBytes: self::MAX_BODY_BYTES,
        );

        return $server->run($transport);
    }

    /**
     * Reconstrói o cache de discovery (`data/cache/mcp_elements.json`) fora do
     * caminho de request.
     *
     * O cache é invalidado no upgrade do addon; sem este aquecimento, o PRIMEIRO
     * request depois do deploy paga o scan de atributos inteiro — e paga
     * segurando o `SessionLock`, o que aparece no cliente como
     * `DeadlineExceeded` numa chamada que deveria ser trivial. `setLazyLoading(false)`
     * força os loaders a rodarem no `build()`, que é o que grava o cache.
     *
     * Falha NUNCA propaga: aquecer é otimização, e derrubar a ativação do addon
     * por causa dela seria trocar lentidão por indisponibilidade.
     */
    public function warmElementCache(): bool
    {
        try {
            $this->buildServer(self::compatLogger(), eager: true);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function buildServer(LoggerInterface $logger, bool $eager = false): McpServer
    {
        $container = new CompatContainer();
        $container->set(LocalApiClient::class, $this->localApi);
        foreach ([
            BillingTools::class, ClientTools::class, DashboardTools::class, DomainTools::class,
            OrderTools::class, ProjectManagerTools::class, QuoteTools::class,
            ServiceTools::class, SupportInfoTools::class,
            TicketTools::class,
        ] as $toolClass) {
            $container->set($toolClass, new $toolClass($this->localApi));
        }
        // SystemTools needs CRM probe capability
        $container->set(SystemTools::class, new SystemTools(
            $this->localApi,
            null,
            static fn(): bool => \WHMCS\Database\Capsule::schema()->hasTable(CrmSchema::TABLE_RESOURCES)
        ));
        $container->set(CrmTools::class, new CrmTools($this->crm));
        // Domínio nt_chips: não usa LocalAPI (não há comando WHMCS para chips),
        // então tem ponte e guard próprios em vez do LocalApiClient.
        $container->set(ChipTools::class, new ChipTools());
        // Domínio de tradução (Fase 1: e-mail): também não usa LocalAPI (não há
        // comando de escrita para tblemailtemplates), então tem repositório
        // Capsule e guard próprios, no mesmo padrão do nt_chips.
        $container->set(TranslationTools::class, new TranslationTools());
        // Fase 2 do mesmo domínio (produto/grupo de produto, via
        // tbldynamic_translations) — repositório e mapa próprios, mesmo
        // padrão de TranslationTools.
        $container->set(TranslationCatalogTools::class, new TranslationCatalogTools());
        // Fase 3 do mesmo domínio (custom field, addon de produto,
        // departamento de suporte) — classe própria só para não ultrapassar
        // ~400 linhas em TranslationCatalogTools; mesmo padrão de dado/guard.
        $container->set(TranslationCatalogExtrasTools::class, new TranslationCatalogExtrasTools());
        // Fase 4 (última) do mesmo domínio (KB e anúncio) — modelo de
        // linha-filha (parentid/catid), diferente de tbldynamic_translations;
        // repositórios próprios (AnnouncementRepository/KnowledgebaseRepository).
        $container->set(TranslationContentTools::class, new TranslationContentTools());
        $container->set(LoggerInterface::class, $logger);

        $server = McpServer::builder()
            ->setServerInfo(self::SERVER_NAME, self::SERVER_VERSION)
            ->setProtocolVersion(self::PROTOCOL_VERSION)
            ->setModernVersions([self::MODERN_PROTOCOL_VERSION])
            ->setCapabilities(self::capabilities())
            ->setContainer($container)
            ->setLogger($logger)
            // Issue #29: sem isto, toda recusa de gate vira `-32603 Error while
            // executing tool` e o motivo fica só no Activity Log.
            ->setReferenceHandler(new AuthorizationAwareReferenceHandler(new ReferenceHandler($container)))
            ->setDiscovery(
                $this->baseDir,
                ['Tools'],
                [],
                new FileElementCache($this->dataDir . '/cache/' . self::ELEMENTS_CACHE_FILE, DiscoveryState::class)
            )
            ->setSession(
                new SecureFileSessionStore($this->dataDir . '/sessions', self::SESSION_TTL),
                gcProbability: 1,
                gcDivisor: 20,
            )
            ->setPaginationLimit(200)
            ->setLazyLoading(!$eager)
            ->build();

        return $server;
    }

    /**
     * Capabilities declaradas explicitamente: este servidor expõe SÓ tools.
     *
     * A autodetecção do SDK (`Builder::detectCapabilities()`) anuncia
     * `resources`, `resourcesSubscribe` e `prompts` sempre que há "fonte
     * opaca" — e discovery por atributo é uma —, além de cravar `logging` e
     * `completions` em `true`. O comentário do SDK chama isso de
     * "over-advertising is harmless", o que é verdade no protocolo mas não na
     * UI: o cliente cria as seções Prompts/Resources e elas aparecem vazias,
     * lendo como feature quebrada (reportado no Cursor). Não temos nenhum
     * `#[McpPrompt]`/`#[McpResource]` registrado, e o logger é um sink que
     * descarta tudo — anunciar essas capacidades seria promessa sem lastro.
     *
     * ATENÇÃO: isto NÃO se atualiza sozinho. Ao registrar o primeiro prompt ou
     * resource, ligar a flag correspondente aqui, senão o cliente nunca vai
     * pedir a lista.
     */
    public static function capabilities(): ServerCapabilities
    {
        return new ServerCapabilities(
            tools: true,
            toolsListChanged: false,
            resources: false,
            resourcesSubscribe: false,
            resourcesListChanged: false,
            prompts: false,
            promptsListChanged: false,
            logging: false,
            completions: false,
        );
    }

    /**
     * PSR-3 sem type-hints nos parâmetros: compatível tanto com a interface v1
     * que o WHMCS carrega quanto com a v3 do vendor.
     */
    public static function compatLogger(): LoggerInterface
    {
        return new class implements LoggerInterface {
            public function emergency($message, array $context = []): void {}
            public function alert($message, array $context = []): void {}
            public function critical($message, array $context = []): void {}
            public function error($message, array $context = []): void {}
            public function warning($message, array $context = []): void {}
            public function notice($message, array $context = []): void {}
            public function info($message, array $context = []): void {}
            public function debug($message, array $context = []): void {}
            public function log($level, $message, array $context = []): void {}
        };
    }
}
