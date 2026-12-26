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

namespace App\Http\Controllers\Api\Client;

use App\Helpers\Countries;
use App\Http\Controllers\Controller;
use App\Models\Account\Customer;
use App\Models\ActionLog;
use App\Rules\Valid2FACodeRule;
use App\Services\Account\AccountDeletionException;
use App\Services\Account\AccountDeletionService;
use App\Services\Account\AccountEditService;
use App\Services\Billing\FiscalProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PragmaRX\Google2FAQRCode\Google2FA;

/**
 * @OA\Tag(
 *     name="Customer Profile",
 *     description="Profile management endpoints for customer API"
 * )
 */
class ProfileController extends Controller
{
    /**
     * @OA\Get(
     *     path="/client/profile",
     *     summary="Get current user profile",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\Response(
     *         response=200,
     *         description="Profile data",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="data", type="object",
     *                 @OA\Property(property="id", type="integer"),
     *                 @OA\Property(property="email", type="string"),
     *                 @OA\Property(property="firstname", type="string"),
     *                 @OA\Property(property="lastname", type="string"),
     *                 @OA\Property(property="address", type="string"),
     *                 @OA\Property(property="city", type="string"),
     *                 @OA\Property(property="country", type="string"),
     *                 @OA\Property(property="phone", type="string"),
     *                 @OA\Property(property="balance", type="number"),
     *                 @OA\Property(property="two_factor_enabled", type="boolean"),
     *                 @OA\Property(property="created_at", type="string", format="date-time")
     *             )
     *         )
     *     )
     * )
     */
    public function show(Request $request, FiscalProfileService $fiscalProfiles): JsonResponse
    {
        $customer = $request->user();

        return response()->json([
            'data' => [
                'id' => $customer->id,
                'email' => $customer->email,
                'firstname' => $customer->firstname,
                'lastname' => $customer->lastname,
                'legal_name' => $customer->legal_name,
                'company_name' => $customer->legal_name,
                'billing_details' => $customer->billing_details,
                'address' => $customer->address,
                'address2' => $customer->address2,
                'city' => $customer->city,
                'zipcode' => $customer->zipcode,
                'region' => $customer->region,
                'country' => $customer->country,
                'country_name' => Countries::getName($customer->country),
                'phone' => $customer->phone,
                'balance' => $customer->balance,
                'formatted_balance' => formatted_price($customer->balance),
                'locale' => $customer->locale,
                'email_verified' => $customer->hasVerifiedEmail(),
                'two_factor_enabled' => $customer->twoFactorEnabled(),
                'has_security_question' => $customer->security_question_id !== null,
                'created_at' => $customer->created_at->toIso8601String(),
                'fiscal_profile' => [
                    'completed' => $customer->hasCompleteFiscalProfile(),
                    'status' => $fiscalProfiles->status($customer),
                    'customer_type' => $customer->customer_type,
                    'tax_subject_status' => $customer->tax_subject_status,
                    'legal_name' => $customer->legal_name,
                    'company_name' => $customer->legal_name,
                    'siren' => $customer->siren,
                    'siret' => $customer->siret,
                    'vat_number' => $customer->vat_number,
                    'tax_registration_number' => $customer->tax_registration_number,
                    'company_country' => $customer->company_country,
                    'rna_number' => $customer->rna_number,
                    'is_public_entity' => (bool) $customer->is_public_entity,
                    'chorus_service_code' => $customer->chorus_service_code,
                    'chorus_commitment_number' => $customer->chorus_commitment_number,
                    'billing_details' => $customer->billing_details,
                    'electronic_routing' => $fiscalProfiles->electronicRouting($customer),
                    'evidence' => $fiscalProfiles->evidence($customer),
                ],
            ],
        ]);
    }

