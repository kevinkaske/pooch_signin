<?php
declare(strict_types=1);

namespace PoochSignin;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MysqliDb;
use RuntimeException;
use Throwable;

/**
 * Maps sign-ins (a method and that method's id for the person) to the app's users.
 *
 * The method and subject must match exactly, case and accents included. Nothing here signs
 * anyone in or links an account by email: SignsIn does that, only for verified emails and only
 * with the accounts_by_email setting.
 * A sign-in that belongs to another user is never moved: accounts are never merged here.
 *
 * $profile, given with each sign-in, may hold:
 *   email          the person's email address, as the method reports it
 *   email_verified true only when the method has proved the person controls that address
 *   name           a display name
 */
final class Identities
{
	public function __construct(
		private MysqliDb $db,
		private string $table = 'signin_identities',
		private string $userColumn = 'user_id',
	) {
		foreach ([$table, $userColumn] as $name) {
			if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name)) {
				throw new InvalidArgumentException('Not a plain table or column name: '.$name);
			}
		}
	}

	public static function fromSettings(MysqliDb $db, array $settings): self
	{
		return new self($db, $settings['identities_table'], $settings['user_column']);
	}

	/**
	 * The user id for a sign-in. The first time it's used, $createUser is called (inside the
	 * same transaction) with the profile and must return a new user id.
	 *
	 * @param callable(array<string,mixed>):int $createUser
	 */
	public function signIn(string $method, string $subject, array $profile, callable $createUser): int
	{
		self::check($method, $subject);
		return $this->transaction(function () use ($method, $subject, $profile, $createUser): int {
			$identity = $this->find($method, $subject, true);
			if ($identity !== null) {
				$this->db->rawQuery("UPDATE `{$this->table}` SET email = ?, email_verified = ?, last_used_at = ? WHERE id = ?",
					[self::email($profile), self::emailVerified($profile), self::now(), (int) $identity['id']]);
				return (int) $identity['user_id'];
			}
			$userId = (int) $createUser($profile);
			if ($userId < 1) {
				throw new RuntimeException('signinCreateUser() must return the new user\'s id.');
			}
			$this->attach($userId, $method, $subject, $profile);
			return $userId;
		});
	}

	/** Add a sign-in to a user. Refused (AlreadyLinked) if it belongs to another user. */
	public function link(int $userId, string $method, string $subject, array $profile): void
	{
		self::check($method, $subject);
		$this->transaction(function () use ($userId, $method, $subject, $profile): void {
			$existing = $this->find($method, $subject, true);
			if ($existing !== null) {
				if ((int) $existing['user_id'] === $userId) {
					return;
				}
				throw new AlreadyLinked('That sign-in already belongs to a different account. Contact support to combine accounts.');
			}
			$this->attach($userId, $method, $subject, $profile);
		});
	}

	/** The user a sign-in belongs to, or null if it has never been used. */
	public function userFor(string $method, string $subject): ?int
	{
		self::check($method, $subject);
		$identity = $this->find($method, $subject, false);
		return $identity === null ? null : (int) $identity['user_id'];
	}

	/**
	 * Users with a sign-in whose email is $email and was verified by its method. Only for
	 * suggesting which account a new sign-in might belong to: the person must still sign in
	 * to that account before anything is linked.
	 *
	 * @return list<int>
	 */
	public function usersWithVerifiedEmail(string $email): array
	{
		$email = trim($email);
		if ($email === '') {
			return [];
		}
		$rows = $this->db->rawQuery("SELECT DISTINCT `{$this->userColumn}` AS user_id FROM `{$this->table}` WHERE email = ? AND email_verified = 1 ORDER BY user_id", [$email]);
		return is_array($rows) ? array_map(fn (array $r): int => (int) $r['user_id'], $rows) : [];
	}

	/**
	 * Users whose verified email is this address, for accounts_by_email. Only A-Z and a-z are
	 * treated alike. usersWithVerifiedEmail() compares as the database does, where "aná@" equals
	 * "ana@": fine for a suggestion, but here it would let one address into another's account.
	 *
	 * @return list<int>
	 */
	public function usersOwningEmail(string $email): array
	{
		$email = strtolower(trim($email));
		if ($email === '') {
			return [];
		}
		$rows = $this->db->rawQuery("SELECT `{$this->userColumn}` AS user_id, email FROM `{$this->table}` WHERE email = ? AND email_verified = 1 ORDER BY user_id", [$email]);
		$same = array_filter(is_array($rows) ? $rows : [], fn (array $r): bool => strtolower(trim((string) $r['email'])) === $email);
		return array_values(array_unique(array_map(fn (array $r): int => (int) $r['user_id'], $same)));
	}

	/** @return list<array<string,mixed>> the user's sign-ins, oldest first, with user_id for the user column */
	public function forUser(int $userId): array
	{
		$rows = $this->db->rawQuery("SELECT *, `{$this->userColumn}` AS user_id FROM `{$this->table}` WHERE `{$this->userColumn}` = ? ORDER BY created_at, id", [$userId]);
		return is_array($rows) ? $rows : [];
	}

	/** The method names the user can sign in with */
	public function methodsFor(int $userId): array
	{
		return array_values(array_unique(array_map(fn (array $r): string => (string) $r['method'], $this->forUser($userId))));
	}

	/**
	 * Remove one of the user's sign-ins (by its row id). Returns false when the user has no
	 * such sign-in. Throws LastSignIn rather than leave the account with no way to sign in.
	 */
	public function remove(int $userId, int $identityId): bool
	{
		return $this->transaction(function () use ($userId, $identityId): bool {
			$rows = $this->db->rawQuery("SELECT id FROM `{$this->table}` WHERE `{$this->userColumn}` = ? FOR UPDATE", [$userId]);
			$ids = array_map(fn (array $r): int => (int) $r['id'], is_array($rows) ? $rows : []);
			if (!in_array($identityId, $ids, true)) {
				return false;
			}
			if (count($ids) === 1) {
				throw new LastSignIn('Add another way to sign in before removing this one.');
			}
			$this->db->rawQuery("DELETE FROM `{$this->table}` WHERE id = ? AND `{$this->userColumn}` = ?", [$identityId, $userId]);
			return true;
		});
	}

	/** The row for exactly this sign-in. The table already compares exactly; this checks again in PHP. */
	private function find(string $method, string $subject, bool $forUpdate): ?array
	{
		$rows = $this->db->rawQuery("SELECT id, method, subject, `{$this->userColumn}` AS user_id FROM `{$this->table}` WHERE method = ? AND subject = ?".($forUpdate ? ' FOR UPDATE' : ''), [$method, $subject]);
		foreach (is_array($rows) ? $rows : [] as $row) {
			if ($row['method'] === $method && $row['subject'] === $subject) {
				return $row;
			}
		}
		return null;
	}

	private function attach(int $userId, string $method, string $subject, array $profile): void
	{
		$now = self::now();
		$this->db->rawQuery("INSERT INTO `{$this->table}` (`{$this->userColumn}`, method, subject, email, email_verified, created_at, last_used_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
			[$userId, $method, $subject, self::email($profile), self::emailVerified($profile), $now, $now]);
		if ($this->db->getLastErrno() !== 0) {
			throw new RuntimeException('Could not save the sign-in: '.$this->db->getLastError());
		}
	}

	private function transaction(callable $work): mixed
	{
		$this->db->startTransaction();
		try {
			$result = $work();
			$this->db->commit();
			return $result;
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
	}

	private static function check(string $method, string $subject): void
	{
		if (!Method::isName($method)) {
			throw new InvalidArgumentException('Not a sign-in method name: '.$method);
		}
		if ($subject === '' || strlen($subject) > 255 || !mb_check_encoding($subject, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $subject)) {
			throw new InvalidArgumentException('A sign-in needs an id of 1 to 255 bytes of text from its method.');
		}
	}

	/** The profile's email, when it's a plausible address, or null */
	public static function email(array $profile): ?string
	{
		$email = $profile['email'] ?? null;
		if (!is_string($email)) {
			return null;
		}
		$email = trim($email);
		return $email !== '' && strlen($email) <= 320 && str_contains($email, '@') && !preg_match('/[\x00-\x20\x7f]/', $email) ? $email : null;
	}

	/** True only when the method says so with true, and there is an email */
	public static function emailVerified(array $profile): int
	{
		return (int) (self::email($profile) !== null && ($profile['email_verified'] ?? false) === true);
	}

	private static function now(): string
	{
		return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
	}
}
