# Changelog

What changed in each release of pooch_signin.

## Unreleased
The first version: accounts that any number of sign-in methods can share.

- `SignedIn` for every controller: `signinUserId()`, `requireSignIn()`, `signinAccount()`.
- `SignsIn` for method plugins: `signinComplete()`, `signinFailed()`, `signinNeedsFreshSignIn()`.
- `SigninActions` and `setup/`: the sign-in page, sign-out, adding and removing methods, the offer to connect a new
  sign-in to an account with the same verified email, and a test sign-in for development.
- Sign-ins are stored by method and subject, and only ever match exactly. The subject is the provider's account id, or
  the trimmed, lowercased address for methods where the email address is the identity.