    /**
     * @OA\Put(
     *     path="/client/profile",
     *     summary="Update profile information",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="firstname", type="string"),
     *             @OA\Property(property="lastname", type="string"),
     *             @OA\Property(property="address", type="string"),
     *             @OA\Property(property="address2", type="string"),
     *             @OA\Property(property="city", type="string"),
     *             @OA\Property(property="zipcode", type="string"),
     *             @OA\Property(property="region", type="string"),
     *             @OA\Property(property="country", type="string", example="FR", description="Code of an enabled country, in capital letters"),
     *             @OA\Property(property="phone", type="string")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Profile updated successfully",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="message", type="string"),
     *             @OA\Property(property="data", type="object")
     *         )
     *     )
     * )
     */
    public function update(Request $request): JsonResponse
    {
        $customer = $request->user();

        $validated = $request->validate([
            'firstname' => ['sometimes', 'required', 'string', 'max:100', AccountEditService::NO_ANGLE_BRACKETS_RULE],
            'lastname' => ['sometimes', 'required', 'string', 'max:100', AccountEditService::NO_ANGLE_BRACKETS_RULE],
            'address' => ['sometimes', 'nullable', 'string', 'max:255', AccountEditService::NO_ANGLE_BRACKETS_RULE],
            'address2' => ['sometimes', 'nullable', 'string', 'max:255', AccountEditService::NO_ANGLE_BRACKETS_RULE],
            'city' => ['sometimes', 'nullable', 'string', 'max:100', AccountEditService::NO_ANGLE_BRACKETS_RULE],
            'zipcode' => ['sometimes', 'nullable', 'string', 'max:20'],
            'region' => ['sometimes', 'nullable', 'string', 'max:100', AccountEditService::NO_ANGLE_BRACKETS_RULE],
            'country' => ['sometimes', 'required', 'string', Rule::in(array_keys(Countries::names()))],
            'phone' => ['sometimes', 'string', ...AccountEditService::phoneRules()],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255', AccountEditService::NO_ANGLE_BRACKETS_RULE],
            'company_name' => ['sometimes', 'nullable', 'string', 'max:255', AccountEditService::NO_ANGLE_BRACKETS_RULE],
            'billing_details' => ['sometimes', 'nullable', 'string', 'max:255', AccountEditService::NO_ANGLE_BRACKETS_RULE],
        ]);

        if (array_key_exists('legal_name', $validated)) {
            $validated['company_name'] = $validated['legal_name'];
        }

        $customer->fill($validated);

        if ($customer->isDirty('email')) {
            $customer->email_verified_at = null;
        }

        $customer->save();

        return response()->json([
            'message' => __('client.profile.updated'),
            'data' => [
                'id' => $customer->id,
                'email' => $customer->email,
                'firstname' => $customer->firstname,
                'lastname' => $customer->lastname,
                'legal_name' => $customer->legal_name,
                'company_name' => $customer->legal_name,
                'billing_details' => $customer->billing_details,
            ],
        ]);
    }

    /**
     * @OA\Put(
     *     path="/client/profile/fiscal",
     *     summary="Update the fiscal profile",
     *     description="A field left out keeps its value.",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="customer_type", type="string", enum={"individual", "business", "association"}),
     *             @OA\Property(property="tax_subject_status", type="string", enum={"unknown", "non_taxable", "taxable_not_vat_liable", "vat_liable"}),
     *             @OA\Property(property="legal_name", type="string", nullable=true),
     *             @OA\Property(property="siren", type="string", nullable=true, example="123456789"),
     *             @OA\Property(property="siret", type="string", nullable=true, example="12345678900012"),
     *             @OA\Property(property="vat_number", type="string", nullable=true),
     *             @OA\Property(property="tax_registration_number", type="string", nullable=true),
     *             @OA\Property(property="rna_number", type="string", nullable=true, example="W123456789"),
     *             @OA\Property(property="is_public_entity", type="boolean", nullable=true),
     *             @OA\Property(property="chorus_service_code", type="string", nullable=true),
     *             @OA\Property(property="chorus_commitment_number", type="string", nullable=true),
     *             @OA\Property(property="address", type="string"),
     *             @OA\Property(property="address2", type="string", nullable=true),
     *             @OA\Property(property="zipcode", type="string"),
     *             @OA\Property(property="city", type="string"),
     *             @OA\Property(property="region", type="string"),
     *             @OA\Property(property="country", type="string", example="FR"),
     *             @OA\Property(property="billing_details", type="string", nullable=true)
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Fiscal profile updated",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="message", type="string"),
     *             @OA\Property(property="data", type="object")
     *         )
     *     ),
     *
     *     @OA\Response(response=422, description="Invalid value")
     * )
     */
    public function updateFiscal(Request $request, FiscalProfileService $service): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $request->user();
        $customer = $service->update($customer, $request->all());

