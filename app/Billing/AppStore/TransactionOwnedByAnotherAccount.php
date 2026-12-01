<?php

namespace App\Billing\AppStore;

use RuntimeException;

/**
 * An App Store purchase is already linked to another Plain Week account: it is never moved silently.
 */
final class TransactionOwnedByAnotherAccount extends RuntimeException {}
