<?php

namespace Tests\Feature\Helpdesk;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TicketEditorNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_customer_editors_have_a_translated_name(): void
    {
        $department = $this->department();
        $ticket = $this->ticket();
        $customer = Customer::findOrFail($ticket->customer_id);
        SupportMessage::create(['ticket_id' => $ticket->id, 'customer_id' => $customer->id, 'message' => 'Mine']);
        $this->actingAs($customer);

        $this->assertSame([__('global.content')], $this->editorNames($this->get(route('front.support.create', ['department' => $department->id]))));
        $this->assertEqualsCanonicalizing([__('helpdesk.message'), __('helpdesk.support.show.replyinticket')], array_unique($this->editorNames($this->get(route('front.support.show', $ticket)))));
    }

    public function test_the_staff_editors_have_a_translated_name(): void
    {
        $department = $this->department();
        $ticket = $this->ticket();
        $create = $this->performAdminAction('GET', route('admin.helpdesk.tickets.create', ['department_id' => $department->id, 'customer_id' => $ticket->customer_id]));
        SupportMessage::create(['ticket_id' => $ticket->id, 'admin_id' => Admin::firstOrFail()->id, 'message' => 'Mine']);

        $this->assertSame([__('global.content')], $this->editorNames($create));
        $this->assertEqualsCanonicalizing([__('helpdesk.message'), __('helpdesk.support.show.replyinticket')], array_unique($this->editorNames($this->performAdminAction('GET', route('admin.helpdesk.tickets.show', $ticket)))));
    }

    public function test_the_editor_takes_over_the_name_of_its_field(): void
    {
        $script = File::get(resource_path('global/js/mdeditor.js'));

        $this->assertStringContainsString("setOption('screenReaderLabel', accessibleName(editor))", $script);
        $this->assertStringContainsString("return editor.getAttribute('aria-label') || label?.textContent.trim() || PLACEHOLDER", $script);
    }

    private function department(): SupportDepartment
    {
        return SupportDepartment::firstOrCreate(['name' => 'Support'], ['description' => 'Support', 'icon' => 'bi bi-question']);
    }

    private function ticket(): SupportTicket
    {
        return SupportTicket::factory()->create(['customer_id' => Customer::factory()->create()->id, 'department_id' => $this->department()->id, 'status' => SupportTicket::STATUS_OPEN]);
    }

    /**
     * The editor hides the field and takes its name: its "aria-label", or the label bound to its id.
     */
    private function editorNames(TestResponse $page): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$page->assertOk()->getContent());
        $xpath = new \DOMXPath($document);
        $names = [];
        foreach ($xpath->query('//textarea[contains(concat(" ", @class, " "), " editor ")]') as $editor) {
            $id = $editor->getAttribute('id');
            $label = $id === '' ? null : $xpath->query("//label[@for='{$id}']")->item(0);
            $names[] = $editor->getAttribute('aria-label') ?: trim($label?->textContent ?? '');
        }

        return $names;
    }
}
