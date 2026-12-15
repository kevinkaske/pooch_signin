<?php
declare(strict_types=1);

namespace PoochSignin;

/**
 * Who is signed in, for every controller. Use it in your ApplicationController, and give it the
 * one method every app needs, which creates a user for a sign-in nobody has used before:
 *
 *   class ApplicationController extends Controller{
 *       use PoochSignin\SignedIn;
 *
 *       protected function signinCreateUser(array $profile): int {
 *           return $this->db->insert('users', array('name' => $profile['name'] ?? null, 'created_at' => gmdate('Y-m-d H:i:s')));
 *       }
 *   }
 *
 * Methods declared in ApplicationController can't be reached by URL in Pooch.
 */
trait SignedIn
{
	/** The signed-in user's id, or null */
	protected function signinUserId(): ?int
	{
		$id = $_SESSION[$this->signinSettings()['session_key']] ?? null;
		return (is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0 ? (int) $id : null;
	}

	/**
	 * The signed-in user's id. Anyone else is sent to sign in, and brought back afterwards to
	 * $returnPath (default: the page they asked for).
	 */
	protected function requireSignIn(?string $returnPath = null): int
	{
		$userId = $this->signinUserId();
		if ($userId !== null) {
			return $userId;
		}
		ReturnPath::remember($returnPath ?? currentPath());
		$this->redirect($this->signinSettings()['login_path']);
		return 0; // not reached: redirect() exits
	}

	/** Sign the visitor out of this app, e.g. when their user no longer exists */
	protected function signinForgetUser(): void
	{
		unset($_SESSION[$this->signinSettings()['session_key']]);
	}

	/**
	 * For an account page: the user's sign-ins (each with its method's label), the methods they
	 * can add (each with a link that adds it), and whether one may be removed (not the last).
	 *
	 * @return array{sign_ins:list<array<string,mixed>>,can_add:list<array{name:string,label:string,url:string}>,can_remove:bool}
	 */
	protected function signinAccount(int $userId): array
	{
		$settings = $this->signinSettings();
		$signIns = Identities::fromSettings($this->db, $settings)->forUser($userId);
		foreach ($signIns as $i => $row) {
			$method = Methods::find((string) $row['method']) ?? ($row['method'] === 'dev' ? Methods::devMethod() : null);
			$signIns[$i]['label'] = $method === null ? (string) $row['method'] : $method->label;
		}
		$canAdd = [];
		foreach (Methods::enabled($settings) as $method) {
			$canAdd[] = ['name' => $method->name, 'label' => $method->label, 'url' => StartLinks::add($method->name)];
		}
		return ['sign_ins' => $signIns, 'can_add' => $canAdd, 'can_remove' => count($signIns) > 1];
	}

	/** @return array<string,mixed> */
	protected function signinSettings(): array
	{
		return Settings::fromConfig((array) $this->config);
	}
}
