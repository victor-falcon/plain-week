<?php

namespace App\Billing\AppStore;

use RuntimeException;

/**
 * A JWS from Apple (a transaction, its renewal info, a server notification) that does not verify, or that is not for
 * this app or a product Plain Week sells.
 */
final class InvalidSignedPayload extends RuntimeException {}
