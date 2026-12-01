<?php

namespace App\Billing\GooglePlay;

use RuntimeException;

/**
 * Google Play could not be asked: not configured, unreachable, or it refused the service account.
 */
class GooglePlayUnavailable extends RuntimeException {}
