<?php

namespace Tests\Feature\Snippets;

use App\Library\Snippets\OutboundMessageGuard;
use App\Library\Snippets\SnippetContext;
use App\Library\Snippets\SnippetRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Snippets\Concerns\SnippetFixtures;
use Tests\TestCase;

class SnippetRendererTest extends TestCase
{
    use RefreshDatabase;
    use SnippetFixtures;

    private function render(string $text, $business, $contact, ?string $fallback = null, ?string $booking = null)
    {
        return app(SnippetRenderer::class)->render($text, SnippetContext::forConversation($business, $contact, $booking), $fallback);
    }

    public function test_inserts_contact_values_and_keeps_surrounding_text(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Dana']);

        $r = $this->render('Typed first. Hi {{contact_first_name}}!', $business, $contact);

        $this->assertSame('Typed first. Hi Dana!', $r->text);
        $this->assertTrue($r->isComplete());
    }

    public function test_missing_first_name_stays_literal_without_a_fallback_and_uses_it_when_configured(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business);

        $without = $this->render('Hi {{contact_first_name}}', $business, $contact);
        $this->assertSame('Hi {{contact_first_name}}', $without->text);
        $this->assertSame(['contact_first_name'], $without->missing);
        $this->assertFalse($without->isComplete());

        $with = $this->render('Hi {{contact_first_name}}', $business, $contact, 'there');
        $this->assertSame('Hi there', $with->text);
        $this->assertTrue($with->isComplete());
    }

    public function test_fallback_applies_only_to_first_name(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business);

        $r = $this->render('{{contact_email}} / {{contact_first_name}}', $business, $contact, 'there');

        $this->assertSame('{{contact_email}} / there', $r->text);
        $this->assertSame(['contact_email'], $r->missing);
    }

    public function test_unknown_tokens_are_reported_and_left_literal(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Dana']);

        $r = $this->render('Hi {{nonsense_value}}', $business, $contact);

        $this->assertSame('Hi {{nonsense_value}}', $r->text);
        $this->assertSame(['nonsense_value'], $r->unknown);
        $this->assertFalse($r->isComplete());
    }

    public function test_deposit_and_balance_come_from_the_selected_bookings_own_document(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Dana']);
        $deal = $this->deal($business, null, $contact);
        $this->booking($business, $contact, $deal->id);
        $this->terms($business, $contact, $deal->id, 15000, 35050);

        $r = $this->render('Deposit {{deposit_amount}}, balance {{balance_due}}', $business, $contact);

        $this->assertSame('Deposit $150, balance $350.50', $r->text);
    }

    public function test_a_literal_zero_deposit_is_a_value_not_a_missing_one(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Dana']);
        $deal = $this->deal($business, null, $contact);
        $this->booking($business, $contact, $deal->id);
        $this->terms($business, $contact, $deal->id, 0, 20000);

        $r = $this->render('Deposit {{deposit_amount}}', $business, $contact);

        $this->assertSame('Deposit $0', $r->text);
        $this->assertTrue($r->isComplete());
    }

    public function test_a_booking_without_payment_terms_leaves_amounts_missing(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Dana']);
        $this->booking($business, $contact, null);

        $r = $this->render('Deposit {{deposit_amount}}', $business, $contact);

        $this->assertSame('Deposit {{deposit_amount}}', $r->text);
        $this->assertSame(['deposit_amount'], $r->missing);
    }

    public function test_two_bookings_are_ambiguous_and_never_borrow_a_deposit(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Dana']);
        $dealA = $this->deal($business, null, $contact, 'A');
        $dealB = $this->deal($business, null, $contact, 'B');
        $this->booking($business, $contact, $dealA->id, 5);
        $second = $this->booking($business, $contact, $dealB->id, 9);
        $this->terms($business, $contact, $dealA->id, 15000, null);

        $ambiguous = $this->render('Deposit {{deposit_amount}} on {{event_date}}', $business, $contact);
        $this->assertSame('Deposit {{deposit_amount}} on {{event_date}}', $ambiguous->text);
        $this->assertContains('deposit_amount', $ambiguous->ambiguous);

        // The operator picks the second booking: it has no document, so nothing is borrowed from the first.
        $uid = \DB::table('appointments')->where('id', $second)->value('uid');
        $picked = $this->render('Deposit {{deposit_amount}}', $business, $contact, null, $uid);
        $this->assertSame('Deposit {{deposit_amount}}', $picked->text);
        $this->assertSame(['deposit_amount'], $picked->missing);
        $this->assertSame([], $picked->ambiguous);
    }

    public function test_another_contacts_booking_cannot_be_chosen(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => 'Dana']);
        $other = $this->crmContact($business, ['FIRST_NAME' => 'Eve']);
        $foreign = $this->booking($business, $other);
        $uid = \DB::table('appointments')->where('id', $foreign)->value('uid');

        $r = $this->render('On {{event_date}}', $business, $contact, null, $uid);

        $this->assertSame('On {{event_date}}', $r->text);
    }

    public function test_html_values_are_escaped_for_email(): void
    {
        [, $business] = $this->crmTenant();
        $contact = $this->crmContact($business, ['FIRST_NAME' => '<b>Dana</b>']);

        $r = $this->render("Hi {{contact_first_name}}\nBye", $business, $contact);

        $html = app(SnippetRenderer::class)->toHtml($r->text);
        $this->assertStringContainsString('&lt;b&gt;Dana&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('<br', $html);
    }

    public function test_outbound_guard_catches_any_leftover_token(): void
    {
        $this->assertSame([], OutboundMessageGuard::unresolved('Hello there', null));
        $this->assertNotSame([], OutboundMessageGuard::unresolved('Hello {{contact_first_name}}'));
        $this->assertNotSame([], OutboundMessageGuard::unresolved('ok', 'Subject {{whatever}}'));
        $this->assertSame([], OutboundMessageGuard::unresolved('Price is $0', 'Single { brace }'));
    }
}
