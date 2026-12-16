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
            return $responses[$key] ?? ['result' => 'success'];
        });
        $tz = new \DateTimeZone('America/Sao_Paulo');
        return new DashboardTools($api, static fn () => new \DateTimeImmutable('2026-12-16 11:00:00', $tz));
    }

    private function responses(): array
    {
        return [
            'GetOrders' => ['result' => 'success', 'totalresults' => 12, 'orders' => ['order' => [
                ['id' => 2, 'date' => '2026-12-14 08:00:00', 'name' => 'Fulano', 'email' => 'f@x.test', 'amount' => '99.90',
                 'lineitems' => ['lineitem' => [['product' => 'NT VPS KVM', 'amount' => '99.90']]]],
                ['id' => 1, 'date' => '2026-12-04 10:00:00', 'lineitems' => ['lineitem' => ['product' => 'NT-Host Plesk']]],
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

        $json = json_encode($out);
        foreach (['Fulano', 'f@x.test', 'cliente@x.test', '99.90'] as $pii) {
            $this->assertStringNotContainsString($pii, $json);
        }
    }

    public function test_only_read_commands_are_called_with_clamped_limits(): void
    {
        $this->makeTools($this->responses())->opsSummary(orders_limit: 500, tickets_limit: 0);

        $this->assertSame(['GetOrders', 'GetTicketCounts', 'GetSupportDepartments', 'GetTickets', 'GetTickets'], array_column($this->calls, 0));
        $this->assertSame(25, $this->calls[0][1]['limitnum']);
        $this->assertSame(1, $this->calls[3][1]['limitnum']);
    }

    public function test_error_envelope_names_the_section(): void
    {
        $r = $this->responses();
        $r['GetTicketCounts'] = ['result' => 'error', 'message' => 'boom'];
        $out = json_decode($this->makeTools($r)->opsSummary(), true);

        $this->assertSame('error', $out['result']);
        $this->assertSame('ticket_counts', $out['section']);
        $this->assertStringContainsString('GetTicketCounts', $out['message'], 'mensagem já saneada pelo LocalApiClient');
    }

    public function test_empty_collections_yield_empty_lists(): void
    {
        $out = json_decode($this->makeTools(['GetOrders' => ['result' => 'success', 'totalresults' => 0, 'orders' => []]])->opsSummary(), true);

        $this->assertSame(0, $out['orders']['pending_total']);
        $this->assertSame([], $out['orders']['items']);
        $this->assertSame([], $out['tickets']['awaiting']);
    }
}
