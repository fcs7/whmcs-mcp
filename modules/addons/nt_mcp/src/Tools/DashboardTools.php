<?php
// src/Tools/DashboardTools.php
namespace NtMcp\Tools;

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
 * pagamento. Só ids, nome do produto, assunto/status do ticket, datas e
 * contagens. Todos os comandos chamados são classe READ no LocalApiClient.
 */
class DashboardTools
{
    private const AWAITING_STATUSES = ['Open', 'Customer-Reply'];

    /** Página de GetOrders e teto de páginas: até 500 pendentes entram na contagem de atraso. */
    private const ORDERS_PAGE = 100;
    private const ORDERS_MAX_PAGES = 5;

    /**
     * Assunto é texto livre do cliente: pode trazer e-mail, CPF/CNPJ, telefone,
     * valor ou número de cartão. Mascarado antes de sair (ordem importa: cartão
     * e documento antes de telefone, que é mais genérico).
     */
    private const SUBJECT_MASKS = [
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/u' => '[e-mail]',
        '/\b\d(?:[ .-]?\d){12,18}\b/u' => '[número]',
        '/\b\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}\b/u' => '[CNPJ]',
        '/\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b/u' => '[CPF]',
        '/(?:R\$|US\$|\$|€)\s?\d[\d.,]*/u' => '[valor]',
        '/\b\d[\d.]*,\d{2}\b/u' => '[valor]',
        '/(?:\+?55\s?)?\(?\d{2}\)?\s?9?\d{4}[\s-]?\d{4}\b/u' => '[telefone]',
    ];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    public function __construct(private readonly LocalApiClient $api, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    #[McpTool(
        name: 'whmcs_ops_summary',
        description: 'Resumo de operação para painéis somente leitura, numa única chamada: pedidos pendentes (total, contagem de atrasados sobre todos os pendentes até 500, os mais antigos com produto e idade em dias), tickets (ativos, aguardando resposta, contagem por status) e tickets aguardando resposta (assunto com e-mail, documento, telefone e valores mascarados; número, departamento, idade). Sem identidade de cliente e sem valores financeiros.',
        annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
    )]
    public function opsSummary(
        #[Schema(minimum: 1, maximum: 25)] int $orders_limit = 10,
        #[Schema(minimum: 1, maximum: 25)] int $tickets_limit = 10,
        #[Schema(minimum: 1, maximum: 90)] int $late_days = 7,
    ): string {
        $ordersLimit = max(1, min(25, $orders_limit));
        $ticketsLimit = max(1, min(25, $tickets_limit));
        $lateDays = max(1, min(90, $late_days));
        $now = ($this->now)();

        // Todas as páginas de pendentes (até o teto): a ordem de GetOrders não é
        // garantida e o atraso tem de ser contado sobre o conjunto, não sobre a amostra.
        $allOrders = [];
        $pendingTotal = 0;
        for ($page = 0; $page < self::ORDERS_MAX_PAGES; $page++) {
            $resp = $this->api->call('GetOrders', ['status' => 'Pending', 'limitnum' => self::ORDERS_PAGE, 'limitstart' => $page * self::ORDERS_PAGE]);
            if (self::isError($resp)) {
                return self::error('orders', $resp);
            }
            $pendingTotal = max($pendingTotal, (int) ($resp['totalresults'] ?? 0));
            $rows = self::rows($resp, 'orders', 'order');
            array_push($allOrders, ...$rows);
            if (count($rows) < self::ORDERS_PAGE || count($allOrders) >= $pendingTotal) {
                break;
            }
        }
        $counts = $this->api->call('GetTicketCounts', ['includeCountsByStatus' => true]);
        if (self::isError($counts)) {
            return self::error('ticket_counts', $counts);
        }
        $departments = $this->departmentNames();

        $tickets = [];
        $seen = [];
        foreach (self::AWAITING_STATUSES as $status) {
            $resp = $this->api->call('GetTickets', ['status' => $status, 'limitnum' => $ticketsLimit]);
            if (self::isError($resp)) {
                return self::error('tickets', $resp);
            }
            foreach (self::rows($resp, 'tickets', 'ticket') as $t) {
                $id = (int) ($t['id'] ?? 0);
                if ($id <= 0 || isset($seen[$id]) || self::isSample($t)) {
                    continue;
                }
                $seen[$id] = true;
                $tickets[] = $t;
            }
        }
        // Quem espera há mais tempo primeiro.
        usort($tickets, static fn (array $a, array $b): int => strcmp((string) ($a['lastreply'] ?? $a['date'] ?? ''), (string) ($b['lastreply'] ?? $b['date'] ?? '')));
        $tickets = array_slice($tickets, 0, $ticketsLimit);

        $orderItems = [];
        foreach ($allOrders as $o) {
            $line = self::rows($o, 'lineitems', 'lineitem')[0] ?? [];
            $age = self::ageDays((string) ($o['date'] ?? ''), $now);
            $orderItems[] = [
                'id' => (int) ($o['id'] ?? 0),
                'product' => (string) ($line['product'] ?? '') !== '' ? (string) $line['product'] : 'Pedido',
                'date' => (string) ($o['date'] ?? ''),
                'age_days' => $age,
                'late' => $age !== null && $age > $lateDays,
            ];
        }
        usort($orderItems, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        $lateCount = count(array_filter($orderItems, static fn (array $o): bool => $o['late']));
        $pendingTotal = max($pendingTotal, count($orderItems));

        $status = is_array($counts['status'] ?? null) ? $counts['status'] : [];
        $n = static fn (string $k): int => (int) ($status[$k]['count'] ?? 0);

        return ToolJson::encodeCompact([
            'result' => 'success',
            'generated_at' => $now->format(\DateTimeInterface::ATOM),
            'orders' => [
                'pending_total' => $pendingTotal,
                'late_days' => $lateDays,
                'late_count' => $lateCount,
                // true se havia mais pendentes que o teto lido: late_count é então um mínimo.
                'late_count_partial' => count($orderItems) < $pendingTotal,
                'items' => array_slice($orderItems, 0, $ordersLimit),
            ],
            'tickets' => [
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
                'awaiting' => array_map(static fn (array $t): array => [
                    'id' => (int) $t['id'],
                    'tid' => (string) ($t['tid'] ?? ''),
                    'subject' => self::maskSubject((string) ($t['subject'] ?? '')),
                    'status' => (string) ($t['status'] ?? ''),
                    'priority' => (string) ($t['priority'] ?? ''),
                    'department' => $departments[(int) ($t['deptid'] ?? 0)] ?? '',
                    'last_reply' => (string) ($t['lastreply'] ?? $t['date'] ?? ''),
                    'age_minutes' => self::ageMinutes((string) ($t['lastreply'] ?? $t['date'] ?? ''), $now),
                ], $tickets),
            ],
        ]);
    }

    /** @return array<int, string> Departamentos são opcionais: falha aqui não derruba o resumo. */
    private function departmentNames(): array
    {
        $resp = $this->api->call('GetSupportDepartments', []);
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
    private static function ageDays(string $date, \DateTimeImmutable $now): ?int
    {
        $d = self::parse($date, $now);
        if ($d === null) {
            return null;
        }
        $a = new \DateTimeImmutable($d->format('Y-m-d'), $now->getTimezone());
        $b = new \DateTimeImmutable($now->format('Y-m-d'), $now->getTimezone());
        return max(0, (int) $a->diff($b)->format('%r%a'));
    }

    private static function ageMinutes(string $date, \DateTimeImmutable $now): ?int
    {
        $d = self::parse($date, $now);
        return $d === null ? null : max(0, intdiv($now->getTimestamp() - $d->getTimestamp(), 60));
    }

    private static function parse(string $date, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $date) || str_starts_with($date, '0000')) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat(strlen($date) === 10 ? '!Y-m-d' : (strlen($date) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s'), $date, $now->getTimezone());
        return $d === false ? null : $d;
    }

    private static function isError(array $r): bool
    {
        return ($r['result'] ?? $r['status'] ?? null) === 'error';
    }

    private static function error(string $section, array $r): string
    {
        return ToolJson::encodeCompact([
            'result' => 'error',
            'section' => $section,
            'message' => (string) ($r['message'] ?? 'Falha na leitura'),
        ]);
    }
}
