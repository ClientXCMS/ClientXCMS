<?php

namespace Tests\Fixtures;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Models\Provisioning\Service;

// Like the pack addon: the services of a pack end with it.
class PackServerType extends RecordingServerType
{
    /** The services of the pack keep their own end date. */
    public bool $leavesServices = false;

    public function onRenew(Service $service): ServiceStateChangeDTO
    {
        if ($this->leavesServices) {
            return parent::onRenew($service);
        }
        Service::where('pack_id', $service->id)->get()->each(fn (Service $child) => $child->update(['expires_at' => $service->expires_at]));

        return parent::onRenew($service);
    }

    public function suspendAccount(Service $service): ServiceStateChangeDTO
    {
        Service::where('pack_id', $service->id)->get()->each(fn (Service $child) => $child->suspend('Suspended with its pack'));

        return parent::suspendAccount($service);
    }

    public function expireAccount(Service $service): ServiceStateChangeDTO
    {
        Service::where('pack_id', $service->id)->get()->each(fn (Service $child) => $child->expire());

        return parent::expireAccount($service);
    }
}
