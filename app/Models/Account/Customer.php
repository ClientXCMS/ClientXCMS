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

namespace App\Models\Account;

use App\Casts\CustomRawPhoneNumberCast;
use App\Contracts\Notifications\HasNotifiableVariablesInterface;
use App\Contracts\Notifications\NotifiablePlaceholderInterface;
use App\Contracts\Notifications\ProvidesMailData;
use App\Core\Gateway\BalanceType;
use App\Mail\Auth\ResetPasswordEmail;
use App\Mail\Auth\VerifyEmail;
use App\Models\ActionLog;
use App\Models\Billing\Invoice;
use App\Models\Helpdesk\SupportTicket;
use App\Models\Provisioning\Service;
use App\Models\Traits\CanBlocked;
use App\Models\Traits\CanUse2FA;
use App\Models\Traits\ChangesPassword;
use App\Models\Traits\HasMetadata;
use App\Models\Traits\HasPaymentMethods;
use App\Models\Traits\HasSecurityQuestion;
use App\Models\Traits\Loggable;
use App\Observers\CustomerObserver;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Passkeys\Passkeys;
use Laravel\Sanctum\HasApiTokens;

/**
 * @OA\Schema (
 *      schema="Customer",
 *     title="Customer",
 *     description="Customer model"
 * )
 *
 * @property int $id
 * @property string $firstname
 * @property string $lastname
 * @property string $email
 * @property string $locale
 * @property $phone
 * @property string $address
 * @property string $support_id
 * @property string|null $address2
 * @property string $city
 * @property string $country
 * @property string $region
 * @property string $zipcode
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property float $balance
 * @property Carbon|null $last_login
 * @property string|null $last_ip
 * @property int $is_confirmed
 * @property string|null $confirmation_token
 * @property int $is_deleted
 * @property Carbon|null $deleted_at
 * @property string|null $totp_secret
 * @property int $dark_mode
 * @property string|null $notes
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Account\EmailMessage> $emails
 * @property-read int|null $emails_count
 * @property-read string $full_name
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Invoice> $invoices
 * @property-read int|null $invoices_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Metadata> $metadata
 * @property-read int|null $metadata_count
 * @property-read \Illuminate\Notifications\DatabaseNotificationCollection<int, \Illuminate\Notifications\DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SupportTicket> $tickets
 * @property-read int|null $tickets_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \Laravel\Sanctum\PersonalAccessToken> $tokens
 * @property-read int|null $tokens_count
 *
 * @method static \Database\Factories\Core\CustomerFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereAddress2($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereBalance($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereCity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereConfirmationToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereCountry($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereDarkMode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereEmailVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereFirstname($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereIsConfirmed($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereIsDeleted($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereLastIp($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereLastLogin($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereLastname($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereLocale($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer wherePhone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereRegion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereRememberToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereTotpSecret($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereZipcode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer withTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer withoutTrashed()
 *
 * @property string|null $company_name
 * @property string|null $company_country
 * @property \Illuminate\Support\Carbon|null $vat_number_validated_at
 * @property string|null $billing_details
 * @property int $gdpr_compliment
 * @property \Illuminate\Support\Carbon|null $terms_accepted_at
 * @property string|null $terms_accepted_link
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereBillingDetails($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereCompanyName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereGdprCompliment($value)
 *
 * @mixin \Eloquent
 */
class Customer extends Authenticatable implements \Illuminate\Contracts\Auth\MustVerifyEmail, HasNotifiableVariablesInterface, NotifiablePlaceholderInterface, PasskeyUser, ProvidesMailData
{
    public const TYPE_INDIVIDUAL = 'individual';

    public const TYPE_BUSINESS = 'business';

    public const TYPE_ASSOCIATION = 'association';

    public const TAX_STATUS_UNKNOWN = 'unknown';

    public const TAX_STATUS_NON_TAXABLE = 'non_taxable';

    public const TAX_STATUS_TAXABLE_NOT_VAT_LIABLE = 'taxable_not_vat_liable';

    public const TAX_STATUS_VAT_LIABLE = 'vat_liable';

    // What a deleted account keeps of its owner.
    public const ERASED_IDENTITY = [
        'firstname' => 'Deleted',
        'lastname' => 'Deleted',
        'avatar_path' => null,
        'security_question_id' => null,
        'security_answer' => null,
        'remember_token' => null,
        'confirmation_token' => null,
        'totp_secret' => null,
        'terms_accepted_at' => null,
        'terms_accepted_link' => null,
    ];

