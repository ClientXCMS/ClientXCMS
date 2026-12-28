<?php

namespace Tests\Feature\Security;

use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TicketAttachmentTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_type_of_an_attachment_is_read_from_its_content(): void
    {
        Storage::fake('local');
        $customer = $this->createCustomerModel();
        $department = SupportDepartment::create(['name' => 'x', 'description' => 'x', 'icon' => 'x']);
        $ticket = new SupportTicket;
        $ticket->forceFill(['customer_id' => $customer->id, 'subject' => 'x', 'priority' => 'low', 'department_id' => $department->id])->save();
        $image = UploadedFile::fake()->image('screen.png');

        foreach (['text/html', 'image/png', 'anything the browser says'] as $declared) {
            $ticket->addAttachment(new UploadedFile($image->getPathname(), 'screen.png', $declared, test: true), $customer->id);
        }

        $this->assertSame(['image/png', 'image/png', 'image/png'], $ticket->attachments()->pluck('mime')->all());
    }
}
