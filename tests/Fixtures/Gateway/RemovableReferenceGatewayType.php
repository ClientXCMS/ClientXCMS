<?php

namespace Tests\Fixtures\Gateway;

use App\Abstracts\PaymentMethodSourceDTO;
use App\Models\Account\Customer;

class RemovableReferenceGatewayType extends RecordingSourcesGatewayType
{
    const UUID = 'removable-reference';

    protected string $uuid = self::UUID;

    // References the provider refuses to remove for now, and every removal it was asked for.
    public static array $refused = [];

    public static array $asked = [];

    public function getSources(Customer $customer): array
    {
        return collect(['src_a', 'src_b'])->map(fn (string $id) => new PaymentMethodSourceDTO($id, 'visa', '4242', '12', '30', $customer->id, self::UUID, $customer->email))->all();
    }

    public function removeSource(PaymentMethodSourceDTO $sourceDTO)
    {
        self::$asked[] = $sourceDTO->id;
        if (in_array($sourceDTO->id, self::$refused, true)) {
            throw new \RuntimeException('Card of owner@example.com could not be removed', 503);
        }
    }
}
