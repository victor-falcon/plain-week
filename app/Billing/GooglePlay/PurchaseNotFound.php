<?php

namespace App\Billing\GooglePlay;

use RuntimeException;

/**
 * Google Play knows no purchase of that product with that token.
 */
class PurchaseNotFound extends RuntimeException {}