        return response()->json(['message' => __('einvoicing.profile.saved'), 'data' => [
            ...$customer->only(['customer_type', 'tax_subject_status', 'legal_name', 'siren', 'siret', 'vat_number', 'vat_number_validated_at', 'tax_registration_number', 'company_country', 'rna_number', 'is_public_entity', 'chorus_service_code', 'chorus_commitment_number', 'billing_details', 'address', 'address2', 'zipcode', 'city', 'region', 'country']),
            'company_name' => $customer->legal_name,
            'completed' => $customer->hasCompleteFiscalProfile(),
            'status' => $service->status($customer),
            'electronic_routing' => $service->electronicRouting($customer),
            'evidence' => $service->evidence($customer),
        ]]);
    }

    /**
     * @OA\Put(
     *     path="/client/profile/password",
     *     summary="Change password",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"current_password", "password", "password_confirmation"},
     *
     *             @OA\Property(property="current_password", type="string"),
     *             @OA\Property(property="password", type="string"),
     *             @OA\Property(property="password_confirmation", type="string")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Password changed successfully"
     *     )
     * )
     */
    public function password(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
        ]);

        $request->user()->changePassword($request->password, $request->user()->currentAccessToken()?->id);
        ActionLog::log(ActionLog::PASSWORD_CHANGED, Customer::class, $request->user()->id, null, $request->user()->id);

        return response()->json([
            'message' => __('client.profile.changepassword'),
        ]);
    }

    /**
     * @OA\Post(
     *     path="/client/profile/2fa",
     *     summary="Enable or disable 2FA",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"code"},
     *
     *             @OA\Property(property="code", type="string", example="123456"),
     *             @OA\Property(property="secret", type="string", description="Required when enabling 2FA")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="2FA toggled successfully",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="message", type="string"),
     *             @OA\Property(property="enabled", type="boolean"),
     *             @OA\Property(property="recovery_codes", type="array", @OA\Items(type="string"))
     *         )
     *     )
     * )
     */
    public function toggle2fa(Request $request): JsonResponse
    {
        $customer = $request->user();

        if ($customer->twoFactorEnabled()) {
            // Disable 2FA
            $request->validate([
                'code' => ['required', 'string', 'size:6', Valid2FACodeRule::forAccount($customer)],
            ]);

            ActionLog::log(ActionLog::TWO_FACTOR_DISABLED, Customer::class, $customer->id, null, $customer->id);
            $customer->twoFactorDisable();

            return response()->json([
                'message' => __('client.profile.2fa.disabled'),
                'enabled' => false,
            ]);
        } else {
            // Enable 2FA
            $request->validate([
                'secret' => ['required', 'string'],
                'code' => ['required', 'string', 'size:6', new Valid2FACodeRule($request->secret)],
            ]);

            ActionLog::log(ActionLog::TWO_FACTOR_ENABLED, Customer::class, $customer->id, null, $customer->id);
            $customer->twoFactorEnable($request->secret);

            return response()->json([
                'message' => __('client.profile.2fa.enabled'),
                'enabled' => true,
                'recovery_codes' => $customer->twoFactorRecoveryCodes(),
            ]);
        }
    }

    /**
     * @OA\Get(
     *     path="/client/profile/2fa/setup",
     *     summary="Get 2FA setup information (secret and QR code)",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\Response(
     *         response=200,
     *         description="2FA setup data",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="secret", type="string"),
     *             @OA\Property(property="qr_code", type="string", description="SVG QR code")
     *         )
     *     )
     * )
     */
    public function setup2fa(Request $request): JsonResponse
    {
        $customer = $request->user();

        if ($customer->twoFactorEnabled()) {
            return response()->json([
                'error' => __('client.profile.2fa.already_enabled'),
            ], 400);
        }

        $google = new Google2FA;
        $secret = $google->generateSecretKey();
        $google->setQrcodeService(
            new \PragmaRX\Google2FAQRCode\QRCode\Bacon(
                new \BaconQrCode\Renderer\Image\SvgImageBackEnd
            )
        );

        $qrcode = $google->getQRCodeInline(
            config('app.name'),
            $customer->email,
            $secret
        );

        return response()->json([
            'secret' => $secret,
            'qr_code' => $qrcode,
        ]);
    }

    /**
     * @OA\Post(
     *     path="/client/profile/2fa/recovery-codes",
     *     summary="Get 2FA recovery codes",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"code"},
     *
     *             @OA\Property(property="code", type="string", description="Current 2FA code", example="123456")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Recovery codes",
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="recovery_codes", type="array", @OA\Items(type="string"))
     *         )
     *     )
     * )
     */
    public function recoveryCodes(Request $request): JsonResponse
    {
        $customer = $request->user();

        if (! $customer->twoFactorEnabled()) {
            return response()->json([
                'error' => __('client.profile.2fa.not_enabled'),
            ], 400);
        }

        // Recovery codes stand in for the second factor, so reading them takes a current code, not the token alone.
        $request->validate([
            'code' => ['required', 'string', 'size:6', Valid2FACodeRule::forAccount($customer)],
        ]);

        ActionLog::log(ActionLog::TWO_FACTOR_RECOVERY_CODES_GENERATED, Customer::class, $customer->id, null, $customer->id);

        return response()->json([
            'recovery_codes' => $customer->twoFactorRecoveryCodes(),
        ]);
    }

    /**
     * @OA\Post(
     *     path="/client/profile/security-question",
     *     summary="Save security question",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"security_question_id", "security_answer", "current_password"},
     *
     *             @OA\Property(property="security_question_id", type="integer"),
     *             @OA\Property(property="security_answer", type="string"),
     *             @OA\Property(property="current_password", type="string")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Security question saved"
     *     )
     * )
     */
    public function saveSecurityQuestion(Request $request): JsonResponse
    {
        $request->validate([
            'security_question_id' => ['required', 'exists:security_questions,id'],
            'security_answer' => ['required', 'string', 'min:2', 'max:100'],
            'current_password' => ['required', 'current_password'],
        ]);

        $request->user()->setSecurityQuestion(
            (int) $request->security_question_id,
            $request->security_answer
        );
        ActionLog::log(ActionLog::SECURITY_QUESTION_UPDATED, Customer::class, $request->user()->id, null, $request->user()->id);

        return response()->json([
            'message' => __('client.profile.security_question_saved'),
        ]);
    }

    /**
     * @OA\Delete(
     *     path="/client/profile",
     *     summary="Delete account",
     *     tags={"Customer Profile"},
     *     security={{"bearerAuth": {}}},
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"password"},
     *
     *             @OA\Property(property="password", type="string"),
     *             @OA\Property(property="code", type="string", description="Current 2FA code, required when two-factor authentication is enabled", example="123456")
     *         )
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Account deleted"
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Wrong password, or missing or wrong 2FA code"
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="Cannot delete account (active services, etc.)"
     *     )
     * )
     */
    public function deleteAccount(Request $request): JsonResponse
    {
        $customer = $request->user();
        $rules = ['password' => ['required', 'current_password']];
        if ($customer->twoFactorEnabled()) {
            $rules['code'] = ['required', 'string', 'size:6', Valid2FACodeRule::forAccount($customer)];
        }
        $request->validate($rules);

        try {
            app(AccountDeletionService::class)->delete($request->user());

            return response()->json([
                'message' => __('client.profile.delete.success'),
            ]);
        } catch (AccountDeletionException $e) {
            return response()->json([
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'error' => __('client.profile.delete.error'),
            ], 400);
        }
    }
}
