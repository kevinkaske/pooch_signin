<?php
declare(strict_types=1);

namespace PoochSignin;

use InvalidArgumentException;

/** The sign-in methods installed plugins have registered. */
final class Methods
{
	/** @var array<string,Method> */
	private static array $methods = [];

	/** Called by a method plugin, once. Registering the same name again replaces it. */
	public static function register(Method $method): void
	{
		self::$methods[$method->name] = $method;
	}

	/** For tests */
	public static function forgetAll(): void
	{
		self::$methods = [];
	}

	public static function find(string $name): ?Method
	{
		return self::$methods[$name] ?? null;
	}

	/**
	 * The methods to offer: those named in the signin methods setting, in that order, or
	 * every registered one. The dev method (dev_login) comes last when it's on.
	 *
	 * @return list<Method>
	 */
	public static function enabled(array $settings): array
	{
		if ($settings['methods'] === null) {
			$methods = array_values(array_filter(self::$methods, fn (Method $m): bool => $m->name !== 'dev'));
		} else {
			$methods = [];
			foreach ($settings['methods'] as $name) {
				if (!isset(self::$methods[$name])) {
					throw new InvalidArgumentException('The signin methods setting names "'.$name.'", but no installed plugin adds it.');
				}
				if ($name !== 'dev') {
					$methods[] = self::$methods[$name];
				}
			}
		}
		if ($settings['dev_login']) {
			$methods[] = self::devMethod();
		}
		return $methods;
	}

	/** An enabled method by name, or null */
	public static function enabledMethod(array $settings, string $name): ?Method
	{
		foreach (self::enabled($settings) as $method) {
			if ($method->name === $name) {
				return $method;
			}
		}
		return null;
	}

	public static function devMethod(): Method
	{
		return new Method('dev', 'Test sign-in (development only)', '/signin/dev', 'signin/_dev');
	}
}