    // What a deleted account keeps of its fiscal profile; its issued invoices hold their own copy.
    public const ERASED_FISCAL_PROFILE = [
        'company_name' => null,
        'legal_name' => null,
        'customer_type' => self::TYPE_INDIVIDUAL,
        'tax_subject_status' => self::TAX_STATUS_UNKNOWN,
        'is_public_entity' => false,
        'chorus_service_code' => null,
        'chorus_commitment_number' => null,
        'siren' => null,
        'siret' => null,
        'vat_number' => null,
        'vat_number_validated_at' => null,
        'tax_registration_number' => null,
        'company_country' => null,
        'rna_number' => null,
        'fiscal_profile_completed' => false,
    ];

    use CanBlocked, CanUse2FA, ChangesPassword, HasApiTokens, HasFactory, HasMetadata, HasPaymentMethods, HasSecurityQuestion, Loggable, MustVerifyEmail, Notifiable, PasskeyAuthenticatable, softDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     *
     * @OA\Property(
     *     property="email",
     *     type="string",
     *     description="Customer email"
     * )
     * @OA\Property(
     *     property="password",
     *     type="string",
     *     description="Customer password"
     * )
     * @OA\Property(
     *     property="firstname",
     *     type="string",
     *     description="Customer firstname"
     * )
     * @OA\Property(
     *     property="lastname",
     *     type="string",
     *     description="Customer lastname"
     * )
     * @OA\Property(
     *     property="phone",
     *     type="string",
     *     description="Customer phone"
     * )
     * @OA\Property(
     *     property="address",
     *     type="string",
     *     description="Customer address"
     * )
     * @OA\Property(
     *     property="address2",
     *     type="string",
     *     description="Customer address line 2"
     * )
     * @OA\Property(
     *     property="city",
     *     type="string",
     *     description="Customer city"
     * )
     * @OA\Property(
     *     property="country",
     *     type="string",
     *     description="Customer country"
     * )
     * @OA\Property(
     *     property="locale",
     *     type="string",
     *     description="Customer locale"
     * )
     * @OA\Property(
     *     property="region",
     *     type="string",
     *     description="Customer region"
     * )
     * @OA\Property(
     *     property="zipcode",
     *     type="string",
     *     description="Customer zipcode"
     * )
     * @OA\Property(
     *     property="email_verified_at",
     *     type="string",
     *     format="date-time",
     *     description="Customer email verification timestamp"
     * )
     * @OA\Property(
     *     property="is_confirmed",
     *     type="boolean",
     *     description="Customer confirmation status"
     * )
     * @OA\Property(
     *     property="is_deleted",
     *     type="boolean",
     *     description="Customer deletion status"
     * )
     * @OA\Property(
     *     property="dark_mode",
     *     type="boolean",
     *     description="Customer theme mode"
     * )
     * @OA\Property(
     *     property="last_login",
     *     type="string",
     *     format="date-time",
     *     description="Last login timestamp"
     * )
     * @OA\Property(
     *     property="last_ip",
     *     type="string",
     *     description="Last login IP address"
     * )
     * @OA\Property(
     *     property="company_name",
     *     type="string",
     *     description="Customer company name"
     * )
     * @OA\Property(
     *     property="billing_details",
     *     type="string",
     *     description="Customer billing details"
     * * )
     * @OA\Property(
     *     property="gdpr_compliment",
     *     type="boolean",
     *     description="Indicates if the customer has given GDPR consent"
     * )
     */
    protected $fillable = [
        'email',
        'password',
        'firstname',
        'lastname',
        'email',
        'phone',
        'support_id',
        'address',
        'address2',
        'city',
        'country',
        'region',
        'zipcode',
        'email_verified_at',
        'is_confirmed',
        'is_deleted',
        'last_login',
        'dark_mode',
        'last_ip',
        'notes',
        'balance',
        'locale',
        'billing_details',
        'company_name',
        'customer_type',
        'tax_subject_status',
        'is_public_entity',
        'chorus_service_code',
        'chorus_commitment_number',
        'fiscal_profile_completed',
        'legal_name',
        'siren',
        'siret',
        'vat_number',
        'tax_registration_number',
        'company_country',
        'rna_number',
        'avatar_path',
        'gdpr_compliment',
        'security_question_id',
        'security_answer',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $customer) {
            // A VIES confirmation, and the company country it gave, only hold for the number it was given for.
            if ($customer->isDirty('vat_number') && $customer->getOriginal('vat_number_validated_at') !== null
                && ! $customer->isDirty('vat_number_validated_at')) {
                $vatNumbers = app(\App\Services\Billing\VatNumberValidator::class);
                if ($vatNumbers->normalize($customer->vat_number) !== $vatNumbers->normalize($customer->getOriginal('vat_number'))) {
                    $customer->vat_number_validated_at = null;
                    if (! $customer->isDirty('company_country')) {
                        $customer->company_country = null;
                    }
                }
            }
            $legalNameChanged = $customer->isDirty('legal_name');
            $companyNameChanged = $customer->isDirty('company_name');

            if ($legalNameChanged) {
                $customer->company_name = $customer->legal_name;
            } elseif ($companyNameChanged) {
                $customer->legal_name = $customer->company_name;
                if (filled($customer->company_name)) {
                    $customer->customer_type = self::TYPE_BUSINESS;
                    $customer->fiscal_profile_completed = app(\App\Services\Billing\FiscalProfileService::class)->isComplete($customer);
                } else {
                    $customer->fiscal_profile_completed = false;
                }
            }
        });
        static::deleting(function (self $customer) {
            $customer->tokens()->delete();
        });
        static::forceDeleted(fn (self $customer) => app(\App\Services\Account\AvatarService::class)->purge($customer));
    }

    protected $attributes = [
        'dark_mode' => false,
        'balance' => 0,
        'country' => 'FR',
        'locale' => 'fr_FR',
        'gdpr_compliment' => false,
        'tax_subject_status' => self::TAX_STATUS_UNKNOWN,
        'is_public_entity' => false,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'updated_at',
        'last_ip',
        'security_answer',
        'terms_accepted_at',
        'terms_accepted_link',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'fiscal_profile_completed' => 'boolean',
        'is_public_entity' => 'boolean',
        'vat_number_validated_at' => 'datetime',
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'last_login' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'phone' => CustomRawPhoneNumberCast::class.':FR',
        'balance' => 'decimal:2',
    ];

    public static function boot()
    {
        parent::boot();
        static::observe(CustomerObserver::class);
    }

    public static function sumCustomers()
    {
        return Service::countCustomers();
    }

    public function sendEmailVerificationNotification()
    {
        $this->notify(new VerifyEmail($this));
    }

    public function sendPasswordResetNotification($token)
    {
        $this->notify(new ResetPasswordEmail($token));
    }

    public function markEmailAsVerified()
    {
        return $this->forceFill([
            'email_verified_at' => $this->freshTimestamp(),
            'is_confirmed' => true,
        ])->save();
    }

    public function emails()
    {
        return $this->hasMany(EmailMessage::class, 'recipient_id');
    }

    public function services(bool $hidden = false)
    {
        if (! $hidden) {
            return $this->hasMany(Service::class, 'customer_id')->whereNot('status', Service::STATUS_HIDDEN);
        }

        return $this->hasMany(Service::class, 'customer_id');
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'customer_id');
    }

    public function creditNotes()
    {
        return $this->hasMany(\App\Models\Billing\CreditNote::class, 'customer_id');
    }

    public function tickets()
    {
        return $this->hasMany(SupportTicket::class, 'customer_id');
    }

    public function customerNotes()
    {
        return $this->hasMany(CustomerNote::class, 'customer_id');
    }

    public function ownedAccountAccesses()
    {
        return $this->hasMany(CustomerAccountAccess::class, 'owner_customer_id');
    }

    public function receivedAccountAccesses()
    {
        return $this->hasMany(CustomerAccountAccess::class, 'sub_customer_id');
    }

    public function accountInvitations()
    {
        return $this->hasMany(CustomerAccountInvitation::class, 'owner_customer_id');
    }

    public function pendingAccountInvitations()
    {
        return $this->accountInvitations()
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
    }

    protected static function newFactory()
    {
        return \Database\Factories\Core\CustomerFactory::new();
    }

    public function getFullNameAttribute(): string
    {
        return $this->firstname.' '.$this->lastname;
    }

    public function getPasskeyDisplayName(): string
    {
        return trim($this->full_name) ?: $this->email;
    }

    public function getPasskeyUsername(): string
    {
        return $this->email;
    }

    /**
     * Get the passkeys associated with the user.
     *
     * @param  \Laravel\Passkeys\Passkey  $passkey
     * @return HasMany<Passkey, Model>
     *
     * @phpstan-return HasMany<Passkey, Model>
     */
    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkeys::passkeyModel(), 'user_id');
    }

    public function excerptFullName(int $length = 24): string
    {
        return \Str::limit($this->fullName, $length);
    }

    /**
     * @return list<string> permissions this customer can share on their services
     */
    public function shareableServicePermissions(): array
    {
        return CustomerAccountAccess::servicePermissions($this->services(true)->distinct()->orderBy('type')->pluck('type'));
    }

    public function hasServicePermission(Service $service, string $permission)
    {
        if ($service->status === Service::STATUS_HIDDEN) {
            return false;
        }
        if ($service->customer_id == $this->id) {
            return true;
        }
        // Delegated access stops while the owner account is banned or suspended.
        if ($service->customer === null || $service->customer->isBlocked()) {
            return false;
        }

        return $this->receivedAccountAccesses()
            ->where('owner_customer_id', $service->customer_id)
            ->whereJsonContains('permissions', $permission)
            ->where(function ($query) use ($service) {
                $query->where('all_services', true)
                    ->orWhereHas('services', function ($services) use ($service) {
                        $services->whereKey($service->id);
                    });
            })
            ->exists();
    }

    public function hasInvoicePermission(Invoice $invoice, string $permission)
    {
        if ($invoice->isDraft()) {
            return false;
        }
        if ($invoice->customer_id == $this->id) {
            return true;
        }
        // Delegated access stops while the owner account is banned or suspended.
        if ($invoice->customer === null || $invoice->customer->isBlocked()) {
            return false;
        }

        return $this->receivedAccountAccesses()
            ->where('owner_customer_id', $invoice->customer_id)
            ->whereJsonContains('permissions', $permission)
            ->exists();
    }

    public function canPayInvoiceWithGateway(Invoice $invoice, string $gatewayUuid): bool
    {
        // The balance gateway spends the owner's credit: sub-users need invoice.balance as well.
        return $gatewayUuid !== BalanceType::UUID || $this->hasInvoicePermission($invoice, 'invoice.balance');
    }

    public function getConfirmationUrl()
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addMinutes(Config::get('auth.verification.expire', 60)),
            [
                'id' => $this->getKey(),
                'hash' => sha1($this->getEmailForVerification()),
            ]
        );
    }

    public function supportRelatedItems()
    {
        return $this->invoices->where('status', '!=', Invoice::STATUS_DRAFT)->concat($this->services)->mapWithKeys(function ($item) {
            return [$item->relatedType().'-'.$item->relatedId() => $item->relatedName()];
        })->put('none', __('helpdesk.support.create.relatednone'));
    }

    public function initials()
    {
        return $this->firstname[0].$this->lastname[0];
    }

    public function notify($instance)
    {
        try {
            app(Dispatcher::class)->send($this, $instance);
            \Cache::forget('notification_error');
        } catch (\Exception $e) {
            \Cache::put('notification_error', $e->getMessage().' | Date : '.date('Y-m-d H:i:s'), 3600 * 24);
        }
    }

    public function addFund(float $amount, ?string $reason = null)
    {
        $old = $this->balance;
        // Atomic balance update: a single SQL UPDATE prevents lost-update races
        // where two parallel requests both read the same starting balance and
        // overwrite each other. We still wrap in a transaction so the audit log
        // is consistent with the actual write.
        \DB::transaction(function () use ($amount) {
            static::where('id', $this->id)->update(['balance' => \DB::raw('balance + '.(float) $amount)]);
            $this->refresh();
        });
        if ($reason !== null) {
            $reason = ' '.strtolower(__('global.for')).' '.$reason;
            ActionLog::log(ActionLog::BALANCE_CHANGED, self::class, $this->id, current_staff()?->id, $this->id, ['old' => formatted_price($old), 'new' => formatted_price($this->balance), 'reason' => $reason], ['balance' => $old], ['balance' => $this->balance]);
        }
    }

    /**
     * Atomically debit the customer's balance. Returns true if the debit
     * succeeded, false if there are not enough funds (or another concurrent
     * request drained the balance first). Used by the Balance gateway and
     * the addBalance() flow to defeat lost-update races between two parallel
     * invoice payments.
     */
    public function tryDeductBalance(float $amount, ?string $reason = null): bool
    {
        if ($amount <= 0) {
            return false;
        }
        $affected = static::where('id', $this->id)
            ->where('balance', '>=', $amount)
            ->update(['balance' => \DB::raw('balance - '.(float) $amount)]);
        if ($affected === 0) {
            return false;
        }
        $old = $this->balance;
        $this->refresh();
        if ($reason !== null) {
            $reason = ' '.strtolower(__('global.for')).' '.$reason;
            ActionLog::log(ActionLog::BALANCE_CHANGED, self::class, $this->id, current_staff()?->id, $this->id, ['old' => formatted_price($old), 'new' => formatted_price($this->balance), 'reason' => $reason], ['balance' => $old], ['balance' => $this->balance]);
        }

        return true;
    }

    public function getBadgeColor()
    {
        if ($this->isBanned()) {
            return 'red';
        }
        if ($this->isSuspended() || ! $this->is_confirmed) {
            return 'yellow';
        }

        return 'green';
    }

    public function getNotificationVariables(): array
    {
        return [
            '%customer_name%' => $this->fullname,
            '%customer_email%' => $this->email,
            '%customer_phone%' => $this->phone,
            '%customer_address%' => $this->address,
            '%customer_address2%' => $this->address2,
            '%customer_city%' => $this->city,
            '%customer_country%' => $this->country,
            '%customer_region%' => $this->region,
            '%customer_zipcode%' => $this->zipcode,
            '%customer_locale%' => $this->locale,
            '%customer_firstname%' => $this->firstname,
            '%customer_lastname%' => $this->lastname,
        ];
    }

    public function toMailData(?string $locale = null): array
    {
        return [
            'firstname' => $this->firstname,
            'lastname' => $this->lastname,
            'full_name' => $this->fullname,
            'email' => $this->email,
            // Cast to an object by the model; a template may only receive a scalar.
            'phone' => $this->phone ? (string) $this->phone : null,
            'city' => $this->city,
            'country' => $this->country,
            'locale' => $this->locale,
        ];
    }

    public static function getNotificationContextVariables(): array
    {
        return [
            '%customer_name%',
            '%customer_email%',
            '%customer_phone%',
            '%customer_address%',
            '%customer_address2%',
            '%customer_city%',
            '%customer_country%',
            '%customer_region%',
            '%customer_zipcode%',
            '%customer_locale%',
            '%customer_firstname%',
            '%customer_lastname%',
        ];
    }

    public function getPendingInvoices()
    {
        return $this->invoices()->where('status', 'pending')->get();
    }

    public function getPendingInvoicesArray()
    {
        return $this->getPendingInvoices()->mapWithKeys(function (Invoice $invoice) {
            return [
                $invoice->id => __('global.invoice').' - '.$invoice->invoice_number,
            ];
        });
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function generateBillingAddress()
    {
        return [
            'firstname' => e($this->firstname),
            'lastname' => e($this->lastname),
            'company_name' => e($this->company_name),
            'address' => e($this->address),
            'address2' => e($this->address2),
            'city' => e($this->city),
            'country' => e($this->country),
            'region' => e($this->region),
            'zipcode' => e($this->zipcode),
            'phone' => e($this->phone),
            'email' => e($this->email),
            'billing_details' => e($this->billing_details),
            'customer_type' => $this->customer_type,
            'legal_name' => e($this->legal_name),
            'siren' => $this->siren,
            'siret' => $this->siret,
            'vat_number' => $this->vat_number,
            'tax_registration_number' => $this->tax_registration_number,
            'company_country' => $this->company_country,
            'rna_number' => $this->rna_number,
            'tax_subject_status' => $this->tax_subject_status,
        ];
    }

    public function hasCompleteFiscalProfile(): bool
    {
        if (! $this->fiscal_profile_completed) {
            return false;
        }

        return app(\App\Services\Billing\FiscalProfileService::class)->isComplete($this);
    }

    /**
     * Check if customer is trusted based on account age and service count.
     * Used for review auto-publication (Option 4).
     */
    public function isTrustedForReviews(): bool
    {
        // If trusted client feature is disabled, always return false
        if (! setting('reviews_trusted_client_enabled', false)) {
            return false;
        }

        // Check account age
        $minMonths = (int) setting('reviews_trusted_client_min_months', 6);
        $accountAgeInMonths = $this->created_at->diffInMonths(now());

        if ($accountAgeInMonths < $minMonths) {
            return false;
        }

        // Check active service count
        $minServices = (int) setting('reviews_trusted_client_min_services', 3);
        $activeServicesCount = $this->services()
            ->where('status', 'active')
            ->count();

        if ($activeServicesCount < $minServices) {
            return false;
        }

        return true;
    }
}
