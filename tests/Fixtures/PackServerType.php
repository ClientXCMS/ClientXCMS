<?php

namespace Tests\Fixtures;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;

// Like the pack addon: the services of a pack end with it.
class PackServerType extends RecordingServerType
{
    public function onRenew(Service $service): ServiceStateChangeDTO
    {
        Service::where('pack_id', $service->id)->get()->each(fn (Service $child) => $child->update(['expires_at' => $service->expires_at]));

        return parent::onRenew($service);
    }
}
