<?php

namespace NtMcp\Tests\Tools;

use NtMcp\Tools\DashboardTools;
use NtMcp\Whmcs\LocalApiClient;
use PHPUnit\Framework\TestCase;

class DashboardToolsTest extends TestCase
{
    /** @var list<array{0: string, 1: array}> */
    private array $calls = [];

    private function makeTools(array $responses): DashboardTools
    {
        $api = new LocalApiClient('testadmin');
        $api->setCallable(function (string $cmd, array $params) use ($responses) {
            $this->calls[] = [$cmd, $params];
            $key = $cmd === 'GetTickets' ? $cmd . ':' . $params['status'] : $cmd;
            $r = $responses[$key] ?? ['result' => 'success'];
            return is_callable($r) ? $r($params) : $r;
        });
        $tz = new \DateTimeZone('America/Sao_Paulo');
        return new DashboardTools($api, static fn () => new \DateTimeImmutable('2026-12-16 11:00:00', $tz));
    }

    private function responses(): array
    {
        return [
            'GetOrders' => ['result' => 'success', 'totalresults' => 12, 'orders' => ['order' => [
                ['id' => 2, 'date' => '2026-12-14 08:00:00', 'name' => 'Fulano', 'email' => 'f@x.test', 'amount' => '99.90',
                 'lineitems' => ['lineitem' => [['type' => 'product', 'product' => 'NT VPS KVM', 'amount' => '99.90']]]],
                ['id' => 1, 'date' => '2026-12-04 10:00:00', 'lineitems' => ['lineitem' => ['type' => 'product', 'product' => 'NT-Host Plesk']]],
            ]]],
            'GetTicketCounts' => ['result' => 'success', 'allActive' => 3, 'awaitingReply' => 2, 'flaggedTickets' => 1,
                'filteredDepartments' => [1, 2], 'status' => ['open' => ['count' => 1], 'customerreply' => ['count' => 1], 'inprogress' => ['count' => 1]]],
            'GetSupportDepartments' => ['result' => 'success', 'departments' => ['department' => [['id' => 3, 'name' => 'Suporte Telecom']]]],
            'GetTickets:Open' => ['result' => 'success', 'tickets' => ['ticket' => [
                ['id' => 10, 'tid' => '736396', 'deptid' => 3, 'userid' => 16, 'subject' => 'EMAIL REJEITADO', 'status' => 'Open',
                 'lastreply' => '2026-12-16 09:12:00', 'email' => 'cliente@x.test', 'name' => 'Cliente'],
                ['id' => 11, 'userid' => 0, 'subject' => 'This is a sample ticket', 'status' => 'Open', 'lastreply' => '2026-12-01 00:00:00'],
            ]]],
            'GetTickets:Customer-Reply' => ['result' => 'success', 'tickets' => ['ticket' => [
                ['id' => 12, 'tid' => '614215', 'deptid' => 9, 'userid' => 21, 'subject' => 'Fatura', 'status' => 'Customer-Reply', 'lastreply' => '2026-12-15 10:00:00'],
            ]]],
        ];
    }

    public function test_summary_projects_closed_fields_and_flags_late_orders(): void
    {
        $out = json_decode($this->makeTools($this->responses())->opsSummary(), true);

        $this->assertSame('success', $out['result']);
        $this->assertSame(12, $out['orders']['pending_total']);
        $this->assertSame(1, $out['orders']['late_count']);
        $this->assertSame([1, 2], array_column($out['orders']['items'], 'id'), 'mais antigo primeiro');
        $this->assertSame(['id' => 1, 'product' => 'NT-Host Plesk', 'date' => '2026-12-04 10:00:00', 'age_days' => 12, 'late' => true], $out['orders']['items'][0]);
        $this->assertSame(['id', 'product', 'date', 'age_days', 'late'], array_keys($out['orders']['items'][1]));

        $this->assertSame(3, $out['tickets']['active']);
        $this->assertSame(2, $out['tickets']['awaiting_reply']);
        $this->assertSame(1, $out['tickets']['by_status']['in_progress']);
        $this->assertTrue($out['tickets']['department_scope_limited']);
        $this->assertSame([12, 10], array_column($out['tickets']['awaiting'], 'id'), 'sample oculto, espera mais longa primeiro');
        $this->assertSame('Suporte Telecom', $out['tickets']['awaiting'][1]['department']);
        $this->assertSame('', $out['tickets']['awaiting'][0]['department']);
        $this->assertSame(108, $out['tickets']['awaiting'][1]['age_minutes']);
        $this->assertSame('Ticket #736396 · Suporte Telecom', $out['tickets']['awaiting'][1]['label']);
        $this->assertArrayNotHasKey('subject', $out['tickets']['awaiting'][1], 'assunto é opt-in');
        $this->assertSame(['Open', 'Customer-Reply'], $out['tickets']['awaiting_statuses']);
        $this->assertSame(1, $out['tickets']['samples_excluded']);
        $this->assertFalse($out['tickets']['awaiting_partial']);
        $this->assertSame([], $out['errors']);

        $json = json_encode($out);
        foreach (['Fulano', 'f@x.test', 'cliente@x.test', '99.90', 'EMAIL REJEITADO', 'Fatura'] as $pii) {
            $this->assertStringNotContainsString($pii, $json);
        }
    }

