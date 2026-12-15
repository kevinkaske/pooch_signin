<?php
declare(strict_types=1);

namespace PoochSignin;

/**
 * Links (not forms) to add a sign-in method to the account, or to confirm the existing account
 * with one. They're links because many methods leave the site for a provider, and browsers apply
 * a form's CSP form-action to every redirect after it. Each link carries a token derived from the
 * session's CSRF token, so another site can't start these for a visitor.
 */
final class StartLinks
{
	public static function add(string $method): string
	{
		return self::url('/signin/add', $method);
	}

	public static function confirm(string $method): string
	{
		return self::url('/signin/confirm', $method);
	}

	public static function isValid(mixed $given): bool
	{
		$secret = $_SESSION['pooch_csrf_token'] ?? '';
		return is_string($secret) && $secret !== '' && is_string($given) && hash_equals(self::tokenFor($secret), $given);
	}

	/** Never the CSRF token itself, which stays out of URLs */
	public static function tokenFor(string $csrfToken): string
	{
		return hash_hmac('sha256', 'pooch_signin start link', $csrfToken);
	}

	private static function url(string $path, string $method): string
	{
		return basePath().$path.'?'.http_build_query(['method' => $method, 'token' => self::tokenFor(csrfToken())], '', '&', PHP_QUERY_RFC3986);
	}
}
