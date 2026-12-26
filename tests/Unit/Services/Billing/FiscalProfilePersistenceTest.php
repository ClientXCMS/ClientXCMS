<?php

namespace Tests\Unit\Services\Billing;

use App\Models\Account\Customer;
use App\Models\Billing\Invoice;
use App\Services\Billing\FiscalProfileService;
use App\Services\Store\TaxesService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FiscalProfilePersistenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('firstname')->default('Test');
            $table->string('lastname')->default('Customer');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->boolean('dark_mode')->default(false);
            $table->decimal('balance', 12, 2)->default(0);
            $table->string('locale')->default('fr_FR');
            $table->boolean('gdpr_compliment')->default(false);
            $table->string('customer_type')->default('individual');
            $table->string('tax_subject_status')->default('unknown');
            $table->boolean('is_public_entity')->default(false);
            $table->string('chorus_service_code', 100)->nullable();
            $table->string('chorus_commitment_number', 100)->nullable();
            $table->boolean('fiscal_profile_completed')->default(false);
            $table->string('company_name')->nullable();
            $table->string('legal_name')->nullable();
            $table->string('siren', 9)->nullable();
            $table->string('siret', 14)->nullable();
            $table->string('vat_number')->nullable();
            $table->timestamp('vat_number_validated_at')->nullable();
            $table->string('tax_registration_number')->nullable();
            $table->string('company_country', 2)->nullable();
            $table->string('rna_number', 10)->nullable();
            $table->string('address')->default('1 rue du Test');
            $table->string('address2')->nullable();
            $table->string('zipcode')->default('75001');
            $table->string('city')->default('Paris');
            $table->string('region')->default('Île-de-France');
            $table->string('country')->default('FR');
            $table->string('billing_details')->nullable();
            $table->timestamps();
        });
        Schema::create('action_logs', function (Blueprint $table) {
            $table->id();
            foreach (['customer_id', 'staff_id', 'action', 'model', 'model_id', 'payload'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('action_log_entries', function (Blueprint $table) {
            $table->id();
            foreach (['action_log_id', 'attribute', 'old_value', 'new_value'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });
    }

    public function test_legacy_company_name_is_synchronized_to_the_canonical_name(): void
    {
        $customer = Customer::create(['company_name' => 'Legacy SAS', 'siren' => '123456789']);
        $this->assertSame('Legacy SAS', $customer->legal_name);
        $this->assertSame(Customer::TYPE_BUSINESS, $customer->customer_type);
        $this->assertTrue($customer->fiscal_profile_completed);
    }

    public function test_legal_name_wins_and_the_complete_profile_is_saved_atomically(): void
    {
        $customer = Customer::create();
        $customer = (new FiscalProfileService)->update($customer, [
            'customer_type' => 'business', 'legal_name' => 'Canonical SAS', 'company_name' => 'Legacy value',
            'siren' => '123456789', 'address' => '2 rue du Test', 'zipcode' => '69001',
            'city' => 'Lyon', 'region' => 'Auvergne-Rhône-Alpes', 'country' => 'FR',
            'billing_details' => 'Référence client 42',
        ]);
        $this->assertSame('Canonical SAS', $customer->legal_name);
        $this->assertSame('Canonical SAS', $customer->company_name);
        $this->assertSame('Référence client 42', $customer->billing_details);
        $this->assertTrue($customer->fiscal_profile_completed);
    }

    public function test_company_country_is_kept_for_a_company_and_cleared_for_an_individual(): void
    {
        setting()->set('store_vat_rate', TaxesService::VAT_RATE_BY_COMPANY_COUNTRY);
        $customer = (new FiscalProfileService)->update(Customer::create(), [
            'customer_type' => 'business', 'legal_name' => 'Example GmbH', 'tax_registration_number' => 'DE123456789',
            'company_country' => 'DE', 'address' => '2 rue du Test', 'zipcode' => '69001',
            'city' => 'Lyon', 'region' => 'Auvergne-Rhône-Alpes', 'country' => 'FR', 'siren' => '123456789',
        ], byStaff: true);
        $this->assertSame('DE', $customer->company_country);

        $invoice = new Invoice(['currency' => 'EUR', 'paymethod' => 'stripe']);
        $invoice->setRelation('customer', $customer);
        $invoice->billing_address = $customer->generateBillingAddress();
        $this->assertSame('DE', (new FiscalProfileService)->snapshot($invoice)['tax']['country']);

        $customer = (new FiscalProfileService)->update($customer, ['customer_type' => 'individual'], byStaff: true);
        $this->assertNull($customer->company_country);
    }

    private function businessWithVatNumber(string $vatNumber): array
    {
        return [
            'customer_type' => 'business', 'legal_name' => 'Example SARL', 'vat_number' => $vatNumber,
            'address' => '1 rue du Test', 'zipcode' => '75001', 'city' => 'Paris', 'region' => 'Île-de-France',
            'country' => 'FR', 'siren' => '123456789',
        ];
    }

    public function test_a_vat_number_vies_confirms_stores_the_vies_country(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'BE', 'valid' => true])]);

        $customer = (new FiscalProfileService)->update(Customer::create(), $this->businessWithVatNumber('BE0123456789'));

        $this->assertNotNull($customer->vat_number_validated_at);
        $this->assertSame('BE', $customer->company_country);
    }

    public function test_a_company_country_sent_by_the_customer_is_ignored(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'DE', 'valid' => true])]);
        $service = new FiscalProfileService;

        $customer = $service->update(Customer::create(), ['company_country' => 'LU'] + $this->businessWithVatNumber('DE123456789'));
        $this->assertSame('DE', $customer->company_country);

        $customer = $service->update(Customer::create(), ['company_country' => 'LU'] + $this->businessWithVatNumber(''));
        $this->assertNull($customer->company_country);
    }

    public function test_a_staff_override_is_kept_when_the_customer_saves_again(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'DE', 'valid' => true])]);
        $service = new FiscalProfileService;
        $customer = $service->update(Customer::create(), ['company_country' => 'AT'] + $this->businessWithVatNumber('DE123456789'), byStaff: true);
        $this->assertSame('AT', $customer->company_country);

        $customer = $service->update($customer, ['city' => 'Lyon'] + $this->businessWithVatNumber('DE123456789'));

        $this->assertSame('AT', $customer->company_country);
    }

    public function test_staff_leaving_the_country_empty_gets_the_vies_country(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['countryCode' => 'EL', 'valid' => true])]);

        $customer = (new FiscalProfileService)->update(Customer::create(), ['company_country' => ''] + $this->businessWithVatNumber('EL123456789'), byStaff: true);

        $this->assertSame('GR', $customer->company_country);
    }

    public function test_a_new_vat_number_replaces_the_country_it_gave(): void
    {
        Http::fake(fn ($request) => Http::response(['countryCode' => $request['countryCode'], 'valid' => true]));
        $service = new FiscalProfileService;
        $customer = $service->update(Customer::create(), $this->businessWithVatNumber('DE123456789'));

        $customer = $service->update($customer, $this->businessWithVatNumber('BE0123456789'));
        $this->assertSame('BE', $customer->company_country);

        $customer = $service->update($customer, $this->businessWithVatNumber(''));
        $this->assertNull($customer->company_country);
        $this->assertNull($customer->vat_number_validated_at);
    }

    public function test_a_vat_number_vies_rejects_is_refused(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['valid' => false])]);
        $customer = Customer::create();

        try {
            (new FiscalProfileService)->update($customer, $this->businessWithVatNumber('LU00000000'));
            $this->fail('An invalid VAT number must be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('vat_number', $exception->errors());
        }
        $this->assertNull($customer->fresh()->vat_number);
        $this->assertNull($customer->fresh()->company_country);
    }

    public function test_a_vies_timeout_accepts_the_number_without_deducing_the_country(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::failedConnection()]);

        $customer = (new FiscalProfileService)->update(Customer::create(), $this->businessWithVatNumber('LU12345678'));

        $this->assertSame('LU12345678', $customer->vat_number);
        $this->assertNull($customer->vat_number_validated_at);
        $this->assertNull($customer->company_country);
    }

    public function test_a_disabled_check_never_calls_vies_nor_deduces_the_country(): void
    {
        setting()->set('billing_vies_check', false);
        Http::fake();

        $customer = (new FiscalProfileService)->update(Customer::create(), $this->businessWithVatNumber('LU12345678'));

        Http::assertNothingSent();
        $this->assertNull($customer->vat_number_validated_at);
        $this->assertNull($customer->company_country);
    }

    public function test_an_unchanged_validated_number_is_not_checked_again(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['valid' => true])]);
        $service = new FiscalProfileService;
        $customer = $service->update(Customer::create(), $this->businessWithVatNumber('DE123456789'));

        $customer = $service->update($customer, ['city' => 'Lyon'] + $this->businessWithVatNumber('DE 123 456 789'));

        Http::assertSentCount(1);
        $this->assertNotNull($customer->vat_number_validated_at);
    }

    public function test_changing_the_vat_number_elsewhere_drops_the_confirmation_and_its_country(): void
    {
        Http::fake(['ec.europa.eu/*' => Http::response(['valid' => true])]);
        $customer = (new FiscalProfileService)->update(Customer::create(), $this->businessWithVatNumber('DE123456789'));

        $customer->update(['vat_number' => 'LU12345678']);

        $this->assertNull($customer->fresh()->vat_number_validated_at);
        $this->assertNull($customer->fresh()->company_country);
    }

    public function test_additional_billing_details_are_frozen_in_the_snapshot(): void
    {
        $customer = Customer::create(['billing_details' => 'Purchase order 42']);
        $invoice = new Invoice(['currency' => 'EUR', 'paymethod' => 'stripe']);
        $invoice->setRelation('customer', $customer);
        $invoice->billing_address = $customer->generateBillingAddress();

        $snapshot = (new FiscalProfileService)->snapshot($invoice);
        $customer->billing_details = 'Changed later';

        $this->assertSame('Purchase order 42', $snapshot['buyer']['additional_details']);
    }

    public function test_association_qualification_is_persisted_and_frozen_in_the_snapshot(): void
    {
        $customer = Customer::create();
        $customer = (new FiscalProfileService)->update($customer, [
            'customer_type' => Customer::TYPE_ASSOCIATION,
            'tax_subject_status' => Customer::TAX_STATUS_NON_TAXABLE,
            'legal_name' => 'Association Exemple',
            'rna_number' => 'W123456789',
            'address' => '1 rue du Test',
            'zipcode' => '75001',
            'city' => 'Paris',
            'region' => 'Île-de-France',
            'country' => 'FR',
        ]);
        $invoice = new Invoice(['currency' => 'EUR', 'paymethod' => 'stripe']);
        $invoice->setRelation('customer', $customer);
        $invoice->billing_address = $customer->generateBillingAddress();

        $snapshot = (new FiscalProfileService)->snapshot($invoice);

        $this->assertTrue($customer->fiscal_profile_completed);
        $this->assertSame('W123456789', $snapshot['buyer']['rna_number']);
        $this->assertSame(Customer::TAX_STATUS_NON_TAXABLE, $snapshot['buyer']['tax_subject_status']);
        $this->assertSame(FiscalProfileService::ROUTING_EREPORTING, $snapshot['tax']['electronic_routing']);
    }

    public function test_pdf_fiscal_parties_prefer_the_frozen_snapshot(): void
    {
        $customer = Customer::create([
            'customer_type' => Customer::TYPE_ASSOCIATION,
            'legal_name' => 'Nom actuel',
            'address' => 'Adresse actuelle',
        ]);
        $invoice = new Invoice(['currency' => 'EUR', 'paymethod' => 'stripe']);
        $invoice->setRelation('customer', $customer);
        $invoice->billing_address = $customer->generateBillingAddress();
        $invoice->billing_snapshot = [
            'seller' => ['legal_name' => 'Vendeur figé', 'address' => '10 rue du Vendeur', 'siren' => '123456789'],
            'buyer' => [
                'type' => Customer::TYPE_ASSOCIATION,
                'legal_name' => 'Association figée',
                'rna_number' => 'W123456789',
                'address' => ['address' => '20 rue Figée', 'zipcode' => '59000', 'city' => 'Lille', 'country' => 'FR'],
            ],
        ];

        $parties = $invoice->fiscalPartiesForPdf();

        $this->assertSame('Vendeur figé', $parties['seller']['legal_name']);
        $this->assertSame('Association figée', $parties['buyer']['legal_name']);
        $this->assertSame('W123456789', $parties['buyer']['rna_number']);
        $this->assertSame('20 rue Figée', $parties['buyer']['address']);
    }

    /**
     * FiscalProfileService::snapshot() stores the seller address as an array,
     * which is the shape real invoices carry.
     */
    private function invoiceWithRealSnapshot(): Invoice
    {
        $customer = Customer::create(['legal_name' => 'Client', 'address' => 'Adresse actuelle']);
        $invoice = new Invoice(['currency' => 'EUR', 'paymethod' => 'stripe']);
        $invoice->setRelation('customer', $customer);
        $invoice->billing_address = $customer->generateBillingAddress();
        $invoice->billing_snapshot = [
            'seller' => [
                'legal_name' => 'Vendeur figé',
                'address' => [
                    'address' => '10 rue du Vendeur',
                    'address2' => 'Bâtiment B',
                    'zipcode' => '75001',
                    'city' => 'Paris',
                    'country' => 'FR',
                ],
            ],
            'buyer' => [
                'legal_name' => 'Client figé',
                'address' => ['address' => '20 rue Figée', 'zipcode' => '59000', 'city' => 'Lille', 'country' => 'FR'],
            ],
        ];

        return $invoice;
    }

    public function test_seller_address_is_always_a_string_whatever_the_snapshot_shape(): void
    {
        $parties = $this->invoiceWithRealSnapshot()->fiscalPartiesForPdf();

        $this->assertSame('10 rue du Vendeur', $parties['seller']['address']);
        $this->assertSame('75001', $parties['seller']['zipcode']);
        $this->assertSame('Paris', $parties['seller']['city']);
    }

    public function test_invoice_pdf_partial_renders_with_a_snapshot_seller_address(): void
    {
        $parties = $this->invoiceWithRealSnapshot()->fiscalPartiesForPdf();

        $html = view('front.billing.partials.fiscal-parties', ['fiscalParties' => $parties])->render();

        $this->assertStringContainsString('10 rue du Vendeur', $html);
        $this->assertStringContainsString('20 rue Figée', $html);
    }

    public function test_invoice_web_partial_shows_a_plain_string_seller_address(): void
    {
        $customer = Customer::create(['legal_name' => 'Client', 'address' => 'Adresse actuelle']);
        $invoice = new Invoice(['currency' => 'EUR', 'paymethod' => 'stripe']);
        $invoice->setRelation('customer', $customer);
        $invoice->billing_address = $customer->generateBillingAddress();
        $invoice->billing_snapshot = [
            'seller' => ['legal_name' => 'Vendeur', 'address' => '3 rue Sans Instantané'],
            'buyer' => ['legal_name' => 'Client'],
        ];

        $parties = $invoice->fiscalPartiesForPdf();
        $html = view('front.billing.partials.fiscal-party-web', [
            'party' => $parties['seller'],
            'role' => 'seller',
        ])->render();

        $this->assertStringContainsString('3 rue Sans Instantané', $html);
    }
}
