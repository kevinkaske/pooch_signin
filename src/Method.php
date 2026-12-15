<?php
declare(strict_types=1);

namespace PoochSignin;

use InvalidArgumentException;

/**
 * A sign-in method a plugin adds, such as Google or email links. The plugin registers it
 * once (Methods::register()) and the core shows it on the sign-in page.
 */
final class Method
{
	/**
	 * @param string      $name      stored with each identity, so never change it: 'google', 'password'
	 * @param string      $label     shown to people: 'Google', 'Email link'
	 * @param string      $startPath the page in the app that starts this method: '/google/start'.
	 *                               Adding it to an account, and confirming an account, also go there.
	 * @param string|null $partial   a view under views/ shown on the sign-in page instead of a button,
	 *                               such as a form: 'passwordless/_form'
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $label,
		public readonly string $startPath,
		public readonly ?string $partial = null,
	) {
		if (!self::isName($name)) {
			throw new InvalidArgumentException('A sign-in method name uses lowercase letters, numbers and "_", starting with a letter: '.$name);
		}
		if (trim($label) === '') {
			throw new InvalidArgumentException('Sign-in method '.$name.' needs a label.');
		}
		if (ReturnPath::safe($startPath, '') === '') {
			throw new InvalidArgumentException('Sign-in method '.$name.' needs a start path in the app, such as /'.$name.'/start.');
		}
		if ($partial !== null && !isSafeViewPath($partial)) {
			throw new InvalidArgumentException('Sign-in method '.$name.' has a partial that is not a view path: '.$partial);
		}
	}

	public static function isName(string $name): bool
	{
		return preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name) === 1;
	}
}
