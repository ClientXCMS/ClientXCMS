<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\Services\Account;

use App\Mail\Account\EmailAddressNotifiable;
use App\Mail\Auth\ConfirmRegistrationEmail;
use App\Mail\Auth\RegistrationAttemptEmail;
use App\Models\Account\Customer;
use App\Models\Account\PendingRegistration;
use App\Models\ActionLog;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

// Sign-up in two steps: the form only sends a link, the account exists once its address owner clicks it.
class RegistrationService
{
    private const CUSTOMER_FIELDS = ['email', 'firstname', 'lastname', 'address', 'address2', 'city', 'zipcode', 'region', 'country', 'locale', 'dark_mode', 'gdpr_compliment'];

    // The same work runs for a free and a taken address (password hashed, one queued mail), so neither the answer nor its timing tells them apart.
    public function request(array $data): void
    {
        $data['email'] = strtolower((string) $data['email']);
        $data['password'] = Hash::make((string) $data['password']);
        unset($data['password_confirmation']);
        // The terms are accepted in the form, not when the link is clicked.
        $data['terms_accepted_at'] = empty($data['terms_accepted_link']) ? null : now()->toDateTimeString();

        if ($this->emailIsTaken($data['email'])) {
            Customer::where('email', $data['email'])->first()?->notify(new RegistrationAttemptEmail);

            return;
        }

        [, $plainToken] = PendingRegistration::open($data, (int) Config::get('auth.verification.expire', 60));
        $recipient = new EmailAddressNotifiable($data['email'], $data['firstname'] ?? null, $data['lastname'] ?? null, $data['locale'] ?? null);
        rescue(fn () => Notification::route('mail', $data['email'])->notify(new ConfirmRegistrationEmail($recipient, $plainToken)));
    }

    public function confirm(string $plainToken, ?string $ip): RegistrationConfirmation
    {
        $pending = PendingRegistration::findByPlainToken($plainToken);
        if ($pending === null || ($pending->confirmed_at === null && $pending->isExpired())) {
            return new RegistrationConfirmation(RegistrationConfirmation::INVALID);
        }

        $result = DB::transaction(function () use ($pending) {
            $pending = PendingRegistration::whereKey($pending->id)->lockForUpdate()->first();
            if ($pending === null || $pending->confirmed_at !== null) {
                return new RegistrationConfirmation(RegistrationConfirmation::ALREADY_CONFIRMED);
            }
            $data = $pending->data ?? [];
            $pending->forceFill(['confirmed_at' => now(), 'data' => null])->save();

            return $this->createCustomer($data);
        });

        if ($result->customer !== null) {
            event(new Registered($result->customer));
            ActionLog::log(ActionLog::NEW_REGISTERED, Customer::class, $result->customer->id, null, $result->customer->id, ['ip' => $ip]);
        }

        return $result;
    }

    // The unique index on customers.email settles an address taken since the link was sent.
    private function createCustomer(array $data): RegistrationConfirmation
    {
        try {
            $customer = new Customer(array_intersect_key($data, array_flip(self::CUSTOMER_FIELDS)) + [
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
            ]);
            $customer->forceFill(array_filter(Arr::only($data, ['terms_accepted_at', 'terms_accepted_link'])))->save();
        } catch (UniqueConstraintViolationException) {
            return new RegistrationConfirmation(RegistrationConfirmation::EMAIL_TAKEN);
        }
        $customer->markEmailAsVerified();
        if (! empty($data['security_question_id']) && ! empty($data['security_answer'])) {
            $customer->setSecurityQuestion((int) $data['security_question_id'], (string) $data['security_answer']);
        }
        foreach (['origin_url', 'origin'] as $key) {
            if (! empty($data[$key])) {
                $customer->attachMetadata($key, $data[$key]);
            }
        }

        return new RegistrationConfirmation(RegistrationConfirmation::CREATED, $customer, $data['redirect'] ?? null);
    }

    private function emailIsTaken(string $email): bool
    {
        $rules = AccountEditService::rules('', true);

        return AccountEditService::uniquenessValidator(['email' => $email], ['email' => $rules['email']])->fails();
    }
}
