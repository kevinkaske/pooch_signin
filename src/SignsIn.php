<?php
declare(strict_types=1);

namespace PoochSignin;

use RuntimeException;

/**
 * For a sign-in method's controller (which extends your ApplicationController). Once the method
 * has proved who the person is, it calls signinComplete() and the core does the rest: signs them
 * in, creates their user the first time, adds the sign-in to their account, or offers to connect
 * it to an existing account with the same verified email (with accounts_by_email, it signs them
 * straight in to that account). So email_verified must be true only when the method has proved
 * that the person controls the address: a method that's wrong about it gives accounts away.
 *
 *   $this->signinComplete('google', $claims['sub'], [
 *       'email' => $claims['email'] ?? null,
 *       'email_verified' => ($claims['email_verified'] ?? false) === true,
 *       'name' => $claims['name'] ?? null,
 *       'fresh' => $forcedNewSignIn,   // see Intent::needsFreshSignIn()
 *   ]);
 *
 * When the method fails (a canceled sign-in, a bad code), call signinFailed() with a message for
 * the person instead. Both redirect and end the request.
 */
trait SignsIn
{
	/** True when this sign-in adds the method to an account or confirms one: make it a fresh sign-in */
	protected function signinNeedsFreshSignIn(string $method): bool
	{
		return Intent::needsFreshSignIn($method);
	}

	/** @param array<string,mixed> $profile email, email_verified, name, fresh */
	protected function signinComplete(string $method, string $subject, array $profile): void
	{
		$settings = $this->signinSettings();
		if (Methods::enabledMethod($settings, $method) === null) {
			throw new RuntimeException('Sign-in method "'.$method.'" isn\'t enabled in $config[\'signin\'][\'methods\'].');
		}
		$identities = Identities::fromSettings($this->db, $settings);
		$intent = Intent::take($method);
		$fresh = ($profile['fresh'] ?? false) === true;

		if ($intent !== null && $intent['mode'] === 'link') {
			$this->signinFinishLink($identities, $settings, (int) $intent['user_id'], $method, $subject, $profile, $fresh);
		}
		if ($intent !== null && $intent['mode'] === 'confirm') {
			$this->signinFinishConfirm($identities, $settings, $method, $subject, $profile, $fresh);
		}
		$this->signinFinishSignIn($identities, $settings, $method, $subject, $profile);
	}

	/** The method couldn't sign the person in: show $message where they started */
	protected function signinFailed(string $method, string $message): void
	{
		$settings = $this->signinSettings();
		$intent = Intent::take($method);
		flash('error', $message);
		$this->redirect(match ($intent['mode'] ?? null) {
			'link' => $settings['account_path'],
			'confirm' => $settings['connect_path'],
			default => $settings['login_path'],
		});
	}

	/** Called once the session holds the user. Override to refresh a profile, record the sign-in... */
	protected function signinSignedIn(int $userId, string $method, array $profile): void
	{
	}

	/** Adding a method to the signed-in user's account */
	private function signinFinishLink(Identities $identities, array $settings, int $intendedUser, string $method, string $subject, array $profile, bool $fresh): void
	{
		$userId = $this->signinUserId();
		if ($userId === null || $userId !== $intendedUser) {
			flash('error', 'Sign in to your account before adding another way to sign in.');
			$this->redirect($settings['login_path']);
		}
		if (!$fresh) {
			flash('error', 'Please sign in again to add this.');
			$this->redirect($settings['account_path']);
		}
		if ($settings['one_account_per_email'] && $this->signinEmailBelongsToAnotherUser($identities, $profile, $userId)) {
			flash('error', 'That sign-in uses an email address that belongs to a different account. Contact support to combine accounts.');
			$this->redirect($settings['account_path']);
		}
		try {
			$identities->link($userId, $method, $subject, $profile);
			flash('notice', $this->signinLabel($method).' sign-in added.');
		} catch (AlreadyLinked $e) {
			flash('error', $e->getMessage());
		}
		$this->redirect($settings['account_path']);
	}

	/**
	 * The person signed in fresh to prove an existing account is theirs. If that sign-in belongs
	 * to one of the accounts the offer suggested, connect the offer's new sign-in to it.
	 */
	private function signinFinishConfirm(Identities $identities, array $settings, string $method, string $subject, array $profile, bool $fresh): void
	{
		$offer = Offer::current();
		if ($offer === null) {
			flash('error', 'That sign-in expired. Please sign in again.');
			$this->redirect($settings['login_path']);
		}
		$userId = $fresh ? $identities->userFor($method, $subject) : null;
		if ($userId === null || !in_array($userId, $offer['users'], true)) {
			flash('error', 'That sign-in isn\'t part of the account with this email. Choose one of the options below.');
			$this->redirect($settings['connect_path']);
		}
		Offer::clear();
		try {
			$identities->link($userId, $offer['method'], $offer['subject'], $offer['profile']);
		} catch (AlreadyLinked $e) {
			flash('error', $e->getMessage());
			$this->redirect($settings['login_path']);
		}
		$identities->signIn($method, $subject, $profile, fn (): int => throw new RuntimeException('The sign-in disappeared while connecting.'));
		flash('notice', 'Your '.$this->signinLabel($offer['method']).' sign-in is now connected to your account.');
		$this->signinStart($userId, $method, $profile);
	}

