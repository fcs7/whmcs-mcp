<?php
// src/Tools/DashboardTools.php
namespace NtMcp\Tools;

use NtMcp\Whmcs\DownstreamFailureException;
use NtMcp\Whmcs\LocalApiClient;
use NtMcp\Whmcs\ToolJson;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

/**
 * Leituras agregadas para painéis somente leitura (widget "Operação WHMCS",
 * dashboards). Uma única tool devolve, numa ida e volta MCP, o que antes
 * exigia três (list_orders + get_ticket_counts + list_tickets) e mais
 * departamentos — o cliente faz 1 chamada em vez de 3 ou 4.
 *
 * Contrato da saída: PROJEÇÃO FECHADA. Nenhum campo de identidade do cliente
 * (nome, e-mail, documento), nenhum valor monetário, nenhum dado de
 * pagamento. Só ids, nome do produto (rótulo genérico em linha de
 * domínio), status/prioridade/departamento do ticket, datas e contagens; o
 * assunto só com include_subject=true. Todos os comandos chamados são classe READ no LocalApiClient.
 */
class DashboardTools
{
    private const AWAITING_STATUSES = ['Open', 'Customer-Reply'];

    /** Página de GetOrders e teto de páginas: até 500 pendentes entram na contagem de atraso. */
    private const ORDERS_PAGE = 100;
    private const ORDERS_MAX_PAGES = 5;

    /** Página de GetTickets e teto por status: até 300 tickets de cada status entram na ordenação. */
    private const TICKETS_PAGE = 100;
    private const TICKETS_MAX_PAGES = 3;

