<?php
declare(strict_types=1);

namespace PoochSignin;

use InvalidArgumentException;

/**
 * Reads $config['signin'] and fills in defaults. Every setting is optional.
 *
 *   $config['signin'] = array(
 *       'methods' => array('google', 'passwordless'),   // which installed methods to offer, in order
 *   );
 */
final class Settings
{
	private const DEFAULTS = [
		// The sign-in methods to offer, by name and in order. null offers every installed one.
		'methods' => null,
		// $_SESSION key that holds the signed-in user's id.
		'session_key' => 'user_id',
		// Where identities are stored, and the column that points at your users table.
		'identities_table' => 'signin_identities',
		'user_column' => 'user_id',
		// Paths in your app.
		'login_path' => '/login',
		'after_sign_in' => '/',
		'after_sign_out' => '/',
		'account_path' => '/account',
		'connect_path' => '/signin/connect',
		// When a new sign-in's verified email matches a verified sign-in of an existing account,
		// offer to connect it to that account (after signing in the way they did before) instead
		// of quietly creating a second account.
		'offer_connect' => true,
		// Never let two accounts share a verified email: such a new sign-in must connect to the
		// existing account, an unverified email can't open an account, and a method whose email
		// belongs to another account can't be added. Turns offer_connect on.
		'one_account_per_email' => false,
		// The verified email address is the account: a new sign-in with the same one goes straight
		// into that account, with no offer. It trusts every enabled method's email_verified (see
		// the README). Turns one_account_per_email on.
		'accounts_by_email' => false,
		// Sign in as a test user by typing a name, without any provider. Only when
		// $config['env'] is 'dev'.
		'dev_login' => false,
	];

	/** @return array<string,mixed> */
	public static function fromConfig(array $config): array
	{
		$given = $config['signin'] ?? [];
		if (!is_array($given)) {
			throw new InvalidArgumentException("\$config['signin'] must be an array.");
		}
		$unknown = array_diff(array_keys($given), array_keys(self::DEFAULTS));
		if ($unknown !== []) {
			throw new InvalidArgumentException('Unknown signin setting: '.implode(', ', $unknown).'.');
		}
		$settings = array_merge(self::DEFAULTS, $given);

		if ($settings['methods'] !== null) {
			if (!is_array($settings['methods'])) {
				throw new InvalidArgumentException("signin methods must be a list of method names, or null for all of them.");
			}
			foreach ($settings['methods'] as $name) {
				if (!is_string($name) || !Method::isName($name)) {
					throw new InvalidArgumentException('Not a sign-in method name: '.var_export($name, true).'.');
				}
			}
			$settings['methods'] = array_values(array_unique($settings['methods']));
		}
		if (!is_string($settings['session_key']) || $settings['session_key'] === '') {
			throw new InvalidArgumentException('signin session_key must be a name.');
		}
		foreach (['identities_table', 'user_column'] as $name) {
			if (!is_string($settings[$name]) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $settings[$name])) {
				throw new InvalidArgumentException("signin {$name} must be a plain table or column name.");
			}
		}
		foreach (['login_path', 'after_sign_in', 'after_sign_out', 'account_path', 'connect_path'] as $name) {
			$path = $settings[$name];
			if (!is_string($path) || ReturnPath::safe($path, '') === '') {
				throw new InvalidArgumentException("signin {$name} must be a path in this app, such as '/login'.");
			}
		}
		foreach (['offer_connect', 'one_account_per_email', 'accounts_by_email', 'dev_login'] as $name) {
			$settings[$name] = (bool) $settings[$name];
		}
		$settings['one_account_per_email'] = $settings['one_account_per_email'] || $settings['accounts_by_email'];
		$settings['offer_connect'] = $settings['offer_connect'] || $settings['one_account_per_email'];
		$settings['dev_login'] = $settings['dev_login'] && ($config['env'] ?? 'prod') === 'dev';
		return $settings;
	}
}
