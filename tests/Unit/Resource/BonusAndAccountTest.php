<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Resource;

use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Tests\GoldenCases;
use PHPUnit\Framework\TestCase;

final class BonusAndAccountTest extends TestCase
{
    use AhAssertions;

    public function test_bonus_periods_and_sections_keep_group_offers_separate_from_products(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->transport->on('/mobile-services/bonuspage/v3/metadata', new Response(200, GoldenCases::fixture('bonus.json')));
        $fake->respond('/mobile-services/bonuspage/v2/section', ['bonusGroups' => [['title' => 'Groente', 'id' => 77]]]);
        $bonus = $fake->client()->bonus();

        $this->assertSame('2026-09-14', $bonus->periods()[0]['bonusStartDate']);
        $this->assertSame(77, $bonus->section('Groente', '2026-09-14')['bonusGroups'][0]['id']);
        $this->assertStringEndsWith('/section?application=AHWEBSHOP&date=2026-09-14&promotionType=NATIONAL&category=Groente', $fake->transport->requests()[1]->url);
    }

    public function test_the_default_section_date_is_today_in_amsterdam(): void
    {
        $fake = new FakeAlbertHeijn(gmmktime(23, 30, 0, 1, 15, 2027));
        $fake->respond('/mobile-services/bonuspage/v2/section', ['bonusGroups' => []]);
        $fake->respond('/mobile-services/bonuspage/v2/section', ['bonusGroups' => []]);

        $fake->client()->bonus()->section('Groente');
        $fake->clock->setNow(gmmktime(22, 30, 0, 1, 15, 2027));
        $fake->client()->bonus()->section('Groente');

        $this->assertStringContainsString('date=2027-01-16', $fake->transport->requests()[0]->url);
        $this->assertStringContainsString('date=2027-01-15', $fake->transport->requests()[1]->url);
    }

    public function test_bonus_validation_happens_before_any_request_and_malformed_periods_are_rejected(): void
    {
        $fake = new FakeAlbertHeijn;
        $bonus = $fake->client()->bonus();

        foreach ([['', '2026-09-14'], ['  ', '2026-09-14'], [str_repeat('a', 201), '2026-09-14'], ['Groente', '2026-02-30'], ['Groente', '14-09-2026'], ['Groente', '2026-9-4'], ['Groente', 'tomorrow']] as [$category, $date]) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $bonus->section($category, $date));
        }

        $this->assertSame([], $fake->transport->requests());

        $fake->respond('/mobile-services/bonuspage/v3/metadata', ['periods' => 'x']);
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $bonus->periods());
    }

    public function test_receipts_preserve_upstream_amounts_and_use_the_selected_profile(): void
    {
        $fake = (new FakeAlbertHeijn)->connect('personal', 'selected-account');
        $fake->graphql(['posReceiptsPage' => ['posReceipts' => [['id' => 'receipt-1', 'totalAmount' => ['amount' => 12.34]]]]]);

        $receipts = $fake->client('personal')->account()->receipts(10, 5);

        $this->assertSame(12.34, $receipts[0]['totalAmount']['amount']);
        $request = $fake->transport->requests()[0];
        $this->assertSame('Bearer selected-account', $request->header('Authorization'));
        $this->assertSame(['offset' => 10, 'limit' => 5], FakeTransport::body($request)['variables']);
    }

    public function test_receipt_profile_and_active_order_read_member_data(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $fake->graphql(['posReceiptDetails' => ['id' => 'r1', 'products' => []]]);
        $fake->graphql(['member' => ['id' => 5, 'name' => ['first' => 'A', 'last' => 'B']]]);
        $fake->respond('/mobile-services/order/v1/summaries/active', ['orderId' => 9]);
        $account = $fake->client('personal')->account();

        $this->assertSame('r1', $account->receipt('r1')['id']);
        $this->assertSame(5, $account->profile()['id']);
        $this->assertSame(9, $account->activeOrder()['orderId']);
        $this->assertSame(['id' => 'r1'], FakeTransport::body($fake->transport->requests()[0])['variables']);
        $this->assertStringEndsWith('/order/v1/summaries/active?sortBy=DEFAULT', $fake->transport->requests()[2]->url);
    }

    public function test_account_reads_need_a_connected_profile_and_valid_input(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $account = $fake->client('personal')->account();

        foreach ([[-1, 20], [0, 0], [0, 101]] as [$offset, $limit]) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $account->receipts($offset, $limit));
        }

        foreach (['', '   ', str_repeat('a', 201)] as $id) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): array => $account->receipt($id));
        }

        $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client()->account()->profile());
        $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client()->account()->activeOrder());
        $this->assertSame([], $fake->transport->requests());
    }

    public function test_malformed_account_responses_are_rejected(): void
    {
        $fake = (new FakeAlbertHeijn)->connect();
        $fake->graphql(['member' => null])->graphql(['posReceiptsPage' => ['posReceipts' => 'x']])->graphql([]);
        $account = $fake->client('personal')->account();

        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $account->profile());
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $account->receipts());
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $account->receipt('r'));
    }
}
