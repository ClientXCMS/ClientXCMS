<?php

namespace Tests\Feature\Admin;

use App\Models\Provisioning\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminAlertTextTest extends TestCase
{
    use RefreshDatabase;

    private function alert(string $type, string $message): string
    {
        session()->flash($type, $message);

        return view('admin.shared.alerts')->render();
    }

    #[DataProvider('alertTypes')]
    public function test_an_alert_shows_the_characters_it_was_given(string $type): void
    {
        $html = $this->alert($type, 'Node <pve title="1"> & co');

        $this->assertStringContainsString('Node &lt;pve title=&quot;1&quot;&gt; &amp; co', $html);
        $this->assertStringNotContainsString('<pve', $html);
    }

    public static function alertTypes(): array
    {
        return ['success' => ['success'], 'error' => ['error'], 'warning' => ['warning'], 'info' => ['info']];
    }

    public function test_the_page_of_a_service_shows_the_message_of_its_last_renewal_and_delivery_as_text(): void
    {
        $service = $this->createServiceModel($this->createCustomerModel()->id, Service::STATUS_PENDING);
        $service->attachMetadata('renewal_error', 'Answer <renewal>1</renewal>');
        $service->attachMetadata('renewal_tries', '2');
        $service->forceFill(['delivery_errors' => 'Answer <delivery>1</delivery>'])->save();

        $this->performAdminAction('GET', route('admin.services.show', $service))
            ->assertOk()
            ->assertSee('Renewal error (trial : 2) : Answer &lt;renewal&gt;1&lt;/renewal&gt;', false)
            ->assertSee('Answer &lt;delivery&gt;1&lt;/delivery&gt;', false)
            ->assertDontSee('<renewal>', false)
            ->assertDontSee('<delivery>', false);
    }

    #[DataProvider('formattedAlerts')]
    public function test_an_alert_keeps_its_line_breaks_its_emphasis_and_its_links_to_the_store(string $sent, string $shown): void
    {
        $this->assertStringContainsString($shown, $this->alert('success', $sent));
    }

    public static function formattedAlerts(): array
    {
        return [
            'line breaks' => ['First<br>Second<br/>Third', 'First<br>Second<br>Third'],
            'emphasis' => ['<span>Key <b><code>1|abc</code></b></span>', '<span>Key <b><code>1|abc</code></b></span>'],
            'link of the store' => ['<a href="/admin/x?a=1&b=2" class="alert-link" target="_blank">here</a>', '<a href="/admin/x?a=1&amp;b=2" class="underline">here</a>'],
            'text already encoded' => ['Zo&eacute; O&#039;Neil', 'Zo&eacute; O&#039;Neil'],
            'link to another site' => ['<a href="https://example.org/">there</a>', '&lt;a href=&quot;https://example.org/&quot;&gt;there&lt;/a&gt;'],
            'link without its scheme' => ['<a href="//example.org/">there</a>', '&lt;a href=&quot;//example.org/&quot;&gt;there&lt;/a&gt;'],
            'emphasis with an attribute' => ['<b title="1">Key</b>', '&lt;b title=&quot;1&quot;&gt;Key'],
        ];
    }
}
