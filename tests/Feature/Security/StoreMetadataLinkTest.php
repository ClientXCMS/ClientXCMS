<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Store links taken from metadata (group_url, basket_url, personalized_product_url)
 * are printed into an href: only http, https, mailto, tel and relative URLs are kept.
 */
class StoreMetadataLinkTest extends TestCase
{
    use RefreshDatabase;

    private function saveMetadata($model, array $values)
    {
        return $this->performAdminAction('PUT', route('admin.metadata.update'), [
            'model' => get_class($model),
            'model_id' => $model->id,
            'metadata_key' => array_keys($values),
            'metadata_value' => array_values($values),
        ], ['admin.manage_metadata', 'admin.manage_products', 'admin.manage_groups']);
    }

    private function storePages($group): array
    {
        return [
            $this->get(route('front.store.index'))->assertOk()->getContent(),
            $this->get(route('front.store.group', ['group' => $group->fresh()->slug]))->assertOk()->getContent(),
        ];
    }

    public function test_metadata_editor_refuses_a_store_link_with_a_script_scheme(): void
    {
        $group = $this->createGroupModel();
        $product = $this->createProductModel();

        foreach ([[$group, 'group_url'], [$product, 'basket_url'], [$product, 'personalized_product_url']] as [$model, $key]) {
            $this->saveMetadata($model, [$key => 'javascript:alert(document.domain)'])->assertUnprocessable()->assertJsonValidationErrors('metadata_value');
            $this->assertNull($model->fresh()->getMetadata($key), $key);
        }
    }

    public function test_stored_store_links_with_a_script_scheme_fall_back_to_the_store_pages(): void
    {
        $group = $this->createGroupModel();
        $product = $this->createProductModel();
        $personalized = $this->createProductModel();
        $group->attachMetadata('group_url', 'javascript:alert(document.domain)');
        $product->attachMetadata('basket_url', "java\tscript:alert(document.domain)");
        $personalized->attachMetadata('is_personalized_product', '1');
        $personalized->attachMetadata('personalized_product_url', 'data:text/html,x');

        [$index, $groupPage] = $this->storePages($group);

        $this->assertSame(
            ['store index' => 0, 'group page' => 0],
            ['store index' => substr_count($index, 'script:alert'), 'group page' => substr_count($groupPage, 'script:alert') + substr_count($groupPage, 'data:text/html')]
        );
        $this->assertTrue(str_contains($index, 'href="'.route('front.store.group', $group->fresh()->slug).'"'), 'group link falls back to the group page');
        $this->assertTrue(str_contains($groupPage, 'href="'.route('front.store.basket.add', $product->id).'"'), 'order link falls back to the basket');
        $this->assertTrue(str_contains($groupPage, 'href="'.route('front.support.create').'"'), 'quote link falls back to the support form');
    }

    public function test_store_links_with_an_https_target_are_kept(): void
    {
        $group = $this->createGroupModel();
        $product = $this->createProductModel();
        $personalized = $this->createProductModel();
        $this->saveMetadata($group, ['group_url' => 'https://partner.example/offers'])->assertRedirect();
        $this->saveMetadata($product, ['basket_url' => 'https://partner.example/order'])->assertRedirect();
        $this->saveMetadata($personalized, ['is_personalized_product' => '1', 'personalized_product_url' => '/support/create?product=quote'])->assertRedirect();

        [$index, $groupPage] = $this->storePages($group);

        $this->assertTrue(str_contains($index, 'href="https://partner.example/offers"'), 'group link kept');
        $this->assertTrue(str_contains($groupPage, 'href="https://partner.example/order"'), 'order link kept');
        $this->assertTrue(str_contains($groupPage, 'href="/support/create?product=quote"'), 'quote link kept');
    }
}
