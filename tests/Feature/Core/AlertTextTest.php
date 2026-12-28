<?php

namespace Tests\Feature\Core;

use App\Helpers\AlertSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AlertTextTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('linkedAlerts')]
    public function test_an_alert_with_a_link_shows_a_sentence_and_its_link(string $key): void
    {
        app()->setLocale('fr');

        $html = AlertSanitizer::clean(__($key, ['url' => url('/target')]));

        $this->assertStringContainsString('<a href="'.url('/target').'" class="underline">Cliquez ici</a> pour ', $html);
        $this->assertStringNotContainsString('&', str_replace(['&#039;', '&quot;'], '', $html));
        $this->assertDoesNotMatchRegularExpression('/  /', $html);
    }

    public static function linkedAlerts(): array
    {
        return ['address to verify' => ['client.alerts.email_not_verified'], 'renewal to pay' => ['client.alerts.service_not_paid']];
    }

    public function test_the_banner_of_an_address_to_verify_is_readable_on_the_page(): void
    {
        app()->setLocale('fr');
        $customer = $this->createCustomerModel();
        $customer->forceFill(['email_verified_at' => null, 'locale' => 'fr_FR'])->save();

        $page = $this->actingAs($customer)->get(route('front.client.index'));

        $page->assertSee('pas vérifiée. <a href="'.route('verification.send').'" class="underline">Cliquez ici</a> pour recevoir', false)->assertDontSee('&amp;nbsp;', false);
    }

    #[DataProvider('encodedTexts')]
    public function test_a_text_already_encoded_is_not_encoded_twice(string $sent, string $shown): void
    {
        $this->assertSame($shown, AlertSanitizer::clean($sent));
    }

    public static function encodedTexts(): array
    {
        return [
            'translation with a hard space' => ['Factuur.&nbsp;Betaal', 'Factuur.&nbsp;Betaal'],
            'name of a customer' => [e("Zoé O'Neil"), 'Zoé O&#039;Neil'],
            'markup sent encoded' => [e('<script>x</script>'), '&lt;script&gt;x&lt;/script&gt;'],
            'markup sent as is' => ['<img src=x> & co', '&lt;img src=x&gt; &amp; co'],
            'link to another site' => ['<a href="/&#47;other.example">x</a>', '&lt;a href=&quot;/&#47;other.example&quot;&gt;x&lt;/a&gt;'],
        ];
    }

    public function test_the_french_texts_hold_no_encoded_space(): void
    {
        foreach (File::allFiles(base_path('lang/fr')) as $file) {
            $this->assertStringNotContainsString('&nbsp;', $file->getContents(), $file->getRelativePathname());
        }
    }
}