	/** A plain sign-in, or for one nobody has used before whose verified email matches an account, the offer to connect */
	private function signinFinishSignIn(Identities $identities, array $settings, string $method, string $subject, array $profile): void
	{
		if ($settings['accounts_by_email']) {
			$this->signinFinishByEmail($identities, $settings, $method, $subject, $profile);
		}
		if ($settings['offer_connect'] && $identities->userFor($method, $subject) === null) {
			$email = Identities::email($profile);
			$verified = Identities::emailVerified($profile) === 1;
			// Strict mode: an unverified address can't open an account, or the same address could
			// later turn up verified on a second one
			if ($settings['one_account_per_email'] && $email !== null && !$verified) {
				flash('error', 'Please verify your email address, then sign in again.');
				$this->redirect($settings['login_path']);
			}
			$candidates = $verified ? $identities->usersWithVerifiedEmail((string) $email) : [];
			if ($candidates !== []) {
				Offer::begin($method, $subject, $profile, $candidates, !$settings['one_account_per_email']);
				$this->redirect($settings['connect_path']);
			}
		}
		$userId = $identities->signIn($method, $subject, $profile, fn (array $p): int => $this->signinNewUser($p, $method));
		$this->signinStart($userId, $method, $profile);
	}

	/** A plain sign-in with accounts_by_email: a new sign-in joins the account that has its verified email */
	private function signinFinishByEmail(Identities $identities, array $settings, string $method, string $subject, array $profile): void
	{
		$email = Identities::email($profile);
		$verified = Identities::emailVerified($profile) === 1;
		$owners = $verified ? $identities->usersOwningEmail((string) $email) : [];
		$userId = $identities->userFor($method, $subject);
		$stored = $profile;
		if ($userId !== null) {
			// A known sign-in always reaches its own account. If its address is now another
			// account's, it's saved as unverified, so the address still leads to one account.
			if ($owners !== [] && !in_array($userId, $owners, true)) {
				$stored['email_verified'] = false;
			}
		} elseif ($email !== null && !$verified) {
			// The same message whether or not an account has the address, so this can't be used to find out
			flash('error', 'Please verify your email address, then sign in again. If you already have an account, sign in the way you did before.');
			$this->redirect($settings['login_path']);
		} elseif (count($owners) > 1) {
			error_log('pooch_signin: refused a new '.$method.' sign-in because users '.implode(', ', $owners).' share its verified email. Combine them, or remove the sign-in from all but one.');
			flash('error', 'More than one account uses this email address. Sign in the way you did before, or contact support to combine them.');
			$this->redirect($settings['login_path']);
		}
		$userId = $identities->signIn($method, $subject, $stored, fn (): int => $owners[0] ?? $this->signinNewUser($profile, $method));
		$this->signinStart($userId, $method, $profile);
	}

	/** Creates the user for a new sign-in with the app's signinCreateUser() */
	private function signinNewUser(array $profile, string $method): int
	{
		if (!method_exists($this, 'signinCreateUser')) {
			throw new RuntimeException('Add protected function signinCreateUser(array $profile): int to your ApplicationController (see pooch_signin\'s README).');
		}
		$profile['method'] = $method;
		return (int) $this->signinCreateUser($profile);
	}

	/** Sign $userId in: a new session id (so a planted one is worthless), then where they were going */
	private function signinStart(int $userId, string $method, array $profile): void
	{
		$settings = $this->signinSettings();
		$returnTo = ReturnPath::take($settings['after_sign_in']);
		$this->signinNewSessionId();
		Offer::clear();
		Intent::clear();
		$_SESSION[$settings['session_key']] = $userId;
		$this->signinSignedIn($userId, $method, $profile);
		$this->redirect($returnTo);
	}

	/** A new session id, keeping the session's data */
	protected function signinNewSessionId(): void
	{
		if (session_status() !== PHP_SESSION_ACTIVE) {
			throw new RuntimeException('pooch_signin needs a session: turn on $config[\'sessions\'].');
		}
		session_regenerate_id(true);
	}

	private function signinEmailBelongsToAnotherUser(Identities $identities, array $profile, int $userId): bool
	{
		if (Identities::emailVerified($profile) !== 1) {
			return false;
		}
		return array_values(array_diff($identities->usersWithVerifiedEmail((string) Identities::email($profile)), [$userId])) !== [];
	}

	private function signinLabel(string $method): string
	{
		$found = Methods::find($method) ?? ($method === 'dev' ? Methods::devMethod() : null);
		return $found === null ? $method : $found->label;
	}
}
