<?php

namespace App\Billing\GooglePlay;

use RuntimeException;

/**
 * The purchase token is already linked to another account: one purchase gives access to one account.
 */
class PurchaseBelongsToAnotherAccount extends RuntimeException {}
