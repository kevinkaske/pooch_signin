<?php
declare(strict_types=1);

namespace PoochSignin\Tests;

use RuntimeException;

/** Thrown where Pooch would end the request (redirect, halt, notFound) */
final class Stopped extends RuntimeException
{
	public function __construct(public readonly string $how, public readonly string $to = '', public readonly int $status = 0)
	{
		parent::__construct($how.' '.$to.' '.$status);
	}
}
