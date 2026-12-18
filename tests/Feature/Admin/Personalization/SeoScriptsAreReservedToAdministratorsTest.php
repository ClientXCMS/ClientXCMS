<?php

namespace Tests\Feature\Admin\Personalization;

use App\Models\Admin\Admin;
use App\Models\Admin\Permission;
use App\Models\Admin\Setting;
use Database\Seeders\AdminSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SeoScriptsAreReservedToAdministratorsTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = '<script id="head-marker">window.headMarker = 1</script>';

    private const FOOT = '<script id="foot-marker">window.footMarker = 1</script>';

    private function staff(bool $isAdmin): Admin
    {
        $this->seed(AdminSeeder::class);
        $this->seed(PermissionSeeder::class);
        $admin = Admin::first();
        $role = $admin->role;
        $role->is_admin = $isAdmin;
        $role->level = $isAdmin ? 100 : 50;
        $role->save();
        $role->permissions()->sync($isAdmin ? [] : Permission::where('name', Permission::MANAGE_SETTINGS)->pluck('id'));

        return $admin->fresh();
    }

    private function stored(string $name): ?string
    {
        return DB::table('settings')->where('name', $name)->value('value');
    }

    private function save(Admin $staff, array $data)
    {
        return $this->actingAs($staff, 'admin')->putJson(route('admin.settings.personalization.seo'), ['seo_site_title' => 'Shop'] + $data);
    }

    public function test_an_administrator_role_can_set_head_and_foot_scripts(): void
    {
        $this->save($this->staff(true), ['seo_headscripts' => self::HEAD, 'seo_footscripts' => self::FOOT])->assertRedirect();

        $this->assertSame(self::HEAD, $this->stored('seo_headscripts'));
        $this->assertSame(self::FOOT, $this->stored('seo_footscripts'));
    }

    public function test_a_staff_role_without_administrator_rights_cannot_set_scripts(): void
    {
        Setting::updateSettings(['seo_headscripts' => 'kept-head', 'seo_footscripts' => 'kept-foot']);

        $this->save($this->staff(false), ['seo_headscripts' => self::HEAD, 'seo_footscripts' => self::FOOT])
            ->assertJsonValidationErrors(['seo_headscripts', 'seo_footscripts']);

        $this->assertSame('kept-head', $this->stored('seo_headscripts'));
        $this->assertSame('kept-foot', $this->stored('seo_footscripts'));
    }

    public function test_a_staff_role_without_administrator_rights_keeps_the_scripts_when_saving_the_page(): void
    {
        Setting::updateSettings(['seo_headscripts' => 'kept-head', 'seo_footscripts' => 'kept-foot']);

        $this->save($this->staff(false), ['seo_description' => 'New description', 'seo_headscripts' => '', 'seo_footscripts' => ''])
            ->assertRedirect();

        $this->assertSame('New description', $this->stored('seo_description'));
        $this->assertSame('kept-head', $this->stored('seo_headscripts'));
        $this->assertSame('kept-foot', $this->stored('seo_footscripts'));
    }

    public function test_the_script_fields_are_shown_to_administrator_roles_only(): void
    {
        $url = route('admin.settings.show', ['card' => 'personalization', 'uuid' => 'seo']);

        $this->actingAs($this->staff(true), 'admin')->get($url)
            ->assertOk()
            ->assertSee('name="seo_headscripts"', false)
            ->assertSee('name="seo_footscripts"', false)
            ->assertDontSee(__('personalization.seo.scripts_reserved'))
            ->assertDontSee(__('personalization.seo.scripts_refused'));

        $this->actingAs($this->staff(false), 'admin')->get($url)
            ->assertOk()
            ->assertDontSee('name="seo_headscripts"', false)
            ->assertDontSee('name="seo_footscripts"', false)
            ->assertSee(__('personalization.seo.scripts_reserved'))
            ->assertDontSee(__('personalization.seo.scripts_refused'));
    }

    public function test_a_role_without_administrator_rights_is_told_why_a_page_with_scripts_is_refused(): void
    {
        $url = route('admin.settings.show', ['card' => 'personalization', 'uuid' => 'seo']);
        $staff = $this->staff(false);

        foreach (['seo_headscripts' => self::HEAD, 'seo_footscripts' => self::FOOT] as $field => $script) {
            $this->actingAs($staff, 'admin')->from($url)
                ->put(route('admin.settings.personalization.seo'), ['seo_site_title' => 'Shop', 'seo_description' => 'Kept description', $field => $script])
                ->assertRedirect($url);

            $this->get($url)
                ->assertOk()
                ->assertSee('role="alert">'.e(__('personalization.seo.scripts_refused')), false)
                ->assertSee('value="Kept description"', false);
        }
        $this->assertNull($this->stored('seo_description'));
    }

    public function test_another_refused_field_does_not_mention_the_scripts(): void
    {
        $url = route('admin.settings.show', ['card' => 'personalization', 'uuid' => 'seo']);

        $this->actingAs($this->staff(false), 'admin')->from($url)
            ->put(route('admin.settings.personalization.seo'), ['seo_site_title' => ''])
            ->assertSessionHasErrors('seo_site_title');

        $this->get($url)->assertOk()->assertDontSee(__('personalization.seo.scripts_refused'));
    }

    public function test_an_administrator_role_with_a_refused_script_is_not_told_scripts_are_reserved(): void
    {
        $url = route('admin.settings.show', ['card' => 'personalization', 'uuid' => 'seo']);

        $this->actingAs($this->staff(true), 'admin')->from($url)
            ->put(route('admin.settings.personalization.seo'), ['seo_site_title' => 'Shop', 'seo_headscripts' => str_repeat('a', 65536)])
            ->assertSessionHasErrors('seo_headscripts');

        $this->get($url)->assertOk()->assertDontSee(__('personalization.seo.scripts_refused'));
    }

    public function test_meta_values_stay_inside_their_attribute(): void
    {
        $this->withoutVite();
        Setting::updateSettings([
            'seo_description' => 'Shop "><b id="desc-marker">',
            'seo_keywords' => 'hosting "><b id="keywords-marker">',
            'seo_themecolor' => '#fff"><b id="color-marker">',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('<b id="desc-marker">', false)
            ->assertDontSee('<b id="keywords-marker">', false)
            ->assertDontSee('<b id="color-marker">', false)
            ->assertSee('<meta name="description" content="Shop &quot;&gt;&lt;b id=&quot;desc-marker&quot;&gt;">', false);
    }
}