    public function test_only_read_commands_are_called_with_clamped_limits(): void
    {
        $out = json_decode($this->makeTools($this->responses())->opsSummary(orders_limit: 1, tickets_limit: 0), true);

        $this->assertSame(['GetOrders', 'GetTicketCounts', 'GetTickets', 'GetTickets', 'GetSupportDepartments'], array_column($this->calls, 0));
        $this->assertSame(['status' => 'Pending', 'limitnum' => 100, 'limitstart' => 0], $this->calls[0][1]);
        $this->assertSame(['status' => 'Open', 'limitnum' => 100, 'limitstart' => 0], $this->calls[2][1]);
        $this->assertCount(1, $out['tickets']['awaiting'], 'tickets_limit 0 vira 1');
        $this->assertCount(1, $out['orders']['items']);
        $this->assertSame(1, $out['orders']['items'][0]['id'], 'o corte mantém o mais antigo');
    }

    public function test_late_count_covers_every_pending_order_not_only_the_returned_items(): void
    {
        // 150 pendentes, API devolve do mais NOVO para o mais antigo; os 3 mais antigos estão na 2ª página.
        $orders = [];
        for ($i = 150; $i >= 1; $i--) {
            $date = $i <= 3 ? sprintf('2026-11-0%d 10:00:00', $i) : '2026-12-15 10:00:00';
            $orders[] = ['id' => $i, 'date' => $date, 'lineitems' => ['lineitem' => [['product' => 'P' . $i]]]];
        }
        $r = $this->responses();
        $r['GetOrders'] = static fn (array $p) => ['result' => 'success', 'totalresults' => 150,
            'orders' => ['order' => array_slice($orders, $p['limitstart'], $p['limitnum'])]];
        $out = json_decode($this->makeTools($r)->opsSummary(orders_limit: 2), true);

        $this->assertSame(150, $out['orders']['pending_total']);
        $this->assertSame(3, $out['orders']['late_count']);
        $this->assertFalse($out['orders']['late_count_partial']);
        $this->assertSame([1, 2], array_column($out['orders']['items'], 'id'));
        $this->assertSame([0, 100], array_column(array_column(array_filter($this->calls, static fn ($c) => $c[0] === 'GetOrders'), 1), 'limitstart'));
    }

