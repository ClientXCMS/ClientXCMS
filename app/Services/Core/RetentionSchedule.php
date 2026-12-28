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

namespace App\Services\Core;

use App\Models\Account\Customer;
use App\Models\Admin\Admin;
use App\Models\Admin\Role;
use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsOption;
use App\Models\Billing\CreditNote;
use App\Models\Billing\CustomItem;
use App\Models\Billing\Gateway;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Billing\InvoiceLog;
use App\Models\Billing\Subscription;
use App\Models\Helpdesk\SupportAttachment;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Personalization\Section;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\ServiceRenewals;
use App\Models\Provisioning\SubdomainHost;
use App\Models\Store\Coupon;
use App\Models\Store\Group;
use App\Models\Store\Pricing;
use App\Models\Store\Product;

/** How long a record deleted logically is kept, by model. */
class RetentionSchedule
{
    /** Claims between a trader and its customer: Code de commerce, art. L110-4 I. */
    public const CONTRACT_YEARS = 5;

    /** Erased by purge:deleted-records after CONTRACT_YEARS, in this order. */
    public const CONTRACT = [SupportAttachment::class, SupportMessage::class, SupportTicket::class, ServiceRenewals::class, Subscription::class, Service::class];

    /** Loses its identity after CONTRACT_YEARS: the tickets it answered refer to the row. */
    public const STAFF = [Admin::class];

    /** Accounting documents, kept ten years at least: Code de commerce, art. L123-22. Never erased by a task. */
    public const ACCOUNTING = [Invoice::class, InvoiceItem::class, InvoiceLog::class, CreditNote::class, CustomItem::class];

    /** Loses its identity as soon as it is deleted, see CustomerObserver. */
    public const ERASED_ON_DELETION = [Customer::class];

    /** Catalogue and configuration: no personal data, and the documents above refer to them. */
    public const CONFIGURATION = [
        CancellationReason::class, ConfigOption::class, ConfigOptionsOption::class, Coupon::class, Gateway::class, Group::class, Pricing::class,
        Product::class, Role::class, Section::class, Server::class, SubdomainHost::class, SupportDepartment::class,
    ];

    public static function models(): array
    {
        return [...self::CONTRACT, ...self::STAFF, ...self::ACCOUNTING, ...self::ERASED_ON_DELETION, ...self::CONFIGURATION];
    }
}
