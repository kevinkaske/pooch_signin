<?php
declare(strict_types=1);

namespace PoochSignin;

use RuntimeException;

/** The sign-in being added already belongs to a different account. */
final class AlreadyLinked extends RuntimeException
{
}
