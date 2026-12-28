<?php

namespace Tests\Fixtures;

use App\Console\Commands\CustomOnUpdateCommand;

class OfflineCustomOnUpdateCommand extends CustomOnUpdateCommand
{
    // The real step rewrites the language files of the checkout.
    protected function downloadLocales(): void {}
}
