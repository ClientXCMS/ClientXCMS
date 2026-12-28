<?php

namespace Tests\Feature\Admin\Core;

use App\Http\Middleware\RequireAdminPassword;
use App\Mail\Auth\StaffEmailChangedEmail;
use App\Models\Admin\Admin;
use App\Models\Admin\SecurityQuestion;
use Database\Seeders\AdminSeeder;
use Database\Seeders\EmailTemplateSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminProfileSensitiveChangeTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed([AdminSeeder::class, PermissionSeeder::class]);
        $this->admin = Admin::firstOrFail();
        $this->admin->update(['email' => 'before@example.com', 'username' => 'staff']);
        $this->admin->role->update(['is_admin' => true]);
        Notification::fake();
        $this->actingAs($this->admin, 'admin');
    }

    public function test_a_new_address_asks_for_the_password_first(): void
    {
        $this->put(route('admin.staffs.profile'), $this->payload(['email' => 'after@example.com', 'firstname' => 'Changed']))
            ->assertRedirect(route('admin.password.confirm'))
            ->assertSessionHas('warning', __('auth.confirm.not_saved'));

        $stored = $this->admin->fresh();
        $this->assertSame('before@example.com', $stored->email);
        $this->assertNotSame('Changed', $stored->firstname);
        Notification::assertNothingSent();
    }

    public function test_a_new_address_is_saved_once_the_password_is_confirmed_and_the_former_one_is_told(): void
    {
        $this->confirmed()->put(route('admin.staffs.profile'), $this->payload(['email' => 'after@example.com']))
            ->assertSessionHas('success', __('client.profile.updated'));

        $this->assertSame('after@example.com', $this->admin->fresh()->email);
        $this->assertFormerAddressTold('before@example.com');
    }

    public function test_the_rest_of_the_profile_is_saved_without_the_password(): void
    {
        $this->admin->newQuery()->whereKey($this->admin->id)->update(['email' => 'Before@Example.com']);
        $this->actingAs($this->admin->fresh(), 'admin');

        $this->put(route('admin.staffs.profile'), $this->payload(['firstname' => 'Changed']))
            ->assertSessionHas('success', __('client.profile.updated'));

        $this->assertSame('Changed', $this->admin->fresh()->firstname);
        Notification::assertNothingSent();
    }

    public function test_the_security_question_is_removed_once_the_password_is_confirmed(): void
    {
        $question = SecurityQuestion::create(['question' => 'First pet?', 'is_active' => true, 'sort_order' => 1]);
        $this->admin->setSecurityQuestion($question->id, 'answer');

        $this->post(route('admin.profile.security_question'), ['remove_security_question' => '1'])
            ->assertRedirect(route('admin.password.confirm'));
        $this->assertTrue($this->admin->fresh()->hasSecurityQuestion());

        $this->confirmed()->post(route('admin.profile.security_question'), ['remove_security_question' => '1'])
            ->assertSessionHas('success', __('client.profile.security_question_removed'));
        $this->assertFalse($this->admin->fresh()->hasSecurityQuestion());
    }

    public function test_the_staff_form_asks_for_the_password_on_ones_own_address_and_password(): void
    {
        foreach ([['email' => 'after@example.com'], ['password' => 'Changed-Passw0rd-2026!']] as $change) {
            $this->put(route('admin.staffs.update', $this->admin), $this->payload($change + ['id' => $this->admin->id]))
                ->assertRedirect(route('admin.password.confirm'));
        }
        $this->assertSame('before@example.com', $this->admin->fresh()->email);
        $this->assertFalse(Hash::check('Changed-Passw0rd-2026!', $this->admin->fresh()->password));

        $this->confirmed()->put(route('admin.staffs.update', $this->admin), $this->payload(['email' => 'after@example.com', 'id' => $this->admin->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame('after@example.com', $this->admin->fresh()->email);
    }

    public function test_a_colleague_is_told_when_their_address_is_changed_for_them(): void
    {
        $colleague = Admin::factory()->create(['email' => 'colleague@example.com', 'role_id' => $this->admin->role_id]);

        $this->put(route('admin.staffs.update', $colleague), $this->payload(['email' => 'moved@example.com']))
            ->assertSessionHasNoErrors();

        $this->assertSame('moved@example.com', $colleague->fresh()->email);
        $this->assertFormerAddressTold('colleague@example.com');
    }

    public function test_the_notice_speaks_the_language_of_the_account_and_leaves_the_new_address_out(): void
    {
        $this->seed(EmailTemplateSeeder::class);
        $this->admin->update(['locale' => 'fr_FR']);
        $this->admin->update(['email' => 'after@example.com']);

        Notification::assertSentOnDemand(StaffEmailChangedEmail::class, function (StaffEmailChangedEmail $mail, array $channels, object $notifiable) {
            $message = $mail->toMail($notifiable);
            $body = implode(' ', array_map('strval', $message->introLines));
            $this->assertSame('L\'adresse de votre compte d\'équipe a changé', $message->subject);
            $this->assertStringNotContainsString('after@example.com', $body);

            return $mail->recipient->email === 'before@example.com';
        });
    }

    private function assertFormerAddressTold(string $address): void
    {
        Notification::assertSentOnDemandTimes(StaffEmailChangedEmail::class, 1);
        Notification::assertSentOnDemand(StaffEmailChangedEmail::class, fn ($mail, $channels, $notifiable) => $notifiable->routes['mail'] === $address);
    }

    private function confirmed(): static
    {
        return $this->withSession([RequireAdminPassword::SESSION_KEY => time()]);
    }

    private function payload(array $changes): array
    {
        return $changes + [
            'firstname' => $this->admin->firstname, 'lastname' => $this->admin->lastname, 'email' => 'before@example.com',
            'username' => 'staff', 'locale' => 'fr_FR', 'admin_layout' => Admin::LAYOUT_HORIZONTAL, 'role_id' => $this->admin->role_id,
        ];
    }
}
