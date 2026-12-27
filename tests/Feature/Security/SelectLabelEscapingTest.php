<?php

namespace Tests\Feature\Security;

use App\Models\Helpdesk\SupportDepartment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SelectLabelEscapingTest extends TestCase
{
    use RefreshDatabase;

    private const MARKUP = '<b>Sales</b>';

    private const ICON = 'bi bi-hdd"><b>x</b>';

    public function test_select_labels_are_kept_as_text_before_preline_reads_them(): void
    {
        $init = file_get_contents(resource_path('global/js/init.js'));
        $labels = strpos($init, "import './select-labels.js'");

        $this->assertNotFalse($labels);
        $this->assertLessThan(strpos($init, "import 'preline'"), $labels);
        $script = file_get_contents(resource_path('global/js/select-labels.js'));
        $this->assertStringContainsString('select[data-hs-select] option', $script);
        $this->assertStringContainsString("window.addEventListener('load', keepSelectLabelsAsText, true)", $script);
    }

    public function test_a_department_refuses_markup_in_its_name_and_icon(): void
    {
        $this->seed(\Database\Seeders\AdminSeeder::class);
        $department = SupportDepartment::create(['name' => 'Sales', 'description' => 'Sales', 'icon' => 'bi bi-hdd']);
        $data = ['name' => self::MARKUP, 'description' => 'Sales', 'icon' => self::ICON];

        $this->performAdminAction('POST', route('admin.helpdesk.departments.store'), $data)->assertUnprocessable()->assertJsonValidationErrors(['name', 'icon']);
        $this->performAdminAction('PUT', route('admin.helpdesk.departments.update', $department), $data)->assertUnprocessable()->assertJsonValidationErrors(['name', 'icon']);
        $this->assertSame('Sales', $department->fresh()->name);

        $this->performAdminAction('PUT', route('admin.helpdesk.departments.update', $department), ['name' => "Ventes & l'après-vente", 'icon' => 'fa-solid fa-user_2'] + $data)
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame("Ventes & l'après-vente", $department->fresh()->name);
    }

    public function test_the_icon_of_an_existing_department_stays_inside_its_attribute(): void
    {
        SupportDepartment::query()->delete();
        $marked = SupportDepartment::create(['name' => 'Sales', 'description' => 'He said "yes", <b>twice</b>'."\n".'ok', 'icon' => self::ICON]);
        $ordinary = SupportDepartment::create(['name' => 'Support', 'description' => 'Support', 'icon' => 'bi bi-hdd']);
        $customer = $this->createCustomerModel();
        $customer->markEmailAsVerified();

        $pages = [
            $this->actingAs($customer, 'web')->get(route('front.support.create')),
            $this->performAdminAction('GET', route('admin.helpdesk.tickets.create')),
            $this->performAdminAction('GET', route('admin.helpdesk.tickets.create', ['customer_id' => $customer->id])),
        ];
        foreach ($pages as $page) {
            $document = new \DOMDocument;
            @$document->loadHTML('<?xml encoding="utf-8"?>'.$page->assertOk()->getContent());
            $options = new \DOMXPath($document);

            $option = json_decode($options->evaluate('string(//option[@value="'.$marked->id.'"]/@data-hs-select-option)'), true);
            $this->assertSame($marked->description, $option['description']);
            $icon = new \DOMDocument;
            @$icon->loadHTML($option['icon']);
            $this->assertCount(0, $icon->getElementsByTagName('b'));
            $this->assertCount(1, $icon->getElementsByTagName('i'));
            $this->assertSame(self::ICON, $icon->getElementsByTagName('i')->item(0)->getAttribute('class'));

            $option = json_decode($options->evaluate('string(//option[@value="'.$ordinary->id.'"]/@data-hs-select-option)'), true);
            $this->assertSame(['description' => 'Support', 'icon' => '<i class="bi bi-hdd"></i>'], $option);
        }
    }
}
