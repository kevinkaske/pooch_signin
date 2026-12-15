<?php
declare(strict_types=1);

namespace PoochSignin;

/**
 * A new sign-in waiting to be connected to an existing account with the same verified email.
 * Kept in the session for 15 minutes, until the person confirms the account by signing in the
 * way they did before, or (when allowed) chooses a separate account.
 */
final class Offer
{
	public const SESSION_KEY = 'signin_offer';
	public const LIFETIME = 900;

	/** @param list<int> $users the accounts it might belong to */
	public static function begin(string $method, string $subject, array $profile, array $users, bool $allowSeparate): void
	{
		$_SESSION[self::SESSION_KEY] = [
			'method' => $method,
			'subject' => $subject,
			'profile' => $profile,
			'users' => array_values(array_map('intval', $users)),
			'separate' => $allowSeparate,
			'expires' => time() + self::LIFETIME,
		];
	}

	/** @return array{method:string,subject:string,profile:array,users:list<int>,separate:bool,expires:int}|null */
	public static function current(): ?array
	{
		$offer = $_SESSION[self::SESSION_KEY] ?? null;
		if (!is_array($offer) || !is_string($offer['method'] ?? null) || !is_string($offer['subject'] ?? null)
			|| !is_array($offer['profile'] ?? null) || !is_array($offer['users'] ?? null) || $offer['users'] === []
			|| !is_int($offer['expires'] ?? null) || $offer['expires'] < time()) {
			self::clear();
			return null;
		}
		$offer['separate'] = ($offer['separate'] ?? false) === true;
		return $offer;
	}

	public static function clear(): void
	{
		unset($_SESSION[self::SESSION_KEY]);
	}
}
