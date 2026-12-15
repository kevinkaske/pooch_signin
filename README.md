# pooch_signin

[Pooch Sign-in website](https://kevinkaske.github.io/pooch_signin/)

Accounts for [Pooch](https://github.com/kevinkaske/pooch) apps that any number of sign-in methods can share. This is the
core: it keeps track of who is signed in and which sign-ins belong to which user. The methods themselves (Google,
Facebook, passwords, email links...) come from their own plugins, and an app can offer any mix of them.

- One account, many ways in: people can add a method to their account, and remove one (never the last).
- Sign-ins are matched exactly by method and that method's id for the person. By default an email address never signs
  anyone in, and never joins two sign-ins by itself.
- When a new sign-in has the same verified email as an existing account, the core offers to connect them. The
  person has to sign in to the existing account first, so nobody can take over an account by showing up with its email.
- Or make the email address the account: with `accounts_by_email`, every method that has verified the same address
  reaches the same account, with nothing to connect.
- A fresh session id on every sign-in and sign-out. Return paths only ever lead to a page on your site.
- A test sign-in for development, so you can build the rest of your app before setting up any provider.

Needs Pooch 1.9.3 or later, with sessions on (`$config['sessions'] = true`), and MySQL or MariaDB.

## Install

```shell
composer require kevinkaske/pooch_signin
```

Then copy the files in `vendor/kevinkaske/pooch_signin/setup/`:

1. `20260101000000_create_signin_identities.php` to `db/migrations/` (rename the timestamp to now), and run
   `vendor/bin/phinx migrate`. It expects a `users` table with a `BIGINT UNSIGNED` id.
2. `signin_controller.php` to `controllers/`.
3. `views/signin/` to `views/signin/`.
4. Add the trait and `signinCreateUser()` to your `controllers/application_controller.php`, as in
   `application_controller_example.php`:

```php
class ApplicationController extends Controller{
	use PoochSignin\SignedIn;

	//Called the first time someone uses a sign-in nobody has used before. Return the new user's id.
	protected function signinCreateUser(array $profile): int {
		return (int) $this->db->insert('users', array(
			'name' => isset($profile['name']) ? mb_substr((string) $profile['name'], 0, 190) : null,
			'email' => isset($profile['email']) ? $profile['email'] : null, //contact only
			'created_at' => gmdate('Y-m-d H:i:s'),
		));
	}
}
```

Never look up an existing user by email in `signinCreateUser()`: a matching email isn't proof that it's the same person.
The core handles that safely, with the connect offer or `accounts_by_email`.

The sign-in page is `/signin`. To also answer `/login` (the default `login_path`), add a route:
```php
$config['routes'] = array(
	array('/login', 'signin', 'index'),
);
```

Then install at least one method plugin, or turn on the test sign-in while you build (see Settings).

## Using it

In any controller:

```php
$userId = $this->signinUserId();     //the signed-in user's id, or null
$userId = $this->requireSignIn();    //or send them to sign in, and back here afterwards
```

A link to the sign-in page can say where to come back to: `/signin?return=/orders/5`. Sign-out is a form, so other sites
can't sign people out:

```php
<form method="post" action="<?php echo h(basePath()); ?>/signin/logout">
	<?php echo csrfField(); ?>
	<button type="submit">Sign out</button>
</form>
```

### An account page

`signinAccount()` lists the user's sign-ins and the methods they can add. `views/signin/_account.php` shows them, with
Add links and Remove buttons:

```php
class AccountController extends ApplicationController{
	function index(){
		$this->values['signin'] = $this->signinAccount($this->requireSignIn());
	}
}
```
```php
<?php includePartial('signin/_account'); ?>
```

Adding a method takes the person through that method's sign-in, made fresh. How fresh depends on the provider: some
ask for the password again, but Google only has them choose their account, so someone using a browser that's already
signed in to Google can pass. A sign-in that already belongs to another account is never moved.

## Settings

All optional, in `$config['signin']`:

| Setting | Default | What it does |
| --- | --- | --- |
| `methods` | `null` | The method names to offer, in order, such as `array('google', 'passwordless')`. `null` offers every installed method. |
| `session_key` | `'user_id'` | The `$_SESSION` key holding the signed-in user's id. |
| `identities_table` | `'signin_identities'` | The table from the migration. |
| `user_column` | `'user_id'` | Its column holding the user's id. |
| `login_path` | `'/login'` | Where `requireSignIn()` sends people. |
| `after_sign_in` | `'/'` | Where people go after signing in, when there's nowhere to return to. |
| `after_sign_out` | `'/'` | Where people go after signing out. |
| `account_path` | `'/account'` | Your account page, where adding and removing methods return to. |
| `connect_path` | `'/signin/connect'` | The page offering to connect a new sign-in to an existing account. |
| `offer_connect` | `true` | Offer to connect a new sign-in whose verified email matches an existing account, instead of quietly making a second account. |
| `one_account_per_email` | `false` | Never let two accounts share a verified email. Such a sign-in must connect to the existing account, a new sign-in with an unverified email can't open an account, and a method whose email belongs to another account can't be added. Turns `offer_connect` on. |
| `accounts_by_email` | `false` | The verified email address is the account: every method with the same one signs in to the same account, without the connect offer. Turns `one_account_per_email` on. Read [One account per address](#one-account-per-address) first. |
| `dev_login` | `false` | Adds a test sign-in that asks only for a name. It's only used when `$config['env']` is `'dev'`. |

### One account per address

With `'accounts_by_email' => true`, someone who signed up with Google can later use an email link, or any other method,
with the same address and land in the same account:

- A new sign-in with a verified email that an account already has signs straight in to that account, and is added to it.
  Addresses are compared trimmed and with A-Z lowercased, and otherwise exactly.
- A new sign-in with an unverified email is refused, whether or not an account has that address. The person is asked to
  verify it or sign in the way they did before. One with no email at all gets its own account.
- A sign-in that's been used before always reaches its own account, even if its email changes to another account's.
- If two accounts already shared a verified email before you turned this on, both keep working, but a new sign-in with
  that email is refused and the users' ids are logged. Combine them yourself: the core never picks one.

The trade-off is trust. Each account is only as safe as the least careful method you enable, because any method that
says an address is verified opens the account with that address. Whoever controls the address controls the account, so
an address that passes to someone else (a former employee's, or an expired domain's) takes the account with it. Only
enable methods whose verification you trust. If that's too much, keep the default, where the person has to sign in to
the existing account before anything is connected.

Google is a case to know about. It only
[vouches for who owns an address now](https://developers.google.com/identity/gsi/web/guides/verify-google-id-token) when
it's a `@gmail.com` address or a Google Workspace one (the `hd` claim is set). For any other address, `email_verified`
means the person had it when they made their Google account, so a previous owner of the address could still get in.

### If `users.email` is unique

By default two accounts can have the same email: someone can choose "Make a separate account instead" on the connect
page, and a new sign-in with an unverified email always gets its own account. With a unique index on `users.email`, the
insert in `signinCreateUser()` fails in both cases. Either:

- drop the unique index (the email there is only contact information), or
- set `one_account_per_email` (or `accounts_by_email`) to `true`, which removes that button and refuses new accounts with unverified emails.

Without either, the separate account button returns to the connect page with a message, and a new sign-in with an
unverified email that's already in `users` is an error.

Both settings only know about verified emails from sign-ins. If `users` already had rows before you installed
pooch_signin, a new sign-in with one of their emails still fails on the index until that user has a verified sign-in.

## Writing a sign-in method

A method plugin registers its method once, from a file in its `composer.json` `autoload.files`:

```php
PoochSignin\Methods::register(new PoochSignin\Method(
	'google',          //its name: stored with every sign-in, so never change it
	'Google',          //what people see
	'/google/start',   //the page in the app that starts it
	null               //or a view such as 'passwordless/_form' to show on the sign-in page instead of a button
));
```

Its controller extends the app's `ApplicationController` and uses `PoochSignin\SignsIn`. Once it has proved who the
person is, it hands over to the core with one call, which signs them in (or adds the method to their account, or
offers to connect) and redirects:

```php
$this->signinComplete('google', $claims['sub'], array(
	'email' => $claims['email'] ?? null,
	'email_verified' => ($claims['email_verified'] ?? false) === true,
	'name' => $claims['name'] ?? null,
	'fresh' => $forcedFreshSignIn,
));
```

- The subject (`$claims['sub']` here) is the method's own stable id for the person, up to 255 bytes. It's matched
  exactly, so always send it in the same form.
  - For a provider such as Google or Facebook, use its account id, never an email address or display name, which can
    change hands.
  - For a method where the address itself is the identity, such as email links or a password with an email address, use
    the address, trimmed and lowercased.
- Set `email_verified` to `true` only when the method has proved the person controls the address. It's what allows
  the connect offer, and with `accounts_by_email` it alone opens the account with that address. A method that's wrong
  about it gives accounts away: an attacker could sign up with a password and the victim's address, then wait for the
  victim to arrive and share the account (account pre-hijacking).
  - Google and other providers: pass on their own claim, and only a real `true`. If the provider doesn't say, it's
    `false`.
  - Email links: always `true`, because opening the link is the proof.
  - Username and password: `false` until the address has been confirmed with an emailed link, and `false` again when
    the address changes.
- Always pass the `email` you have, even when it's unverified, so the core can refuse it where it must.
- `fresh`: while `$this->signinNeedsFreshSignIn('google')` is true, the person is adding this method or confirming an
  account, so make them sign in again and pass `'fresh' => true`. With an OAuth provider, ask for the strongest check
  it supports: `prompt=login` and `max_age=0` where they work, and check `auth_time` if it sends one. Google [doesn't
  support asking people to sign in again](https://developers.google.com/identity/siwg/security-bundle), so there use
  `prompt=select_account`, and say so in your plugin's README. Never pass `true` for a sign-in that started before the
  person asked to add or confirm, or that the provider finished without showing them anything. Adding and confirming
  are refused without it. A method that always asks for proof, such as a password, can always pass `true`.
- When the method fails (canceled, a bad code), call `$this->signinFailed('google', 'Sign-in was canceled.')`. It
  shows the message where the person started.

## Tests

```shell
composer install
vendor/bin/phpunit
```

The database tests use MySQL at 127.0.0.1 as root with no password, in a database named `pooch_signin_test`. Set
`DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` and `DB_TEST_DATABASE` to use another. Without a server they're skipped.
