<?php
declare(strict_types=1);

namespace PoochSignin;

/**
 * What the next sign-in with a method is for, when it isn't a plain sign-in: adding it to the
 * signed-in user's account ('link'), or proving an existing account is yours before a new
 * sign-in is connected to it ('confirm'). Kept in the session for 15 minutes.
 *
 * Method plugins only need needsFreshSignIn(): while it's true, make the person sign in again
 * at the provider (for OAuth, the strongest check it supports: see the README) instead of
 * reusing a remembered session, and pass 'fresh' => true in the profile to signinComplete().
 */
final class Intent
{
	public const SESSION_KEY = 'signin_intent';
	public const LIFETIME = 900;

	public static function begin(string $mode, string $method, ?int $userId): void
	{
		$_SESSION[self::SESSION_KEY] = ['mode' => $mode, 'method' => $method, 'user_id' => $userId, 'expires' => time() + self::LIFETIME];
	}

	/** The intent for $method, or null when there is none (or it's for another method or expired) */
	public static function for(string $method): ?array
	{
		$intent = $_SESSION[self::SESSION_KEY] ?? null;
		if (!is_array($intent) || ($intent['method'] ?? null) !== $method || !in_array($intent['mode'] ?? null, ['link', 'confirm'], true)
			|| !is_int($intent['expires'] ?? null) || $intent['expires'] < time()) {
			return null;
		}
		return $intent;
	}

	/** Like for(), and forgets any intent, so it's used once */
	public static function take(string $method): ?array
	{
		$intent = self::for($method);
		self::clear();
		return $intent;
	}

	public static function clear(): void
	{
		unset($_SESSION[self::SESSION_KEY]);
	}

	/** True when the next sign-in with $method must be a fresh one (see the class comment) */
	public static function needsFreshSignIn(string $method): bool
	{
		return self::for($method) !== null;
	}
}
