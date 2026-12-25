<?php

namespace Tests\Feature\Architecture;

use App\Http\Controllers\Api\AbstractApiController;
use App\Http\Middleware\WithoutCredentials;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Models\ActionLogEntries;
use App\Models\Admin\Admin;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceItem;
use App\Models\Helpdesk\SupportAttachment;
use App\Models\Helpdesk\SupportComment;
use App\Models\Helpdesk\SupportDepartment;
use App\Models\Helpdesk\SupportMessage;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Metadata;
use App\Models\Provisioning\CancellationReason;
use App\Models\Provisioning\ConfigOptionService;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\Service;
use App\Models\Provisioning\SubdomainHost;
use App\Models\Store\Coupon;
use App\Models\Store\CouponUsage;
use App\Models\Store\Group;
use App\Models\Store\Pricing;
use App\Models\Store\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * The application API returns whole models: each column it returns is listed here.
 * A new column is either added to the list, or to the `$hidden` of its model.
 */
class ApplicationApiFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const FIELDS = [
        Customer::class => 'address address2 avatar_path balance billing_details chorus_commitment_number chorus_service_code city company_country company_name country created_at customer_type dark_mode deleted_at email email_verified_at firstname fiscal_profile_completed gdpr_compliment id is_confirmed is_deleted is_public_entity last_login lastname legal_name locale notes phone region rna_number security_question_id siren siret tax_registration_number tax_subject_status vat_number vat_number_validated_at zipcode',
        ActionLog::class => 'action created_at customer_id id model model_id payload staff_id updated_at',
        ActionLogEntries::class => 'action_log_id attribute id new_value old_value',
        Invoice::class => 'balance balance_returned_at billing_address billing_snapshot created_at currency customer_id deleted_at due_date external_id fees id invoice_number issued_at notes paid_at paid_from_balance payment_method_id paymethod pdf_sha256 setupfees status subtotal tax total updated_at uuid',
        InvoiceItem::class => 'cancelled_at created_at data deleted_at delivered_at delivering_at description discount id invoice_id name operation_category parent_id quantity refunded_at related_id tax_category tax_exemption_reason type unit_original_price unit_original_setupfees unit_price_ht unit_price_ttc unit_setup_ht unit_setup_ttc updated_at vat_rate',
        SupportAttachment::class => 'admin_id created_at customer_id deleted_at filename id message_id mime path size ticket_id updated_at',
        SupportComment::class => 'admin_id comment created_at id ticket_id updated_at',
        SupportDepartment::class => 'created_at deleted_at description icon id name sla_first_response_minutes sla_resolution_minutes staff_subscribers updated_at',
        SupportMessage::class => 'admin_id created_at customer_id deleted_at edited_at id message read_at ticket_id updated_at',
        SupportTicket::class => 'assigned_to close_reason closed_at closed_by closed_by_id created_at customer_id deleted_at department_id first_response_at first_response_due_at id priority related_id related_type resolution_due_at sla_breached_notified_at staff_subscribers status subject updated_at uuid',
        Metadata::class => 'created_at id key model_id model_type updated_at value',
        CancellationReason::class => 'cancellation_mode created_at deleted_at id reason status updated_at',
        ConfigOptionService::class => 'config_option_id created_at expires_at id key service_id updated_at value',
        Server::class => 'address created_at deleted_at hostname id maxaccounts name port status type updated_at',
        Service::class => 'billing cancellation_reason_id cancelled_at cancelled_reason created_at currency customer_id data deleted_at delivery_attempts delivery_errors description expires_at id invoice_id is_cancelled max_renewals name notes price_ttc product_id renewals server_id status suspend_reason suspended_at trial_ends_at type updated_at uuid',
        SubdomainHost::class => 'created_at deleted_at domain groups id products updated_at',
        Coupon::class => 'applied_month code created_at customer_id deleted_at end_at first_order_only free_setup id is_global max_uses max_uses_per_customer minimum_order_amount products_required start_at type unique_use updated_at usages',
        CouponUsage::class => 'amount coupon_id created_at customer_id id updated_at used_at',
        Group::class => 'badge_color badge_icon badge_title created_at deleted_at description id image name parent_id pinned slug sort_order status updated_at',
        Pricing::class => 'annually biennially currency deleted_at id monthly onetime quarterly related_id related_type semiannually setup_annually setup_biennially setup_monthly setup_onetime setup_quarterly setup_semiannually setup_triennially setup_weekly triennially weekly',
        Product::class => 'created_at deleted_at description group_id id image name pinned sort_order status stock type updated_at',
    ];

    public function test_each_model_returns_the_listed_columns_only(): void
    {
        $returned = [];
        foreach ($this->returnedModels() as $class) {
            $model = new $class;
            $columns = array_diff(Schema::getColumnListing($model->getTable()), $model->getHidden());
            $columns = array_filter($columns, fn (string $column) => ! WithoutCredentials::namesCredential($column));
            sort($columns);
            $returned[$class] = implode(' ', $columns);
        }
        ksort($returned);

        $this->assertSame(self::FIELDS, $returned);
    }

    /** @return list<class-string<Model>> the model of each resource, and the models of its includes */
    private function returnedModels(): array
    {
        $models = [];
        foreach (File::allFiles(app_path('Http/Controllers/Api')) as $file) {
            $class = 'App\\Http\\Controllers\\Api\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (! is_subclass_of($class, AbstractApiController::class)) {
                continue;
            }
            $defaults = (new ReflectionClass($class))->getDefaultProperties();
            $models[] = $defaults['model'];
            foreach ($defaults['relations'] as $relation) {
                $models[] = (new $defaults['model'])->{$relation}()->getRelated()::class;
            }
        }

        // A member of the staff is reduced to four fields wherever it is loaded, see StaffExposureTest.
        return array_values(array_diff(array_unique($models), [Admin::class]));
    }
}
