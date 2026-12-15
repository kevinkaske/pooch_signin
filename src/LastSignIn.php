<?php
declare(strict_types=1);

namespace PoochSignin;

use RuntimeException;

/** Removing this sign-in would leave the account with no way to sign in. */
final class LastSignIn extends RuntimeException
{
}
