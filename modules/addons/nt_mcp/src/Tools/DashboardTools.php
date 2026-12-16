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

    /** Página de GetTickets e teto por status: até 300 tickets de cada status entram na ordenação. */
    private const TICKETS_PAGE = 100;
    private const TICKETS_MAX_PAGES = 3;

    /**
     * Assunto é texto livre do cliente e só sai com include_subject=true.
     * Mesmo assim passa por esta máscara (ordem importa: cartão e documento
     * antes de telefone, que é mais genérico). Nome de pessoa NÃO é
     * mascarável por regex — por isso o assunto é opt-in, não o padrão.
     */
    private const SUBJECT_MASKS = [
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/u' => '[e-mail]',
        '/\b\d(?:[ .-]?\d){12,18}\b/u' => '[número]',
        '/\b\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}\b/u' => '[CNPJ]',
        '/\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b/u' => '[CPF]',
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
        description: 'Resumo de operação para painéis somente leitura, numa única chamada. Pedidos pendentes: total, atrasados contados sobre todos os pendentes (até 500), os mais antigos com produto e idade. Tickets: contagens do GetTicketCounts (ativos, aguardando resposta, por status) e a fila Open + Customer-Reply ordenada por espera sobre até 300 de cada status, com número, status, prioridade, departamento e idade. Sem identidade de cliente e sem valores. O assunto (texto livre do cliente) só sai com include_subject=true, mascarado para e-mail, documento, telefone e valores, mas nomes de pessoas NÃO são mascarados. Cada seção traz available; falha de uma não derruba a outra (result=partial).',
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

        $up = (int) $orders['available'] + (int) $tickets['available'];
        return ToolJson::encodeCompact([
            'result' => $errors === [] ? 'success' : ($up > 0 ? 'partial' : 'error'),
            'generated_at' => $now->format(\DateTimeInterface::ATOM),
            'orders' => $orders,
            'tickets' => $tickets,
            'errors' => $errors,
        ]);
    }

    /** @param list<array{section: string, code: string, message: string}> $errors */
    private function ordersSection(int $limit, int $lateDays, \DateTimeImmutable $now, array &$errors): array
    {
        // Todas as páginas de pendentes (até o teto): a ordem de GetOrders não é
        // garantida e o atraso tem de ser contado sobre o conjunto, não sobre a amostra.
        $all = [];
        $total = 0;
        for ($page = 0; $page < self::ORDERS_MAX_PAGES; $page++) {
            $resp = $this->api->call('GetOrders', ['status' => 'Pending', 'limitnum' => self::ORDERS_PAGE, 'limitstart' => $page * self::ORDERS_PAGE]);
            if (self::isError($resp)) {
                $errors[] = self::err('orders', $resp);
                return ['available' => false];
            }
            $total = max($total, (int) ($resp['totalresults'] ?? 0));
            $rows = self::rows($resp, 'orders', 'order');
            array_push($all, ...$rows);
            if (count($rows) < self::ORDERS_PAGE || count($all) >= $total) {
                break;
            }
        }

        $items = [];
        foreach ($all as $o) {
            $line = self::rows($o, 'lineitems', 'lineitem')[0] ?? [];
            $date = self::parse((string) ($o['date'] ?? ''), $now);
            $age = self::ageDays($date, $now);
            $items[] = [
                'id' => (int) ($o['id'] ?? 0),
                'product' => (string) ($line['product'] ?? '') !== '' ? (string) $line['product'] : 'Pedido',
                'date' => $date?->format('Y-m-d H:i:s'),
                'age_days' => $age,
                'late' => $age !== null && $age > $lateDays,
            ];
        }
        // Mais antigo primeiro; data inválida/ausente vai para o fim.
        usort($items, static fn (array $a, array $b): int => [$a['date'] === null, $a['date']] <=> [$b['date'] === null, $b['date']]);
        $total = max($total, count($items));

        return [
            'available' => true,
            'pending_total' => $total,
            'late_days' => $lateDays,
            'late_count' => count(array_filter($items, static fn (array $o): bool => $o['late'])),
            // true se havia mais pendentes que o teto lido: late_count é então um mínimo.
            'late_count_partial' => count($items) < $total,
            'items' => array_slice($items, 0, $limit),
        ];
    }

    /** @param list<array{section: string, code: string, message: string}> $errors */
    private function ticketsSection(int $limit, bool $withSubject, \DateTimeImmutable $now, array &$errors): array
    {
        $counts = $this->api->call('GetTicketCounts', ['includeCountsByStatus' => true]);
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
        $seen = [];
        $listed = 0;
        $samples = 0;
        $partial = false;
        foreach (self::AWAITING_STATUSES as $st) {
            $got = 0;
            $total = 0;
            for ($page = 0; $page < self::TICKETS_MAX_PAGES; $page++) {
                $resp = $this->api->call('GetTickets', ['status' => $st, 'limitnum' => self::TICKETS_PAGE, 'limitstart' => $page * self::TICKETS_PAGE]);
                if (self::isError($resp)) {
                    $errors[] = self::err('tickets_awaiting', $resp);
                    return $out + ['awaiting_available' => false];
                }
                $total = max($total, (int) ($resp['totalresults'] ?? 0));
                $rows = self::rows($resp, 'tickets', 'ticket');
                $got += count($rows);
                foreach ($rows as $t) {
                    $id = (int) ($t['id'] ?? 0);
                    if ($id <= 0 || isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    if (self::isSample($t)) {
                        $samples++;
                        continue;
                    }
                    $tickets[] = $t + ['_at' => self::parse((string) ($t['lastreply'] ?? $t['date'] ?? ''), $now)];
                }
                if (count($rows) < self::TICKETS_PAGE || $got >= $total) {
                    break;
                }
            }
            $total = max($total, $got);
            $listed += $total;
            $partial = $partial || $got < $total;
        }
        // Quem espera há mais tempo primeiro; data inválida vai para o fim.
        usort($tickets, static fn (array $a, array $b): int => [$a['_at'] === null, $a['_at']] <=> [$b['_at'] === null, $b['_at']]);
        $departments = $this->departmentNames();

        return $out + [
            'awaiting_available' => true,
            // Fila = status Open + Customer-Reply, sem os tickets de exemplo do WHMCS.
            // Pode diferir de awaiting_reply (GetTicketCounts), que segue a config de status do WHMCS.
            'awaiting_statuses' => self::AWAITING_STATUSES,
            'awaiting_listed_total' => max(0, $listed - $samples),
            'samples_excluded' => $samples,
            // true se algum status passou do teto lido: a fila pode não ter os mais antigos.
            'awaiting_partial' => $partial,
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
        if ($format === null || str_starts_with($date, '0000')) {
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
