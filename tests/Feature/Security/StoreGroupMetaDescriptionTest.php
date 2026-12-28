<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The store group page puts the group description in a <meta name="description">
 * tag built by string concatenation: it must be attribute-escaped.
 */
class StoreGroupMetaDescriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_description_cannot_break_out_of_the_meta_tag(): void
    {
        $this->withoutVite();
        $group = $this->createGroupModel();
        $group->update(['description' => 'Our VPS "><script>fetch("/admin/staffs")</script><meta x="']);

        $page = $this->get(route('front.store.group', ['group' => $group->slug]));

        $page->assertOk();
        $page->assertDontSee('<script>fetch("/admin/staffs")</script>', false);
        $page->assertSee('<meta name="description" content="Our VPS &quot;&gt;&lt;script&gt;fetch(&quot;/admin/staffs&quot;)&lt;/script&gt;&lt;meta x=&quot;">', false);
    }

    public function test_ordinary_group_description_is_still_in_the_meta_tag(): void
    {
        $this->withoutVite();
        $group = $this->createGroupModel();
        $group->update(['description' => 'Fast & cheap VPS']);

        $this->get(route('front.store.group', ['group' => $group->slug]))
            ->assertOk()
            ->assertSee('<meta name="description" content="Fast &amp; cheap VPS">', false);
    }
}
