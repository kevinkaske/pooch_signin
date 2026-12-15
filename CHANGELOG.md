# Changelog

What changed in each release of pooch_signin.

## [0.2.0] - 2026-12-15
- New setting `accounts_by_email`, off by default: the verified email address is the account, so every method with the
  same one signs in to the same account without the connect offer. Unverified emails never match, and can't open an
  account. Read "One account per address" in the README before turning it on.
- For method plugins: the README spells out what `email_verified` must mean, because with `accounts_by_email` it alone
  opens an account.
- The README says what counts as a fresh sign-in when a provider, such as Google, can't make people sign in again.

## [0.1.0] - 2026-12-15
The first version: accounts that any number of sign-in methods can share.

- `SignedIn` for every controller: `signinUserId()`, `requireSignIn()`, `signinAccount()`.
- `SignsIn` for method plugins: `signinComplete()`, `signinFailed()`, `signinNeedsFreshSignIn()`.
- `SigninActions` and `setup/`: the sign-in page, sign-out, adding and removing methods, the offer to connect a new
  sign-in to an account with the same verified email, and a test sign-in for development.
- Sign-ins are stored by method and subject, and only ever match exactly. The subject is the provider's account id, or
  the trimmed, lowercased address for methods where the email address is the identity.
- "Make a separate account instead" goes back to the connect page with a message when a unique index, such as one on
  `users.email`, refuses the new user. The README says how to set up an app whose `users.email` is unique.

[0.2.0]: https://github.com/kevinkaske/pooch_signin/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/kevinkaske/pooch_signin/releases/tag/v0.1.0