    /**
     * Assunto é texto livre do cliente e só sai com include_subject=true.
     * Passa por esta máscara de MELHOR ESFORÇO (ordem importa: cartão e documento
     * antes de telefone, que é mais genérico): texto livre pode conter PII não
     * mascarada e nome de pessoa NÃO é mascarável por regex — por isso o assunto
     * é opt-in. É o mesmo assunto que whmcs_list_tickets (fields=lite) já devolve
     * cru ao mesmo token.
     */
    private const SUBJECT_MASKS = [
        '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/u' => '[e-mail]',
        '/\b\d(?:[ .-]?\d){12,18}\b/u' => '[número]',
        '/\b\d{2}[ .]?\d{3}[ .]?\d{3}[ \/]?\d{4}[ -]?\d{2}\b/u' => '[CNPJ]',
        '/\b\d{3}[ .]?\d{3}[ .]?\d{3}[ -]?\d{2}\b/u' => '[CPF]',
        '/(?:R\$|US\$|\$|€)\s?\d[\d.,]*/u' => '[valor]',
        '/\b\d[\d.]*(?:,\d{1,2})?\s?(?:reais|real|conto|contos|pila|mil)\b/iu' => '[valor]',
        '/\b\d[\d.]*,\d{2}\b/u' => '[valor]',
        '/(?:\+?55\s?)?(?:\(?\d{2}\)?\s?)?9?\d{4}[\s-]?\d{4}\b/u' => '[telefone]',
    ];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    public function __construct(private readonly LocalApiClient $api, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    #[McpTool(
        name: 'whmcs_ops_summary',
        description: 'Resumo de operação para painéis somente leitura, numa única chamada. Pedidos pendentes: total, atrasados contados sobre todos os pendentes (até 500), os mais antigos com produto e idade; late_unknown conta pendentes sem data válida. Tickets: contagens do GetTicketCounts (ativos, aguardando resposta, por status) e a fila Open + Customer-Reply ordenada por espera sobre até 300 de cada status, com número, status, prioridade, departamento e idade. Sem identidade de cliente e sem valores. O assunto (texto livre do cliente) só sai com include_subject=true, com máscara de MELHOR ESFORÇO para e-mail, CPF/CNPJ, telefone e valores em formatos comuns; pode conter dados pessoais (nomes nunca são mascarados). Cada seção traz available; falha de uma não derruba a outra (result=partial).',
        annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
    )]
    public function opsSummary(
        #[Schema(minimum: 1, maximum: 25)] int $orders_limit = 10,
        #[Schema(minimum: 1, maximum: 25)] int $tickets_limit = 10,
        #[Schema(minimum: 1, maximum: 90)] int $late_days = 7,
        bool $include_subject = false,
    ): string {
        $ordersLimit = max(1, min(25, $orders_limit));
        $ticketsLimit = max(1, min(25, $tickets_limit));
        $lateDays = max(1, min(90, $late_days));
        $now = ($this->now)();
        $errors = [];

        $orders = $this->ordersSection($ordersLimit, $lateDays, $now, $errors);
        $tickets = $this->ticketsSection($ticketsLimit, $include_subject, $now, $errors);

        $hasData = $orders['available'] || $tickets['available'] || $tickets['awaiting_available'];
        return ToolJson::encodeCompact([
            'result' => $errors === [] ? 'success' : ($hasData ? 'partial' : 'error'),
            'generated_at' => $now->format(\DateTimeInterface::ATOM),
            'orders' => $orders,
            'tickets' => $tickets,
            'errors' => $errors,
        ]);
    }

    /**
     * Leitura que transforma falha downstream não classificada em resposta de erro,
     * para que uma seção não derrube as outras. AuthorizationException (gate) NÃO é
     * capturada: negação de acesso continua subindo para o cliente.
     */
    private function read(string $command, array $params): array
    {
        try {
            return $this->api->call($command, $params);
        } catch (DownstreamFailureException $e) {
            return ['result' => 'error', 'message' => $e->getMessage()];
        }
    }

    /** @param list<array{section: string, code: string, message: string}> $errors */
    private function ordersSection(int $limit, int $lateDays, \DateTimeImmutable $now, array &$errors): array
    {
        // Todas as páginas de pendentes (até o teto): a ordem de GetOrders não é
        // garantida e o atraso tem de ser contado sobre o conjunto, não sobre a amostra.
        $byId = [];
        $total = 0;
        $complete = false;
        // Sem total conhecido, id repetido entre páginas indica paginação deslocada; não dá para provar completude.
        $overlap = false;
        // Linha sem id válido não entra na contagem, então a seção não pode se dizer completa.
        $invalid = false;
        for ($page = 0; $page < self::ORDERS_MAX_PAGES; $page++) {
            $resp = $this->read('GetOrders', ['status' => 'Pending', 'limitnum' => self::ORDERS_PAGE, 'limitstart' => $page * self::ORDERS_PAGE]);
            if (self::isError($resp)) {
                $errors[] = self::err('orders', $resp);
                return ['available' => false];
            }
            $total = max($total, (int) ($resp['totalresults'] ?? 0));
            $rows = self::rows($resp, 'orders', 'order');
            $before = count($byId);
            foreach ($rows as $o) {
                $id = (int) ($o['id'] ?? 0);
                if ($id > 0 && isset($byId[$id])) {
                    $overlap = true;
                } elseif ($id > 0) {
                    $byId[$id] = $o;
                } else {
                    $invalid = true;
                }
            }
            // Página só com ids já vistos: paginação inconsistente; encerra como parcial
            // (sem $complete) em vez de repetir páginas até o teto.
            if (count($rows) > 0 && count($byId) === $before) {
                break;
            }
            // totalresults ausente é DESCONHECIDO (0), não "zero pedidos".
            if (count($rows) < self::ORDERS_PAGE || ($total > 0 && count($byId) >= $total)) {
                $complete = true;
                break;
            }
        }

        $items = [];
        foreach (array_values($byId) as $o) {
            $line = self::rows($o, 'lineitems', 'lineitem')[0] ?? [];
            // Projeção fechada: só product/addon trazem nome de catálogo em `product`; domínio
            // (nome do domínio do cliente), tipo ausente ou desconhecido usam producttype ou rótulo genérico.
            $type = (string) ($line['type'] ?? '');
            $name = in_array($type, ['product', 'addon'], true) ? (string) ($line['product'] ?? '') : (string) ($line['producttype'] ?? '');
            $product = $name !== '' ? $name : ($type === 'domain' ? 'Domínio' : 'Pedido');
            $date = self::parse((string) ($o['date'] ?? ''), $now);
            $age = self::ageDays($date, $now);
            $items[] = [
                'id' => (int) ($o['id'] ?? 0),
                'product' => $product,
                'date' => $date?->format('Y-m-d H:i:s'),
                'age_days' => $age,
                'late' => $age !== null && $age > $lateDays,
            ];
        }
        // Mais antigo primeiro; data inválida/ausente vai para o fim.
        usort($items, static fn (array $a, array $b): int => [$a['date'] === null, $a['date']] <=> [$b['date'] === null, $b['date']]);
        $totalUnknown = $total === 0;
        $total = max($total, count($items));

        return [
            'available' => true,
            'pending_total' => $total,
            'late_days' => $lateDays,
            'late_count' => count(array_filter($items, static fn (array $o): bool => $o['late'])),
            'late_unknown' => count(array_filter($items, static fn (array $o): bool => $o['age_days'] === null)),
            // true se o teto foi atingido sem confirmar o fim ou se faltam pendentes: late_count é então um mínimo.
            'late_count_partial' => !$complete || count($items) < $total || ($totalUnknown && $overlap) || $invalid,
            'items' => array_slice($items, 0, $limit),
        ];
    }

    /** @param list<array{section: string, code: string, message: string}> $errors */
    private function ticketsSection(int $limit, bool $withSubject, \DateTimeImmutable $now, array &$errors): array
    {
        $counts = $this->read('GetTicketCounts', ['includeCountsByStatus' => true]);
        $out = ['available' => !self::isError($counts)];
        if ($out['available']) {
            $status = is_array($counts['status'] ?? null) ? $counts['status'] : [];
            $n = static fn (string $k): int => (int) ($status[$k]['count'] ?? 0);
            $out += [
                // Escopo: status ATIVOS do WHMCS (inclui personalizados marcados como ativos)
                // e só os departamentos do admin do token quando department_scope_limited.
                'active' => (int) ($counts['allActive'] ?? 0),
                'awaiting_reply' => (int) ($counts['awaitingReply'] ?? 0),
                'flagged' => (int) ($counts['flaggedTickets'] ?? 0),
                'by_status' => [
                    'open' => $n('open'),
                    'customer_reply' => $n('customerreply'),
                    'in_progress' => $n('inprogress'),
                    'answered' => $n('answered'),
                    'on_hold' => $n('onhold'),
                ],
                'department_scope_limited' => !empty($counts['filteredDepartments']),
            ];
        } else {
            $errors[] = self::err('ticket_counts', $counts);
        }

        // Fila: todas as páginas de cada status (até o teto) e ordenação GLOBAL por espera.
        $tickets = [];
        $sampleIds = [];
        $partial = false;
        // Linha sem id válido não entra na contagem, então a seção não pode se dizer completa.
        $invalid = false;
        foreach (self::AWAITING_STATUSES as $st) {
            $statusIds = [];
            $total = 0;
            $complete = false;
            $overlap = false;
            for ($page = 0; $page < self::TICKETS_MAX_PAGES; $page++) {
                $resp = $this->read('GetTickets', ['status' => $st, 'limitnum' => self::TICKETS_PAGE, 'limitstart' => $page * self::TICKETS_PAGE]);
                if (self::isError($resp)) {
                    $errors[] = self::err('tickets_awaiting', $resp);
                    return $out + ['awaiting_available' => false];
                }
                $total = max($total, (int) ($resp['totalresults'] ?? 0));
                $rows = self::rows($resp, 'tickets', 'ticket');
                $before = count($statusIds);
                foreach ($rows as $t) {
                    $id = (int) ($t['id'] ?? 0);
                    if ($id <= 0) {
                        $invalid = true;
                        continue;
                    }
                    if (isset($statusIds[$id])) {
                        $overlap = true;
                    }
                    $statusIds[$id] = true;
                    if (self::isSample($t)) {
                        // Última leitura vence também na classificação.
                        unset($tickets[$id]);
                        $sampleIds[$id] = true;
                        continue;
                    }
                    unset($sampleIds[$id]);
                    // Atribuição explícita: um `_at` vindo do upstream não pode sobrescrever o nosso.
                    $t['_at'] = self::parse((string) ($t['lastreply'] ?? ''), $now) ?? self::parse((string) ($t['date'] ?? ''), $now);
                    // Mesmo ticket lido de novo (mudou de status entre as consultas): a última leitura vence.
                    $tickets[$id] = $t;
                }
                // Página só com ids já vistos: paginação inconsistente; encerra como parcial.
                if (count($rows) > 0 && count($statusIds) === $before) {
                    break;
                }
                if (count($rows) < self::TICKETS_PAGE || ($total > 0 && count($statusIds) >= $total)) {
                    $complete = true;
                    break;
                }
            }
            $partial = $partial || !$complete || count($statusIds) < $total || ($total === 0 && $overlap);
        }
        // Quem espera há mais tempo primeiro; data inválida vai para o fim.
        usort($tickets, static fn (array $a, array $b): int => [$a['_at'] === null, $a['_at']] <=> [$b['_at'] === null, $b['_at']]);
        $departments = $this->departmentNames($errors);

        return $out + [
            'awaiting_available' => true,
            // Fila = status Open + Customer-Reply, sem os tickets de exemplo do WHMCS.
            // Pode diferir de awaiting_reply (GetTicketCounts), que segue a config de status do WHMCS.
            'awaiting_statuses' => self::AWAITING_STATUSES,
            'awaiting_listed_total' => count($tickets),
            'samples_excluded' => count($sampleIds),
            // true se algum status passou do teto lido: a fila pode não ter os mais antigos.
            'awaiting_partial' => $partial || $invalid,
            'awaiting' => array_map(static function (array $t) use ($departments, $now, $withSubject): array {
                $dept = $departments[(int) ($t['deptid'] ?? 0)] ?? '';
                $tid = (string) ($t['tid'] ?? '');
                $row = [
                    'id' => (int) $t['id'],
                    'tid' => $tid,
                    // Descrição segura para exibir sem o assunto.
                    'label' => 'Ticket #' . $tid . ($dept !== '' ? ' · ' . $dept : ''),
                    'status' => (string) ($t['status'] ?? ''),
                    'priority' => (string) ($t['priority'] ?? ''),
                    'department' => $dept,
                    'last_reply' => $t['_at']?->format('Y-m-d H:i:s'),
                    'age_minutes' => $t['_at'] === null ? null : max(0, intdiv($now->getTimestamp() - $t['_at']->getTimestamp(), 60)),
                ];
                if ($withSubject) {
                    $row['subject'] = self::maskSubject((string) ($t['subject'] ?? ''));
                }
                return $row;
            }, array_slice($tickets, 0, $limit)),
        ];
    }

    /**
     * @param list<array{section: string, code: string, message: string}> $errors
     * @return array<int, string> Departamentos são opcionais: falha não derruba o resumo,
     *     mas é reportada em errors[] e o result vira partial.
     */
    private function departmentNames(array &$errors): array
    {
        $resp = $this->read('GetSupportDepartments', []);
        if (self::isError($resp)) {
            $errors[] = self::err('departments', $resp);
            return [];
        }
        $names = [];
        foreach (self::rows($resp, 'departments', 'department') as $d) {
            $id = (int) ($d['id'] ?? 0);
            if ($id > 0) {
                $names[$id] = (string) ($d['name'] ?? '');
            }
        }
        return $names;
    }

    /** @return list<array<string, mixed>> Aceita `{k: {item: [...]}}`, `{k: {item: {...}}}`, `{k: [...]}` e ausência. */
    private static function rows(array $source, string $outer, string $inner): array
    {
        $v = $source[$outer] ?? [];
        if (is_array($v) && array_key_exists($inner, $v)) {
            $v = $v[$inner];
        }
        if (!is_array($v)) {
            return [];
        }
        if ($v !== [] && !array_is_list($v)) {
            $v = [$v];
        }
        return array_values(array_filter($v, 'is_array'));
    }

    private static function maskSubject(string $subject): string
    {
        $masked = preg_replace(array_keys(self::SUBJECT_MASKS), array_values(self::SUBJECT_MASKS), $subject);
        return is_string($masked) ? $masked : '';
    }

    private static function isSample(array $t): bool
    {
        if ((int) ($t['userid'] ?? 0) !== 0) {
            return false;
        }
        $text = strtolower(($t['subject'] ?? '') . ' ' . ($t['name'] ?? '') . ' ' . ($t['email'] ?? ''));
        foreach (TicketTools::SAMPLE_MARKERS as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }
        return false;
    }

    /** Dias de calendário no fuso do servidor (o mesmo em que o WHMCS grava as datas). */
    private static function ageDays(?\DateTimeImmutable $d, \DateTimeImmutable $now): ?int
    {
        if ($d === null) {
            return null;
        }
        $a = new \DateTimeImmutable($d->format('Y-m-d'), $now->getTimezone());
        $b = new \DateTimeImmutable($now->format('Y-m-d'), $now->getTimezone());
        return max(0, (int) $a->diff($b)->format('%r%a'));
    }

    /**
     * Data estrita: o formato tem de fazer ida e volta sem alteração. Isso
     * recusa `2026-02-31`, que o createFromFormat "corrige" para 03-03
     * (getLastErrors() só avisa, e devolve false no PHP 8.2+ sem aviso).
     */
    private static function parse(string $date, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $formats = [10 => '!Y-m-d', 16 => '!Y-m-d H:i', 19 => '!Y-m-d H:i:s'];
        $format = $formats[strlen($date)] ?? null;
        if ($format === null || str_starts_with($date, '0000') || str_contains($date, "\0")) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat($format, $date, $now->getTimezone());
        if ($d === false || $d->format(substr($format, 1)) !== $date) {
            return null;
        }
        return $d;
    }

    private static function isError(array $r): bool
    {
        return ($r['result'] ?? $r['status'] ?? null) === 'error';
    }

    /** @return array{section: string, code: string, message: string} */
    private static function err(string $section, array $r): array
    {
        return ['section' => $section, 'code' => 'upstream_error', 'message' => (string) ($r['message'] ?? 'Falha na leitura')];
    }
}
