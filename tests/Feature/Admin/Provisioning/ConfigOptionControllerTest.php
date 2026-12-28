<?php

namespace Tests\Feature\Admin\Provisioning;

use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsOption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConfigOptionControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_option_value_is_only_deleted_through_its_own_option(): void
    {
        $single = $this->createOptionModel(ConfigOption::TYPE_DROPDOWN, 'single');
        $multiple = $this->createOptionModel(ConfigOption::TYPE_DROPDOWN, 'multiple');
        $this->createOptionValueModel($multiple->id);
        $lastValue = ConfigOptionsOption::where('config_option_id', $single->id)->firstOrFail();

        $this->performAdminAction('DELETE', route('admin.configoptions.destroy_option', ['config_option' => $multiple->id, 'option' => $lastValue->id]), [], ['admin.manage_configoptions'])
            ->assertNotFound();
        $this->assertTrue(ConfigOptionsOption::whereKey($lastValue->id)->exists());

        $this->performAdminAction('DELETE', route('admin.configoptions.destroy_option', ['config_option' => $single->id, 'option' => $lastValue->id]), [], ['admin.manage_configoptions'])
            ->assertSessionHas('error');
        $this->assertTrue(ConfigOptionsOption::whereKey($lastValue->id)->exists());

        $value = ConfigOptionsOption::where('config_option_id', $multiple->id)->firstOrFail();
        $this->performAdminAction('DELETE', route('admin.configoptions.destroy_option', ['config_option' => $multiple->id, 'option' => $value->id]), [], ['admin.manage_configoptions'])
            ->assertSessionHas('success');
        $this->assertFalse(ConfigOptionsOption::whereKey($value->id)->exists());
    }
}
