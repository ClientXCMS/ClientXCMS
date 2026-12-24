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

namespace App\Observers;

use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\Store\Basket\Basket;

class CustomerObserver
{
    public function updated(Customer $customer)
    {
        if ($customer->isDirty('balance') && auth('admin')->check()) {
            $old = $customer->getOriginal('balance');
            $reason = strtolower(__('global.by')).' '.auth('admin')->user()->username;
            ActionLog::log(ActionLog::BALANCE_CHANGED, Customer::class, $customer->id, auth('admin')->id(), $customer->id, ['old' => formatted_price($old), 'new' => formatted_price($customer->balance), 'reason' => $reason], ['balance' => $old], ['balance' => $customer->balance]);
        }
    }

    public function deleting(Customer $customer)
    {
        $customer->services()->lazyById()->each->releaseStockUnit();
        $customer->services()->delete();
        $customer->invoices()->delete();
        $customer->emails()->delete();
        $customer->tickets()->delete();
        $customer->getLogsAction()->delete();
        // The cascade declared on these tables never fires: the customer row is only soft deleted.
        $customer->ownedAccountAccesses()->delete();
        $customer->receivedAccountAccesses()->delete();
        $customer->accountInvitations()->delete();
        Basket::where('user_id', (string) $customer->id)->update(['user_id' => null, 'ip_address' => null]);
        $customer->update([
            'email' => 'deleted-'.$customer->id.'@clientxcms.com',
            'phone' => null,
            'address' => 'Deleted',
            'address2' => 'Deleted',
            'city' => 'Deleted',
            'state' => 'Deleted',
            'zipcode' => '00000',
            'country' => 'Deleted',
            'notes' => 'Deleted',
            'password' => 'deleted',
            'locale' => 'en',
            'region' => 'Deleted',
            'email_verified_at' => null,
            'is_confirmed' => false,
            'dark_mode' => false,
            'last_login' => null,
            'last_ip' => null,
            'balance' => 0,
            'billing_details' => null,
            'company_name' => null,
            'gdpr_compliment' => false,
            'security_question_id' => null,
            'security_question_answer' => null,
        ]);
        if ($customer->support_id) {
            $customer->update(['support_id' => null]);
        }
    }
}
