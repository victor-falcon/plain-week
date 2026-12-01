<?php

namespace App\Billing;

/**
 * A native app store whose purchases give access (`store_purchases.store`).
 */
enum Store: string
{
    case GooglePlay = 'google_play';
    case AppStore = 'app_store';
}