    public function test_late_count_is_flagged_partial_beyond_the_page_cap(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = static fn (array $p) => ['result' => 'success', 'totalresults' => 900,
            'orders' => ['order' => array_map(static fn ($i) => ['id' => $p['limitstart'] + $i + 1, 'date' => '2026-12-15 10:00:00'], range(0, 99))]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame(900, $out['orders']['pending_total']);
        $this->assertTrue($out['orders']['late_count_partial']);
        $this->assertCount(5, array_filter($this->calls, static fn ($c) => $c[0] === 'GetOrders'));
    }

    public function test_subject_masks_pii_and_money_typed_by_the_customer(): void
    {
        $r = $this->responses();
        $r['GetTickets:Open']['tickets']['ticket'][0]['subject'] = 'Cobrança de R$ 1.234,56 para joao.silva@empresa.com.br CPF 123.456.789-09 CNPJ 12.345.678/0001-90 tel (61) 99876-5432 cartão 4111 1111 1111 1111 total 99,90';
        $out = json_decode($this->makeTools($r)->opsSummary(include_subject: true), true);
        $subject = $out['tickets']['awaiting'][1]['subject'];

        foreach (['1.234,56', 'joao.silva', '123.456.789-09', '12.345.678/0001-90', '99876-5432', '4111', '99,90'] as $leak) {
            $this->assertStringNotContainsString($leak, $subject);
        }
        $this->assertSame('Cobrança de [valor] para [e-mail] CPF [CPF] CNPJ [CNPJ] tel [telefone] cartão [número] total [valor]', $subject);
        $this->assertSame('EMAIL REJEITADO', json_decode($this->makeTools($this->responses())->opsSummary(include_subject: true), true)['tickets']['awaiting'][1]['subject'], 'assunto comum intacto');

        $r['GetTickets:Open']['tickets']['ticket'][0]['subject'] = 'Ana Exemplo - 150 reais - 99999-1234 - fixo 3333-4444';
        $this->assertSame('Ana Exemplo - [valor] - [telefone] - fixo [telefone]', json_decode($this->makeTools($r)->opsSummary(include_subject: true), true)['tickets']['awaiting'][1]['subject'],
            'valor por extenso e telefone sem DDD; nome NÃO é mascarável, por isso o assunto é opt-in');
    }

    private function ordersCalls(): int
    {
        return count(array_filter($this->calls, static fn ($c) => $c[0] === 'GetOrders'));
    }

    public function test_downstream_exception_in_departments_keeps_summary_partial(): void
    {
        $r = $this->responses();
        $r['GetSupportDepartments'] = static function (): never {
            throw new \RuntimeException('db gone Ana a@x.test');
        };
        $json = $this->makeTools($r)->opsSummary();
        $out = json_decode($json, true);

        $this->assertSame('partial', $out['result']);
        $this->assertTrue($out['orders']['available']);
        $this->assertTrue($out['tickets']['available']);
        $this->assertTrue($out['tickets']['awaiting_available']);
        $this->assertContains('departments', array_column($out['errors'], 'section'));
        $this->assertStringNotContainsString('db gone', $json);
        $this->assertStringNotContainsString('a@x.test', $json);
    }

    public function test_downstream_exception_in_orders_keeps_tickets(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = static function (): never {
            throw new \RuntimeException('boom');
        };
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertFalse($out['orders']['available']);
        $this->assertTrue($out['tickets']['available']);
        $this->assertSame('partial', $out['result']);
        $this->assertContains('orders', array_column($out['errors'], 'section'));
    }

    public function test_authorization_exception_still_propagates(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = static function (): never {
            throw new \NtMcp\Whmcs\AuthorizationException('negado');
        };
        $this->expectException(\NtMcp\Whmcs\AuthorizationException::class);
        $this->makeTools($r)->opsSummary();
    }

    public function test_departments_error_response_is_reported(): void
    {
        $r = $this->responses();
        $r['GetSupportDepartments'] = ['result' => 'error', 'message' => 'x'];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame('partial', $out['result']);
        $this->assertContains('departments', array_column($out['errors'], 'section'));
        $this->assertSame([12, 10], array_column($out['tickets']['awaiting'], 'id'));
        $this->assertSame('', $out['tickets']['awaiting'][1]['department']);
    }

    public function test_orders_without_totalresults_keep_paginating_and_flag_cap(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = static fn (array $p) => ['result' => 'success',
            'orders' => ['order' => array_map(static fn ($i) => ['id' => $p['limitstart'] + $i + 1, 'date' => '2026-12-15 10:00:00'], range(0, 99))]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame(5, $this->ordersCalls());
        $this->assertSame(500, $out['orders']['pending_total']);
        $this->assertTrue($out['orders']['late_count_partial']);
    }

    public function test_orders_without_totalresults_stop_on_short_page(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = static fn (array $p) => ['result' => 'success',
            'orders' => ['order' => array_map(static fn ($i) => ['id' => $p['limitstart'] + $i + 1, 'date' => '2026-12-15 10:00:00'], range(0, $p['limitstart'] === 0 ? 99 : 49))]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame(2, $this->ordersCalls());
        $this->assertSame(150, $out['orders']['pending_total']);
        $this->assertFalse($out['orders']['late_count_partial']);
    }

    public function test_duplicate_orders_across_pages_are_counted_once(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = static function (array $p) {
            $ids = $p['limitstart'] === 0 ? range(200, 101) : range(101, 2);
            return ['result' => 'success', 'totalresults' => 199,
                'orders' => ['order' => array_map(static fn ($id) => ['id' => $id, 'date' => '2026-11-01 10:00:00'], $ids)]];
        };
        $out = json_decode($this->makeTools($r)->opsSummary(orders_limit: 25), true);

        $this->assertSame(199, $out['orders']['pending_total']);
        $this->assertSame(199, $out['orders']['late_count']);
        $this->assertFalse($out['orders']['late_count_partial']);
        $ids = array_column($out['orders']['items'], 'id');
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_repeated_ticket_pages_flag_queue_partial(): void
    {
        $r = $this->responses();
        $r['GetTickets:Open'] = static fn (array $p) => ['result' => 'success', 'totalresults' => 200,
            'tickets' => ['ticket' => array_map(static fn ($i) => ['id' => 100 + $i, 'userid' => 5, 'lastreply' => '2026-12-16 10:00:00'], range(1, 100))]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertTrue($out['tickets']['awaiting_partial']);
        $this->assertSame(101, $out['tickets']['awaiting_listed_total'], '100 do Open + 1 do Customer-Reply');
    }

    public function test_unknown_order_dates_are_counted_in_late_unknown(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = ['result' => 'success', 'totalresults' => 2, 'orders' => ['order' => [
            ['id' => 1, 'date' => '0000-00-00 00:00:00'],
            ['id' => 2, 'date' => '2026-11-01 10:00:00'],
        ]]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame(1, $out['orders']['late_unknown']);
        $this->assertSame(1, $out['orders']['late_count']);
    }

    public function test_empty_lastreply_falls_back_to_ticket_date(): void
    {
        $r = $this->responses();
        $r['GetTickets:Open']['tickets']['ticket'] = [
            ['id' => 20, 'tid' => 'A', 'userid' => 5, 'lastreply' => '', 'date' => '2026-01-10 10:00:00'],
            ['id' => 21, 'tid' => 'B', 'userid' => 5, 'lastreply' => '2026-12-01 10:00:00'],
        ];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame(20, $out['tickets']['awaiting'][0]['id']);
        $this->assertSame('2026-01-10 10:00:00', $out['tickets']['awaiting'][0]['last_reply']);
    }

    public function test_subject_mask_covers_spaced_documents_and_unicode_email(): void
    {
        $mask = function (string $subject): string {
            $r = $this->responses();
            $r['GetTickets:Open']['tickets']['ticket'][0]['subject'] = $subject;
            return json_decode($this->makeTools($r)->opsSummary(include_subject: true), true)['tickets']['awaiting'][1]['subject'];
        };

        $this->assertStringContainsString('[CPF]', $mask('CPF 123 456 789 09'));
        $this->assertStringContainsString('[CNPJ]', $mask('CNPJ 12 345 678/0001-90'));
        $this->assertSame('[e-mail]', $mask('joao@domínio.com.br'));
    }

    public function test_failed_section_does_not_drop_the_others(): void
    {
        $r = $this->responses();
        $r['GetTicketCounts'] = ['result' => 'error', 'message' => 'boom'];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame('partial', $out['result']);
        $this->assertTrue($out['orders']['available']);
        $this->assertSame(12, $out['orders']['pending_total']);
        $this->assertFalse($out['tickets']['available']);
        $this->assertArrayNotHasKey('active', $out['tickets']);
        $this->assertTrue($out['tickets']['awaiting_available'], 'a fila não depende das contagens');
        $this->assertSame('ticket_counts', $out['errors'][0]['section']);
        $this->assertSame('upstream_error', $out['errors'][0]['code']);
        $this->assertStringContainsString('GetTicketCounts', $out['errors'][0]['message'], 'mensagem já saneada pelo LocalApiClient');

        $r = $this->responses();
        $r['GetOrders'] = ['result' => 'error', 'message' => 'x'];
        $r['GetTickets:Open'] = ['result' => 'error', 'message' => 'y'];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);
        $this->assertSame('partial', $out['result']);
        $this->assertSame(['available' => false], $out['orders']);
        $this->assertTrue($out['tickets']['available']);
        $this->assertFalse($out['tickets']['awaiting_available']);
        $this->assertSame(['orders', 'tickets_awaiting'], array_column($out['errors'], 'section'));

        $r['GetTicketCounts'] = ['result' => 'error', 'message' => 'z'];
        $this->assertSame('error', json_decode($this->makeTools($r)->opsSummary(), true)['result'], 'tudo falhou');
    }

    public function test_queue_alone_keeps_summary_partial(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = $r['GetTicketCounts'] = ['result' => 'error', 'message' => 'unavailable'];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame('partial', $out['result']);
        $this->assertFalse($out['orders']['available']);
        $this->assertFalse($out['tickets']['available']);
        $this->assertTrue($out['tickets']['awaiting_available']);
        $this->assertSame([12, 10], array_column($out['tickets']['awaiting'], 'id'));
        $this->assertSame(['orders', 'ticket_counts'], array_column($out['errors'], 'section'));
    }

    public function test_queue_counts_unique_non_sample_tickets_before_display_limit(): void
    {
        $r = $this->responses();
        $duplicate = $r['GetTickets:Open']['tickets']['ticket'][0];
        $duplicate['status'] = 'Customer-Reply';
        $r['GetTickets:Customer-Reply']['tickets']['ticket'][] = $duplicate;
        $out = json_decode($this->makeTools($r)->opsSummary(tickets_limit: 1), true);

        $this->assertSame(2, $out['tickets']['awaiting_listed_total']);
        $this->assertSame(1, $out['tickets']['samples_excluded']);
        $this->assertSame([12], array_column($out['tickets']['awaiting'], 'id'));
        $this->assertFalse($out['tickets']['awaiting_partial']);
    }

    public function test_awaiting_queue_is_sorted_globally_across_pages(): void
    {
        // 250 Open, API do mais NOVO ao mais antigo: os 2 que esperam há mais tempo estão na 3ª página.
        $open = [];
        for ($i = 250; $i >= 1; $i--) {
            $open[] = ['id' => 1000 + $i, 'tid' => (string) $i, 'userid' => 5, 'status' => 'Open',
                'lastreply' => $i <= 2 ? sprintf('2026-11-0%d 08:00:00', $i) : '2026-12-16 10:00:00'];
        }
        $r = $this->responses();
        $r['GetTickets:Open'] = static fn (array $p) => ['result' => 'success', 'totalresults' => 250,
            'tickets' => ['ticket' => array_slice($open, $p['limitstart'], $p['limitnum'])]];
        $r['GetTickets:Customer-Reply'] = static fn (array $p) => ['result' => 'success', 'totalresults' => 400,
            'tickets' => ['ticket' => array_map(static fn ($k) => ['id' => 5000 + $p['limitstart'] + $k, 'userid' => 5, 'lastreply' => '2026-12-16 10:30:00'], range(0, 99))]];
        $out = json_decode($this->makeTools($r)->opsSummary(tickets_limit: 3), true);

        $this->assertSame(['1', '2'], array_slice(array_column($out['tickets']['awaiting'], 'tid'), 0, 2));
        $this->assertSame(550, $out['tickets']['awaiting_listed_total']);
        $this->assertTrue($out['tickets']['awaiting_partial'], 'Customer-Reply passou do teto de 300');
        $this->assertCount(6, array_filter($this->calls, static fn ($c) => $c[0] === 'GetTickets'), '3 páginas de Open + 3 (teto) de Customer-Reply');
    }

    public function test_invalid_dates_become_null_instead_of_rolling_over(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = ['result' => 'success', 'totalresults' => 3, 'orders' => ['order' => [
            ['id' => 7, 'date' => '2026-02-31 10:00:00'],
            ['id' => 8, 'date' => '0000-00-00 00:00:00'],
            ['id' => 9, 'date' => '2026-12-01'],
        ]]];
        $r['GetTickets:Open']['tickets']['ticket'][0]['lastreply'] = '2026-13-01 00:00:00';
        $out = json_decode($this->makeTools($r)->opsSummary(), true);
        $byId = array_column($out['orders']['items'], null, 'id');

        $this->assertNull($byId[7]['date']);
        $this->assertNull($byId[7]['age_days']);
        $this->assertFalse($byId[7]['late']);
        $this->assertNull($byId[8]['date']);
        $this->assertSame(15, $byId[9]['age_days']);
        $this->assertSame(9, $out['orders']['items'][0]['id'], 'data válida antes das inválidas');
        $ticket = array_column($out['tickets']['awaiting'], null, 'id')[10];
        $this->assertNull($ticket['last_reply']);
        $this->assertNull($ticket['age_minutes']);
        $this->assertSame(10, end($out['tickets']['awaiting'])['id'], 'data inválida vai para o fim da fila');
    }

    public function test_empty_collections_yield_empty_lists(): void
    {
        $out = json_decode($this->makeTools(['GetOrders' => ['result' => 'success', 'totalresults' => 0, 'orders' => []]])->opsSummary(), true);

        $this->assertSame(0, $out['orders']['pending_total']);
        $this->assertSame([], $out['orders']['items']);
        $this->assertSame([], $out['tickets']['awaiting']);
    }

    private function ids(int $from, int $to, array $extra = []): array
    {
        $rows = [];
        for ($i = $from; $i <= $to; $i++) {
            $rows[] = ['id' => $i, 'tid' => (string) $i, 'userid' => 5, 'subject' => 's', 'lastreply' => '2026-12-01 10:00:00', 'date' => '2026-12-01 10:00:00'] + $extra;
        }
        return $rows;
    }

    public function test_orders_page_without_new_ids_stops_and_flags_partial(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = static fn (array $p): array => ['result' => 'success', 'orders' => ['order' => match ($p['limitstart']) {
            0, 100 => array_map(static fn (int $i): array => ['id' => $i, 'date' => '2026-12-01 10:00:00'], range(1, 100)),
            default => [],
        }]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertCount(2, array_filter($this->calls, static fn (array $c): bool => $c[0] === 'GetOrders'));
        $this->assertSame(100, $out['orders']['pending_total']);
        $this->assertTrue($out['orders']['late_count_partial']);
    }

    public function test_ticket_page_without_new_ids_flags_queue_partial(): void
    {
        $r = $this->responses();
        $r['GetTickets:Open'] = fn (array $p): array => ['result' => 'success', 'tickets' => ['ticket' => $p['limitstart'] < 200 ? $this->ids(1, 100) : []]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertTrue($out['tickets']['awaiting_partial']);
        $this->assertCount(2, array_filter($this->calls, static fn (array $c): bool => $c[0] === 'GetTickets' && $c[1]['status'] === 'Open'));
    }

    public function test_nul_byte_date_does_not_break_summary(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = ['result' => 'success', 'totalresults' => 1, 'orders' => ['order' => [['id' => 5, 'date' => "2026-12-1\0"]]]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame('success', $out['result']);
        $this->assertNull($out['orders']['items'][0]['date']);
        $this->assertSame(1, $out['orders']['late_unknown']);
    }

    public function test_upstream_at_field_cannot_override_internal(): void
    {
        $r = $this->responses();
        $r['GetTickets:Open']['tickets']['ticket'][0]['_at'] = 'abc';
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame('success', $out['result']);
        $this->assertSame('2026-12-16 09:12:00', array_column($out['tickets']['awaiting'], null, 'id')[10]['last_reply']);
    }

    public function test_ticket_read_again_with_new_status_keeps_latest_read(): void
    {
        $r = $this->responses();
        $r['GetTickets:Open'] = ['result' => 'success', 'tickets' => ['ticket' => [
            ['id' => 1, 'tid' => '1', 'userid' => 5, 'status' => 'Open', 'lastreply' => '2026-01-01 10:00:00'],
        ]]];
        $r['GetTickets:Customer-Reply'] = ['result' => 'success', 'tickets' => ['ticket' => [
            ['id' => 1, 'tid' => '1', 'userid' => 5, 'status' => 'Customer-Reply', 'lastreply' => '2026-12-15 10:00:00'],
            ['id' => 2, 'tid' => '2', 'userid' => 5, 'status' => 'Customer-Reply', 'lastreply' => '2026-11-01 10:00:00'],
        ]]];

        $one = json_decode($this->makeTools($r)->opsSummary(tickets_limit: 1), true);
        $this->assertSame(2, $one['tickets']['awaiting'][0]['id']);

        $all = json_decode($this->makeTools($r)->opsSummary(tickets_limit: 25), true);
        $this->assertSame([2, 1], array_column($all['tickets']['awaiting'], 'id'));
        $this->assertSame('Customer-Reply', $all['tickets']['awaiting'][1]['status']);
        $this->assertSame(2, $all['tickets']['awaiting_listed_total']);
    }

    public function test_downstream_exception_on_second_ticket_page_drops_only_queue(): void
    {
        $r = $this->responses();
        $r['GetTickets:Open'] = fn (array $p): array => $p['limitstart'] === 0
            ? ['result' => 'success', 'totalresults' => 150, 'tickets' => ['ticket' => $this->ids(1, 100)]]
            : throw new \RuntimeException('x');
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertFalse($out['tickets']['awaiting_available']);
        $this->assertTrue($out['tickets']['available']);
        $this->assertTrue($out['orders']['available']);
        $this->assertSame('partial', $out['result']);
        $this->assertContains('tickets_awaiting', array_column($out['errors'], 'section'));
    }

    public function test_downstream_exception_in_ticket_counts_keeps_queue(): void
    {
        $r = $this->responses();
        $r['GetTicketCounts'] = static fn (array $p): array => throw new \RuntimeException('x');
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertFalse($out['tickets']['available']);
        $this->assertTrue($out['tickets']['awaiting_available']);
        $this->assertSame('partial', $out['result']);
        $this->assertContains('ticket_counts', array_column($out['errors'], 'section'));
    }

    /** Chave nova exige atualizar este teste de propósito (evita vazar campo sensível sem decisão). */
    public function test_output_matches_the_exact_contract_keys(): void
    {
        $out = json_decode($this->makeTools($this->responses())->opsSummary(include_subject: false), true);
        $keys = static fn (array $a): array => array_keys($a);
        $queueRow = ['id', 'tid', 'label', 'status', 'priority', 'department', 'last_reply', 'age_minutes'];

        $this->assertEqualsCanonicalizing(['result', 'generated_at', 'orders', 'tickets', 'errors'], $keys($out));
        $this->assertEqualsCanonicalizing(['available', 'pending_total', 'late_days', 'late_count', 'late_unknown', 'late_count_partial', 'items'], $keys($out['orders']));
        $this->assertEqualsCanonicalizing(['id', 'product', 'date', 'age_days', 'late'], $keys($out['orders']['items'][0]));
        $this->assertEqualsCanonicalizing(['available', 'active', 'awaiting_reply', 'flagged', 'by_status', 'department_scope_limited', 'awaiting_available', 'awaiting_statuses', 'awaiting_listed_total', 'samples_excluded', 'awaiting_partial', 'awaiting'], $keys($out['tickets']));
        $this->assertEqualsCanonicalizing(['open', 'customer_reply', 'in_progress', 'answered', 'on_hold'], $keys($out['tickets']['by_status']));
        $this->assertEqualsCanonicalizing($queueRow, $keys($out['tickets']['awaiting'][0]));

        $with = json_decode($this->makeTools($this->responses())->opsSummary(include_subject: true), true);
        $this->assertEqualsCanonicalizing([...$queueRow, 'subject'], $keys($with['tickets']['awaiting'][0]));
    }

    public function test_sample_reclassified_between_reads_follows_latest_read(): void
    {
        $real = ['id' => 5, 'tid' => '5', 'userid' => 16, 'subject' => 'Problema real', 'lastreply' => '2026-12-16 09:00:00'];
        $sample = ['id' => 5, 'userid' => 0, 'subject' => 'This is a sample ticket', 'lastreply' => '2026-12-16 09:00:00'];
        $empty = ['result' => 'success', 'tickets' => ['ticket' => []]];

        $r = $this->responses();
        $r['GetTickets:Open'] = ['result' => 'success', 'tickets' => ['ticket' => [$real]]];
        $r['GetTickets:Customer-Reply'] = ['result' => 'success', 'tickets' => ['ticket' => [$sample]]];
        $t = json_decode($this->makeTools($r)->opsSummary(), true)['tickets'];
        $this->assertSame([], array_column($t['awaiting'], 'id'));
        $this->assertSame(1, $t['samples_excluded']);
        $this->assertSame(0, $t['awaiting_listed_total']);

        $r['GetTickets:Open'] = ['result' => 'success', 'tickets' => ['ticket' => [$sample]]];
        $r['GetTickets:Customer-Reply'] = ['result' => 'success', 'tickets' => ['ticket' => [$real]]];
        $t = json_decode($this->makeTools($r)->opsSummary(), true)['tickets'];
        $this->assertSame([5], array_column($t['awaiting'], 'id'));
        $this->assertSame(0, $t['samples_excluded']);
        $this->assertSame(1, $t['awaiting_listed_total']);
    }

    public function test_overlapping_pages_without_total_flag_partial(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = static fn (array $p): array => ['result' => 'success', 'orders' => ['order' => array_map(
            static fn (int $i): array => ['id' => $i, 'date' => '2026-12-15 10:00:00'],
            match ($p['limitstart']) { 0 => range(1, 100), 100 => range(2, 101), default => [] },
        )]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);
        $this->assertSame(101, $out['orders']['pending_total']);
        $this->assertTrue($out['orders']['late_count_partial']);

        $r = $this->responses();
        $r['GetTickets:Open'] = fn (array $p): array => ['result' => 'success', 'tickets' => ['ticket' => match ($p['limitstart']) {
            0 => $this->ids(1, 100), 100 => $this->ids(2, 101), default => [],
        }]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);
        $this->assertTrue($out['tickets']['awaiting_partial']);
    }

    public function test_line_item_without_known_type_uses_generic_label(): void
    {
        $label = function (array $line): array {
            $r = $this->responses();
            $r['GetOrders'] = ['result' => 'success', 'totalresults' => 1, 'orders' => ['order' => [['id' => 5, 'date' => '2026-12-01 10:00:00', 'lineitems' => ['lineitem' => [$line]]]]]];
            $json = $this->makeTools($r)->opsSummary();
            return [json_decode($json, true)['orders']['items'][0]['product'], $json];
        };

        $this->assertSame('Backup Extra', $label(['type' => 'addon', 'product' => 'Backup Extra'])[0]);
        [$product, $json] = $label(['product' => 'joao.com.br']);
        $this->assertSame('Pedido', $product);
        $this->assertStringNotContainsString('joao', $json);
        $this->assertSame('Upgrade', $label(['type' => 'upgrade', 'product' => 'x.com.br', 'producttype' => 'Upgrade'])[0]);
    }

    public function test_domain_line_item_does_not_expose_domain_name(): void
    {
        $line = ['type' => 'domain', 'product' => 'joaosilva.com.br', 'producttype' => 'Domain Registration'];
        $r = $this->responses();
        $r['GetOrders'] = ['result' => 'success', 'totalresults' => 1, 'orders' => ['order' => [['id' => 5, 'date' => '2026-12-01 10:00:00', 'lineitems' => ['lineitem' => [$line]]]]]];
        $json = $this->makeTools($r)->opsSummary();
        $this->assertSame('Domain Registration', json_decode($json, true)['orders']['items'][0]['product']);
        $this->assertStringNotContainsString('joaosilva', $json);

        unset($line['producttype']);
        $r['GetOrders']['orders']['order'][0]['lineitems']['lineitem'] = [$line];
        $json = $this->makeTools($r)->opsSummary();
        $this->assertSame('Domínio', json_decode($json, true)['orders']['items'][0]['product']);
        $this->assertStringNotContainsString('joaosilva', $json);
    }

    public function test_rows_without_valid_id_flag_partial(): void
    {
        $r = $this->responses();
        $r['GetOrders'] = ['result' => 'success', 'orders' => ['order' => [
            ['id' => 1, 'date' => '2026-12-15 10:00:00'],
            ['date' => '2026-12-15 10:00:00'],
        ]]];
        $r['GetTickets:Open'] = ['result' => 'success', 'tickets' => ['ticket' => [
            ['id' => 7, 'userid' => 5, 'lastreply' => '2026-12-16 10:00:00'],
            ['id' => 0, 'userid' => 5, 'lastreply' => '2026-12-16 10:00:00'],
        ]]];
        $r['GetTickets:Customer-Reply'] = ['result' => 'success', 'tickets' => ['ticket' => []]];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame(1, $out['orders']['pending_total']);
        $this->assertTrue($out['orders']['late_count_partial']);
        $this->assertSame(1, $out['tickets']['awaiting_listed_total']);
        $this->assertTrue($out['tickets']['awaiting_partial']);
    }
}
