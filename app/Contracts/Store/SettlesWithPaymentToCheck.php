<?php

namespace App\Contracts\Store;

/** A gateway that reads the payment which waits for staff before it charges a saved method, and calls SavedPaymentService::attempt() for each new charge. Any other one is not asked meanwhile. */
interface SettlesWithPaymentToCheck {}
