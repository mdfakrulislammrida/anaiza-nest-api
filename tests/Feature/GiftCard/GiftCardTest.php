<?php

namespace Tests\Feature\GiftCard;

use App\Filament\Resources\OrderResource\Pages\EditOrder;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Support\GiftCard\GiftCard;
use App\Support\GiftCard\GiftCardRenderer;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class GiftCardTest extends TestCase
{
    use RefreshDatabase;

    private const ENGLISH = "Happy birthday, Ammu!\nWith all my love,\nRafi";

    private const BANGLA = "প্রিয় আম্মু,\nশুভ জন্মদিন! ক্ষমা, স্ত্রী, ত্রিশ, কর্ম, সূর্য, শ্রদ্ধা।";

    private function order(array $over = []): Order
    {
        static $n = 0;
        $n++;
        $customer = Customer::create(['name' => "Customer {$n}", 'phone' => '0171000000'.$n, 'password' => bcrypt('x'), 'address' => 'House 12', 'division' => 'Dhaka', 'district' => 'Dhaka', 'thana' => 'Banani']);

        return Order::create($over + [
            'customer_id' => $customer->id, 'payment_method' => 'cod', 'status' => 'pending', 'subtotal' => 1000, 'delivery_fee' => 80, 'total' => 1080,
            'is_gift' => true, 'gift_message' => self::ENGLISH,
        ]);
    }

    private function admin(?array $permissions = null): User
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $role = $permissions === null ? null : Role::create(['name' => 'Staff', 'slug' => 'staff-'.uniqid(), 'permissions' => $permissions]);
        $user = User::factory()->create(['role_id' => $role?->id]);
        $this->actingAs($user);

        return $user;
    }

    private function pdf(string $bytes): Document
    {
        return (new Parser)->parseContent($bytes);
    }

    private function render(string $message): array
    {
        return app(GiftCardRenderer::class)->render([new GiftCard($message)]);
    }

    public function test_an_english_card_is_one_a6_page_with_the_message_and_the_background(): void
    {
        $this->admin();
        $order = $this->order();

        $response = $this->get(route('orders.gift-card', ['order' => $order, 'download' => 1]))->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment; filename="gift-note-'.$order->number().'.pdf"', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $bytes = $response->getContent();
        $document = $this->pdf($bytes);
        $this->assertCount(1, $document->getPages());

        // A6 is 105 x 148 mm = 297.64 x 419.53 pt.
        $this->assertMatchesRegularExpression('#/MediaBox \[0 0 297\.6\d* 419\.5\d*\]#', $bytes);

        $text = preg_replace('/\s+/u', ' ', trim($document->getPages()[0]->getText()));
        // The message, then "From" and the name typed at checkout (the customer's name for an order without one), as the old printed note had.
        $this->assertSame('Happy birthday, Ammu! With all my love, Rafi From Customer 1', $text);

        // The owner's background, unchanged: an image of 1238 x 1747 pixels on the page.
        $this->assertMatchesRegularExpression('#/Width 1238\b#', $bytes);
        $this->assertMatchesRegularExpression('#/Height 1747\b#', $bytes);
    }

    public function test_the_from_line_is_the_name_typed_at_checkout_and_only_when_there_is_one(): void
    {
        $order = $this->order(['ship_name' => 'Subarna Shaha', 'gift_message' => 'Shuvo Janmodin my lovely Didi']);
        $card = GiftCard::forOrder($order);
        $this->assertSame('Subarna Shaha', $card->from);
        $this->assertNull($card->to);

        $text = preg_replace('/\s+/u', ' ', trim($this->pdf(app(GiftCardRenderer::class)->render([$card])['pdf'])->getPages()[0]->getText()));
        $this->assertSame('Shuvo Janmodin my lovely Didi From Subarna Shaha', $text);

        // No name, no line (and never a "To" line: checkout has no recipient box).
        $plain = preg_replace('/\s+/u', ' ', trim($this->pdf($this->render('Love you')['pdf'])->getPages()[0]->getText()));
        $this->assertSame('Love you', $plain);
        $this->assertStringNotContainsString('To', $plain);
    }

    public function test_a_long_note_with_a_from_line_still_fits_or_warns_and_keeps_the_name(): void
    {
        $renderer = app(GiftCardRenderer::class);
        $long = str_repeat('Thank you for every cup of tea we shared this year. ', 10);

        $without = $renderer->layout(new GiftCard($long));
        $with = $renderer->layout(new GiftCard($long, null, 'Subarna Shaha'));
        // The From line is part of what has to fit: never bigger than without it.
        $this->assertLessThanOrEqual($without->fontSize, $with->fontSize);
        $this->assertFalse($with->tooLong);

        $result = $renderer->render([new GiftCard(str_repeat("A line of the note\n", 40), null, 'Subarna Shaha')]);
        $this->assertTrue($result['layouts'][0]->tooLong);
        $pages = $this->pdf($result['pdf'])->getPages();
        $this->assertCount(1, $pages);
        // When the message is cut, the name is kept.
        $this->assertStringContainsString('From Subarna Shaha', preg_replace('/\s+/u', ' ', $pages[0]->getText()));
    }

    public function test_a_bangla_from_name_is_set_in_the_bangla_font(): void
    {
        $bytes = app(GiftCardRenderer::class)->render([new GiftCard('Happy birthday!', null, 'সুবর্ণা সাহা')])['pdf'];

        $this->assertStringContainsString('HindSiliguri', $bytes);
        $this->assertStringContainsString('From', $this->pdf($bytes)->getPages()[0]->getText());
        $this->assertMatchesRegularExpression('/[\x{0980}-\x{09FF}]/u', $this->pdf($bytes)->getPages()[0]->getText());
    }

    public function test_line_breaks_are_kept(): void
    {
        $text = $this->pdf($this->render("One\n\nTwo\nThree")['pdf'])->getPages()[0]->getText();

        $this->assertMatchesRegularExpression('/One\s*\n.*Two\s*\nThree/su', $text);
    }

    public function test_a_bangla_card_is_shaped_in_the_bangla_font(): void
    {
        $result = $this->render(self::BANGLA);
        $bytes = $result['pdf'];
        $text = $this->pdf($bytes)->getPages()[0]->getText();

        $this->assertStringContainsString('HindSiliguri', $bytes);
        $this->assertMatchesRegularExpression('/[\x{0980}-\x{09FF}]/u', $text);
        // Without shaping every hasant (্) would be its own glyph and come back as text; shaped, they are part of the joined letters (ক্ষ, স্ত্র, reph).
        $this->assertStringNotContainsString("\u{09CD}", $text);
        $this->assertFalse($result['layouts'][0]->tooLong);
        $this->assertNull($result['layouts'][0]->warning());

        // The renderer picks the font per letter: a mixed line still has its English words in Fraunces.
        $mixed = $this->render('Eid Mubarak! ঈদ মোবারক!')['pdf'];
        $this->assertStringContainsString('Fraunces', $mixed);
        $this->assertStringContainsString('HindSiliguri', $mixed);
    }

    public function test_a_long_note_shrinks_and_a_too_long_note_is_cut_with_a_warning(): void
    {
        $renderer = app(GiftCardRenderer::class);

        $short = $renderer->layout(new GiftCard('Love you.'));
        $this->assertSame(GiftCardRenderer::MAX_SIZE, $short->fontSize);

        $long = $renderer->layout(new GiftCard(str_repeat('Thank you for every cup of tea we shared this year. ', 10)));
        $this->assertLessThan(GiftCardRenderer::MAX_SIZE, $long->fontSize);
        $this->assertGreaterThanOrEqual(GiftCardRenderer::MIN_SIZE, $long->fontSize);
        $this->assertFalse($long->tooLong);

        $tooLong = $this->render(str_repeat("A line of the note\n", 40))['layouts'][0];
        $this->assertTrue($tooLong->tooLong);
        $this->assertSame(GiftCardRenderer::MIN_SIZE, $tooLong->fontSize);
        $this->assertStringEndsWith('…', $tooLong->printedText);
        $this->assertStringContainsString('too long for one card', (string) $tooLong->warning());

        // Still one page: what does not fit is never spilled onto a second card.
        $this->assertCount(1, $this->pdf($this->render(str_repeat("A line of the note\n", 40))['pdf'])->getPages());
    }

    public function test_html_and_special_characters_are_printed_as_text_not_run(): void
    {
        $message = "<b>bold</b> & <script>alert(1)</script> \"quoted\" 'single' <img src=x onerror=alert(1)>";
        $text = preg_replace('/\s+/u', ' ', trim($this->pdf($this->render($message)['pdf'])->getPages()[0]->getText()));

        $this->assertStringContainsString('<b>bold</b> &', $text);
        $this->assertStringContainsString('<script>alert(1)</script>', $text);
        $this->assertStringContainsString('"quoted" \'single\'', $text);
        $this->assertStringContainsString('<img src=x onerror=alert(1)>', $text);
    }

    public function test_emoji_print_in_the_monochrome_emoji_font_with_no_warning(): void
    {
        $result = $this->render("Shuvo Janmodin my lovely Didi 💗 💗 💗\n❤️ 🎁 ✨ 🎂 🌙");
        $layout = $result['layouts'][0];

        $this->assertSame(['💗', '💗', '💗', '❤', '🎁', '✨', '🎂', '🌙'], $layout->emoji);
        $this->assertSame([], $layout->leftOut);
        $this->assertNull($layout->warning());
        // Every emoji is still in the printed text (the invisible "emoji style" mark after ❤ is dropped, nothing else).
        $this->assertSame("Shuvo Janmodin my lovely Didi 💗 💗 💗\n❤ 🎁 ✨ 🎂 🌙", $layout->printedText);
        $this->assertStringContainsString('NotoEmoji', $result['pdf']);
        $this->assertStringContainsString('Shuvo Janmodin my lovely Didi', $this->pdf($result['pdf'])->getPages()[0]->getText());
    }

    public function test_emoji_bangla_and_english_in_one_note(): void
    {
        $result = $this->render("Happy birthday 🎂\nশুভ জন্মদিন ❤️ ক্ষমা");
        $layout = $result['layouts'][0];

        $this->assertSame(['🎂', '❤'], $layout->emoji);
        $this->assertNull($layout->warning());
        foreach (['Fraunces', 'HindSiliguri', 'NotoEmoji'] as $font) {
            $this->assertStringContainsString($font, $result['pdf']);
        }
        $text = $this->pdf($result['pdf'])->getPages()[0]->getText();
        $this->assertStringContainsString('Happy birthday', $text);
        $this->assertStringNotContainsString("\u{09CD}", $text);
    }

    public function test_emoji_at_the_start_the_end_and_alone(): void
    {
        $renderer = app(GiftCardRenderer::class);

        foreach (['🎉Congrats!' => ['🎉'], 'Love you ❤' => ['❤'], '🎁' => ['🎁']] as $message => $expected) {
            $result = $renderer->render([new GiftCard($message)]);
            $this->assertSame($expected, $result['layouts'][0]->emoji, $message);
            $this->assertNull($result['layouts'][0]->warning(), $message);
            $this->assertSame($message, $result['layouts'][0]->printedText, $message);
            $this->assertCount(1, $this->pdf($result['pdf'])->getPages());
        }

        // A card with only an emoji is still a card.
        $this->admin();
        $order = $this->order(['gift_message' => '🎁']);
        $this->get(route('orders.gift-card', $order))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_skin_tones_are_printed_plain_and_symbols_that_cannot_be_drawn_still_warn(): void
    {
        $layout = $this->render("Well done 👍🏽\nEid Mubarak 🇧🇩 漢")['layouts'][0];

        // The card is one colour: a skin tone has nothing to show, so the thumb prints plain.
        $this->assertSame(['👍'], $layout->emoji);
        // A flag needs a font that joins its two letter-symbols, and the card fonts have no Chinese: both are left out and named.
        $this->assertSame(['🇧🇩', '漢'], $layout->leftOut);
        $this->assertSame("Well done 👍\nEid Mubarak", $layout->printedText);
        $this->assertSame('Left out because the card fonts cannot print them: 🇧🇩 漢.', $layout->warning());
    }

    public function test_no_message_means_no_card(): void
    {
        $this->admin();

        $blank = $this->order(['gift_message' => "  \n "]);
        $notGift = $this->order(['is_gift' => false, 'gift_message' => 'Kept from before']);
        $none = $this->order(['gift_message' => null]);

        foreach ([$blank, $notGift, $none] as $order) {
            $this->assertNull(GiftCard::forOrder($order));
            $this->get(route('orders.gift-card', $order))->assertNotFound();
        }

        $this->expectException(\InvalidArgumentException::class);
        app(GiftCardRenderer::class)->render([]);
    }

    public function test_order_notes_are_never_printed_only_the_gift_message(): void
    {
        $this->admin();
        $order = $this->order(['gift_note' => 'Leave it with the guard', 'gift_message' => 'Happy Eid']);

        $text = $this->pdf($this->get(route('orders.gift-card', $order))->assertOk()->getContent())->getText();

        $this->assertStringContainsString('Happy Eid', $text);
        $this->assertStringNotContainsString('guard', $text);
    }

    public function test_only_admins_who_can_manage_orders_get_a_card_and_there_is_no_public_address(): void
    {
        $order = $this->order();

        // Not signed in: sent to the login page, never a PDF.
        $this->get(route('orders.gift-card', $order))->assertRedirect(route('filament.admin.auth.login'));

        $this->admin(['products.manage']);
        $this->get(route('orders.gift-card', $order))->assertForbidden();

        $this->admin(['orders.manage']);
        $this->get(route('orders.gift-card', $order))->assertOk();

        // The one card address is the admin one; nothing under /api makes or serves a card.
        $cardRoutes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'gift-card'))->map->uri()->values()->all();
        $this->assertSame(['admin/orders/{order}/gift-card'], $cardRoutes);
        $this->get('/api/orders/'.$order->id.'/gift-card')->assertNotFound();
    }

    public function test_the_bulk_pdf_has_one_page_per_card_in_order_and_skips_orders_without_a_message(): void
    {
        $result = app(GiftCardRenderer::class)->render([new GiftCard('First card'), new GiftCard(self::BANGLA), new GiftCard('Third card')]);
        $pages = $this->pdf($result['pdf'])->getPages();

        $this->assertCount(3, $pages);
        $this->assertStringContainsString('First card', $pages[0]->getText());
        $this->assertStringContainsString('Third card', $pages[2]->getText());

        $this->admin();
        $with = $this->order(['gift_message' => 'One']);
        $with2 = $this->order(['gift_message' => 'Two']);
        $without = $this->order(['is_gift' => false, 'gift_message' => null]);

        Livewire::test(ListOrders::class)
            ->callTableBulkAction('downloadGiftCards', [$with, $without, $with2])
            ->assertFileDownloaded(GiftCardRenderer::bulkFilename())
            ->assertNotified('Gift cards ready');

        Livewire::test(ListOrders::class)
            ->callTableBulkAction('downloadGiftCards', [$without])
            ->assertNoFileDownloaded()
            ->assertNotified('No gift cards to make');
    }

    public function test_the_admin_has_the_filter_the_row_action_and_the_order_page_section(): void
    {
        $this->admin();
        $with = $this->order(['gift_message' => 'Happy Eid']);
        $without = $this->order(['is_gift' => false, 'gift_message' => null]);

        Livewire::test(ListOrders::class)
            ->filterTable('has_gift_note', true)
            ->assertCanSeeTableRecords([$with])
            ->assertCanNotSeeTableRecords([$without])
            ->assertTableActionVisible('downloadGiftCard', $with)
            ->assertTableActionHidden('downloadGiftCard', $without)
            // The old "Print gift note" button is gone: the card is the only gift note.
            ->assertTableActionDoesNotExist('printGiftNote');

        Livewire::test(EditOrder::class, ['record' => $with->getRouteKey()])
            ->assertSee('Gift note card')
            ->assertSee(route('orders.gift-card', ['order' => $with]), false)
            ->assertActionVisible('downloadGiftCard')
            ->assertActionDoesNotExist('printGiftNote');

        Livewire::test(EditOrder::class, ['record' => $without->getRouteKey()])
            ->assertDontSee('Gift note card')
            ->assertActionHidden('downloadGiftCard');
    }

    public function test_making_cards_changes_nothing_on_existing_orders(): void
    {
        $this->admin();
        $orders = [
            $this->order(['gift_message' => self::ENGLISH, 'status' => 'delivered']),
            $this->order(['gift_message' => self::BANGLA, 'status' => 'preorder']),
            $this->order(['gift_message' => str_repeat("Long\n", 60)]),
        ];
        $before = Order::query()->orderBy('id')->get()->map->getAttributes()->all();

        foreach ($orders as $order) {
            $this->get(route('orders.gift-card', $order))->assertOk();
        }
        Livewire::test(ListOrders::class)->callTableBulkAction('downloadGiftCards', $orders);
        Livewire::test(EditOrder::class, ['record' => $orders[0]->getRouteKey()])->assertSee('Gift note card');
        $this->artisan('giftcards:check')->assertSuccessful();

        $this->assertSame($before, Order::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_the_check_command_reports_every_existing_card(): void
    {
        $ok = $this->order(['gift_message' => self::ENGLISH]);
        $bangla = $this->order(['gift_message' => self::BANGLA]);
        $long = $this->order(['gift_message' => str_repeat("Long line\n", 60)]);
        $this->order(['gift_message' => 'Shuvo Janmodin my lovely Didi 💗 💗 💗']);
        $flag = $this->order(['gift_message' => 'Eid Mubarak 🇧🇩 🌙']);
        $this->order(['is_gift' => false, 'gift_message' => null]);

        $this->artisan('giftcards:check')
            ->expectsOutput('Gift cards made: 5')
            ->expectsOutput('With emoji: 2, of which every emoji printed: 1')
            ->expectsOutput('Not shown whole (too long, or a symbol left out): 2 -> '.$long->number().' (too long), '.$flag->number().' (1 symbol(s) left out)')
            ->expectsOutput('Failed: 0')
            ->assertSuccessful();

        $this->assertNotNull($ok->fresh());
        $this->assertNotNull($bangla->fresh());
    }

    public function test_file_names(): void
    {
        $this->assertSame('gift-note-AN1234.pdf', GiftCardRenderer::filename('AN1234'));
        $this->assertSame('gift-note-AN1234.pdf', GiftCardRenderer::filename('AN/12"34'));
        $this->assertSame('gift-notes-2026-12-01.pdf', GiftCardRenderer::bulkFilename(new \DateTimeImmutable('2026-12-01 10:00')));
    }
}
