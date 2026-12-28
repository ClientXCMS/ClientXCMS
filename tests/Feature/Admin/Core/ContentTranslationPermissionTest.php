<?php

namespace Tests\Feature\Admin\Core;

use App\Http\Controllers\Admin\Helpdesk\Support\DepartmentController;
use App\Http\Controllers\Admin\Personalization\MenuLinkController;
use App\Http\Controllers\Admin\Security\SecurityQuestionController;
use App\Http\Controllers\Admin\Store\GroupController;
use App\Http\Controllers\Admin\Store\ProductController;
use App\Models\Admin\SecurityQuestion;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Personalization\MenuLink;
use App\Models\Personalization\Section;
use App\Models\Personalization\Translation;
use App\Models\Store\Group;
use App\Models\Store\Product;
use App\Models\Traits\Translatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContentTranslationPermissionTest extends TestCase
{
    use RefreshDatabase;

    private const PERSONALIZATION = 'admin.manage_personalization';

    #[DataProvider('contents')]
    public function test_translating_a_content_asks_for_the_permission_to_edit_it(string $class, string $key, string $permission): void
    {
        $content = $this->content($class);
        $others = array_diff([self::PERSONALIZATION, 'admin.manage_products', 'admin.manage_groups', 'admin.manage_departments', 'admin.manage_settings'], [$permission]);

        $this->translate($content, $key, array_values($others))->assertForbidden();
        $this->assertSame(0, Translation::where('model', $class)->count());

        $this->translate($content, $key, [$permission])->assertSessionHas('success');
        $this->assertSame('Translated', $content->fresh()->trans($key, null, 'fr_FR'));
    }

    public static function contents(): array
    {
        return [
            'product' => [Product::class, 'name', 'admin.manage_products'],
            'group' => [Group::class, 'name', 'admin.manage_groups'],
            'department' => [SupportDepartment::class, 'name', 'admin.manage_departments'],
            'security question' => [SecurityQuestion::class, 'question', 'admin.manage_settings'],
            'menu link' => [MenuLink::class, 'name', self::PERSONALIZATION],
        ];
    }

    #[DataProvider('contents')]
    public function test_the_permission_to_translate_is_the_one_of_the_page_of_the_content(string $class, string $key, string $permission): void
    {
        $controller = [
            Product::class => ProductController::class, Group::class => GroupController::class, SupportDepartment::class => DepartmentController::class,
            SecurityQuestion::class => SecurityQuestionController::class, MenuLink::class => MenuLinkController::class,
        ][$class];

        $this->assertSame((new \ReflectionProperty($controller, 'managedPermission'))->getDefaultValue(), $class::translationPermission());
        $this->assertSame($permission, $class::translationPermission());
    }

    public function test_a_translatable_content_of_an_extension_keeps_the_personalization_permission(): void
    {
        $content = new class extends Model
        {
            use Translatable;
        };

        $this->assertSame(self::PERSONALIZATION, $content::translationPermission());
        $this->assertSame(self::PERSONALIZATION, Section::translationPermission());
    }

    public function test_a_model_that_is_not_translatable_is_refused_before_it_is_looked_at(): void
    {
        $this->performAdminAction('POST', route('admin.translations.index'), ['model' => File::class, 'model_id' => 1, 'translations' => ['fr_FR' => ['name' => 'x']]], ['admin.manage_products'])->assertForbidden();
        $this->performAdminAction('POST', route('admin.translations.index'), ['model' => ['a'], 'model_id' => 1, 'translations' => ['fr_FR' => ['name' => 'x']]], [self::PERSONALIZATION])->assertInvalid('model');
    }

    private function content(string $class): Model
    {
        return match ($class) {
            Product::class => $this->createProductModel(),
            Group::class => $this->createProductModel()->group,
            SupportDepartment::class => SupportDepartment::create(['name' => 'Support', 'description' => 'Support', 'icon' => 'bi bi-question']),
            SecurityQuestion::class => SecurityQuestion::create(['question' => 'Question', 'is_active' => true]),
            MenuLink::class => MenuLink::create(['name' => 'Link', 'url' => '/', 'type' => 'front', 'position' => 1]),
        };
    }

    private function translate(Model $content, string $key, array $permissions): TestResponse
    {
        return $this->performAdminAction('POST', route('admin.translations.index'), [
            'model' => $content::class, 'model_id' => $content->getKey(), 'translations' => ['fr_FR' => [$key => 'Translated']],
        ], $permissions);
    }
}
